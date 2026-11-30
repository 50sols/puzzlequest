import 'package:flutter/foundation.dart';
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
  int minMinutes=8,minLevels=3,maxThirtyMinutes=3;
  Map<String,String> units={};
  static bool get supportedMobile => !kIsWeb &&
    (defaultTargetPlatform==TargetPlatform.android ||
     defaultTargetPlatform==TargetPlatform.iOS);
  bool get canServe=>supportedMobile &&
      (testMode || (productionBuildConfigured && productionLive));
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
  Future<void> refresh(ApiClient api) async {
    if(api.token==null)return;
    try{
      final settings=await api.get('ads/config');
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
      productionLive=false; // Fail closed for production on API outage.
      notifyListeners();
    }
  }
}
