import 'dart:async';
import 'package:flutter/foundation.dart';
import 'package:google_mobile_ads/google_mobile_ads.dart';
import 'session.dart';
import 'api.dart';
import 'ad_policy.dart';
import 'models.dart';

/// Ads never grant resources locally. Only a signed Google SSV callback to
/// Laravel can change a wallet or add a preview entitlement.
class RewardedAdException implements Exception {
  const RewardedAdException(this.code);
  final String code;
  @override String toString() => 'RewardedAdException($code)';
}

class RewardedAdsService {
  RewardedAdsService(this.session);
  final PuzzleSession session;
  static const bool buildConfigured = bool.fromEnvironment('ADMOB_CONFIGURED',defaultValue:false);
  static bool get testAds => PuzzleAdPolicy.testMode;
  static bool get canPreviewTestAd => testAds && PuzzleAdPolicy.supportedMobile;

  static Future<void> previewTestAd() async {
    if (!canPreviewTestAd) throw StateError('Test ads require a mobile debug build');
    final adUnit=PuzzleAdPolicy.instance.unit('rewarded');
    if(adUnit==null)throw StateError('Test rewarded ad unit unavailable');
    await MobileAds.instance.initialize();
    final loaded = Completer<RewardedAd>();
    await RewardedAd.load(adUnitId: adUnit, request: const AdRequest(),
      rewardedAdLoadCallback: RewardedAdLoadCallback(
        onAdLoaded: (ad) {
          if (loaded.isCompleted) {
            unawaited(ad.dispose());
          } else {
            loaded.complete(ad);
          }
        },
        onAdFailedToLoad: (error) {
          if (!loaded.isCompleted) loaded.completeError(StateError(error.message));
        },
      ),
    );
    final ad = await loaded.future.timeout(const Duration(seconds: 30), onTimeout: () {
      final error = TimeoutException('Test ad did not load');
      // Complete the original future too, so a late ad gets disposed.
      loaded.completeError(error);
      throw error;
    });
    final closed = Completer<void>();
    ad.fullScreenContentCallback = FullScreenContentCallback<RewardedAd>(
      onAdDismissedFullScreenContent: (_) => closed.complete(),
      onAdFailedToShowFullScreenContent: (_, error) => closed.completeError(StateError(error.message)),
    );
    try {
      await ad.show(onUserEarnedReward: (_, _) {});
      await closed.future.timeout(const Duration(minutes: 3));
    } finally {
      await ad.dispose();
    }
  }

  /// Explicit QA preview: bypasses frequency caps but never records an
  /// authorization or grants a reward. This action is unavailable in paid builds.
  static Future<void> previewTestInterstitial() async {
    if(!canPreviewTestAd)throw StateError('QA-only ad preview');
    final unit=PuzzleAdPolicy.instance.unit('interstitial');
    if(unit==null)throw StateError('Google demo interstitial unavailable');
    final loaded=Completer<InterstitialAd?>();
    await MobileAds.instance.initialize();
    await InterstitialAd.load(adUnitId:unit,request:const AdRequest(),
      adLoadCallback:InterstitialAdLoadCallback(
        onAdLoaded:(ad){
          if(loaded.isCompleted)unawaited(ad.dispose());
          else loaded.complete(ad);
        },
        onAdFailedToLoad:(error){
          if(!loaded.isCompleted)loaded.completeError(StateError('$error'));
        },
      ),
    );
    final ad=await loaded.future.timeout(const Duration(seconds:20));
    if(ad==null)return;
    final finished=Completer<void>();
    ad.fullScreenContentCallback=FullScreenContentCallback<InterstitialAd>(
      onAdDismissedFullScreenContent:(_){
        if(!finished.isCompleted)finished.complete();
      },
      onAdFailedToShowFullScreenContent:(_,error){
        if(!finished.isCompleted)finished.completeError(StateError('$error'));
      },
    );
    try{
      await ad.show();
      await finished.future.timeout(const Duration(minutes:2));
    }finally{await ad.dispose();}
  }

