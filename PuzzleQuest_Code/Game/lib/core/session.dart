import 'dart:async';
import 'dart:convert';
import 'package:crypto/crypto.dart';
import 'package:flutter/widgets.dart';
import 'offline_journal.dart';
import 'package:flutter/foundation.dart';
import 'package:shared_preferences/shared_preferences.dart';
import 'package:flutter_secure_storage/flutter_secure_storage.dart';
import 'api.dart';
import 'models.dart';
import 'push_service.dart';
import 'ad_policy.dart';
import 'world_downloads.dart';
import 'studio_artwork.dart';
import 'foreground_scheduler.dart';

class PuzzleSession extends ChangeNotifier with WidgetsBindingObserver {
  PuzzleSession({ApiClient? client}) : api = client ?? ApiClient();
  final ApiClient api;
  final ForegroundScheduler scheduler=ForegroundScheduler();
  final WorldContentDownloads worldDownloads=WorldContentDownloads();
  final StudioArtworkStore _artworkPrefetch=StudioArtworkStore();
  Future<void>? _artPrefetchJob;
  String? _artPrefetchCatalogKey;
  PushService? _pushService;
  /// Not an OS permission flag: records the last FCM registration outcome.
  String get pushRegistrationState => !PushService.enabledInBuild
      ? 'build_not_configured'
      : (_pushService?.registrationState ?? 'not_requested');
  final _secure = const FlutterSecureStorage();
  static const String tokenKey = 'puzzlequest.v1.token';
  bool ready = false, busy = false, offline = false, offlineGuest = false, arabic = true;
  /// The splash reports REAL initialization milestones and stops at 100%
  /// only when the online/offline startup outcome is fully settled.
  double startupProgress = 0;
  void _startupStep(double fraction) {
    startupProgress=fraction.clamp(0.0,1.0).toDouble();
    notifyListeners();
  }
  /// Null: checking, true: API reachable, false: unreachable. Never used for rewards.
  bool? serverReachable;
  bool _statusChecking=false;
  int visibleRefreshSeconds=60,activityRefreshSeconds=60,catalogRefreshSeconds=600;
  int presenceRefreshSeconds=30;
  void _applyPerformancePolicy(dynamic raw){
    final policy=obj(raw);
    if(policy['schema_version']!=1)return;
    final mode=policy['mode'];
    if(mode!='normal'&&mode!='high'&&mode!='critical')return;
    int bounded(String key,int fallback,int min,int max){
      final value=policy[key];
      return value is int?value.clamp(min,max).toInt():fallback;
    }
    visibleRefreshSeconds=bounded('visible_seconds',60,60,300);
    activityRefreshSeconds=bounded('activity_seconds',60,60,300);
    catalogRefreshSeconds=bounded('catalog_seconds',600,600,1800);
    presenceRefreshSeconds=bounded('presence_seconds',30,30,60);
  }
  Future<void> checkServerStatus() async {
    if(_statusChecking)return;
    _statusChecking=true;
    final before=serverReachable;
    try {
      final result=await api.get('status').timeout(const Duration(seconds:6));
      serverReachable=result['service']=='PuzzleQuest';
      if(serverReachable==true)_applyPerformancePolicy(result['performance']);
    } catch (_) { serverReachable=false; }
    finally { _statusChecking=false; if(!_disposed&&before!=serverReachable)notifyListeners(); }
  }

  bool reduceMotion = false, soundEnabled = true, hapticsEnabled = true;
  final Set<Object> _voiceAudioOwners={};
  bool get gameSoundEnabled=>soundEnabled&&_voiceAudioOwners.isEmpty;
  void holdVoiceAudio(Object owner){_voiceAudioOwners.add(owner);}
  void releaseVoiceAudio(Object owner){_voiceAudioOwners.remove(owner);}
  String? status;
  Map<String,dynamic> player = {}, daily = {}, catalogData = {};
  /// Selected world affects only published artwork, not gameplay eligibility.
  String selectedWorldId = 'green_valley';
  int catalogEpoch = 0;
  String? selectedVillageId;
  List<Map<String,dynamic>> get publishedVillages {
    final docs=arr(catalogData['studio_content']).map(obj)
      .where((d)=>d['kind']=='village_scene' && d['id'] is String).toList();
    docs.sort((a,b)=>number(a['position']).compareTo(number(b['position'])));
    return docs;
  }
  /// Never project one world's buildings or restoration zones onto another.
  /// Scenes predating world_id are retained only as Green Valley content.
  List<Map<String,dynamic>> villagesForWorld(String worldId) =>
      publishedVillages.where((scene) =>
        scene['world_id']==worldId ||
        (scene['world_id']==null && worldId=='green_valley')).toList();

  Map<String,dynamic> get publishedStudioAssets => obj(catalogData['studio_assets']);

  Future<void> chooseWorld(String worldId) async {
    if(worldId==selectedWorldId)return;
    final allowed=worlds.map(obj).any((world) =>
      world['id']==worldId && world['published']==true);
    if(!allowed && !(worldId=='green_valley' && worlds.isEmpty))return;
    selectedWorldId=worldId;
    selectedVillageId=null;
    notifyListeners();
    final prefs=await SharedPreferences.getInstance();
    await prefs.setString('puzzlequest.selected_world',worldId);
    await prefs.remove('puzzlequest.selected_village');
  }

  Future<void> chooseVillage(String id) async {
    if(!villagesForWorld(selectedWorldId).any((v)=>v['id']==id))return;
    selectedVillageId=id;
    final prefs=await SharedPreferences.getInstance();
    await prefs.setString('puzzlequest.selected_village',id);
    notifyListeners();
  }

