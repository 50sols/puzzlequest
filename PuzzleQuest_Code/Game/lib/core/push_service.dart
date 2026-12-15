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
  bool _disposed=false;
  int _consentEpoch=0;
  String? _registeredBearer,_registeredToken;
  DateTime? _registeredAt;
  String? _configBearer;
  Future<bool>? _configTask;
  Future<void>? _disableTask;
  String? _consentedBearer;
  final Set<String> _seenMessages={};
  bool _acceptMessage(RemoteMessage event){
    if(_disposed||_consentedBearer==null||session.api.token!=_consentedBearer)return false;
    final id=event.messageId;
    if(id==null||id.isEmpty)return true;
    if(_seenMessages.length>=128)_seenMessages.remove(_seenMessages.first);
    return _seenMessages.add(id);
  }
  bool _current(int epoch,String? bearer)=>!_disposed&&epoch==_consentEpoch&&bearer!=null&&session.api.token==bearer;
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
  Future<bool> configure({required bool userConsent}) {
    if(!userConsent)return disable().then((_)=>false);
    if(_disposed)return Future.value(false);
    final disabling=_disableTask;
    if(disabling!=null)return disabling.then((_)=>configure(userConsent:true));
    final bearer=session.api.token;
    if(_configTask!=null&&_configBearer==bearer)return _configTask!;
    if(_consentedBearer!=bearer)_seenMessages.clear();
    _consentedBearer=null;
    final epoch=++_consentEpoch;_configBearer=bearer;
    late final Future<bool> task;
    task=_configure(epoch,bearer).whenComplete((){if(identical(_configTask,task))_configTask=null;});
    _configTask=task;return task;
  }
  Future<bool> _configure(int epoch,String? bearer) async {
    if(!enabledInBuild){registrationState='build_not_configured';return false;}
    if(!session.authenticated){registrationState='login_required';return false;}
    if(!await hasSystemPermission()){
      if(_current(epoch,bearer))registrationState='os_permission_missing';return false;
    }
    if(!_current(epoch,bearer))return false;
    try {
      await Firebase.initializeApp();
      if(!_current(epoch,bearer))return false;
      final messaging=FirebaseMessaging.instance;
      await messaging.setAutoInitEnabled(true);
      final settings=await messaging.requestPermission(
        alert:true,badge:true,sound:true,provisional:false);
      if(!_current(epoch,bearer))return false;
      if(settings.authorizationStatus!=AuthorizationStatus.authorized){
        registrationState='os_permission_missing';return false;
      }
      if(defaultTargetPlatform==TargetPlatform.iOS) {
        await messaging.setForegroundNotificationPresentationOptions(
          alert:true,badge:true,sound:true);
      }
      if(!_current(epoch,bearer))return false;
      _consentedBearer=bearer;
      // Listen once while this consented session is active; never emit a
      // second local alert on iOS (where the system presents it directly).
      _openedSubscription ??= FirebaseMessaging.onMessageOpenedApp.listen((event){
        if(_acceptMessage(event)&&event.data['screen']=='friends_arena')session.noteArenaNotification();
      });
      if(!_initialMessageRead){
        _initialMessageRead=true;
        final initial=await messaging.getInitialMessage();
        if(initial!=null&&_current(epoch,bearer)&&_acceptMessage(initial)&&initial.data['screen']=='friends_arena')session.noteArenaNotification();
      }
      _foregroundSubscription ??= FirebaseMessaging.onMessage.listen((event){
        if(!_acceptMessage(event))return;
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
      if(!_current(epoch,bearer))return false;
      if(token==null || token.isEmpty){
        registrationState='fcm_token_unavailable';return false;
      }
      await _register(token,epoch,bearer);
      if(!_current(epoch,bearer))return false;
      registrationState='registered';
      await _tokenSubscription?.cancel();
      if(!_current(epoch,bearer))return false;
      _tokenSubscription=messaging.onTokenRefresh.listen((token){
        if(!_current(epoch,bearer))return;
        unawaited(_register(token,epoch,bearer).then((_){
          if(_current(epoch,bearer))registrationState='registered';
        }).catchError((Object _){if(_current(epoch,bearer))registrationState='registration_failed';}));
      });
      return true;
    } catch (_) {
      if(_current(epoch,bearer))registrationState='registration_failed';
      rethrow;
    }
  }
  Future<void> _register(String token,int epoch,String? bearer) async {
    if(!_current(epoch,bearer))return;
    if(_registeredBearer==bearer&&_registeredToken==token&&_registeredAt!=null&&
        DateTime.now().difference(_registeredAt!)<const Duration(minutes:15))return;
    await session.api.post('push/devices',{
      'token':token,
      'platform':defaultTargetPlatform==TargetPlatform.iOS?'ios':'android',
      'permission':true,
    });
    if(_current(epoch,bearer)){
      _registeredBearer=bearer;_registeredToken=token;_registeredAt=DateTime.now();
    }
  }
  Future<void> disable(){
    final existing=_disableTask;if(existing!=null)return existing;
    late final Future<void> task;
    task=_disable().whenComplete((){if(identical(_disableTask,task))_disableTask=null;});
    _disableTask=task;return task;
  }
  Future<void> _disable() async {
    _consentEpoch++;_consentedBearer=null;_seenMessages.clear();_configTask=null;_configBearer=null;
    _registeredBearer=null;_registeredToken=null;_registeredAt=null;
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
    _disposed=true;_consentEpoch++;_consentedBearer=null;_seenMessages.clear();_configTask=null;
    _registeredBearer=null;_registeredToken=null;_registeredAt=null;
    _tokenSubscription?.cancel();
    _foregroundSubscription?.cancel();
    _openedSubscription?.cancel();
  }
}