  /// Only the deliberate Next Level action may call this method.
  /// No interstitial is shown on opening the app, during puzzle play or exit.
  static Future<void> showBetweenLevels(PuzzleSession session,String attemptId) async {
    final policy=PuzzleAdPolicy.instance;
    if(!policy.interstitialEnabled || !policy.canServe ||
       !session.authenticated || session.offline)return;
    final unit=policy.unit('interstitial');
    if(unit==null)return;
    try {
      final decision=await session.api.post('ads/interstitial/authorize',
          {'attempt_id':attemptId});
      if(decision['eligible']!=true)return;
      final loaded=Completer<InterstitialAd?>();
      await MobileAds.instance.initialize();
      await InterstitialAd.load(adUnitId:unit,request:const AdRequest(),
        adLoadCallback:InterstitialAdLoadCallback(
          onAdLoaded:(ad){
            if(loaded.isCompleted){unawaited(ad.dispose());}
            else loaded.complete(ad);
          },
          onAdFailedToLoad:(_){
            if(!loaded.isCompleted)loaded.complete(null);
          },
        ),
      );
      final ad=await loaded.future.timeout(const Duration(seconds:6),
        onTimeout:()=>null);
      if(ad==null)return;
      final done=Completer<void>();
      ad.fullScreenContentCallback=FullScreenContentCallback<InterstitialAd>(
        onAdDismissedFullScreenContent:(_){
          if(!done.isCompleted)done.complete();
        },
        onAdFailedToShowFullScreenContent:(_,__){
          if(!done.isCompleted)done.complete();
        },
      );
      try {
        await ad.show();
        await done.future.timeout(const Duration(minutes:2));
      } finally {await ad.dispose();}
    }catch(_){
      // No network/ad fill: continue to the requested next stage normally.
    }
  }

  Future<Map<String,dynamic>> showRewarded({required String attemptId,required String kind}) async {
    if(!PuzzleAdPolicy.instance.rewardedEnabled)throw const RewardedAdException('not_ready');
    if (testAds) {
      await previewTestAd();
      return {'test_ad': true};
    }
    if (!buildConfigured || !PuzzleAdPolicy.instance.canServe)
      throw const RewardedAdException('not_ready');
    final platform=defaultTargetPlatform==TargetPlatform.iOS?'ios':'android';
    Map<String,dynamic> request;
    try {
      request=await session.api.post('ads/requests',
        {'attempt_id':attemptId,'type':kind,'platform':platform});
    }on ApiException catch(e){
      // A delayed Google callback may have credited the same first-time reward
      // after the previous attempt timed out. Never show a second ad for it.
      if(kind=='bonus_coins' && e.message=='bonus_already_claimed'){
        await session.refreshPlayer();
        return {'already_granted':true};
      }
      rethrow;
    }
    final rewardId='${request['reward_request_id']}';
    final ssv=obj(request['ssv']);
    final unit='${request['ad_unit']}';
    if(rewardId=='null'||unit.isEmpty)throw const RewardedAdException('not_ready');
    // Reconciles a callback received before a retry, without charging another
    // ad impression. This is display-only until the server confirms SSV.
    if(request['reused']==true){
      try {
        final status=await session.api.get('ads/requests/$rewardId');
        if(obj(status['request'])['state']=='granted'){
          await session.refreshPlayer();
          return {'already_granted':true};
        }
      }catch(_){ /* Try a new impression for the same pending SSV request. */ }
    }
    await MobileAds.instance.initialize();
    final loaded=Completer<RewardedAd>();
    var timedOut=false;
    try {
      await RewardedAd.load(adUnitId:unit,request:const AdRequest(),
        rewardedAdLoadCallback:RewardedAdLoadCallback(
          onAdLoaded:(ad) {
            if(timedOut || loaded.isCompleted)unawaited(ad.dispose());
            else loaded.complete(ad);
          },
          onAdFailedToLoad:(_) {
            if(!timedOut && !loaded.isCompleted)
              loaded.completeError(const RewardedAdException('unavailable'));
          },
        ));
    }catch(_){
      throw const RewardedAdException('unavailable');
    }
    final RewardedAd ad;
    try {
      ad=await loaded.future.timeout(const Duration(seconds:30),
        onTimeout:(){
          timedOut=true;
          throw const RewardedAdException('unavailable');
        });
    }on RewardedAdException{rethrow;}
    catch(_){throw const RewardedAdException('unavailable');}
    final finished=Completer<void>();
    try {
      await ad.setServerSideOptions(ServerSideVerificationOptions(
        userId:'${ssv['user_id']}', customData:'${ssv['custom_data']}',
      ));
      ad.fullScreenContentCallback=FullScreenContentCallback<RewardedAd>(
        onAdDismissedFullScreenContent:(_) {if(!finished.isCompleted)finished.complete();},
        onAdFailedToShowFullScreenContent:(_,error) {
          if(!finished.isCompleted)finished.completeError(const RewardedAdException('unavailable'));
        },
      );
      await ad.show(onUserEarnedReward:(_, reward){
        // Google confirmation on device is NOT an SSV grant.
      });
      await finished.future.timeout(const Duration(minutes:3));
    } finally {await ad.dispose();}
    for(var i=0;i<12;i++){
      await Future<void>.delayed(const Duration(seconds:2));
      try {
        final status=await session.api.get('ads/requests/$rewardId');
        if(obj(status['request'])['state']=='granted') {
          await session.refreshPlayer();
          return status;
        }
      }catch(_){
        // Transient network failures must not be reported as revoked rewards.
      }
    }
    // Do not award anything locally: an authenticated SSV callback may still
    // arrive later and the UI can reconcile the same request on retry.
    return {'verification_pending':true,'reward_request_id':rewardId};
  }
}