  List<LevelSpec> levels = const [];
  List<dynamic> worlds = const [];
  List<LevelSpec> _bundledLevels = const [];
  bool _catalogProjectionDirty=false;
  Future<void>? _catalogRefresh;
  String? _catalogRefreshBearer,_catalogRevision,_catalogRevisionBearer;
  String? previousGuestToken;
  final Map<String, dynamic> _cache = {};
  // Cached server data is display-only. It must never authorize an offline claim.
  final Set<String> _staleResponses = {};
  bool _presenceInFlight=false;
  Future<void> heartbeatFriendsPresence() async {
    if(_presenceInFlight || !_foreground || !authenticated || offline || guest || player['email_verified']!=true) return;
    _presenceInFlight=true;
    try {await api.post('social/presence',{},false);} catch (_) {
      // Presence is best effort. Never fake an online server confirmation.
    } finally {_presenceInFlight=false;}
  }
  bool _watchingRecovery=false, _foreground=true, _recovering=false;
  bool reauthenticationRequired=false;
  int recoveryEpoch=0;
  final Set<String> _activeGameplayAttempts={};
  int _mountedGameplayScreens=0;
  Object? _gameplayOwner;
  String? activeGameplayChallenge;
  Future<bool> Function()? _prepareGameplayExit;
  bool get gameplayMounted=>_mountedGameplayScreens>0;
  bool get foreground=>_foreground;
  int arenaNotificationEpoch=0;
  void noteArenaNotification(){arenaNotificationEpoch++;notifyListeners();}
  void enterGameplay({Object? owner,String? challengeId,Future<bool> Function()? prepareExit}){
    _mountedGameplayScreens++;_gameplayOwner=owner;
    activeGameplayChallenge=challengeId;_prepareGameplayExit=prepareExit;
    WidgetsBinding.instance.addPostFrameCallback((_){notifyListeners();});
  }
  void leaveGameplay({Object? owner}){
    if(_mountedGameplayScreens>0)_mountedGameplayScreens--;
    if(identical(owner,_gameplayOwner)){
      _gameplayOwner=null;activeGameplayChallenge=null;_prepareGameplayExit=null;
      WidgetsBinding.instance.addPostFrameCallback((_){notifyListeners();});
    }
  }
  Future<bool> prepareForLiveChallenge() async {
    if(activeGameplayChallenge!=null)return false;
    return await _prepareGameplayExit?.call()??true;
  }
  bool _liveRefreshBusy=false;
  DateTime _lastLiveCatalog=DateTime.fromMillisecondsSinceEpoch(0);
  DateTime? _lastVisiblePlayer;
  String? _visibleRefreshBearer;
  Future<void> refreshVisibleSession({bool catalog=false}) async {
    if(_liveRefreshBusy||!_foreground||!authenticated||offline||busy||gameplayMounted)return;
    _liveRefreshBusy=true;
    try{
      final bearer=api.token;
      if(_visibleRefreshBearer!=bearer){
        _visibleRefreshBearer=bearer;
        _lastVisiblePlayer=null;
        _lastLiveCatalog=DateTime.fromMillisecondsSinceEpoch(0);
      }
      final now=DateTime.now();
      if(_lastVisiblePlayer==null||now.difference(_lastVisiblePlayer!)>=Duration(seconds:visibleRefreshSeconds)){
        _lastVisiblePlayer=now;
        await refreshPlayer(background:true);
      }
      if(_disposed||api.token!=bearer||!_foreground)return;
      if(catalog&&now.difference(_lastLiveCatalog)>=Duration(seconds:catalogRefreshSeconds)){
        _lastLiveCatalog=DateTime.now();
        await refreshCatalog(background:true);
      }
    }catch(_){/* Retain the last verified state during transport errors. */}
    finally{_liveRefreshBusy=false;}
  }

  void registerGameplayAttempt(String id)=>_activeGameplayAttempts.add(id);
  void unregisterGameplayAttempt(String id)=>_activeGameplayAttempts.remove(id);

  /// Retry real API health, not just Wi-Fi availability. No new native plugin.
  /// Only authenticated, foreground sessions are polled.
  void startRecoveryMonitor() {
    if(_watchingRecovery)return;
    _watchingRecovery=true;
    WidgetsBinding.instance.addObserver(this);
    unawaited(checkServerStatus());
    scheduler.register(this,'status',seconds:()=>60,run:checkServerStatus);
    scheduler.register(this,'recovery',seconds:()=>10,
      enabled:()=>authenticated&&!reauthenticationRequired&&(offline||_staleResponses.isNotEmpty),
      run:()async{await recoverOnline();});
    scheduler.register(this,'presence',seconds:()=>presenceRefreshSeconds,
      enabled:()=>authenticated&&!offline&&!guest&&player['email_verified']==true,
      run:heartbeatFriendsPresence);
    unawaited(heartbeatFriendsPresence());
    // Also reconcile saved journals when the application starts online.
    if(authenticated && !reauthenticationRequired)unawaited(recoverOnline());
  }

  @override
  void didChangeAppLifecycleState(AppLifecycleState state){
    _foreground=state==AppLifecycleState.resumed;
    scheduler.setForeground(_foreground);
    api.setBackgroundEnabled(_foreground);
    if(_foreground)unawaited(checkServerStatus());
    if(_foreground)unawaited(heartbeatFriendsPresence());
    if(_foreground && authenticated && !reauthenticationRequired){
      unawaited(recoverOnline());
      // Reconcile a permission changed from Android/iOS system Settings.
      unawaited(syncStoredNotificationChoice());
    }
  }

  /// Only the server can validate attempts, balances and claimed rewards.
  /// Never sync local practice journals, nor race the mounted gameplay widget.
  Future<bool> _reconcileStoredAttempts(String bearer) async {
    // The mounted level owns its journal, including while art is loading.
    if(_mountedGameplayScreens>0)return false;
    var changed=false;
    final prefs=await SharedPreferences.getInstance();
    for(final key in prefs.getKeys().where((k)=>k.startsWith('pq.active_attempt.'))){
      if(api.token!=bearer)return changed;
      final attemptId=prefs.getString(key);
      if(attemptId==null || attemptId.isEmpty ||
          _activeGameplayAttempts.contains(attemptId))continue;
      final journal=await PlacementJournal.restore(attemptId);
      if(journal.offlineTicket || prefs.containsKey('pq.attempt_snapshot.$attemptId')){
        // Ticket replay requires active level geometry and ticket expiration
        // checks; the game will retry it when the level screen is mounted.
        continue;
      }
      try {
        final live=await api.get('attempts/$attemptId');
        if(api.token!=bearer)return changed;
        if(live['state']=='completed'){
          await journal.discardAfterServerConfirmation();
          await prefs.remove(key);
          changed=true;
          continue;
        }
        if(live['state']!='playing' && live['state']!='paused')continue;
        if(journal.events.isEmpty)continue;
        // Match the gameplay writer's idempotency hash and exact event IDs.
        final events=List<Map<String,dynamic>>.from(journal.events);
        final operation=sha256.convert(utf8.encode(jsonEncode(events))).toString();
        final result=await api.postWithKey('attempts/$attemptId/events',
          {'events':events},operation);
        if(api.token!=bearer)return changed;
        final ack=arr(result['placed_piece_ids']).map((value)=>'$value').toSet();
        if(ack.containsAll(events.map((event)=>'${event['piece_id']}'))){
          await journal.markAcknowledged();
          changed=true;
        }
        if(result['state']=='completed'){
          await journal.discardAfterServerConfirmation();
          await prefs.remove(key);
          changed=true;
        }
      }on ApiException catch(error){
        if(error.status==0)rethrow;
        // Do not discard unconfirmed events, expired tickets or wrong-owner
        // attempts; they remain available for review / later retry.
      }catch(_){ /* Keep the pending journal untouched on unexpected failures. */ }
    }
    return changed;
  }

