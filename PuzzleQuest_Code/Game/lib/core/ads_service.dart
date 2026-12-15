import 'dart:async';
import 'package:flutter/foundation.dart';
import 'package:google_mobile_ads/google_mobile_ads.dart';
import 'package:shared_preferences/shared_preferences.dart';
import 'session.dart';
import 'api.dart';
import 'ad_policy.dart';
import 'reward_confirmation.dart';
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
    final bearer=session.api.token;
    bool current()=>session.foreground&&bearer!=null&&session.api.token==bearer&&!session.offline;
    if(!current()||!policy.interstitialEnabled || !policy.canServe ||
       !session.authenticated || session.offline)return;
    final unit=policy.unit('interstitial');
    if(unit==null)return;
    try {
      final decision=await session.api.post('ads/interstitial/authorize',
          {'attempt_id':attemptId});
      if(!current()||decision['eligible']!=true)return;
      final loaded=Completer<InterstitialAd?>();
      var abandoned=false;
      await MobileAds.instance.initialize();
      if(!current())return;
      await InterstitialAd.load(adUnitId:unit,request:const AdRequest(),
        adLoadCallback:InterstitialAdLoadCallback(
          onAdLoaded:(ad){
            if(abandoned||loaded.isCompleted||!current()){
              unawaited(ad.dispose());if(!loaded.isCompleted)loaded.complete(null);
            }else loaded.complete(ad);
          },
          onAdFailedToLoad:(_){
            if(!loaded.isCompleted)loaded.complete(null);
          },
        ),
      );
      final ad=await loaded.future.timeout(const Duration(seconds:6),
        onTimeout:(){abandoned=true;return null;});
      if(ad==null)return;
      if(!current()||!policy.interstitialEnabled||!policy.canServe){await ad.dispose();return;}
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

  static bool _rewardedInFlight=false;

  Future<Map<String,dynamic>> showRewarded({required String attemptId,required String kind}) async {
    if(_rewardedInFlight)throw const RewardedAdException('in_progress');
    _rewardedInFlight=true;
    try{
      return await _showRewarded(attemptId:attemptId,kind:kind);
    }finally{
      _rewardedInFlight=false;
    }
  }

  Future<Map<String,dynamic>> _showRewarded({required String attemptId,required String kind}) async {
    final bearer=session.api.token;
    final originalPlayer=session.player['id'];
    bool sameAccount()=>session.api.token==bearer&&session.player['id']==originalPlayer;
    bool active()=>sameAccount()&&session.foreground&&!session.offline;
    void ensureActive(){if(!active())throw const RewardedAdException('unavailable');}
    ensureActive();
    // Re-check publisher settings and privacy consent on an explicit ad tap.
    // Never bypass the live-gate, Google UMP or server-authoritative reward.
    if(!testAds && session.authenticated && !session.offline){
      await PuzzleAdPolicy.instance.ensurePrivacyConsent();
      ensureActive();
      await PuzzleAdPolicy.instance.refresh(session.api);
      ensureActive();
    }
    if(!PuzzleAdPolicy.instance.rewardedEnabled)throw const RewardedAdException('not_ready');
    if (testAds) {
      await previewTestAd();
      return {'test_ad': true};
    }
    if (!buildConfigured || !PuzzleAdPolicy.instance.canServe)
      throw const RewardedAdException('not_ready');
    // Persist only a genuinely earned impression while Google SSV is pending.
    // This survives navigation and process death without issuing another ad.
    final playerId=originalPlayer;
    final pendingKey=playerId==null?null:'pq.rewarded.pending.$playerId.$attemptId.$kind';
    final SharedPreferences? pendingPrefs=pendingKey==null
        ? null : await SharedPreferences.getInstance();
    ensureActive();
    final saved=pendingKey==null?null:pendingPrefs?.getString(pendingKey);
    if(saved!=null && saved.isNotEmpty){
      try{
        final outcome=await _checkReward(saved,expectedBearer:bearer);
        ensureActive();
        if(outcome['ad_not_completed']==true ||
            (outcome['confirmed']==true && (kind!='full_image' ||
            !arr(outcome['entitlements']).any((e)=>
              obj(e)['source']=='rewarded' && obj(e)['state']=='granted')))){
          await pendingPrefs!.remove(pendingKey!);
        }
        // Keep an unconsumed verified image entitlement recoverable if its
        // activation failed or the player navigated before opening it.
        return outcome;
      }catch(_){
        ensureActive();
        return {'verification_pending':true,'reward_request_id':saved};
      }
    }
    final platform=defaultTargetPlatform==TargetPlatform.iOS?'ios':'android';
    Map<String,dynamic> request;
    try {
      request=await session.api.post('ads/requests',
        {'attempt_id':attemptId,'type':kind,'platform':platform});
    }on ApiException catch(e){
      // A delayed Google callback may have credited the same first-time reward
      // after the previous attempt timed out. Never show a second ad for it.
      if(kind=='bonus_coins' && e.message=='bonus_already_claimed'){
        ensureActive();
        await session.refreshPlayer();
        ensureActive();
        return {'already_granted':true};
      }
      rethrow;
    }
    ensureActive();
    final rewardId='${request['reward_request_id']}';
    final ssv=obj(request['ssv']);
    final unit='${request['ad_unit']}';
    if(rewardId=='null'||unit.isEmpty)throw const RewardedAdException('not_ready');
    // If a prior attempt was verified, grant its outcome without another ad.
    if(request['reused']==true){
      try{
        final previous=await _checkReward(rewardId,expectedBearer:bearer);
        ensureActive();
        if(previous['confirmed']==true)return previous;
      }catch(_){ /* Prior attempt may have failed before showing an ad. */ }
    }
    ensureActive();
    await MobileAds.instance.initialize();
    ensureActive();
    final loaded=Completer<RewardedAd>();
    var timedOut=false;
    try {
      await RewardedAd.load(adUnitId:unit,request:const AdRequest(),
        rewardedAdLoadCallback:RewardedAdLoadCallback(
          onAdLoaded:(ad) {
            if(timedOut || loaded.isCompleted)unawaited(ad.dispose());
            else loaded.complete(ad);
          },
          onAdFailedToLoad:(error) {
            if(!timedOut && !loaded.isCompleted){
              loaded.completeError(RewardedAdException(
                error.code==3?'no_fill':'unavailable'));
            }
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
    final earnedOnDevice=Completer<void>();
    Future<bool>? persistedEarnedProof;
    try {
      ensureActive();
      await ad.setServerSideOptions(ServerSideVerificationOptions(
        userId:'${ssv['user_id']}', customData:'${ssv['custom_data']}',
      ));
      ad.fullScreenContentCallback=FullScreenContentCallback<RewardedAd>(
        onAdDismissedFullScreenContent:(_) {
          if(!finished.isCompleted)finished.complete();
        },
        onAdFailedToShowFullScreenContent:(_,error) {
          if(!finished.isCompleted) {
            finished.completeError(const RewardedAdException('unavailable'));
          }
        },
      );
      ensureActive();
      await ad.show(onUserEarnedReward:(_, reward) {
        // SDK acknowledgement is UX-only: NEVER credit the wallet here.
        if(!earnedOnDevice.isCompleted)earnedOnDevice.complete();
        if(pendingPrefs!=null && pendingKey!=null){
          persistedEarnedProof=pendingPrefs.setString(pendingKey,rewardId);
        }
      });
      // Normally dismissal resolves immediately. Mediation SDKs occasionally
      // omit a dismissal event; release the loading state shortly after the
      // actual SDK reward event instead of spinning for three minutes.
      await Future.any(<Future<void>>[
        finished.future,
        earnedOnDevice.future.then((_) async {
          await Future<void>.delayed(const Duration(seconds:12));
        }),
      ]).timeout(const Duration(seconds:90),
        onTimeout:()=>throw const RewardedAdException('unavailable'));
    } finally {await ad.dispose();}
    // Different mediation adapters may fire "earned" after "dismissed".
    if(!earnedOnDevice.isCompleted){
      try {
        await earnedOnDevice.future.timeout(const Duration(seconds:2));
      }on TimeoutException{
        // No trusted client-side completion signal yet. Still perform one
        // authenticated status lookup in case Google SSV already arrived.
      }
    }
    // Do not race a fast status reply against the durable, on-device proof.
    if(persistedEarnedProof!=null) {
      try { await persistedEarnedProof; } catch (_) {
        // An already signed server grant remains valid, even if disk fails.
      }
    }
    ensureActive();
    if(!earnedOnDevice.isCompleted){
      try {
        final outcome=await _checkReward(rewardId,expectedBearer:bearer);
        ensureActive();
        if(outcome['confirmed']==true)return outcome;
      }catch(_){}
      return {'ad_not_completed':true,'reward_request_id':rewardId};
    }

    // Confirmation can be delayed independently of the SDK. Cap polling at
    // ten seconds (including network errors), release the button in all cases,
    // and let the player check again WITHOUT replaying an advertisement.
    Map<String,dynamic>? grantedResponse;
    final confirmed=await const RewardConfirmationPoller().waitForGrant(()async{
      final response=await session.api.get('ads/requests/$rewardId');
      if(obj(response['request'])['state']=='granted'){
        grantedResponse=response;
        return true;
      }
      return false;
    },isActive:active).timeout(const Duration(seconds:10),onTimeout:()=>false);
    ensureActive();
    if(confirmed && grantedResponse!=null){
      final result=RewardGrantResult.fromServer(rewardId,grantedResponse!);
      if(result['confirmed']==true){
        await _refreshConfirmedBalance(expectedBearer:bearer);
        ensureActive();
        if(pendingPrefs!=null && pendingKey!=null && kind!='full_image'){
          await pendingPrefs.remove(pendingKey);
        }
        return result;
      }
    }
    return {'verification_pending':true,'reward_request_id':rewardId};
  }

  /// Recover the SDK-earned SSV proof after navigation or process restart.
  /// Merely owning a request ID never authorizes a reward.
  Future<String?> pendingRewardId({
    required String attemptId,required String kind,
  }) async {
    final playerId=session.player['id'];
    if(playerId==null || !session.authenticated)return null;
    final prefs=await SharedPreferences.getInstance();
    final value=prefs.getString('pq.rewarded.pending.$playerId.$attemptId.$kind');
    return value==null || value.isEmpty?null:value;
  }

  /// A signed SSV notification can arrive after the ad closes. Reconcile it
  /// automatically, not just after a manual "Check reward" button press.
  /// A watcher can be abandoned when its route is disposed; the persisted
  /// earned proof is used to restart verification on a future visit.
  Future<Map<String,dynamic>> waitForGrant({
    required String attemptId,required String kind,required String requestId,
    bool Function()? isActive,
    PendingRewardWatcher watcher=const PendingRewardWatcher(),
  }) async {
    final bearer=session.api.token;
    final playerId=session.player['id'];
    bool active()=>bearer!=null&&session.api.token==bearer&&session.player['id']==playerId&&session.foreground&&(isActive?.call()??true);
    final result=await watcher.watch(() async {
      final response=await session.api.get('ads/requests/$requestId');
      final request=obj(response['request']);
      if(request['attempt_id']?.toString()!=attemptId ||
         request['type']?.toString()!=kind) {
        throw const FormatException('Reward request binding mismatch');
      }
      return RewardGrantResult.fromServer(requestId,response);
    },requestId:requestId,isActive:active);
    if(!active())return {'verification_pending':true,'reward_request_id':requestId};
    if(result['confirmed']==true){
      await _refreshConfirmedBalance(expectedBearer:bearer);
      if(!active())return {'verification_pending':true,'reward_request_id':requestId};
      if(kind!='full_image'){
        if(playerId!=null){
          final prefs=await SharedPreferences.getInstance();
          await prefs.remove('pq.rewarded.pending.$playerId.$attemptId.$kind');
        }
      }
    } else if(result['ad_not_completed']==true){
      if(playerId!=null){
        final prefs=await SharedPreferences.getInstance();
        await prefs.remove('pq.rewarded.pending.$playerId.$attemptId.$kind');
      }
    }
    return result;
  }

  static bool _backgroundChecking=false;
  static final Set<String> _backgroundConfirmed={};
  static String? _backgroundBearer;
  static int _backgroundCursor=0;
  static bool _balanceRefreshPending=false;

  /// Session-wide, passive recovery continues even after leaving the result
  /// screen; no ad can be re-shown and no client-side grant is possible.
  static Future<void> reconcilePendingInBackground(PuzzleSession session) async {
    if(_backgroundChecking || !session.foreground || !session.authenticated || session.offline)return;
    final bearer=session.api.token;
    if(_backgroundBearer!=bearer){_backgroundBearer=bearer;_backgroundConfirmed.clear();_backgroundCursor=0;_balanceRefreshPending=false;}
    final playerId=session.player['id'];
    if(playerId==null)return;
    _backgroundChecking=true;
    try{
      final prefs=await SharedPreferences.getInstance();
      final prefix='pq.rewarded.pending.$playerId.';
      final keys=prefs.getKeys().where((k){
        if(!k.startsWith(prefix))return false;
        final id=prefs.getString(k);
        return id!=null&&id.isNotEmpty&&!_backgroundConfirmed.contains('$playerId:$id');
      }).toList()..sort();
      final start=keys.isEmpty?0:_backgroundCursor%keys.length;
      final batch=List.generate(keys.length.clamp(0,12).toInt(),(i)=>keys[(start+i)%keys.length]);
      _backgroundCursor=start+batch.length;
      for(final key in batch){
        if(!session.foreground||session.api.token!=bearer)return;
        final requestId=prefs.getString(key);
        if(requestId==null||requestId.isEmpty)continue;
        if(_backgroundConfirmed.contains('$playerId:$requestId'))continue;
        try{
          final response=await session.api.get('ads/requests/$requestId',background:true)
            .timeout(const Duration(seconds:5));
          if(session.api.token!=bearer||!session.foreground)return;
          final outcome=RewardGrantResult.fromServer(requestId,response);
          if(outcome['confirmed']==true){
            if(_backgroundConfirmed.length>=256)_backgroundConfirmed.remove(_backgroundConfirmed.first);
            if(_backgroundConfirmed.add('$playerId:$requestId'))_balanceRefreshPending=true;
            // Keep the proof until the original screen consumes it, especially
            // for full-image entitlements awaiting activation.
          }else if(outcome['ad_not_completed']==true){
            await prefs.remove(key);
          }
        }catch(_){/* Intermittent network failure is not a denied reward. */}
      }
      if(_balanceRefreshPending&&session.api.token==bearer&&session.foreground){
        try{await session.refreshPlayer(background:true).timeout(const Duration(seconds:6));
          if(session.api.token==bearer)_balanceRefreshPending=false;
        }catch(_){/* Keep pending until a later authenticated refresh succeeds. */}
      }
    }finally{_backgroundChecking=false;}
  }

  /// Called only after the server accepted activation of the verified preview.
  Future<void> clearUsedPreview(String attemptId) async {
    final playerId=session.player['id'];
    if(playerId==null)return;
    try {
      final prefs=await SharedPreferences.getInstance();
      await prefs.remove('pq.rewarded.pending.$playerId.$attemptId.full_image');
    }catch(_){ /* Storage issues must not suppress a valid preview. */ }
  }

  Future<Map<String,dynamic>> _checkReward(String requestId,{required String? expectedBearer}) async {
    if(session.api.token!=expectedBearer)throw const RewardedAdException('unavailable');
    final response=await session.api.get('ads/requests/$requestId')
      .timeout(const Duration(seconds:6));
    final result=RewardGrantResult.fromServer(requestId,response);
    if(session.api.token!=expectedBearer)throw const RewardedAdException('unavailable');
    if(result['confirmed']==true)await _refreshConfirmedBalance(expectedBearer:expectedBearer);
    if(session.api.token!=expectedBearer)throw const RewardedAdException('unavailable');
    return result;
  }

  Future<void> _refreshConfirmedBalance({required String? expectedBearer}) async {
    if(expectedBearer==null||session.api.token!=expectedBearer)return;
    try {
      await session.refreshPlayer().timeout(const Duration(seconds:5));
    }catch(_){
      // The signed reward is already granted server-side. Transient /me
      // failures should not leave the rewarded CTA spinning indefinitely.
    }
  }

}
