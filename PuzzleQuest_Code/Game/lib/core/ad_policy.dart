import 'dart:async';
import 'package:flutter/foundation.dart';
import 'package:google_mobile_ads/google_mobile_ads.dart';
import 'api.dart';

/// QA builds always use Google's demo units, including release-mode QA APKs.
/// No paid request is possible without a separate publisher-approved build.
class PuzzleAdPolicy extends ChangeNotifier {
  PuzzleAdPolicy._();
  static final instance=PuzzleAdPolicy._();
  static const testMode=bool.fromEnvironment('ADS_TEST_MODE',defaultValue:true);
  static const productionBuildConfigured=
      bool.fromEnvironment('ADMOB_CONFIGURED',defaultValue:false);

  bool bannerEnabled=true, rewardedEnabled=true, interstitialEnabled=true;
  bool productionLive=false;
  bool _consentReady=false;
  bool privacyOptionsRequired=false;
  Future<void>? _consentTask;
  int minMinutes=8,minLevels=3,maxThirtyMinutes=3;
  Map<String,String> units={};
  static bool get supportedMobile => !kIsWeb &&
    (defaultTargetPlatform==TargetPlatform.android ||
     defaultTargetPlatform==TargetPlatform.iOS);
  bool get canServe=>supportedMobile &&
      (testMode || (productionBuildConfigured && productionLive && _consentReady));

  /// Google's UMP must decide whether requests are allowed before any paid ad.
  /// One request per launch; on failure serve no ads, never guess consent.
  Future<void> ensurePrivacyConsent() {
    if(testMode || !productionBuildConfigured || !supportedMobile)return Future.value();
    return _consentTask ??= _gatherPrivacyConsent();
  }
  Future<void> _gatherPrivacyConsent() async {
    final done=Completer<void>();
    Future<void> complete() async {
      try {
        _consentReady=await ConsentInformation.instance.canRequestAds();
        privacyOptionsRequired=(await ConsentInformation.instance
          .getPrivacyOptionsRequirementStatus())==PrivacyOptionsRequirementStatus.required;
      }catch(_) {
        _consentReady=false;
        privacyOptionsRequired=false;
      }
      notifyListeners();
      if(!done.isCompleted)done.complete();
    }
    try {
      ConsentInformation.instance.requestConsentInfoUpdate(
        ConsentRequestParameters(),
        () { ConsentForm.loadAndShowConsentFormIfRequired((_) {
          unawaited(complete());
        }); },
        (_) {unawaited(complete());},
      );
      await done.future.timeout(const Duration(seconds:40));
    }catch(_){
      _consentReady=false;
      notifyListeners();
    }
  }
  Future<void> showPrivacyOptions() async {
    if(!privacyOptionsRequired)return;
    final done=Completer<void>();
    ConsentForm.showPrivacyOptionsForm((_) async {
      try {
        _consentReady=await ConsentInformation.instance.canRequestAds();
      }catch(_){_consentReady=false;}
      notifyListeners();
      if(!done.isCompleted)done.complete();
    });
    await done.future.timeout(const Duration(seconds:40));
  }
  String? unit(String format){
    if(!canServe)return null;
    final android=defaultTargetPlatform==TargetPlatform.android;
    if(testMode){
      switch(format){
        case 'banner':return android
          ?'ca-app-pub-3940256099942544/9214589741'
          :'ca-app-pub-3940256099942544/2435281174';
        case 'interstitial':return android
          ?'ca-app-pub-3940256099942544/1033173712'
          :'ca-app-pub-3940256099942544/4411468910';
        case 'rewarded':return android
          ?'ca-app-pub-3940256099942544/5224354917'
          :'ca-app-pub-3940256099942544/1712485313';
      }
      return null;
    }
    final key='${android?'android':'ios'}_$format';
    final id=units[key];
    return id!=null && RegExp(r'^ca-app-pub-[0-9]{16}/[0-9]{10}$').hasMatch(id)
        ?id:null;
  }
  ApiClient? _refreshClient;
  String? _refreshBearer;
  Future<void>? _refreshTask;
  int _refreshEpoch=0;
  Future<void> refresh(ApiClient api) {
    final bearer=api.token;
    if(identical(_refreshClient,api)&&_refreshBearer==bearer&&_refreshTask!=null)return _refreshTask!;
    final epoch=++_refreshEpoch;
    _refreshClient=api;_refreshBearer=bearer;
    late final Future<void> task;
    task=_refresh(api,bearer,epoch).whenComplete((){if(identical(_refreshTask,task))_refreshTask=null;});
    _refreshTask=task;return task;
  }
  Future<void> _refresh(ApiClient api,String? bearer,int epoch) async {
    if(bearer==null){productionLive=false;units={};notifyListeners();return;}
    try{
      final settings=await api.get('ads/config');
      if(epoch!=_refreshEpoch||api.token!=bearer)return;
      bannerEnabled=settings['banner_enabled']==true;
      rewardedEnabled=settings['rewarded_enabled']==true;
      interstitialEnabled=settings['interstitial_enabled']==true;
      productionLive=settings['production_live']==true;
      minMinutes=(settings['min_minutes'] as num?)?.toInt()??8;
      minLevels=(settings['min_levels'] as num?)?.toInt()??3;
      maxThirtyMinutes=(settings['max_30min'] as num?)?.toInt()??3;
      final raw=settings['units'];
      units=raw is Map?raw.map<String,String>((key,value)=>MapEntry('$key','$value'))
          :<String,String>{};
      notifyListeners();
    }catch(_){
      if(epoch!=_refreshEpoch||api.token!=bearer)return;
      productionLive=false;units={}; // Fail closed on API outage.
      notifyListeners();
    }
  }
}