  /// Single-flight reconnect. Re-reads all server-owned mission/reward data,
  /// then notifies existing routes to replace old FutureBuilder snapshots.
  Future<bool> recoverOnline() async {
    if(_disposed || _recovering || !authenticated || !_foreground || reauthenticationRequired)return false;
    final bearer=api.token!;
    _recovering=true;
    try{
      var current=await api.get('me');
      if(api.token!=bearer)return false;
      final applied=await _reconcileStoredAttempts(bearer);
      if(api.token!=bearer)return false;
      if(applied)current=await api.get('me');
      if(api.token!=bearer)return false;
      reauthenticationRequired=false;
      player=current;
      await _secure.write(key:'puzzlequest.confirmed_player',value:jsonEncode(player));
      offline=false;
      status=null;
      try{await refreshCatalog();}
      on ApiException catch(error){
        if(error.status==0)offline=true;
      }catch(_){ /* Other pages may remain usable even if the catalog fails. */ }
      for(final path in const ['missions','rewards/daily','collections','village']){
        if(api.token!=bearer)return false;
        try{await fetch(path,path);}on ApiException catch(_){
          // The specific screen reports a server error; other screens can recover.
        }catch(_){}
      }
      if(_disposed||api.token!=bearer)return false;
      if(!offline){
        await _flushPendingAvatar();
        unawaited(syncStoredNotificationChoice());
      }
      if(_disposed||api.token!=bearer)return false;
      recoveryEpoch++;
      notifyListeners();
      return !offline;
    }on ApiException catch(error){
      if(_disposed||api.token!=bearer)return false;
      if(error.status==0)offline=true;
      if(error.status==401 || error.status==403)reauthenticationRequired=true;
      status=error.message;
      notifyListeners();
      return false;
    }catch(_){return false;}
    finally{_recovering=false;}
  }
  bool isStale(String key) => _staleResponses.contains(key);
  Future<void>? _connectionProbe;
  Future<void> reportTransportError(Object error) async {
    if(_disposed||error is! ApiException||!const {0,502,503,504}.contains(error.status)||!authenticated||offline)return;
    if(_connectionProbe!=null){await _connectionProbe;return;}
    final bearer=api.token;
    _connectionProbe=()async{
      try{await api.get('me');}
      on ApiException catch(e){
        if(_disposed||api.token!=bearer)return;
        if(const {0,502,503,504}.contains(e.status)){offline=true;_useBundledLevels();}
        else if(e.status==401||e.status==403){reauthenticationRequired=true;notifyListeners();}
      }catch(_){}
      finally{_connectionProbe=null;}
    }();
    await _connectionProbe;
  }


  int get coins => number(obj(player['wallet'])['coins']);
  int get hints => number(obj(player['wallet'])['hints']);
  int get shuffles => number(obj(player['wallet'])['shuffle_uses']);
  int get fullImages => number(obj(player['wallet'])['full_image_uses']);
  int get stars => number(player['stars']);
  bool get authenticated => api.token != null;
  bool get guest => player['is_guest'] == true;
  bool get practiceMode => offline || offlineGuest;
  String get displayName => '${player['name'] ?? (arabic ? 'ضيف' : 'Guest')}';
  String tr(String ar, String en) => arabic ? ar : en;

  /// Keep the signed-in user on the home screen during network outages.
  /// Bundled levels are independent practice content; no offline minting.
  void _useBundledLevels() {
    if(_catalogProjectionDirty)return;
    _catalogProjectionDirty=true;
    _catalogRevision=null;_catalogRevisionBearer=null;
    // Keep the last authorized remote catalog; the gameplay store enforces
    // cache-only access offline. Never lose published worlds after an outage.
    final retained=authenticated?levels.where((l)=>l.downloadable).toList():<LevelSpec>[];
    final ids=retained.map((l)=>l.id).toSet();
    levels=[...retained,..._bundledLevels.where((l)=>!ids.contains(l.id)).map((l)=>l.withUnlocked(true))];
    catalogEpoch++;
    notifyListeners();
  }

  Future<void> initialize() async {
    ready=false;offline=false;status=null;_startupStep(0);
    try {
      final prefs=await SharedPreferences.getInstance();
      _startupStep(.08);
      arabic=prefs.getBool('puzzlequest.arabic')??true;
      reduceMotion=prefs.getBool('puzzlequest.reduce_motion')??false;
      soundEnabled=prefs.getBool('puzzlequest.sound_enabled')??true;
      hapticsEnabled=prefs.getBool('puzzlequest.haptics_enabled')??true;
      offlineGuest=prefs.getBool('puzzlequest.offline_guest')??false;
      selectedWorldId=prefs.getString('puzzlequest.selected_world')??'green_valley';
      selectedVillageId=prefs.getString('puzzlequest.selected_village');
      _startupStep(.20);
      _bundledLevels=await LocalCatalog.load();
      _startupStep(.35);
      for(final key in const ['missions','collections','village','shop','rewards/daily','leaderboard/weekly']){
        final raw=await _secure.read(key:'puzzlequest.cache.$key');
        if(raw!=null){try{_cache[key]=obj(jsonDecode(raw));}catch(_){}}
        _startupStep((startupProgress+.035).clamp(.35,.58).toDouble());
      }
      final cached=prefs.getString('puzzlequest.catalog');
      if(cached!=null){
        try{_readCatalog(obj(jsonDecode(cached)));}catch(_){}
      }
      final savedPlayer=await _secure.read(key:'puzzlequest.confirmed_player');
      if(savedPlayer!=null){
        try{player=obj(jsonDecode(savedPlayer));}catch(_){}
      }
      api.token=await _secure.read(key:tokenKey);
      await worldDownloads.restore(authenticated&&player['id']!=null?'${player['id']}':null,levels);
      _startupStep(.68);
      if(api.token!=null){
        offlineGuest=false;
        try {
          player=await api.get('me');
          _startupStep(.79);
          await _secure.write(key:'puzzlequest.confirmed_player',value:jsonEncode(player));
          await refreshCatalog();
          _startupStep(.92);
          await _flushPendingAvatar();
        }on ApiException catch(error){
          if(error.status==401||error.status==403){
            await logoutLocalAfterRevocation();
            reauthenticationRequired=true;status=error.message;
          }else{offline=true;status=error.message;_useBundledLevels();}
        }catch(error){
          offline=true;status='$error';_useBundledLevels();
        }
      }else if(offlineGuest){
        player={'name':'Guest','is_guest':true,'offline_practice':true,
          'avatar':prefs.getString('puzzlequest.pending_avatar')};
        offline=true;_useBundledLevels();
      }else{
        player={};
      }
      if(levels.isEmpty)levels=_bundledLevels;
    }catch(error){
      offline=true;status='$error';
      if(_bundledLevels.isNotEmpty)_useBundledLevels();
    }finally{_startupStep(1);ready=true;notifyListeners();}
    unawaited(syncStoredNotificationChoice());
    unawaited(PuzzleAdPolicy.instance.ensurePrivacyConsent().then((_) => PuzzleAdPolicy.instance.refresh(api)));
  }

