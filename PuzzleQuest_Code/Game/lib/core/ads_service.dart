import 'dart:async';
import 'package:flutter/foundation.dart';
import 'package:google_mobile_ads/google_mobile_ads.dart';
import 'session.dart';
import 'ad_policy.dart';
import 'models.dart';

/// Ads never grant resources locally. Only a signed Google SSV callback to
/// Laravel can change a wallet or add a preview entitlement.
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
    if(!PuzzleAdPolicy.instance.rewardedEnabled)throw StateError('Rewarded ads disabled');
    if (testAds) {
      await previewTestAd();
      return {'test_ad': true};
    }
    if (!buildConfigured || !PuzzleAdPolicy.instance.canServe)
      throw StateError('Production AdMob has not passed the go-live gate');
    final platform=defaultTargetPlatform==TargetPlatform.iOS?'ios':'android';
    final request=await session.api.post('ads/requests',
      {'attempt_id':attemptId,'type':kind,'platform':platform});
    final rewardId='${request['reward_request_id']}';
    final ssv=obj(request['ssv']);
    final unit='${request['ad_unit']}';
    if(rewardId=='null'||unit.isEmpty)throw StateError('Invalid ad configuration');
    await MobileAds.instance.initialize();
    final loaded=Completer<RewardedAd>();
    await RewardedAd.load(adUnitId:unit,request:const AdRequest(),
      rewardedAdLoadCallback:RewardedAdLoadCallback(
        onAdLoaded:loaded.complete,
        onAdFailedToLoad:(e)=>loaded.completeError(StateError('Ad unavailable: $e')),
      ));
    final ad=await loaded.future.timeout(const Duration(seconds:30));
    final finished=Completer<void>();
    try {
      await ad.setServerSideOptions(ServerSideVerificationOptions(
        userId:'${ssv['user_id']}', customData:'${ssv['custom_data']}',
      ));
      ad.fullScreenContentCallback=FullScreenContentCallback<RewardedAd>(
        onAdDismissedFullScreenContent:(_) {if(!finished.isCompleted)finished.complete();},
        onAdFailedToShowFullScreenContent:(_,error) {
          if(!finished.isCompleted)finished.completeError(StateError('$error'));
        },
      );
      await ad.show(onUserEarnedReward:(_, reward){
        // Google confirmation on device is NOT an SSV grant.
      });
      await finished.future.timeout(const Duration(minutes:3));
    } finally {await ad.dispose();}
    for(var i=0;i<12;i++){
      await Future<void>.delayed(const Duration(seconds:2));
      final status=await session.api.get('ads/requests/$rewardId');
      if(obj(status['request'])['state']=='granted') {
        await session.refreshPlayer();
        return status;
      }
    }
    throw StateError('Waiting for verified AdMob callback; no reward has been granted yet');
  }
}
