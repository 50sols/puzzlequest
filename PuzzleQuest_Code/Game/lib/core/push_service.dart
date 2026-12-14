import 'dart:async';
import 'package:firebase_core/firebase_core.dart';
import 'package:firebase_messaging/firebase_messaging.dart';
import 'package:flutter/foundation.dart';
import 'package:flutter/services.dart';
import 'session.dart';

/// FCM/APNs registration is opt-in; Inbox is still available without Push.
/// Build flag prevents accidental activation before Apple APNs and FCM IAM
/// have been configured and tested on real devices.
class PushService {
  PushService(this.session);
  final PuzzleSession session;
  static const enabledInBuild = bool.fromEnvironment('PUSH_CONFIGURED',defaultValue:false);
  static const choiceKey = 'puzzlequest.notifications.first_choice.v1';
  static const MethodChannel _native = MethodChannel('puzzlequest/notifications');

  /// Called only following an explicit player Allow tap; does not require FCM.
  static Future<bool> requestSystemPermission() async {
    try { return await _native.invokeMethod<bool>('request') ?? false; }
    on PlatformException { return false; }
    on MissingPluginException { return false; }
  }
  static Future<bool> hasSystemPermission() async {
    try { return await _native.invokeMethod<bool>('status') ?? false; }
    on PlatformException { return false; }
    on MissingPluginException { return false; }
  }
  StreamSubscription<String>? _tokenSubscription;
  StreamSubscription<RemoteMessage>? _foregroundSubscription;
  StreamSubscription<RemoteMessage>? _openedSubscription;
  bool _initialMessageRead=false;
  String registrationState = 'not_requested';

  /// FCM does not automatically display incoming messages in the foreground.
  /// Only show a local Android notification for an explicitly opted-in player.
  /// iOS uses native foreground presentation options without duplicates.
  static Future<bool> showForegroundOnAndroid({
    required String title, required String body,String? imageUrl,
  }) async {
    if(!enabledInBuild || defaultTargetPlatform!=TargetPlatform.android)return false;
    if(title.trim().isEmpty && body.trim().isEmpty)return false;
    if(!await hasSystemPermission())return false;
    try {
      return await _native.invokeMethod<bool>('showForeground',{
        'title':title.trim(),'body':body.trim(),'image_url':imageUrl,
      })??false;
    } on PlatformException {return false;}
      on MissingPluginException {return false;}
  }

  /// An OS "Allow" response is not proof that a device is registered.
  /// Only a successful authenticated POST /push/devices marks it registered.
  Future<bool> configure({required bool userConsent}) async {
    if(!userConsent){registrationState='consent_off';return false;}
    if(!enabledInBuild){registrationState='build_not_configured';return false;}
    if(!session.authenticated){registrationState='login_required';return false;}
    if(!await hasSystemPermission()){
      registrationState='os_permission_missing';return false;
    }
    try {
      await Firebase.initializeApp();
      final messaging=FirebaseMessaging.instance;
      await messaging.setAutoInitEnabled(true);
      final settings=await messaging.requestPermission(
        alert:true,badge:true,sound:true,provisional:false);
      if(settings.authorizationStatus!=AuthorizationStatus.authorized){
        registrationState='os_permission_missing';return false;
      }
      if(defaultTargetPlatform==TargetPlatform.iOS) {
        await messaging.setForegroundNotificationPresentationOptions(
          alert:true,badge:true,sound:true);
      }
      // Listen once while this consented session is active; never emit a
      // second local alert on iOS (where the system presents it directly).
      _openedSubscription ??= FirebaseMessaging.onMessageOpenedApp.listen((event){
        if(event.data['screen']=='friends_arena')session.noteArenaNotification();
      });
      if(!_initialMessageRead){
        _initialMessageRead=true;
        final initial=await messaging.getInitialMessage();
        if(initial?.data['screen']=='friends_arena')session.noteArenaNotification();
      }
      _foregroundSubscription ??= FirebaseMessaging.onMessage.listen((event){
        if(event.data['screen']=='friends_arena'){
          session.noteArenaNotification();
          return; // Foreground invite is handled once by the app-wide dialog.
        }
        final notification=event.notification;
        if(notification==null)return;
        unawaited(showForegroundOnAndroid(
          title:notification.title??'PuzzleQuest',
          body:notification.body??'',imageUrl:event.data['image_url'],
        ));
      });
      final token=await messaging.getToken();
      if(token==null || token.isEmpty){
        registrationState='fcm_token_unavailable';return false;
      }
      await _register(token);
      registrationState='registered';
      await _tokenSubscription?.cancel();
      _tokenSubscription=messaging.onTokenRefresh.listen((token){
        unawaited(_register(token).then((_){
          registrationState='registered';
        }).catchError((Object _){registrationState='registration_failed';}));
      });
      return true;
    } catch (_) {
      registrationState='registration_failed';
      rethrow;
    }
  }
  Future<void> _register(String token) async {
    await session.api.post('push/devices',{
      'token':token,
      'platform':defaultTargetPlatform==TargetPlatform.iOS?'ios':'android',
      'permission':true,
    });
  }
  Future<void> disable() async {
    registrationState='consent_off';
    await _tokenSubscription?.cancel();
    await _foregroundSubscription?.cancel();
    await _openedSubscription?.cancel();
    _openedSubscription=null;
    _tokenSubscription=null;
    _foregroundSubscription=null;
    if(!enabledInBuild)return;
    try{
      final messaging=FirebaseMessaging.instance;
      await messaging.setAutoInitEnabled(false);
      await messaging.deleteToken();
    }catch(_){ /* Server consent remains OFF independently. */ }
  }
  void dispose(){
    _tokenSubscription?.cancel();
    _foregroundSubscription?.cancel();
    _openedSubscription?.cancel();
  }
}