  Future<void> startOfflinePractice() async {
    _bundledLevels=_bundledLevels.isEmpty?await LocalCatalog.load():_bundledLevels;
    offline=true;offlineGuest=true;
    final prefs=await SharedPreferences.getInstance();
    await prefs.setBool('puzzlequest.offline_guest',true);
    player={'name':'Guest','is_guest':true,'offline_practice':true,
      'avatar':prefs.getString('puzzlequest.pending_avatar')};
    _useBundledLevels();
    notifyListeners();
  }

  Future<T> run<T>(Future<T> Function() task) async {
    busy = true; status = null; notifyListeners();
    try { final result = await task(); return result; }
    on ApiException catch (e) {
      if(e.status==0){offline=true;_useBundledLevels();}
      status=e.message;rethrow;
    }
    finally { busy = false; notifyListeners(); }
  }

  Future<void> setLanguage(bool isArabic) async {
    arabic = isArabic; notifyListeners();
    (await SharedPreferences.getInstance()).setBool('puzzlequest.arabic', isArabic);
  }

  /// These are presentation/device preferences. They cannot influence scoring
  /// or server-authoritative economy and are intentionally account-independent.
  Future<void> setReduceMotion(bool value) async {
    reduceMotion=value; notifyListeners();
    await (await SharedPreferences.getInstance()).setBool('puzzlequest.reduce_motion',value);
  }
  Future<void> setSoundEnabled(bool value) async {
    soundEnabled=value; notifyListeners();
    await (await SharedPreferences.getInstance()).setBool('puzzlequest.sound_enabled',value);
  }
  Future<void> setHapticsEnabled(bool value) async {
    hapticsEnabled=value; notifyListeners();
    await (await SharedPreferences.getInstance()).setBool('puzzlequest.haptics_enabled',value);
  }

  Future<void> _authorize(Map<String, dynamic> response) async {
    if (response['state'] == 'mandatory_email_otp') throw const ApiException(423, 'mandatory_email_otp');
    final next = response['access_token'];
    if (next is! String || next.isEmpty) throw const FormatException('Missing session token');
    if (guest && api.token != null) previousGuestToken = api.token;
    if(player['id']!=obj(response['player'])['id']){
      worldDownloads.clearOwner();
      _cache.clear();_staleResponses.clear();catalogData={};worlds=[];levels=_bundledLevels;_catalogRevision=null;_catalogRevisionBearer=null;
      _catalogProjectionDirty=false;_artPrefetchCatalogKey=null;_shopWarmAt=null;
      final prefs=await SharedPreferences.getInstance();await prefs.remove('puzzlequest.catalog');
      for(final key in const ['missions','collections','village','shop','rewards/daily','leaderboard/weekly']){
        await _secure.delete(key:'puzzlequest.cache.$key');
      }
    }
    api.token = next;
    await _secure.write(key: tokenKey, value: next);
    player = obj(response['player']);
    offlineGuest=false;offline=false;reauthenticationRequired=false;
    final prefs=await SharedPreferences.getInstance();
    await prefs.remove('puzzlequest.offline_guest');
    await _secure.write(key:'puzzlequest.confirmed_player',value:jsonEncode(player));
    notifyListeners();
    try{await refreshCatalog();}on ApiException catch(e){
      if(e.status==0){offline=true;_useBundledLevels();}
      // Authentication succeeded. A catalog outage must not make signup fail.
    }
    if(!offline)await _flushPendingAvatar();
    unawaited(syncStoredNotificationChoice());
    unawaited(PuzzleAdPolicy.instance.ensurePrivacyConsent().then((_) => PuzzleAdPolicy.instance.refresh(api)));
  }
  Map<String,dynamic> get device => {'device_name':'PuzzleQuest Mobile',
    'platform': defaultTargetPlatform == TargetPlatform.iOS ? 'ios' : 'android'};
  Future<void> startGuest({required bool ageConfirmed}) async {
    if(!ageConfirmed)throw const ApiException(422,'age_confirmation_required');
    try{
      await run(() async => _authorize(await api.post('auth/guest',{
        ...device,'age_confirmed_13':ageConfirmed,
      },false)));
    }on ApiException catch(e){
      if(e.status!=0)rethrow;
      await startOfflinePractice();
    }
  }
  Future<Map<String,dynamic>> login(String email,String password) => run(() async {
    final result = await api.post('auth/login', {...device,'email':email,'password':password},false);
    if (result['state'] != 'mandatory_email_otp') await _authorize(result);
    return result;
  });
  Future<Map<String,dynamic>> register(String name,String email,String password,
    {required String termsVersion,required bool ageConfirmed,required bool termsAccepted}) => run(() async {
    final originalGuestId=guest?player['id']:null;
    final result = await api.post('auth/register', {
      ...device,'name':name,'email':email,'password':password,
      'password_confirmation':password,'age_confirmed_13':ageConfirmed,
      'terms_accepted':termsAccepted,'terms_version':termsVersion,
    });
    await _authorize(result);
    // Upgrading the same guest identity is not a merge into a different user.
    // The server has already preserved this guest's balances/progress.
    if(originalGuestId!=null && player['id']==originalGuestId){
      previousGuestToken=null;
    }
    return result;
  });
  Future<Map<String,dynamic>> requestOtp(String email,String purpose) => run(() async =>
    api.post('auth/otp/request',{'email':email,'purpose':purpose},false));
  Future<void> verifyOtp(String challenge,String code,String purpose) => run(() async {
    final result = await api.post('auth/otp/verify',{
      ...device,'challenge_id':challenge,'code':code,'purpose':purpose},false);
    await _authorize(result);
  });
  Future<void> resetPassword(String challenge,String code,String password) => run(() async {
    await api.post('auth/password/reset',{
      'challenge_id':challenge,'code':code,'password':password,
      'password_confirmation':password,
    });
  });
  Future<void> logout() => run(() async {
    try { await api.post('auth/logout',{}); } catch (_) {}
    try {await _pushService?.disable();}catch(_){}
    api.token = null;player={};offlineGuest=false;offline=false;reauthenticationRequired=false;
    worldDownloads.clearOwner();levels=await LocalCatalog.load();worlds=[];catalogData={};_catalogRevision=null;_catalogRevisionBearer=null;_catalogProjectionDirty=false;_cache.clear();_staleResponses.clear();_shopWarmAt=null;
    final prefs=await SharedPreferences.getInstance();
    await _secure.delete(key:'puzzlequest.confirmed_player');
    await prefs.remove('puzzlequest.offline_guest');
    await prefs.remove('puzzlequest.pending_avatar');
    await prefs.remove('puzzlequest.selected_world');
    await prefs.remove('puzzlequest.selected_village');
    selectedWorldId='green_valley';
    selectedVillageId=null;
    await prefs.remove('puzzlequest.catalog');
    for(final key in const ['missions','collections','village','shop','rewards/daily','leaderboard/weekly']){
      await _secure.delete(key:'puzzlequest.cache.$key');
    }
    await _secure.delete(key:tokenKey);
    notifyListeners();
  });
  Future<void> logoutLocalAfterRevocation() async {
    try {await _pushService?.disable();}catch(_){}
    // The deletion endpoint revoked the server session. Never call auth/logout
    // or refreshPlayer with a token which has just been invalidated.
    api.token=null;player={};offlineGuest=false;offline=false;reauthenticationRequired=false;
    worldDownloads.clearOwner();levels=await LocalCatalog.load();worlds=[];catalogData={};_catalogRevision=null;_catalogRevisionBearer=null;_catalogProjectionDirty=false;_cache.clear();_staleResponses.clear();_shopWarmAt=null;
    final prefs=await SharedPreferences.getInstance();
    await _secure.delete(key:'puzzlequest.confirmed_player');
    await prefs.remove('puzzlequest.offline_guest');
    await prefs.remove('puzzlequest.pending_avatar');
    await prefs.remove('puzzlequest.selected_world');
    await prefs.remove('puzzlequest.selected_village');
    selectedWorldId='green_valley';
    selectedVillageId=null;
    await prefs.remove('puzzlequest.catalog');
    for(final key in const ['missions','collections','village','shop','rewards/daily','leaderboard/weekly']){
      await _secure.delete(key:'puzzlequest.cache.$key');
    }
    await _secure.delete(key:tokenKey);notifyListeners();
  }
  Future<void> mergeGuest() => run(() async {
    final token = previousGuestToken;
    if (token == null) return;
    player = await api.post('account/merge',{'guest_token':token,'confirm':true});
    previousGuestToken = null;notifyListeners();
  });
  Future<void> refreshPlayer({bool background=false}) async {
    if (!authenticated) return;
    final bearer=api.token;
    final next=await api.get('me',background:background);
    if(_disposed||api.token!=bearer)return;
    final changed=jsonEncode(player)!=jsonEncode(next);
    player=next;
    if(changed){await _secure.write(key:'puzzlequest.confirmed_player',value:jsonEncode(player));}
    await _flushPendingAvatar();if(changed)notifyListeners();
  }
  void _readCatalog(Map<String,dynamic> envelope) {
    final inner = obj(envelope['catalog']);
    if (inner['schema_version'] != 1) throw const FormatException('Unsupported content schema');
    final data = arr(inner['levels']).map((e)=>LevelSpec.fromCatalog(obj(e))).toList();
    if(inner['levels'] is! List||inner['worlds'] is! List)throw const FormatException('Incomplete content catalog');
    levels = data;worlds=arr(inner['worlds']); catalogData = inner;
    _catalogProjectionDirty=false;
    catalogEpoch++;
    if(worlds.isNotEmpty && !worlds.map(obj).any((world) =>
      world['id']==selectedWorldId && world['published']==true)){
      selectedWorldId='green_valley';
      selectedVillageId=null;
    }
    notifyListeners();
  }
  Future<void> refreshCatalog({bool background=false}) {
    if(!authenticated)return Future<void>.value();
    final bearer=api.token;
    if(_catalogRefresh!=null&&_catalogRefreshBearer==bearer)return _catalogRefresh!;
    _catalogRefreshBearer=bearer;
    late final Future<void> task;
    task=_refreshCatalog(background:background).whenComplete((){if(identical(_catalogRefresh,task))_catalogRefresh=null;});
    _catalogRefresh=task;return task;
  }
  Future<void> _refreshCatalog({bool background=false}) async {
    final bearer=api.token;
    if(bearer==null)return;
    final known=(!_catalogProjectionDirty&&_catalogRevisionBearer==bearer&&catalogData['schema_version']==1)?_catalogRevision:null;
    final result=await api.get(known==null?'catalog':'catalog?known_revision=$known',background:background);
    if(_disposed||api.token!=bearer)return;
    if(result['unchanged']==true){
      if(known==null||result['catalog_sync']!=1||result['catalog_revision']!=known||_catalogProjectionDirty){
        _catalogRevision=null;_catalogRevisionBearer=null;
        throw const FormatException('Invalid unchanged catalog response');
      }
      // Keep exactly the existing catalog and downloaded-world projection.
      // Avoid decoding, disk writes, artwork warming and widget invalidation.
      offline=false;
      return;
    }
    final incoming=obj(result['catalog']);
    final previous=Map<String,dynamic>.of(catalogData)..remove('generated_at');
    final next=Map<String,dynamic>.of(incoming)..remove('generated_at');
    if(_catalogProjectionDirty||jsonEncode(previous)!=jsonEncode(next)){_readCatalog(result);}
    final revision=result['catalog_revision'];
    _catalogRevision=result['catalog_sync']==1&&revision is String&&RegExp(r'^[a-f0-9]{64}
    await worldDownloads.restore(player['id']!=null?'${player['id']}':null,levels);
    if(api.token!=bearer)return;
    // Puzzles must not bulk-download on catalog refresh; the user must
    // unlock and explicitly start one offline-world download through SSV.
    // Bundled assets remain accessible for normal local practice.
    _warmPublishedArtwork(catalogData);
    if(_shopWarmAt==null||DateTime.now().difference(_shopWarmAt!)>=const Duration(minutes:5)){
      _shopWarmAt=DateTime.now();unawaited(_warmShopArtwork());
    }
    final prefs = await SharedPreferences.getInstance();
    if(!_disposed&&api.token==bearer){
      final encoded=jsonEncode(result);
      if(prefs.getString('puzzlequest.catalog')!=encoded)await prefs.setString('puzzlequest.catalog',encoded);
    }
    await _flushPendingAvatar();
  }
  void _warmPublishedArtwork(Map<String,dynamic> catalog){
    final assets=obj(catalog['studio_assets']);
    final entries=assets.values.map(obj)
        .where((e)=>e['sha256'] is String && e['url'] is String).toList();
    final key=entries.map((e)=>e['sha256'].toString()).toList()..sort();
    final stamp=key.join('|');
    if(_artPrefetchJob!=null||_artPrefetchCatalogKey==stamp)return;
    _artPrefetchJob=()async{
      try{
        // One request at a time, so shared hosting is not hammered. All
        // published studio media (worlds/stages/villages) are warmed.
        for(final entry in entries){
          if(!authenticated || offline)break;
          await _artworkPrefetch.fileFor(entry);
        }
        if(authenticated&&!offline)_artPrefetchCatalogKey=stamp;
      }finally{_artPrefetchJob=null;}
    }();
  }
  DateTime? _shopWarmAt;
  Future<void> _warmShopArtwork()async{
    if(!authenticated || offline)return;
    try{
      final response=await api.get('shop');
      for(final raw in arr(response['offers'])){
        final art=obj(obj(raw)['art']);
        if(art.isNotEmpty)await _artworkPrefetch.fileFor(art);
      }
    }catch(_){/* Optional artwork prefetch must never block gameplay. */}
  }
  LevelSpec? localLevel(String id) {
    for(final entry in _bundledLevels){if(entry.id==id)return entry.withUnlocked(true);}
    return null;
  }
  LevelSpec? level(String id) {
    for (final level in levels) { if (level.id == id) return level; }
    return null;
  }
  Future<Map<String,dynamic>> fetch(String key,String endpoint,{bool background=false}) async {
    const safeCache={'missions','collections','village','shop','rewards/daily','leaderboard/weekly'};
    // A previous network outage must not prevent the next real GET.
    // In particular, missions and daily rewards need to recover after reconnect.
    final bearer=api.token;
    try {
      final data=await api.get(endpoint,background:background);
      if(_disposed||api.token!=bearer)throw const ApiException(401,'Session changed');
      final changed=jsonEncode(_cache[key])!=jsonEncode(data);
      if(safeCache.contains(key)&&changed){
        _cache[key]=data;
        await _secure.write(key:'puzzlequest.cache.$key',value:jsonEncode(data));
      }
      if(_disposed||api.token!=bearer)throw const ApiException(401,'Session changed');
      final wasOffline=offline;
      // An authenticated success proves this API is reachable again; retain
      // catalog recovery as a separate concern.
      if(offline&&bearer!=null){offline=false;status=null;}
      final wasStale=_staleResponses.remove(key);
      if(changed||wasStale||wasOffline)notifyListeners();
      if(wasOffline&&bearer!=null&&_catalogProjectionDirty&&!_recovering){
        unawaited(recoverOnline());
      }
      return data;
    }on ApiException catch(e){
      if(api.token!=bearer)throw const ApiException(401,'Session changed');
      await reportTransportError(e);
      if(_disposed||api.token!=bearer)throw const ApiException(401,'Session changed');
      // Never reuse private cached data after authentication or authorization
      // failures. Restrict stale fallback to transport / temporary server faults.
      final temporarilyUnavailable = e.status==0 ||
          const {429,500,502,503,504}.contains(e.status);
      if(safeCache.contains(key) && temporarilyUnavailable &&
          _cache.containsKey(key)){
        _staleResponses.add(key);
        notifyListeners();
        return cached(key);
      }
      rethrow;
    }
  }
  Map<String,dynamic> cached(String key) => obj(_cache[key]);
  Future<Map<String,dynamic>> mutate(String endpoint,[Map<String,dynamic> data=const {}]) => run(() async {
    final response = await api.post(endpoint,data);
    await refreshPlayer();return response;
  });
  Future<void> saveProfile(Map<String,dynamic> changes) => run(() async {
    player = await api.patch('account/profile',changes);
    await _secure.write(key:'puzzlequest.confirmed_player',value:jsonEncode(player));
    notifyListeners();
  });

  /// Avatar selection is usable offline. Pending changes never affect coins,
  /// progression or verified server rewards.
  Future<void> chooseAvatar(String avatar) async {
    const ids={'explorer_boy_blue','explorer_boy_glasses',
      'explorer_elder_scout','explorer_elder_turquoise',
      'explorer_girl_orange','explorer_girl_purple',
      'explorer_man_orange','explorer_woman_yellow'};
    if(!ids.contains(avatar))throw const FormatException('Invalid avatar');
    player={...player,'avatar':avatar};
    final prefs=await SharedPreferences.getInstance();
    await prefs.setString('puzzlequest.pending_avatar',avatar);
    notifyListeners();
    if(authenticated && !offline) await _flushPendingAvatar();
  }

  Future<void> _flushPendingAvatar() async {
    if(!authenticated || offline)return;
    final prefs=await SharedPreferences.getInstance();
    final pending=prefs.getString('puzzlequest.pending_avatar');
    if(pending==null || pending.isEmpty)return;
    try{
      player=await api.patch('account/profile',{'avatar':pending});
      await prefs.remove('puzzlequest.pending_avatar');
      await _secure.write(key:'puzzlequest.confirmed_player',value:jsonEncode(player));
      notifyListeners();
    }on ApiException catch(e){
      if(e.status==0){offline=true;_useBundledLevels();}
      // Retain the queued choice; the next authenticated refresh retries it.
      player={...player,'avatar':pending};notifyListeners();
    }
  }
  /// Remembers a first-launch or Settings decision; a refusal never opens
  /// the OS prompt. Consent and native authorization are distinct.
  Future<bool> setNotificationChoice(bool allow, {bool? personalizedAds,bool? promotionalPush}) async {
    // QA never invokes the native permission sheet or changes the owner's
    // production server-side notifications consent on a shared player account.
    if(!PushService.enabledInBuild)return false;
    final permitted=allow && await PushService.requestSystemPermission();
    final prefs=await SharedPreferences.getInstance();
    await prefs.setBool(PushService.choiceKey,permitted);
    if(authenticated && !offline){
      final current=obj(player['preferences']);
      final ads=personalizedAds??(current['personalized_ads']==true);
      final promotions=permitted && (promotionalPush??(current['promotional_push']==true));
      await api.post('account/consent',{
        'document_version':'v1',
        'choices':{'notifications':permitted,'personalized_ads':ads,
          'promotional_push':promotions},
      });
      player={...player,'preferences':{...current,'push':permitted,
          'personalized_ads':ads,'promotional_push':promotions}};
      await _secure.write(key:'puzzlequest.confirmed_player',value:jsonEncode(player));
      notifyListeners();
    }
    if(permitted){
      // If this APK has no publisher Firebase configuration yet, choice
      // remains saved but no FCM token is registered or delivery claimed.
      try { await configurePush(true); } catch (_) {}
    }else{
      await configurePush(false);
    }
    return permitted;
  }

  /// Apply the installation's saved consent after guest creation, sign-in,
  /// OTP verification and cold-start recovery (without showing OS UI again).
  Future<void>? _notificationSync;
  String? _notificationSyncBearer;
  Future<void> syncStoredNotificationChoice(){
    final bearer=api.token;
    if(_disposed||bearer==null)return Future.value();
    if(_notificationSync!=null&&_notificationSyncBearer==bearer)return _notificationSync!;
    _notificationSyncBearer=bearer;
    late final Future<void> task;
    task=_syncStoredNotificationChoice(bearer).whenComplete((){if(identical(_notificationSync,task))_notificationSync=null;});
    _notificationSync=task;return task;
  }
  Future<void> _syncStoredNotificationChoice(String bearer) async {
    // A QA login must never disable an existing production FCM opt-in.
    if(!PushService.enabledInBuild || !authenticated || offline)return;
    final prefs=await SharedPreferences.getInstance();
    final saved=prefs.getBool(PushService.choiceKey);
    if(saved==null)return;
    final permitted=saved && await PushService.hasSystemPermission();
    if(_disposed||api.token!=bearer)return;
    try {
      final current=obj(player['preferences']);
      if(current['push']!=permitted){
        await api.post('account/consent',{
          'document_version':'v1',
          'choices':{'notifications':permitted,
            'personalized_ads':current['personalized_ads']==true,
            'promotional_push':current['promotional_push']==true},
        });
        if(_disposed||api.token!=bearer)return;
        player={...player,'preferences':{...current,'push':permitted}};
        await _secure.write(key:'puzzlequest.confirmed_player',value:jsonEncode(player));
        notifyListeners();
      }
      if(_disposed||api.token!=bearer)return;
      if(permitted)await configurePush(true);
      else await configurePush(false);
    } catch (_) {
      // Retry after a later login / launch; local state is not server consent.
    }
  }

  Future<void> configurePush(bool consent) async {
    _pushService ??= PushService(this);
    if(consent){await _pushService!.configure(userConsent:true);}
    else{await _pushService!.disable();}
    if(!_disposed)notifyListeners();
  }

  Future<bool> retryPushRegistration() async {
    if(!PushService.enabledInBuild || !authenticated || offline) return false;
    final prefs=await SharedPreferences.getInstance();
    if(prefs.getBool(PushService.choiceKey)!=true) return false;
    try {
      await configurePush(true);
    } catch (_) {
      notifyListeners();
      return false;
    }
    return pushRegistrationState=='registered';
  }
  bool _disposed=false;
  @override
  void dispose() { _disposed=true; scheduler.dispose();
    if(_watchingRecovery)WidgetsBinding.instance.removeObserver(this);
    _pushService?.dispose();worldDownloads.dispose();_artworkPrefetch.dispose();api.dispose();super.dispose();}
}
).hasMatch(revision)?revision:null;
    _catalogRevisionBearer=_catalogRevision==null?null:bearer;
    offline=false;
    await worldDownloads.restore(player['id']!=null?'${player['id']}':null,levels);
    if(api.token!=bearer)return;
    // Puzzles must not bulk-download on catalog refresh; the user must
    // unlock and explicitly start one offline-world download through SSV.
    // Bundled assets remain accessible for normal local practice.
    _warmPublishedArtwork(catalogData);
    if(_shopWarmAt==null||DateTime.now().difference(_shopWarmAt!)>=const Duration(minutes:5)){
      _shopWarmAt=DateTime.now();unawaited(_warmShopArtwork());
    }
    final prefs = await SharedPreferences.getInstance();
    if(api.token==bearer){
      final encoded=jsonEncode(result);
      if(prefs.getString('puzzlequest.catalog')!=encoded)await prefs.setString('puzzlequest.catalog',encoded);
    }
    await _flushPendingAvatar();
  }
  void _warmPublishedArtwork(Map<String,dynamic> catalog){
    final assets=obj(catalog['studio_assets']);
    final entries=assets.values.map(obj)
        .where((e)=>e['sha256'] is String && e['url'] is String).toList();
    final key=entries.map((e)=>e['sha256'].toString()).toList()..sort();
    final stamp=key.join('|');
    if(_artPrefetchJob!=null||_artPrefetchCatalogKey==stamp)return;
    _artPrefetchJob=()async{
      try{
        // One request at a time, so shared hosting is not hammered. All
        // published studio media (worlds/stages/villages) are warmed.
        for(final entry in entries){
          if(!authenticated || offline)break;
          await _artworkPrefetch.fileFor(entry);
        }
        if(authenticated&&!offline)_artPrefetchCatalogKey=stamp;
      }finally{_artPrefetchJob=null;}
    }();
  }
  DateTime? _shopWarmAt;
  Future<void> _warmShopArtwork()async{
    if(!authenticated || offline)return;
    try{
      final response=await api.get('shop');
      for(final raw in arr(response['offers'])){
        final art=obj(obj(raw)['art']);
        if(art.isNotEmpty)await _artworkPrefetch.fileFor(art);
      }
    }catch(_){/* Optional artwork prefetch must never block gameplay. */}
  }
  LevelSpec? localLevel(String id) {
    for(final entry in _bundledLevels){if(entry.id==id)return entry.withUnlocked(true);}
    return null;
  }
  LevelSpec? level(String id) {
    for (final level in levels) { if (level.id == id) return level; }
    return null;
  }
  Future<Map<String,dynamic>> fetch(String key,String endpoint,{bool background=false}) async {
    const safeCache={'missions','collections','village','shop','rewards/daily','leaderboard/weekly'};
    // A previous network outage must not prevent the next real GET.
    // In particular, missions and daily rewards need to recover after reconnect.
    final bearer=api.token;
    try {
      final data=await api.get(endpoint,background:background);
      if(_disposed||api.token!=bearer)throw const ApiException(401,'Session changed');
      final changed=jsonEncode(_cache[key])!=jsonEncode(data);
      if(safeCache.contains(key)&&changed){
        _cache[key]=data;
        await _secure.write(key:'puzzlequest.cache.$key',value:jsonEncode(data));
      }
      if(_disposed||api.token!=bearer)throw const ApiException(401,'Session changed');
      final wasOffline=offline;
      // An authenticated success proves this API is reachable again; retain
      // catalog recovery as a separate concern.
      if(offline&&bearer!=null){offline=false;status=null;}
      final wasStale=_staleResponses.remove(key);
      if(changed||wasStale||wasOffline)notifyListeners();
      if(wasOffline&&bearer!=null&&_catalogProjectionDirty&&!_recovering){
        unawaited(recoverOnline());
      }
      return data;
    }on ApiException catch(e){
      if(api.token!=bearer)throw const ApiException(401,'Session changed');
      await reportTransportError(e);
      if(_disposed||api.token!=bearer)throw const ApiException(401,'Session changed');
      // Never reuse private cached data after authentication or authorization
      // failures. Restrict stale fallback to transport / temporary server faults.
      final temporarilyUnavailable = e.status==0 ||
          const {429,500,502,503,504}.contains(e.status);
      if(safeCache.contains(key) && temporarilyUnavailable &&
          _cache.containsKey(key)){
        _staleResponses.add(key);
        notifyListeners();
        return cached(key);
      }
      rethrow;
    }
  }
  Map<String,dynamic> cached(String key) => obj(_cache[key]);
  Future<Map<String,dynamic>> mutate(String endpoint,[Map<String,dynamic> data=const {}]) => run(() async {
    final response = await api.post(endpoint,data);
    await refreshPlayer();return response;
  });
  Future<void> saveProfile(Map<String,dynamic> changes) => run(() async {
    player = await api.patch('account/profile',changes);
    await _secure.write(key:'puzzlequest.confirmed_player',value:jsonEncode(player));
    notifyListeners();
  });

  /// Avatar selection is usable offline. Pending changes never affect coins,
  /// progression or verified server rewards.
  Future<void> chooseAvatar(String avatar) async {
    const ids={'explorer_boy_blue','explorer_boy_glasses',
      'explorer_elder_scout','explorer_elder_turquoise',
      'explorer_girl_orange','explorer_girl_purple',
      'explorer_man_orange','explorer_woman_yellow'};
    if(!ids.contains(avatar))throw const FormatException('Invalid avatar');
    player={...player,'avatar':avatar};
    final prefs=await SharedPreferences.getInstance();
    await prefs.setString('puzzlequest.pending_avatar',avatar);
    notifyListeners();
    if(authenticated && !offline) await _flushPendingAvatar();
  }

  Future<void> _flushPendingAvatar() async {
    if(!authenticated || offline)return;
    final prefs=await SharedPreferences.getInstance();
    final pending=prefs.getString('puzzlequest.pending_avatar');
    if(pending==null || pending.isEmpty)return;
    try{
      player=await api.patch('account/profile',{'avatar':pending});
      await prefs.remove('puzzlequest.pending_avatar');
      await _secure.write(key:'puzzlequest.confirmed_player',value:jsonEncode(player));
      notifyListeners();
    }on ApiException catch(e){
      if(e.status==0){offline=true;_useBundledLevels();}
      // Retain the queued choice; the next authenticated refresh retries it.
      player={...player,'avatar':pending};notifyListeners();
    }
  }
  /// Remembers a first-launch or Settings decision; a refusal never opens
  /// the OS prompt. Consent and native authorization are distinct.
  Future<bool> setNotificationChoice(bool allow, {bool? personalizedAds,bool? promotionalPush}) async {
    // QA never invokes the native permission sheet or changes the owner's
    // production server-side notifications consent on a shared player account.
    if(!PushService.enabledInBuild)return false;
    final permitted=allow && await PushService.requestSystemPermission();
    final prefs=await SharedPreferences.getInstance();
    await prefs.setBool(PushService.choiceKey,permitted);
    if(authenticated && !offline){
      final current=obj(player['preferences']);
      final ads=personalizedAds??(current['personalized_ads']==true);
      final promotions=permitted && (promotionalPush??(current['promotional_push']==true));
      await api.post('account/consent',{
        'document_version':'v1',
        'choices':{'notifications':permitted,'personalized_ads':ads,
          'promotional_push':promotions},
      });
      player={...player,'preferences':{...current,'push':permitted,
          'personalized_ads':ads,'promotional_push':promotions}};
      await _secure.write(key:'puzzlequest.confirmed_player',value:jsonEncode(player));
      notifyListeners();
    }
    if(permitted){
      // If this APK has no publisher Firebase configuration yet, choice
      // remains saved but no FCM token is registered or delivery claimed.
      try { await configurePush(true); } catch (_) {}
    }else{
      await configurePush(false);
    }
    return permitted;
  }

  /// Apply the installation's saved consent after guest creation, sign-in,
  /// OTP verification and cold-start recovery (without showing OS UI again).
  Future<void>? _notificationSync;
  String? _notificationSyncBearer;
  Future<void> syncStoredNotificationChoice(){
    final bearer=api.token;
    if(_disposed||bearer==null)return Future.value();
    if(_notificationSync!=null&&_notificationSyncBearer==bearer)return _notificationSync!;
    _notificationSyncBearer=bearer;
    late final Future<void> task;
    task=_syncStoredNotificationChoice(bearer).whenComplete((){if(identical(_notificationSync,task))_notificationSync=null;});
    _notificationSync=task;return task;
  }
  Future<void> _syncStoredNotificationChoice(String bearer) async {
    // A QA login must never disable an existing production FCM opt-in.
    if(!PushService.enabledInBuild || !authenticated || offline)return;
    final prefs=await SharedPreferences.getInstance();
    final saved=prefs.getBool(PushService.choiceKey);
    if(saved==null)return;
    final permitted=saved && await PushService.hasSystemPermission();
    if(_disposed||api.token!=bearer)return;
    try {
      final current=obj(player['preferences']);
      if(current['push']!=permitted){
        await api.post('account/consent',{
          'document_version':'v1',
          'choices':{'notifications':permitted,
            'personalized_ads':current['personalized_ads']==true,
            'promotional_push':current['promotional_push']==true},
        });
        if(_disposed||api.token!=bearer)return;
        player={...player,'preferences':{...current,'push':permitted}};
        await _secure.write(key:'puzzlequest.confirmed_player',value:jsonEncode(player));
        notifyListeners();
      }
      if(_disposed||api.token!=bearer)return;
      if(permitted)await configurePush(true);
      else await configurePush(false);
    } catch (_) {
      // Retry after a later login / launch; local state is not server consent.
    }
  }

  Future<void> configurePush(bool consent) async {
    _pushService ??= PushService(this);
    if(consent){await _pushService!.configure(userConsent:true);}
    else{await _pushService!.disable();}
    if(!_disposed)notifyListeners();
  }

  Future<bool> retryPushRegistration() async {
    if(!PushService.enabledInBuild || !authenticated || offline) return false;
    final prefs=await SharedPreferences.getInstance();
    if(prefs.getBool(PushService.choiceKey)!=true) return false;
    try {
      await configurePush(true);
    } catch (_) {
      notifyListeners();
      return false;
    }
    return pushRegistrationState=='registered';
  }
  bool _disposed=false;
  @override
  void dispose() { _disposed=true; scheduler.dispose();
    if(_watchingRecovery)WidgetsBinding.instance.removeObserver(this);
    _pushService?.dispose();worldDownloads.dispose();_artworkPrefetch.dispose();api.dispose();super.dispose();}
}
