import '../widgets/puzzle_dialog.dart';
import 'dart:async';
import 'dart:convert';
import 'dart:developer' as developer;
import 'dart:math' as math;
import 'dart:typed_data';
import 'package:flame/game.dart';
import 'package:flutter/material.dart';
import 'package:flutter/services.dart';
import 'package:shared_preferences/shared_preferences.dart';
import 'package:uuid/uuid.dart';
import 'package:crypto/crypto.dart';
import '../core/ads_service.dart';
import '../core/api.dart' show ApiException;
import '../core/content.dart';
import '../widgets/flying_puzzle_loader.dart';
import '../widgets/arena_voice_panel.dart';
import '../core/models.dart';
import '../core/offline_journal.dart';
import '../core/session.dart';
import '../core/theme.dart';
import 'puzzle_board.dart';
import 'piece_tray_order.dart';
import '../widgets/puzzle_board_guides.dart';
import '../widgets/component_library.dart';
import 'timed_preview.dart';
import 'puzzle_clock_sync.dart';
import '../core/reward_error_messages.dart';

class PuzzleGameplay extends StatefulWidget {
  const PuzzleGameplay({super.key, required this.level, required this.session,
    required this.onCompleted, required this.onExit, this.onLocalCompleted, this.offlineTicket=false, this.practice=false, this.challengeId,this.challengeMode,this.setupRemainingMs});
  final int? setupRemainingMs;
  final bool offlineTicket;
  final String? challengeId;
  final String? challengeMode;
  /// Practice never creates a server ticket or awards currency.
  final bool practice;
  final LevelSpec level;
  final PuzzleSession session;
  final void Function(Map<String,dynamic> result) onCompleted;
  final VoidCallback onExit;
  final VoidCallback? onLocalCompleted;
  @override State<PuzzleGameplay> createState()=>PuzzleGameplayState();
}
class PuzzleGameplayState extends State<PuzzleGameplay> with WidgetsBindingObserver {
  late final ContentStore _content = ContentStore(cacheOnly:widget.practice&&widget.session.offline);
  late LevelSpec _playLevel=widget.level;
  final GlobalKey _boardDropKey = GlobalKey();
  final ScrollController _trayScroll = ScrollController();
  PuzzleManifest? _manifest;
  PuzzleBoardGame? _board;
  PlacementJournal? _journal;
  Map<String,Uint8List> _pieceImages = {};
  Map<String,Path> _guideContours = {};
  Uint8List? _master;
  String? _attemptId;
  int _seenRecoveryEpoch=0;
  bool _lifecyclePaused=false,_watchingAd=false;
  final PuzzleClockActions _clockActions=PuzzleClockActions();
  bool _clockUnverified=false,_resumeInFlight=false;
  DateTime? _lastExpiryCheck;
  bool _pendingSave=false,_restoringPreview=false;
  double _loadProgress=0;
  String _loadStage='Preparing puzzle';
  void _reportLoading(double value, String stage) {
    if (!mounted) return;
    setState(() { _loadProgress=value.clamp(0.0,1.0).toDouble(); _loadStage=stage; });
  }
  String _loadingStageArabic(String stage) {
    if(stage.startsWith('Loading pieces')) return 'جارٍ تحميل القطع ${stage.substring('Loading pieces'.length)}';
    switch(stage) {
      case 'Loading level information': return 'جارٍ تحميل بيانات المرحلة';
      case 'Preparing puzzle pieces': return 'جارٍ تجهيز قطع البازل';
      case 'Loading completed image': return 'جارٍ تحميل الصورة الكاملة';
      case 'Restoring your puzzle': return 'جارٍ استعادة تقدم اللعب';
      case 'Preparing game board': return 'جارٍ تجهيز لوحة اللعب';
      default: return 'جارٍ تجهيز البازل';
    }
  }
  bool _placing=false;
  String? _draggingPiece,_acceptedDragPiece,_returningPiece;
  BuildContext? _dragSource;
  OverlayEntry? _dragReturn;
  void _clearDragReturn({bool repaint=true}){
    final entry=_dragReturn;_dragReturn=null;
    entry?.remove();entry?.dispose();
    if(_returningPiece!=null){
      _returningPiece=null;
      if(repaint&&mounted)setState((){});
    }
  }
  void _animateInvalidDrop(String id,Uint8List image,Size sourceSize,
      Offset drop,double scale){
    if(!mounted||_exiting||!_gameForeground||!_sameAttemptAccount||
        widget.session.reduceMotion||!scale.isFinite||scale<=0)return;
    final source=_dragSource;
    if(source==null||!source.mounted)return;
    final tray=source.findRenderObject();
    final overlay=Overlay.maybeOf(context,rootOverlay:true);
    final render=overlay?.context.findRenderObject();
    if(tray is! RenderBox||!tray.hasSize||!tray.attached||
        render is! RenderBox||!render.hasSize||!render.attached||overlay==null)return;
    final fitted=applyBoxFit(BoxFit.contain,sourceSize,tray.size).destination;
    if(fitted.isEmpty||!drop.dx.isFinite||!drop.dy.isFinite)return;
    final local=Alignment.center.inscribe(fitted,Offset.zero&tray.size);
    final destination=render.globalToLocal(tray.localToGlobal(local.topLeft))&fitted;
    final origin=render.globalToLocal(drop)&Size(sourceSize.width*scale,sourceSize.height*scale);
    if(!origin.isFinite||!destination.isFinite)return;
    _clearDragReturn(repaint:false);
    _returningPiece=id;
    late final OverlayEntry entry;
    entry=OverlayEntry(builder:(_)=>TweenAnimationBuilder<Rect?>(
      tween:RectTween(begin:origin,end:destination),
      duration:const Duration(milliseconds:190),curve:Curves.easeOutCubic,
      onEnd:(){if(identical(_dragReturn,entry))_clearDragReturn();},
      builder:(_,rect,child)=>Positioned.fromRect(rect:rect!,
        child:IgnorePointer(child:child)),
      child:Image.memory(image,fit:BoxFit.fill,gaplessPlayback:true,
        excludeFromSemantics:true)));
    _dragReturn=entry;overlay.insert(entry);
  }
  final ValueNotifier<int> _lobbySeconds=ValueNotifier<int>(60);
  Timer? _lobbyClock;
  bool _loading=true,_paused=false,_submitting=false,_finished=false,_offlineTicket=false,_practice=false,_exiting=false,_localComplete=false,_syncPending=false;
  String? _error;
  int _elapsed=0;
  int? _serverTimeLimitMs;
  bool _checkingExpiry=false,_pollingServerClock=false;
  DateTime _lastServerClockPoll=DateTime.fromMillisecondsSinceEpoch(0);
  DateTime _lastSaveRetry=DateTime.fromMillisecondsSinceEpoch(0);
  final Stopwatch _stopwatch=Stopwatch();
  bool get _challenge=>widget.challengeId!=null;
  late final String? _attemptBearer=widget.session.api.token;
  late final String _attemptScope=AttemptStorage.ownerScope(widget.session.player['id']);
  bool get _sameAttemptAccount=>!widget.session.reauthenticationRequired&&widget.session.api.token==_attemptBearer&&
    AttemptStorage.ownerScope(widget.session.player['id'])==_attemptScope;
  String get _legacyActiveStorageKey=>_challenge
    ?'pq.challenge_attempt.${widget.challengeId}'
    :widget.practice?'pq.practice_attempt.${widget.level.id}':
      'pq.active_attempt.${widget.level.id}';
  String get _activeStorageKey=>AttemptStorage.scoped(_legacyActiveStorageKey,_attemptScope);
  String get _creationStorageKey=>AttemptStorage.scoped('pq.attempt_creation_op.${widget.level.id}',_attemptScope);
  final ValueNotifier<int> _hudRemaining=ValueNotifier<int>(0);
  Timer? _ticker;
  Timer? _liveTimer;
  Timer? _lobbyDeadlineTimer;
  Map<String,dynamic> _liveStatus={};
  bool _liveRefreshing=false,_liveEnding=false,_liveForfeited=false;
  bool _liveMode=false,_waitingLiveStart=false,_gameForeground=true;
  bool get _isLive=>_challenge&&(_liveMode||widget.challengeMode=='live');
  int _startCountdown=0;
  bool _hasServerPlacement=false;
  String _enteredEpochKey(String attemptId)=>'pq.live_entered.$_attemptScope.$attemptId';
  final Stopwatch _syncClock=Stopwatch()..start();
  Future<void> _refreshLive() async {
    if(!_challenge||_attemptId==null||_finished||_liveRefreshing||_liveEnding||
       _waitingLiveStart||!_gameForeground||!_sameAttemptAccount||widget.session.offline||!mounted)return;
    _liveRefreshing=true;
    try{
      final id=widget.challengeId!;
      final details=_isLive?await widget.session.api.post('social/challenges/$id/heartbeat',{},false):await widget.session.api.get('social/challenges/$id');
      if(!mounted||_exiting||!_sameAttemptAccount)return;
      if(details.containsKey('participants'))setState(()=>_liveStatus=details);
      if(details['state']!='accepted'){
        _liveEnding=true;
        _ticker?.cancel();
        _stopwatch.stop();
        ScaffoldMessenger.of(context).showSnackBar(SnackBar(content:Text(
          widget.session.tr('انتهى التحدي. راجع النتيجة في ساحة الأصدقاء.',
            'Challenge ended. Check the result in Friends Arena.'))));
        widget.onExit();
        return;
      }
      // New backends include the snapshot in the heartbeat response.
    }catch(error){
      if(error is ApiException&&error.status==409&&mounted&&!_exiting){
        try{
          final detail=await widget.session.api.get('social/challenges/${widget.challengeId}');
          if(mounted&&!_exiting&&detail['state']!='accepted'){
            _liveEnding=true;_ticker?.cancel();_stopwatch.stop();widget.onExit();
          }
        }catch(_){}
      }
      // No client-reported forfeit on a transient transport failure.
      // Server checks signed-in heartbeat staleness and opponent activity.
    }finally{_liveRefreshing=false;}
  }
  Future<void> _forfeitIfLive() async {
    if(!_challenge||_liveForfeited||_finished||!_sameAttemptAccount)return;
    _liveForfeited=true;
    try{
      final details=_liveStatus.isEmpty
        ?await widget.session.api.get('social/challenges/${widget.challengeId}')
        :_liveStatus;
      if(_sameAttemptAccount&&details['mode']=='live'&&details['state']=='accepted'){
        await widget.session.api.post('social/challenges/${widget.challengeId}/forfeit',{
          if(_waitingLiveStart||_loading)'setup_abort':true,
        });
      }
    }catch(_){
      // Server heartbeat timeout is authoritative if the exit call fails.
    }
  }
  Widget _livePieceProgress(){
    final players=arr(_liveStatus['participants']).map(obj).toList();
    if(players.isEmpty)return Text(widget.session.tr(
      'جاري مزامنة تقدم الطرفين...', 'Syncing both players...'),
      style:const TextStyle(color:PQColors.gold,fontSize:11));
    return Row(children:[
      for(final entry in players)
        Expanded(child:Padding(padding:const EdgeInsets.symmetric(horizontal:4),
          child:Column(children:[
            Text('${obj(entry['player'])['name']??'?'}',
              textAlign:TextAlign.center,maxLines:1,overflow:TextOverflow.ellipsis,
              style:TextStyle(fontSize:11,fontWeight:FontWeight.w800,
                color:number(obj(entry['player'])['player_id'])==
                  number(widget.session.player['id'])
                    ?const Color(0xFF5DFFC3):const Color(0xFFFF9AB5))),
            Text('${number(entry['pieces_placed'])} / ${number(entry['pieces_total'])}',
              textDirection:TextDirection.ltr,
              style:TextStyle(fontWeight:FontWeight.w900,fontSize:14,
                color:number(obj(entry['player'])['player_id'])==
                  number(widget.session.player['id'])
                    ?const Color(0xFF5DFFC3):const Color(0xFFFF9AB5))),
            LinearProgressIndicator(
              value:number(entry['pieces_total'])>0
                ?(number(entry['pieces_placed'])/number(entry['pieces_total']))
                    .clamp(0.0,1.0).toDouble():0,
              minHeight:4,
              backgroundColor:Colors.white10,
              color:number(obj(entry['player'])['player_id'])==
                  number(widget.session.player['id'])
                ?const Color(0xFF5DFFC3):const Color(0xFFFF9AB5)),
          ]))),
    ]);
  }
  String? _selected,_hintPieceId;
  int _extraTimeAds=0,_skipAdsVerified=0,_shufflesUsed=0,_shuffleAdsVerified=0;
  bool _expiredPromptOpen=false,_rewardActionBusy=false;
  String? _inlinePreviewEntitlement;
  int _inlinePreviewMs=0;
  bool _practiceImageVisible=false;
  String _adLoadingMessage='جارٍ تجهيز الإعلان…';
  Color? _boardFlash;
  Timer? _boardFlashTimer;
  List<String> _trayOrder=[];
  void _flashBoard(Color color){
    _boardFlashTimer?.cancel();
    if(!mounted)return;
    setState(()=>_boardFlash=color);
    _boardFlashTimer=Timer(const Duration(milliseconds:550),(){
      if(mounted)setState(()=>_boardFlash=null);
    });
  }
  @override
  void initState(){
    super.initState();
    // Capture the original identity before any asynchronous initialization.
    // A revoked session can reach this route during an in-flight navigation.
    // Balance enter/leave even in that case, and exit without sending a write.
    final originalAccount=_sameAttemptAccount;
    widget.session.enterGameplay(owner:this,challengeId:widget.challengeId,prepareExit:prepareToLeave);
    if(!originalAccount){
      _exiting=true;
      WidgetsBinding.instance.addPostFrameCallback((_) {if(mounted)widget.onExit();});
      return;
    }
    _seenRecoveryEpoch=widget.session.recoveryEpoch;
    widget.session.addListener(_onRecoveredSession);
    WidgetsBinding.instance.addObserver(this);
    if(_isLive){
      final budget=(widget.setupRemainingMs??60000).clamp(0,60000).toInt();
      final deadline=_syncClock.elapsedMilliseconds+budget;
      _lobbySeconds.value=(budget/1000).ceil();
      _lobbyClock=Timer.periodic(const Duration(milliseconds:250),(_){
        if(!mounted)return;
        _lobbySeconds.value=math.max(0,((deadline-_syncClock.elapsedMilliseconds)/1000).ceil());
      });
      _lobbyDeadlineTimer=Timer(Duration(milliseconds:budget),(){
        if(!mounted||_exiting||_finished||(!_loading&&!_waitingLiveStart&&_error==null))return;
        _exiting=true;
        ScaffoldMessenger.of(context).showSnackBar(SnackBar(content:Text(widget.session.tr('انتهت مهلة تجهيز التحدي','Challenge setup timed out'))));
        widget.onExit();
      });
    }
    _initialize();
    if(_challenge){
      _liveTimer=Timer.periodic(const Duration(seconds:3),(_){
        unawaited(_refreshLive());
      });
    }
  }
  void _onRecoveredSession(){
    if(!mounted)return;
    if(!_sameAttemptAccount){
      if(!_exiting){
        _exiting=true;_ticker?.cancel();_liveTimer?.cancel();_stopwatch.stop();
        WidgetsBinding.instance.addPostFrameCallback((_) {if(mounted)widget.onExit();});
      }
      return;
    }
    if(_seenRecoveryEpoch==widget.session.recoveryEpoch)return;
    _seenRecoveryEpoch=widget.session.recoveryEpoch;
    if(_gameForeground&&!_finished&&_clockUnverified)unawaited(_resolveClockExpiry());
    if(_gameForeground&&!_finished&&_lifecyclePaused&&_paused&&!_watchingAd&&!_rewardActionBusy)unawaited(_resume());
    if(!_practice && !_finished && (_pendingSave||_syncPending)){
      // Gameplay owns live journals; replay here, not concurrently in Session.
      unawaited(retryCompletion());
    }
  }
  @override
  void dispose(){
    widget.session.removeListener(_onRecoveredSession);
    widget.session.leaveGameplay(owner:this);
    if(_attemptId!=null)widget.session.unregisterGameplayAttempt(_attemptId!);
    WidgetsBinding.instance.removeObserver(this);
    _clearDragReturn(repaint:false);_dragSource=null;
    _ticker?.cancel();_liveTimer?.cancel();_boardFlashTimer?.cancel();_lobbyDeadlineTimer?.cancel();_lobbyClock?.cancel();_lobbySeconds.dispose();
    _stopwatch.stop();_hudRemaining.dispose();_content.dispose();_trayScroll.dispose();
    final oldBoard=_board;
    if(oldBoard!=null)WidgetsBinding.instance.addPostFrameCallback((_)=>oldBoard.releaseTextures());
    super.dispose();
  }
  int get _activeMs=>_elapsed+_stopwatch.elapsedMilliseconds;
  int get _limitMs=>_serverTimeLimitMs??
    (PuzzleGameplayPolicy.durationSeconds(_playLevel.pieceCount)+30*_extraTimeAds)*1000;
  int get _remaining=>math.max(0,_limitMs-_activeMs);

  /// An online attempt's server elapsed/remaining time is authoritative.
  /// Rebase the local Stopwatch after each acknowledged action so the HUD
  /// never claims 01:34 when the server has already exhausted the attempt.
  PuzzleClockSnapshot? _applyServerClock(Map<String,dynamic> response){
    if(!mounted||_finished||!_sameAttemptAccount||_practice||_offlineTicket)return null;
    if(response['id']!=null&&'${response['id']}'!=_attemptId)return null;
    PuzzleClockSnapshot snapshot;
    try{snapshot=PuzzleClockSnapshot.fromServer(response);}
    on FormatException{return null;}
    final wasRunning=_stopwatch.isRunning;
    _stopwatch.stop();
    _serverTimeLimitMs=snapshot.limitMs;
    _elapsed=snapshot.elapsedMs;
    if(response.containsKey('extra_time_ads')){
      _extraTimeAds=number(response['extra_time_ads']);
    }
    _stopwatch.reset();
    _hudRemaining.value=_remaining;
    if(wasRunning&&!_paused&&snapshot.playing&&!_localComplete){
      _stopwatch.start();
    }
    setState((){});
    return snapshot;
  }

  /// Confirm an apparent timeout before showing a non-dismissible modal.
  /// A late piece-event response can race an already granted +30s reward.
  Future<void> _resolveClockExpiry([Map<String,dynamic>? serverHint]) async {
    if(_checkingExpiry||_finished||_expiredPromptOpen||!mounted||!_sameAttemptAccount||_exiting||!_gameForeground)return;
    final now=DateTime.now();
    if(serverHint==null&&_lastExpiryCheck!=null&&now.difference(_lastExpiryCheck!)<const Duration(seconds:3))return;
    _lastExpiryCheck=now;
    if(_practice||_offlineTicket){
      if(_remaining==0)await _fail();
      return;
    }
    if(_attemptId==null)return;
    _checkingExpiry=true;
    try{
      Map<String,dynamic> fresh;
      try{
        fresh=await widget.session.api.get('attempts/$_attemptId');
      }catch(error){
        // The preceding mutation reply may itself be authoritative.
        if(serverHint==null){
          if(mounted&&_sameAttemptAccount&&!_exiting){
            // Live time remains server-owned even during a partition. Block
            // input until verification rather than locally pausing a match.
            if(!_isLive)_stopwatch.stop();
            setState(()=>_clockUnverified=true);
          }
          return;
        }
        fresh=serverHint;
      }
      if(!mounted||_finished||!_sameAttemptAccount||_exiting)return;
      final snapshot=_applyServerClock(fresh);
      if(snapshot==null)return;
      if(_clockUnverified)setState(()=>_clockUnverified=false);
      if(snapshot.completed){
        await _handleServerEvents(fresh);
        return;
      }
      if(snapshot.expired){
        await _expireTime();
        return;
      }
      // A stale clock_expired reply must never open Time is up after a valid
      // extension. Restore the server state before accepting new placements.
      if(snapshot.state=='paused'){
        _stopwatch.stop();
        if(mounted)setState(()=>_paused=true);
        await _resume();
      }else if(snapshot.playing&&!_paused&&!_stopwatch.isRunning){
        // Server recovered from a stale client timeout; continue normal play.
        _stopwatch.start();
        if(mounted)setState((){});
      }
    }finally{
      _checkingExpiry=false;
    }
  }

  /// Periodic reconciliation also catches a failed lifecycle pause request:
  /// server elapsed can otherwise drift from the local foreground stopwatch.
  Future<void> _pollServerClock() async {
    if(!_gameForeground||!_sameAttemptAccount||_clockUnverified||_pollingServerClock||_checkingExpiry||_paused||_finished||
       _submitting||_watchingAd||_rewardActionBusy||_localComplete||
       _practice||_offlineTicket||_attemptId==null||!mounted)return;
    _pollingServerClock=true;
    _lastServerClockPoll=DateTime.now();
    final id=_attemptId!;
    try{
      final response=await widget.session.api.get('attempts/$id');
      if(!mounted||_finished||_attemptId!=id)return;
      final snapshot=_applyServerClock(response);
      if(snapshot==null)return;
      if(snapshot.completed){
        await _handleServerEvents(response);
      }else if(snapshot.expired){
        await _resolveClockExpiry(response);
      }else if(snapshot.state=='paused'){
        _stopwatch.stop();
        if(mounted)setState(()=>_paused=true);
        await _resume();
      }
    }catch(_){
      // Don't pop an expiry modal from a transient connectivity failure.
    }finally{
      _pollingServerClock=false;
    }
  }
  int get _skipTarget=>PuzzleGameplayPolicy.skipAdsRequired(_playLevel.pieceCount);
  bool get _terminal=>_finished||_remaining<=0||_localComplete||_clockUnverified;
  List<PuzzlePieceSpec> get _remainingPieces {
    final list=_manifest?.pieces.where((p)=>!(_journal?.placed.contains(p.id)??false)).toList()??[];
    if(_trayOrder.isNotEmpty){
      final rank={for(var i=0;i<_trayOrder.length;i++)_trayOrder[i]:i};
      list.sort((a,b)=>(rank[a.id]??10000).compareTo(rank[b.id]??10000));
    }
    return list;
  }

  Future<void> _initialize() async {
    try{
      await widget.session.waitForAttemptRecovery();
      if(!mounted||_exiting||!_sameAttemptAccount)return;
      _reportLoading(0.02, 'Loading level information');
      Map<String,dynamic>? preparedChallenge;
      if(_challenge){
        preparedChallenge=await widget.session.api.post('social/challenges/${widget.challengeId}/start');
        if(!mounted||_exiting)return;
        final spec=obj(preparedChallenge['level_spec']);
        if(spec.isNotEmpty){
          if(spec['id']!=widget.level.id||spec['revision_id']!=preparedChallenge['revision_id'])throw const FormatException('Challenge revision mismatch');
          _playLevel=LevelSpec.fromCatalog(spec);
        }else if(_isLive){throw const FormatException('Dashboard update required for pinned live content');}
      }
      final manifest=await _content.manifest(_playLevel);
      _reportLoading(0.08, 'Preparing puzzle pieces');
      if(!manifest.valid||manifest.pieces.length!=_playLevel.pieceCount)throw StateError('Invalid puzzle geometry');
      final images=<String,Uint8List>{};
      final guideContours=<String,Path>{};
      for(var start=0;start<manifest.pieces.length;start+=4){
        if(!mounted||_exiting)return;
        await Future.wait(manifest.pieces.skip(start).take(4).map((piece) async {
          images[piece.id]=await _content.bytes(_playLevel,piece.imagePath,
            bundledPath:_playLevel.downloadable?null:_playLevel.bundledPiece(piece));
          _reportLoading(0.08+0.72*images.length/manifest.pieces.length,
            'Loading pieces (${images.length}/${manifest.pieces.length})');
        }));
      }
      // Fetch the exact shapes from the same checksum-verified revision as the
      // PNGs. Cap concurrency to avoid overwhelming cPanel on 100-piece levels.
      // Legacy bundled levels without SVGs stay playable, without false lines.
      final masked=manifest.pieces.where((p)=>p.maskPath.isNotEmpty).toList();
      for(var start=0;start<masked.length;start+=4){
        if(!mounted||_exiting)return;
        final batch=masked.skip(start).take(4);
        await Future.wait(batch.map((piece) async {
          try {
            final mask=await _content.bytes(_playLevel,piece.maskPath,
              bundledPath:_playLevel.downloadable?null:
                'assets/puzzles/${_playLevel.assetFolder}/${piece.maskPath}');
            guideContours[piece.id]=PuzzleBoardGuides.pathFromMaskSvg(
              utf8.decode(mask),piece.target);
          } catch (_) {
            // Never mistake a straight grid for the actual cut shape.
            // The published manifest mandates SVGs; surface broken revisions.
            if(_playLevel.downloadable&&!widget.practice) rethrow;
          }
        }));
      }
      if(_isLive&&guideContours.length!=manifest.pieces.length)throw const FormatException('Live puzzle requires verified cut contours');
      _reportLoading(0.82, 'Loading completed image');
      final master=await _content.master(_playLevel);
      _reportLoading(0.90, 'Restoring your puzzle');
      // Restore an active server-authorized attempt; never mint a new attempt
      // on app restart when a resumable one already exists.
      final prefs=await SharedPreferences.getInstance();
      if(_challenge&&widget.session.offline)throw StateError('Challenge requires internet');
      if(!mounted||_exiting||!_sameAttemptAccount)return;
      final activeKey=_activeStorageKey;
      final scopedId=prefs.getString(activeKey);
      // An unowned legacy pointer must never authorize offline restoration.
      final legacyId=widget.session.offline?null:prefs.getString(_legacyActiveStorageKey);
      final storedId=scopedId??legacyId;
      bool legacyVerified=false;
      Map<String,dynamic>? attempt;
      if(widget.practice){
        // Device-local attempt. Reward/leaderboard state is never fabricated.
        final practiceId='practice_${_attemptScope}_${widget.level.id}_${widget.level.revision.isEmpty?"bundled":widget.level.revision}';
        final saved=await PlacementJournal.restore(practiceId);
        attempt={'id':practiceId,'state':'playing','offline':false,
          'placed_piece_ids':saved.placed.toList(),'elapsed_ms':saved.elapsedMs};
      }else{
      if(storedId!=null&&!_challenge){
        try {
          final found=await widget.session.api.get('attempts/$storedId');
          if(!mounted||_exiting||!_sameAttemptAccount)return;
          if('${found['id']}'!=storedId)throw const FormatException('Attempt identity mismatch');
          if(found['level_id']!=null&&found['level_id']!=widget.level.id)throw const FormatException('Attempt level mismatch');
          legacyVerified=scopedId==null;
          if (found['state'] == 'completed') {
            await (await PlacementJournal.restore(storedId)).discardAfterServerConfirmation();
            await prefs.remove(activeKey);
            await prefs.remove('pq.attempt_snapshot.$storedId');
            await prefs.remove(_creationStorageKey);
            if(legacyVerified&&prefs.getString(_legacyActiveStorageKey)==storedId)await prefs.remove(_legacyActiveStorageKey);
          }
          if(found['state']=='playing'||found['state']=='paused')attempt=found;
          if(found['state']=='timed_out' && found['offline']!=true) {
            // The derived timeout is not a final server state: freeze the
            // expired clock and restore the player's earned-ad choices.
            attempt=await widget.session.api.post('attempts/$storedId/clock',
              {'action':'pause'});
          }
        }on ApiException catch(error){
          // Only an already account-scoped snapshot may bridge a transport
          // outage. Permission errors never grant an offline ticket.
          if(!const {401,403,404,410,0,502,503,504}.contains(error.status))rethrow;
          if(const {0,502,503,504}.contains(error.status)){
            if(scopedId==null||!widget.offlineTicket)rethrow;
            final cached=prefs.getString('pq.attempt_snapshot.$scopedId');
            if(cached!=null&&_attemptBearer!=null&&_attemptScope!='device'){
              final snapshot=obj(jsonDecode(cached));
              if('${snapshot['id']}'==scopedId&&snapshot['offline']==true&&
                  (snapshot['level_id']==null||snapshot['level_id']==widget.level.id))attempt=snapshot;
            }
            if(attempt==null)rethrow;
          }
        }
      }
      if(attempt==null&&_challenge){
        attempt=preparedChallenge;
      }
      if(attempt==null){
        final opKey=_creationStorageKey;
        final operation=prefs.getString(opKey)??const Uuid().v4();
        if(!await prefs.setString(opKey,operation))throw StateError('Unable to persist creation operation');
        if(!mounted||_exiting||!_sameAttemptAccount)return;
        attempt=await widget.session.api.postWithKey('attempts',{
          'level_id':widget.level.id,'offline':widget.offlineTicket,
        },operation);
        // Remove only after the attempt itself has been persisted below.
      }
      }
      if(!mounted||_exiting||!_sameAttemptAccount)return;
      final activeAttempt = attempt;
      final live=activeAttempt['challenge_mode']=='live';
      if(live&&!activeAttempt.containsKey('start_confirmed')){
        throw StateError('The server needs the synchronized arena update.');
      }
      if (activeAttempt['state']=='completed' || activeAttempt['state']=='timed_out') {
        throw StateError('Previous attempt is already finished; return to levels to start a new one.');
      }
      final id='${activeAttempt['id']}';
      if(id=='null')throw const FormatException('Missing attempt id');
      await AttemptStorage.saveAttempt(prefs,pointerKey:activeKey,id:id,snapshot:activeAttempt,
        creationKey:_challenge||widget.practice?null:_creationStorageKey);
      if(legacyVerified&&prefs.getString(_legacyActiveStorageKey)==storedId)await prefs.remove(_legacyActiveStorageKey);
      if(_challenge&&!live)unawaited(_refreshLive());
      final journal=await PlacementJournal.restore(id);
      journal.placed.addAll(arr(activeAttempt['placed_piece_ids']).map((e)=>'$e'));
      // Mount the Flame widget before restoring sprites. Waiting for add()
      // here blocks startup because the game has no mounted component tree.
      _reportLoading(0.97, 'Preparing game board');
      final game=PuzzleBoardGame(manifest,images,predecode:live,restoredPieces:
        manifest.pieces.where((p)=>journal.placed.contains(p.id)).toList());
      if(!mounted||_exiting||!_sameAttemptAccount)return;
      setState((){
        _manifest=manifest;_pieceImages=images;_guideContours=guideContours;_master=master;
        _attemptId=id;_journal=journal;_board=game;
        // Each attempt receives a shuffled visual tray, without consuming
        // server-authoritative paid Shuffle assistance or touching positions.
        _trayOrder=initialPuzzleTrayOrder(
          manifest.pieces.map((piece)=>piece.id).toList(),live?widget.challengeId!:id);
        if(!widget.practice)widget.session.registerGameplayAttempt(id);
        _hasServerPlacement=arr(activeAttempt['placed_piece_ids']).isNotEmpty;
        _loading=false;_loadProgress=live ? .97 : 1;
        _liveMode=live;_waitingLiveStart=live;
        _elapsed=widget.practice||activeAttempt['offline']==true
          ?math.max(number(activeAttempt['elapsed_ms']),journal.elapsedMs)
          :number(activeAttempt['elapsed_ms']);
        _serverTimeLimitMs=widget.practice||activeAttempt['offline']==true
          ?null:number(activeAttempt['time_limit_ms'],0)>0
            ?number(activeAttempt['time_limit_ms']):null;
        _extraTimeAds=number(activeAttempt['extra_time_ads']);
        _paused=live||activeAttempt['state']=='paused';
        _skipAdsVerified=number(activeAttempt['skip_ads_verified']);
        _shufflesUsed=number(activeAttempt['shuffles_used']);
        _shuffleAdsVerified=number(activeAttempt['shuffle_ads_verified']);
        _offlineTicket=activeAttempt['offline']==true;
        _practice=widget.practice;
        _pendingSave=journal.events.isNotEmpty && activeAttempt['offline']!=true && !_practice;
        _localComplete = (_offlineTicket || _practice) && manifest.pieces.every((piece) => journal.placed.contains(piece.id));
        _syncPending = _localComplete && !_practice;
      });
      if(live){
        unawaited(_awaitBothReady(game));
        return;
      }
      if(_paused && activeAttempt['offline']!=true &&
          !_practice && _remaining>0){
        await _resume(); // Only start the local clock after server ACK.
      }
      if (_localComplete) {
        widget.onLocalCompleted?.call();
        unawaited(retryCompletion());
        return;
      }
      if(!_paused && !_stopwatch.isRunning && _remaining>0){
        _stopwatch.start();
      }
      if (_pendingSave) unawaited(_retryPendingSave());
      unawaited(_restorePreviewIfNeeded());
      if(_remaining==0)unawaited(_resolveClockExpiry());
      _startMatchTicker();
    }catch(e){if(mounted)setState((){_loading=false;_error='$e';});}
  }
  void _startMatchTicker(){
    _hudRemaining.value=_remaining;
    _ticker?.cancel();
    _ticker=Timer.periodic(const Duration(milliseconds:300),(_){
      if(!mounted||!_gameForeground||!_sameAttemptAccount||_finished||_paused||_waitingLiveStart)return;
      if(_localComplete){
        if(_pendingSave&&!_submitting&&!_placing&&!widget.session.offline&&DateTime.now().difference(_lastSaveRetry)>=const Duration(seconds:3)){
          _lastSaveRetry=DateTime.now();unawaited(_retryPendingSave());
        }
        return;
      }
      if(_clockUnverified||_remaining==0){unawaited(_resolveClockExpiry());}
      else{
        _hudRemaining.value=_remaining;
        if(_pendingSave&&!_submitting&&!_placing&&!widget.session.offline&&
            DateTime.now().difference(_lastSaveRetry)>=const Duration(seconds:3)){
          _lastSaveRetry=DateTime.now();unawaited(_retryPendingSave());
        }
        if(!_pollingServerClock&&!_checkingExpiry&&
            DateTime.now().difference(_lastServerClockPoll)>=const Duration(seconds:12)){
          unawaited(_pollServerClock());
        }
      }
    });
  }

  Future<void> _awaitBothReady(PuzzleBoardGame game) async {
    try{
      // The Flame board is mounted behind an opaque loading overlay.
      await game.readyForChallenge.timeout(const Duration(seconds:45));
      if(!mounted||_exiting)return;
      setState(()=>_loadProgress=1);
      int? proposal;
      while(mounted&&!_exiting&&!_finished&&_waitingLiveStart&&_sameAttemptAccount){
        if(!_gameForeground){
          await Future<void>.delayed(const Duration(milliseconds:500));continue;
        }
        try{
          final sent=_syncClock.elapsedMilliseconds;
          final reply=await widget.session.api.post(
            'social/challenges/${widget.challengeId}/ready',{
              if(proposal!=null)'ack_start_at_ms':proposal,
            },false);
          final received=_syncClock.elapsedMilliseconds;
          if(!mounted||_exiting||!_sameAttemptAccount)return;
          setState(()=>_liveStatus=reply);
          if(reply['state']!='accepted'){_liveEnding=true;widget.onExit();return;}
          final start=number(reply['start_at_ms']);
          proposal=start>0?start:null;
          if(reply['start_confirmed']==true&&proposal!=null){
            final serverMs=number(reply['server_time_ms']);
            if(serverMs<=0)throw const FormatException('Missing server clock');
            final initialSample=LiveStartSample.estimate(sentMs:sent,receivedMs:received,
              epochMs:proposal,serverMs:serverMs);
            // A slow first reply cannot establish a trustworthy countdown.
            if(initialSample==null){await Future<void>.delayed(const Duration(milliseconds:900));continue;}
            var sample=initialSample;
            var target=sample.targetMs;
            // Process restart after the shared epoch: never replay the
            // countdown or manufacture a fresh clock. Require evidence of
            // previous entry and a fresh, server-authorized playing attempt.
            if(received-target>500&&_attemptId!=null){
              final prefs=await SharedPreferences.getInstance();
              final attemptId=_attemptId!;
              if(!mounted||_exiting||!_sameAttemptAccount)return;
              final entered=prefs.getInt(_enteredEpochKey(attemptId));
              if(canResumeLiveEpoch(epoch:proposal,serverNow:serverMs,
                  confirmed:true,enteredEpoch:entered,
                  hasServerPlacement:_hasServerPlacement)){
                final attempt=await widget.session.api.get('attempts/$attemptId');
                if(!mounted||_exiting||!_sameAttemptAccount||!_gameForeground)return;
                final clock=PuzzleClockSnapshot.fromServer(attempt);
                if('${attempt['id']}'!=attemptId||!clock.playing)throw const FormatException('Live attempt no longer playing');
                _lobbyDeadlineTimer?.cancel();_lobbyClock?.cancel();
                _stopwatch.reset();_elapsed=clock.elapsedMs;_serverTimeLimitMs=clock.limitMs;
                setState((){_waitingLiveStart=false;_paused=false;_startCountdown=0;});
                _stopwatch.start();_startMatchTicker();
                unawaited(_refreshLive());
                if(_pendingSave)unawaited(_retryPendingSave());
                return;
              }
            }
            // Never silently release a board after a missed countdown.
            // Keep a fresh server confirmation until close to the shared epoch.
            var lastCheck=received;
            while(mounted&&!_exiting&&_sameAttemptAccount&&_syncClock.elapsedMilliseconds<target){
              if(!_gameForeground){
                _exiting=true;unawaited(_forfeitIfLive());widget.onExit();return;
              }
              final now=_syncClock.elapsedMilliseconds;
              final seconds=math.max(1,((target-now)/1000).ceil());
              if(_startCountdown!=seconds)setState(()=>_startCountdown=seconds);
              if(now-lastCheck>=1000&&target-now>=450){
                lastCheck=now;
                try{
                  final fresh=await widget.session.api.post(
                    'social/challenges/${widget.challengeId}/ready',{'ack_start_at_ms':proposal},false)
                    .timeout(Duration(milliseconds:math.min(850,math.max(100,target-now-100))));
                  if(!mounted||_exiting||!_sameAttemptAccount)return;
                  if(fresh['state']!='accepted'||fresh['start_confirmed']!=true||number(fresh['start_at_ms'])!=proposal){
                    _liveEnding=true;_exiting=true;widget.onExit();return;
                  }
                  final refreshed=LiveStartSample.estimate(sentMs:now,
                    receivedMs:_syncClock.elapsedMilliseconds,epochMs:proposal,
                    serverMs:number(fresh['server_time_ms']));
                  if(refreshed!=null){
                    // Rebase the countdown from a fresh bounded sample, not
                    // the network latency of the original ready response.
                    sample=refreshed;target=sample.targetMs;
                  }
                  setState(()=>_liveStatus=fresh);
                }catch(_){/* A stale confirmation cannot release the board. */}
              }
              await Future<void>.delayed(const Duration(milliseconds:45));
            }
            if(!mounted||_exiting||!_sameAttemptAccount)return;
            final release=_syncClock.elapsedMilliseconds;
            if(!_gameForeground||!sample.mayRelease(release)){
              _exiting=true;
              ScaffoldMessenger.of(context).showSnackBar(SnackBar(content:Text(widget.session.tr(
                'تعذر تأكيد بداية متزامنة. لم يتم فتح اللوحة.','Synchronized start could not be verified. Board was not released.'))));
              unawaited(_forfeitIfLive());widget.onExit();return;
            }
            _lobbyDeadlineTimer?.cancel();_lobbyClock?.cancel();
            _stopwatch.reset();
            _elapsed=math.max(0,_syncClock.elapsedMilliseconds-target);
            setState((){
              _waitingLiveStart=false;_paused=false;_startCountdown=0;
            });
            _stopwatch.start();
            _startMatchTicker();
            final enteredAttempt=_attemptId;
            if(enteredAttempt!=null){
              final epoch=proposal;
              // Persist only after a verified first board release.
              unawaited(SharedPreferences.getInstance().then((prefs)async{
                await prefs.setInt(_enteredEpochKey(enteredAttempt),epoch);
              }).catchError((Object _){}));
            }
            unawaited(_refreshLive());
            return;
          }
        }catch(_){
          try{
            if(!_sameAttemptAccount||!_gameForeground||_exiting)return;
            final detail=await widget.session.api.get('social/challenges/${widget.challengeId}');
            if(!mounted||_exiting||!_sameAttemptAccount)return;
            if(detail['state']!='accepted'){_liveEnding=true;widget.onExit();return;}
            setState(()=>_liveStatus=detail);
          }catch(_){}
        }
        await Future<void>.delayed(const Duration(milliseconds:900));
      }
    }catch(e){
      if(mounted&&!_exiting)setState((){_error='$e';});
    }
  }

  Future<void> _confirmLeaveLive() async {
    if(_exiting||!mounted)return;
    final confirmed=await showDialog<bool>(context:context,builder:(ctx)=>AlertDialog(
      title:Text(widget.session.tr('مغادرة حلبة اللعب؟','Leave live arena?')),
      content:Text(_waitingLiveStart||_loading?widget.session.tr(
        'سيتم إلغاء انتظار التحدي قبل البداية.','The waiting challenge will be cancelled before the start.'):
        widget.session.tr('المغادرة بعد البدء تُحسب انسحابًا لصالح صديقك.',
          'Leaving after the start is a forfeit in favor of your friend.')),
      actions:[
        TextButton(onPressed:()=>Navigator.pop(ctx,false),child:Text(widget.session.tr('استمرار','Stay'))),
        FilledButton(onPressed:()=>Navigator.pop(ctx,true),child:Text(widget.session.tr('مغادرة','Leave'))),
      ]));
    if(confirmed==true&&mounted){_exiting=true;await _forfeitIfLive();if(mounted)widget.onExit();}
  }

  /// An uncertain network reply is retried with the exact same event IDs.
  /// The backend returns its authoritative placement set; no reward is minted
  /// until the completed response is received.
  String _batchKey(List<Map<String,dynamic>> events) =>
    sha256.convert(utf8.encode(jsonEncode(events))).toString();

  Future<void> _retryPendingSave() async {
    if (!_sameAttemptAccount || !_gameForeground || _offlineTicket || _practice || _submitting || _placing || _journal==null || _attemptId==null ||
        _journal!.events.isEmpty || _finished || !mounted || _exiting) {return;}
    final journal=_journal!;
    final id=_attemptId!;
    setState(()=>_submitting=true);
    try {
      while(mounted&&!_finished&&!_exiting&&identical(journal,_journal)&&journal.events.isNotEmpty){
        // Wait for local durable reservation before sending an immutable batch.
        if(_placing||!_gameForeground||!_sameAttemptAccount)break;
        final batch=journal.events.take(100).map((event)=>Map<String,dynamic>.of(event)).toList();
        await journal.persist();
        if(!mounted||_exiting||!_sameAttemptAccount||!_gameForeground)return;
        final sendClock=Stopwatch()..start();
        final result=await widget.session.api.postWithKey('attempts/$id/events',{'events':batch},_batchKey(batch));
        developer.Timeline.instantSync('pq.placement.ack',arguments:{'ms':sendClock.elapsedMicroseconds/1000,'count':batch.length});
        if(!mounted||!identical(journal,_journal)||id!=_attemptId)return;
        await _handleServerEvents(result);
        final acknowledged=arr(result['placed_piece_ids']).map((x)=>'$x').toSet();
        if(!batch.any((e)=>acknowledged.contains('${e['piece_id']}'))||result['clock_expired']==true||result['state']=='timed_out')break;
      }
    } catch (error) {
      widget.session.reportTransportError(error);
      if (mounted) setState(()=>_pendingSave=true);
    } finally {
      if (mounted) setState(()=>_submitting=false);
    }
  }
  Future<void> _handleServerEvents(Map<String,dynamic> result) async {
    if(!mounted||_exiting||!_sameAttemptAccount||_finished)return;
    if(result['id']!=null&&'${result['id']}'!=_attemptId)return;
    if(result['state']=='timed_out' || result['clock_expired']==true){
      await _resolveClockExpiry(result);return;
    }
    _applyServerClock(result);
    final acknowledged=arr(result['placed_piece_ids']).map((x)=>'$x').toSet();
    final journal=_journal,id=_attemptId;
    if(journal==null||id==null)return;
    await journal.acknowledgePieces(acknowledged);
    if(!mounted||_exiting||!_sameAttemptAccount||!identical(journal,_journal)||id!=_attemptId||_finished)return;
    _pendingSave=journal.events.isNotEmpty;
    if (result['state']=='completed') {
      _stopwatch.stop();_finished=true;
      await journal.discardAfterServerConfirmation();
      final prefs=await SharedPreferences.getInstance();
      if(prefs.getString(_activeStorageKey)==id)await prefs.remove(_activeStorageKey);
      if(_isLive)await prefs.remove(_enteredEpochKey(id));
      if(mounted&&!_exiting&&_sameAttemptAccount&&id==_attemptId)widget.onCompleted(result);
    }
  }
  Future<void> _restorePreviewIfNeeded() async {
    if (_restoringPreview || _attemptId==null || _offlineTicket || _practice || !mounted) return;
    final prefs=await SharedPreferences.getInstance();
    final raw=prefs.getString('pq.active_preview.$_attemptId');
    if(raw==null)return;
    final saved=obj(jsonDecode(raw));
    final entitlement='${saved['id']??''}';
    if(entitlement.isEmpty)return;
    _restoringPreview=true;
    try {
      final activation=await widget.session.api.post(
        'attempts/$_attemptId/preview/activate',{'entitlement_id':entitlement});
      final left=number(activation['remaining_ms']);
      if(left>0 && mounted) {await _preview(left,entitlement);}
      else {await prefs.remove('pq.active_preview.$_attemptId');}
    } catch (_) {
      // Keep the entitlement until its server-confirmed status is known.
    } finally {_restoringPreview=false;}
  }
  Future<void> _expireTime() async {
    if(_finished||_expiredPromptOpen||!mounted||_remaining>0)return;
    if(_practice||_offlineTicket||_challenge){await _fail();return;}
    _expiredPromptOpen=true;
    if(!_paused)await _pause(fromLifecycle:true);
    // Another request may have granted more time during the pause.
    if(!mounted||_remaining>0){_expiredPromptOpen=false;return;}
    final choice=await showDialog<String>(context:context,barrierDismissible:false,
      builder:(ctx)=>PuzzleDialog(
        title:Text(widget.session.tr('انتهى الوقت','Time is up')),
        content:Text(widget.session.tr(
          'تقدر تكمل اللعب بـ30 ثانية إضافية مقابل إعلان مكافأة، أو تجمع إعلانات لتخطي المرحلة. كل مشاهدة تحتاج تأكيد Google.',
          'Watch a rewarded ad for 30 extra seconds, or earn a stage skip through verified ads.')),
        actions:[
          TextButton(onPressed:()=>Navigator.pop(ctx,'exit'),
            child:Text(widget.session.tr('الخروج','Exit'))),
          TextButton(onPressed:()=>Navigator.pop(ctx,'skip'),
            child:Text(widget.session.tr('تخطي بإعلانات ($_skipAdsVerified/$_skipTarget)',
              'Skip with ads ($_skipAdsVerified/$_skipTarget)'))),
          FilledButton(onPressed:()=>Navigator.pop(ctx,'extend'),
            child:Text(widget.session.tr('إعلان = +30 ثانية','Watch ad +30s'))),
        ]));
    _expiredPromptOpen=false;
    if(!mounted)return;
    if(choice=='extend')await _watchExtraTime();
    else if(choice=='skip')await _showSkipStageChoice();
    else widget.onExit();
  }

  Future<Map<String,dynamic>?> _verifiedReward(String kind) async {
    if(_attemptId==null||_watchingAd||!mounted||_practice||_offlineTicket||_challenge)return null;
    setState((){
      _watchingAd=true;
      _adLoadingMessage=widget.session.tr('جارٍ تجهيز إعلان المكافأة…',
        'Preparing rewarded ad…');
    });
    try{
      final ads=RewardedAdsService(widget.session);
      final reward=await ads.showRewarded(attemptId:_attemptId!,kind:kind);
      if(reward['test_ad']==true||reward['ad_not_completed']==true){
        _showError(widget.session.tr('الإعلان غير معتمد، ولم تُحتسب مشاهدة.',
          'Ad not verified. No view was counted.'));
        return null;
      }
      if(reward['confirmed']==true)return reward;
      if(reward['verification_pending']==true){
        if(mounted)setState(()=>_adLoadingMessage=widget.session.tr(
          'بانتظار تأكيد Google للمكافأة…','Waiting for Google reward verification…'));
        final result=await ads.waitForGrant(attemptId:_attemptId!,kind:kind,
          requestId:'${reward['reward_request_id']}',
          isActive:()=>mounted && _attemptId!=null && !_finished);
        if(result['confirmed']==true)return result;
      }
      _showError(widget.session.tr(
        'تأكيد الإعلان لم يصل بعد. لن تُضاف المكافأة حتى يتحقق السيرفر.',
        'Ad confirmation is pending. No reward until server verification.'));
      return null;
    }catch(e){_showError(e);return null;}
    finally{if(mounted)setState(()=>_watchingAd=false);}
  }

  Future<void> _refreshAdAttempt() async {
    if(_attemptId==null||!mounted)return;
    final result=await widget.session.api.get('attempts/$_attemptId');
    if(!mounted)return;
    if(result['state']=='completed'){
      _finished=true;_stopwatch.stop();widget.onCompleted(result);return;
    }
    _applyServerClock(result);
    if(mounted)setState((){
      _skipAdsVerified=number(result['skip_ads_verified']);
      _shufflesUsed=number(result['shuffles_used']);
      _shuffleAdsVerified=number(result['shuffle_ads_verified']);
    });
  }
  Future<void> _watchExtraTime() async {
    if(_rewardActionBusy||_finished||_practice||_offlineTicket)return;
    _rewardActionBusy=true;
    try{
      if(!_paused)await _pause(fromLifecycle:true);
      final earned=await _verifiedReward('extra_time');
      if(earned==null)return;
      await _refreshAdAttempt();
      if(mounted&&!_finished&&_remaining>0) {
        await _resume();
        _showSuccess(widget.session.tr('تمت إضافة 30 ثانية.',
          '30 seconds added successfully.'));
      }
    }catch(e){_showError(e);}
    finally{
      if(mounted&&_paused&&!_finished&&_remaining>0)await _resume();
      _rewardActionBusy=false;
    }
  }
  Future<void> _showSkipStageChoice() async {
    if(_finished||_rewardActionBusy||!mounted||_practice||_offlineTicket)return;
    if(!_paused)await _pause(fromLifecycle:true);
    await _refreshAdAttempt();
    if(!mounted||_finished)return;
    final accepted=await showDialog<bool>(context:context,builder:(ctx)=>PuzzleDialog(
      title:Text(widget.session.tr('تخطي المرحلة بإعلانات','Skip level with ads')),
      content:Text(widget.session.tr(
        'تم اعتماد $_skipAdsVerified من $_skipTarget إعلان. شاهد إعلانًا واحدًا في كل مرة؛ لن يتم تخطي المرحلة إلا بعد اكتمال العدد بتأكيد Google.',
        '$_skipAdsVerified of $_skipTarget ads verified. Watch one at a time; the stage is skipped only after Google verifies all views.')),
      actions:[
        TextButton(onPressed:()=>Navigator.pop(ctx,false),
          child:Text(widget.session.tr('رجوع','Back'))),
        FilledButton(onPressed:()=>Navigator.pop(ctx,true),
          child:Text(widget.session.tr('شاهد إعلان (+1)','Watch one ad (+1)'))),
      ]));
    if(accepted!=true||!mounted){
      if(mounted&&_paused&&!_finished&&_remaining>0)await _resume();
      return;
    }
    _rewardActionBusy=true;
    try{
      final earned=await _verifiedReward('skip_level');
      if(earned==null)return;
      await _refreshAdAttempt();
      if(mounted&&!_finished)_showSuccess(widget.session.tr(
        'إعلانات التخطي المعتمدة: $_skipAdsVerified/$_skipTarget',
        'Verified skip ads: $_skipAdsVerified/$_skipTarget'));
    }catch(e){_showError(e);}
    finally{
      if(mounted&&_paused&&!_finished&&_remaining>0)await _resume();
      _rewardActionBusy=false;
    }
  }
  Future<void> _shuffleFromTray({bool fromPauseMenu=false}) async {
    if(_challenge||_finished||_terminal||_watchingAd||_rewardActionBusy||
        (_paused&&!fromPauseMenu)||_remainingPieces.length<2)return;
    _rewardActionBusy=true;
    final resumeAfter=!_paused||fromPauseMenu;
    try {
      if(!_paused)await _pause(fromLifecycle:true);
      if(!mounted||_attemptId==null)return;
      if(_practice||_offlineTicket){
        if(_shufflesUsed>0){
          _showError(widget.session.tr(
            'أي خلطة إضافية تحتاج إعلان مكافأة واتصالًا بالإنترنت.',
            'Each extra shuffle requires an online rewarded ad.'));
          return;
        }
        final remaining=_remainingPieces.map((p)=>p.id).toList()..shuffle();
        setState((){_trayOrder=remaining;_selected=null;_shufflesUsed=1;});
        _showSuccess(widget.session.tr('تم الخلط مجانًا.','First shuffle is free.'));
        return;
      }
      // The server is authoritative, including after switching devices,
      // background recovery, or an earlier signed grant awaiting consumption.
      final attempt=await widget.session.api.get('attempts/$_attemptId');
      if(!mounted||attempt['state']=='completed')return;
      _shufflesUsed=number(attempt['shuffles_used']);
      _shuffleAdsVerified=number(attempt['shuffle_ads_verified']);
      final free=_shufflesUsed==0;
      final available=_shuffleAdsVerified>=_shufflesUsed;
      if(!free&&!available){
        final accepted=await showDialog<bool>(context:context,builder:(ctx)=>PuzzleDialog(
          title:Text(widget.session.tr('الخلط بإعلان','Rewarded Shuffle')),
          content:Text(widget.session.tr(
            'الخلطة المجانية اتستخدمت. كل خلطة جديدة مقابل إعلان مكافأة واحد، ولا يتم الخلط إلا بعد تأكيد Google.',
            'The free shuffle was used. Each new shuffle requires one verified rewarded ad.')),
          actions:[
            TextButton(onPressed:()=>Navigator.pop(ctx,false),
              child:Text(widget.session.tr('إلغاء','Cancel'))),
            FilledButton(onPressed:()=>Navigator.pop(ctx,true),
              child:Text(widget.session.tr('شاهد إعلان','Watch Ad'))),
          ]));
        if(accepted!=true||!mounted)return;
        final granted=await _verifiedReward('shuffle');
        if(granted==null)return;
      }
      if(!mounted)return;
      // If the SSV grant arrives but the following mutation fails, that
      // credit stays on the server and retries never demand another ad.
      final shuffled=await widget.session.mutate(
        'attempts/$_attemptId/assistance',
        {'type':'shuffle','confirm_purchase':false});
      if(!mounted)return;
      setState((){
        _selected=null;
        _trayOrder=arr(shuffled['tray_order']).map((x)=>'$x').toList();
        _shufflesUsed=number(shuffled['shuffles_used']);
        _shuffleAdsVerified=number(shuffled['shuffle_ads_verified']);
      });
      _showSuccess(free
        ?widget.session.tr('تم الخلط مجانًا.','First shuffle is free.')
        :widget.session.tr('تم الخلط بمكافأة إعلان مؤكدة.',
            'Shuffle awarded after a verified ad.'));
    }catch(e){_showError(e);}
    finally{
      _rewardActionBusy=false;
      if(resumeAfter&&mounted&&_paused&&!_finished&&_remaining>0)await _resume();
    }
  }
  void _showSuccess(String message){
    if(!mounted)return;
    ScaffoldMessenger.maybeOf(context)?.showSnackBar(SnackBar(
      backgroundColor:const Color(0xFF187A38),
      content:Row(children:[
        const Icon(Icons.check_circle_rounded,color:Colors.white),
        const SizedBox(width:8),
        Expanded(child:Text(message,style:const TextStyle(color:Colors.white))),
      ])));
  }
  Future<void> _fail() async {
    if(_finished)return;
    _stopwatch.stop();setState((){_finished=true;});
    await _journal?.persist();
    if(mounted) {await showDialog<void>(context:context,builder:(ctx)=>PuzzleDialog(
      title:Text(widget.session.tr('انتهى الوقت','Time is up')),
      content:Text(widget.session.tr('لم تكتمل الصورة. لا تُمنح مكافأة.','Puzzle not completed. No reward is earned.')),
      actions:[TextButton(onPressed:(){Navigator.pop(ctx);widget.onExit();},child:Text(widget.session.tr('الخروج','Exit')))],
    ));}
  }
  Future<void> retryCompletion() async {
    if (_submitting || _placing || _practice) return;
    if (_offlineTicket) {
      setState(() => _submitting = true);
      try {
        await _syncOffline();
      } finally {
        if (mounted) setState(() => _submitting = false);
      }
    } else {
      await _retryPendingSave();
    }
  }

  Future<bool> prepareToLeave() async {
    if (_exiting) return false;
    if (_submitting||_placing) {
      _showError(widget.session.tr('جارٍ حفظ القطع، انتظر لحظة.', 'Saving pieces. Please wait.'));
      return false;
    }
    _exiting = true;
    try {
      await _forfeitIfLive();
      if (!_loading && _journal != null) await _pause(fromLifecycle: true);
      return mounted;
    } catch (error) {
      _exiting = false;
      _showError(error);
      return false;
    }
  }

  Future<void> _pause({bool fromLifecycle=false}) => _clockActions.run(()=>_pauseNow(fromLifecycle:fromLifecycle));
  Future<void> _pauseNow({required bool fromLifecycle}) async {
    if(!mounted||!_sameAttemptAccount)return;
    if(_isLive){
      if(!fromLifecycle)await _confirmLeaveLive();
      return; // live timer can never be individually paused
    }
    if(_paused||_finished)return;
    if(fromLifecycle)_lifecyclePaused=true;
    _stopwatch.stop();_elapsed=_activeMs; // stopwatch elapsed is captured below before reset
    _stopwatch.reset();
    setState(()=>_paused=true);
    if(_journal!=null){
      _journal!.elapsedMs=_elapsed;
      try{await _journal!.persist();}catch(_){/* Still send the authoritative pause. */}
    }
    if(!mounted||!_sameAttemptAccount)return;
    if(_attemptId!=null && !_offlineTicket && !_practice){
      try{
        final response=await widget.session.api.post('attempts/$_attemptId/clock',{'action':'pause'});
        _applyServerClock(response);
      }catch(_){
        // Do not assume server pause was acknowledged. A subsequent resume
        // rechecks the authoritative elapsed time before restarting locally.
      }
    }
    if(!fromLifecycle&&mounted&&_sameAttemptAccount&&!_exiting&&_gameForeground)unawaited(_showPause());
  }
  Future<void> _resume() => _clockActions.run(()async{
    _resumeInFlight=true;
    try{await _resumeNow();}finally{_resumeInFlight=false;}
  });
  Future<void> _resumeNow() async {
    if(_finished||_remaining<=0||!mounted||!_sameAttemptAccount||!_gameForeground||_exiting)return;
    if(!_paused&&_stopwatch.isRunning)return;
    if(_isLive){
      if(!_waitingLiveStart){setState(()=>_paused=false);if(!_stopwatch.isRunning)_stopwatch.start();}
      return;
    }
    if(_attemptId!=null && !_offlineTicket && !_practice){
      try{
        final response=await widget.session.api.post(
          'attempts/$_attemptId/clock',{'action':'resume'});
        if(!mounted||_finished||!_sameAttemptAccount||_exiting)return;
        final snapshot=_applyServerClock(response);
        if(snapshot==null||!snapshot.playing){
          if(snapshot?.expired==true && !_checkingExpiry){
            unawaited(_resolveClockExpiry(response));
          }
          return;
        }
      }catch(error){
        if(mounted){
          _showError(widget.session.tr(
            'تعذر استئناف المؤقت من السيرفر. حاول الاتصال مجددًا، ولن يستأنف العداد محليًا وحده.',
            'Server could not resume the clock. Retry after reconnecting.'));
          if(!_checkingExpiry)unawaited(_resolveClockExpiry());
        }
        return;
      }
    }
    if(!mounted||!_sameAttemptAccount||_exiting)return;
    if(!_gameForeground){
      // Compensate within the serialized action, before any queued resume.
      // Otherwise a rapid foreground return can leave a late pause last.
      _paused=false;_lifecyclePaused=true;
      await _pauseNow(fromLifecycle:true);return;
    }
    _lifecyclePaused=false;
    _stopwatch.start();
    if(mounted)setState(()=>_paused=false);
  }
  @override
  void didChangeAppLifecycleState(AppLifecycleState state){
    _gameForeground=state==AppLifecycleState.resumed;
    if(!_gameForeground)_clearDragReturn();
    if(_isLive){
      if(_gameForeground&&!_waitingLiveStart){unawaited(_refreshLive());unawaited(_pollServerClock());}
      return;
    }
    if(state==AppLifecycleState.paused||state==AppLifecycleState.inactive||state==AppLifecycleState.hidden){
      if((!_paused||_resumeInFlight)&&!_finished)_lifecyclePaused=true;
      unawaited(_pause(fromLifecycle:true));
    } else if(state==AppLifecycleState.resumed&&_lifecyclePaused&&!_finished&&!_watchingAd&&_remaining>0){
      // Resume only after foreground return; the app is never ticking in the background.
      unawaited(_resume());
    }
  }
  Future<void> _syncOffline()async{
    if(_attemptId==null||_journal==null||!_offlineTicket||!_localComplete||
       !_sameAttemptAccount||_finished||!mounted)return;
    final id=_attemptId!,journal=_journal!;
    _stopwatch.stop();
    final elapsedMs=_activeMs;
    journal.elapsedMs=elapsedMs;
    bool current()=>mounted&&!_exiting&&_sameAttemptAccount&&identical(journal,_journal)&&id==_attemptId;
    try{
      await journal.persist();
      if(!current())return;
      // No speculative submission while offline or backgrounded. The
      // persisted proof is retried only after authenticated recovery.
      if(widget.session.offline||!_gameForeground){
        setState(()=>_syncPending=true);return;
      }
      final events=journal.events.map((event)=>Map<String,dynamic>.of(event)).toList();
      final result=await widget.session.api.post('attempts/$id/offline/sync',{
        'journal':events,'elapsed_ms':elapsedMs,'allocations':[],
      });
      if(!current())return;
      if(result['state']!='completed')throw StateError('Offline result not verified');
      _finished=true;_syncPending=false;
      await journal.discardAfterServerConfirmation();
      final prefs=await SharedPreferences.getInstance();
      if(prefs.getString(_activeStorageKey)==id)await prefs.remove(_activeStorageKey);
      await prefs.remove('pq.attempt_snapshot.$id');
      if(current())widget.onCompleted(result);
    }catch(e){if(!current())return;widget.session.reportTransportError(e);setState(()=>_syncPending=true);_showError(
      widget.session.tr('النتيجة تنتظر تحقق الخادم؛ لن تُمنح مكافأة الآن.','Result pending server verification; no reward has been granted.'));
    }
  }
  Future<void> _acceptPiece(PuzzlePieceSpec piece, Offset local, double boardWidth,
      {bool isDrag = false}) async {
    if (!_sameAttemptAccount || !_gameForeground || _paused || _terminal || _placing || _waitingLiveStart || _journal == null ||
        _manifest == null || _journal!.placed.contains(piece.id)) return;
    if(isDrag&&_draggingPiece!=piece.id)return;
    if(!boardWidth.isFinite||boardWidth<=0)return;
    final manifest = _manifest!;
    final candidate = local * (manifest.boardSize / boardWidth);
    final cell = manifest.boardSize / math.sqrt(manifest.pieces.length);
    // A drop reports the feedback's top-left. A tap aims at the cell center.
    final expected = isDrag
        ? Offset(piece.target[0], piece.target[1])
        : Offset(piece.anchor[0] + cell / 2, piece.anchor[1] + cell / 2);
    if ((candidate - expected).distance > manifest.threshold) {
      if(widget.session.hapticsEnabled)unawaited(HapticFeedback.selectionClick());
      if(!widget.session.reduceMotion&&!_challenge)_flashBoard(Colors.redAccent);
      return;
    }
    if(isDrag)_acceptedDragPiece=piece.id;
    setState(()=>_placing=true);
    try{
      final placement=Stopwatch()..start();
      _journal!.elapsedMs = _activeMs;
      await _journal!.add(piece);
      if(!mounted||_exiting||!_sameAttemptAccount)return;
      developer.Timeline.instantSync('pq.placement.durable',arguments:{'ms':placement.elapsedMicroseconds/1000});
      await _board!.place(piece);
      if(!mounted||_exiting||!_sameAttemptAccount)return;
      developer.Timeline.instantSync('pq.placement.snap',arguments:{'ms':placement.elapsedMicroseconds/1000});
      if(!widget.session.reduceMotion&&!_challenge)_flashBoard(Colors.greenAccent);
      if(_hintPieceId==piece.id)_hintPieceId=null;
      if(widget.session.hapticsEnabled)unawaited(HapticFeedback.lightImpact());
      if(widget.session.gameSoundEnabled)unawaited(SystemSound.play(SystemSoundType.click));
      if (_remainingPieces.isEmpty) {
        _localComplete = true;
        _stopwatch.stop();
        if (mounted) widget.onLocalCompleted?.call();
      }
      // Local practice is intentionally never posted as a trusted attempt.
      if(_practice)return;
      if(_offlineTicket){
        if(_remainingPieces.isEmpty){_localComplete=true;await _syncOffline();}
        return;
      }
      // Durable events remain queued for asynchronous server validation.
      _pendingSave=true;
    }catch(e){
      widget.session.reportTransportError(e);
      _pendingSave=true;
      // Never award locally on uncertain network result. Preserve all journal data.
      _showError(widget.session.tr('الحفظ معلّق. سنحتفظ بمحاولتك على الجهاز.',
        'Save pending; your attempt is preserved locally.'));
    }finally{
      if(mounted){
        setState(()=>_placing=false);
        if(!_practice&&!_offlineTicket&&!_finished)unawaited(_retryPendingSave());
      }
    }
  }
  Future<void> _showPause() async {
    if(!mounted)return;
    await showPuzzleSheet<void>(context:context,isScrollControlled:true,backgroundColor:PQColors.surface,
      builder:(modal)=>SafeArea(child:Padding(padding:const EdgeInsets.all(22),child:Column(
        mainAxisSize:MainAxisSize.min,children:[
          Text(widget.session.tr('إيقاف مؤقت','Paused'),style:Theme.of(modal).textTheme.headlineSmall),
          const SizedBox(height:16),
          PuzzlePopupButton(onPressed:()=>Navigator.pop(modal),child:Text(widget.session.tr('استئناف','Resume'))),
          const SizedBox(height:8),
          if(!_challenge)ListTile(leading:const Icon(Icons.shuffle),title:Text(widget.session.tr('خلط القطع','Shuffle')),
            subtitle:Text(_shufflesUsed==0
              ?widget.session.tr('أول خلطة مجانية لكل محاولة','First shuffle free per attempt')
              :widget.session.tr('كل خلطة أخرى مقابل إعلان مكافأة','Each later shuffle needs a rewarded ad')),
            onTap:()async{Navigator.pop(modal);await _shuffleFromTray(fromPauseMenu:true);}),
          if(!_challenge)ListTile(leading:const Icon(Icons.restart_alt),title:Text(widget.session.tr('إعادة المحاولة','Restart')),
            onTap:()async{
              final confirmed=await showDialog<bool>(context:modal,builder:(ctx)=>PuzzleDialog(
                title:Text(widget.session.tr('إعادة المرحلة؟','Restart level?')),
                content:Text(widget.session.tr('ستبدأ محاولة جديدة؛ لا تكرر مكافأة مكتسبة.','A new attempt will start. Rewards are not duplicated.')),
                actions:[TextButton(onPressed:()=>Navigator.pop(ctx,false),child:Text(widget.session.tr('إلغاء','Cancel'))),
                  FilledButton(onPressed:()=>Navigator.pop(ctx,true),child:Text(widget.session.tr('إعادة المحاولة','Restart')))],
              ));
              if(confirmed==true && mounted && modal.mounted){_exiting=true;Navigator.pop(modal); await _restart();}
            }),
          ListTile(leading:const Icon(Icons.exit_to_app),title:Text(widget.session.tr('خروج','Exit')),
            onTap:()async{
              _exiting=true;
              Navigator.pop(modal);
              await _forfeitIfLive();
              if(mounted)widget.onExit();
            }),
        ],
      ))));
    if(mounted&&!_finished&&!_exiting&&_paused&&!_rewardActionBusy)await _resume();
  }
  Future<void> restartPractice() async { if(_practice)await _restart(); }
  Future<void> _restart() async {
    if(_challenge)return; // The challenge has one pinned attempt, never reroll.
    _clearDragReturn();_dragSource=null;_draggingPiece=null;_acceptedDragPiece=null;
    _stopwatch.stop();_stopwatch.reset();
    _ticker?.cancel();
    final prefs=await SharedPreferences.getInstance();
    await prefs.remove(_activeStorageKey);
    if(_practice)await _journal?.discardAfterServerConfirmation();
    if(_attemptId!=null)widget.session.unregisterGameplayAttempt(_attemptId!);
    if(!mounted)return;
    final oldBoard=_board;
    if(oldBoard!=null)WidgetsBinding.instance.addPostFrameCallback((_)=>oldBoard.releaseTextures());
    setState((){
      _loading=true;_loadProgress=0;_loadStage='Preparing puzzle';_error=null;_board=null;_journal=null;_attemptId=null;
      _master=null;_manifest=null;_pieceImages={};_guideContours={};_selected=null;_hintPieceId=null;
    _extraTimeAds=0;_skipAdsVerified=0;_shufflesUsed=0;_shuffleAdsVerified=0;_inlinePreviewEntitlement=null;_practiceImageVisible=false;
      _boardFlashTimer?.cancel();_boardFlash=null;
      _trayOrder=[];_elapsed=0;_serverTimeLimitMs=null;
      _checkingExpiry=false;_pollingServerClock=false;_clockUnverified=false;_lastExpiryCheck=null;
      _lastServerClockPoll=DateTime.fromMillisecondsSinceEpoch(0);
      _finished=false;_paused=false;_exiting=false;_localComplete=false;_syncPending=false;_pendingSave=false;
      _practice=false;
    });
    await _initialize();
  }
  Future<void> _hint() async {
    if(_challenge||_terminal||_attemptId==null||_manifest==null || _watchingAd)return;
    final choice=await showDialog<String>(context:context,builder:(ctx)=>PuzzleDialog(
      title:Text(widget.session.tr('رصيد التلميحات: ${widget.session.hints}',
        'Available hints: ${widget.session.hints}')),
      content:Text(widget.session.tr(
        'استخدم تلميحًا من رصيدك، أو شاهد إعلان مكافأة لإضافة تلميح جديد للرصيد.',
        'Use a saved hint, or choose a rewarded ad to add one new hint.')),
      actions:[
        TextButton(onPressed:()=>Navigator.pop(ctx),
          child:Text(widget.session.tr('إلغاء','Cancel'))),
        if(widget.session.hints>0)TextButton(
          onPressed:()=>Navigator.pop(ctx,'use'),
          child:Text(widget.session.tr('استخدام','Use hint'))),
        FilledButton(onPressed:()=>Navigator.pop(ctx,'watch'),
          child:Text(widget.session.tr('مشاهدة إعلان (+1)','Watch ad (+1)'))),
      ],
    ));
    if(choice=='watch')await _rewardedHint();
    if(choice=='use')await _useHint();
  }

  Future<void> _useHint() async {
    if(_terminal||_attemptId==null||_manifest==null)return;
    final selected=_selected;
    if(selected==null || !_remainingPieces.any((p)=>p.id==selected)){
      _showError(widget.session.tr(
        'اختار قطعة أولًا قبل استخدام التلميح.',
        'Select a puzzle piece before spending a hint.'));
      return;
    }
    try{
      final r=await widget.session.mutate('attempts/$_attemptId/assistance',
        {'type':'hint','piece_id':selected});
      if(r['piece_id']?.toString()!=selected)
        throw const FormatException('Unexpected hint piece');
      if(mounted)setState(()=>_hintPieceId=selected);
    }catch(e){_showError(e);}
  }

  Future<void> _rewardedHint() async {
    if(_attemptId==null || _watchingAd || !mounted)return;
    setState(()=>_watchingAd=true);
    try{
      await _pause(fromLifecycle:true);
      final answer=await RewardedAdsService(widget.session)
        .showRewarded(attemptId:_attemptId!,kind:'hint');
      if(answer['test_ad']==true){
        _showError(widget.session.tr('إعلان تجريبي؛ لن يمنح تلميحًا إلا بعد تحقق Google.',
          'Test ad only. Real hints require verified Google SSV.'));
      }else if(answer['verification_pending']==true){
        unawaited(_verifyHintAutomatically(_attemptId!,
          '${answer['reward_request_id']}'));
      }else if(answer['ad_not_completed']==true){
        _showError(widget.session.tr('لم يؤكد Google اكتمال الإعلان. يمكنك المحاولة مرة أخرى.',
          'Google did not confirm completion. You can retry.'));
      }else if(answer['confirmed']==true){
        if(mounted)setState((){});
        _showSuccess(widget.session.tr(
          'تم إضافة تلميح واحد لرصيدك. اختَر استخدامه متى تحب.',
          'One hint added to your balance. Choose when to use it.'));
      }
    }catch(e){_showError(e);}
    finally{
      if(mounted)setState(()=>_watchingAd=false);
      if(_paused)await _resume();
    }
    // Earning and spending are separate user decisions.
  }
  Future<void> _verifyHintAutomatically(
      String attemptId,String requestId) async {
    final result=await RewardedAdsService(widget.session).waitForGrant(
      attemptId:attemptId,kind:'hint',requestId:requestId,
      isActive:()=>mounted && _attemptId==attemptId && !_terminal);
    if(!mounted || _attemptId!=attemptId)return;
    if(result['confirmed']==true && widget.session.hints>0){
      setState((){});
      _showSuccess(widget.session.tr(
        'التلميح الجديد اتضاف لرصيدك. اضغط زر التلميح لاستخدامه.',
        'New hint credited. Tap Hint when you want to spend it.'));
    }
  }

  Future<void> _verifyImageAutomatically(
      String attemptId,String requestId) async {
    final result=await RewardedAdsService(widget.session).waitForGrant(
      attemptId:attemptId,kind:'full_image',requestId:requestId,
      isActive:()=>mounted && _attemptId==attemptId && !_terminal);
    if(!mounted || _attemptId!=attemptId || _terminal ||
       result['confirmed']!=true)return;
    final grant=arr(result['entitlements']).where((e)=>
      obj(e)['state']=='granted' && obj(e)['source']=='rewarded');
    if(grant.isEmpty)return;
    final entitlementId='${obj(grant.first)['id']}';
    if(_watchingAd)return;
    setState(()=>_watchingAd=true);
    try{
      await _pause(fromLifecycle:true);
      final activated=await widget.session.api.post(
        'attempts/$attemptId/preview/activate',
        {'entitlement_id':entitlementId});
      await RewardedAdsService(widget.session).clearUsedPreview(attemptId);
      if(mounted)setState(()=>_watchingAd=false);
      if(_paused)await _resume();
      if(mounted)await _preview(
        number(activated['remaining_ms'],10000),entitlementId);
    }catch(e){if(mounted)_showError(e);}
    finally{
      if(mounted && _watchingAd)setState(()=>_watchingAd=false);
      if(_paused)await _resume();
    }
  }

  Widget _previewChoice(BuildContext dialogContext,{
    required String title,required String detail,
    required IconData icon,required String choice}) => Material(
      color:const Color(0xFF351052),borderRadius:BorderRadius.circular(16),
      child:InkWell(onTap:()=>Navigator.pop(dialogContext,choice),
        borderRadius:BorderRadius.circular(16),
        child:Container(width:double.infinity,
          padding:const EdgeInsets.symmetric(horizontal:14,vertical:16),
          decoration:BoxDecoration(borderRadius:BorderRadius.circular(16),
            border:Border.all(color:const Color(0xFFF5CA70),width:2)),
          child:Row(children:[
            Icon(icon,color:const Color(0xFFFFD876),size:28),
            const SizedBox(width:12),
            Expanded(child:Column(crossAxisAlignment:CrossAxisAlignment.start,
              children:[
                Text(title,style:const TextStyle(color:Colors.white,
                  fontSize:16,fontWeight:FontWeight.bold)),
                const SizedBox(height:5),
                Text(detail,style:const TextStyle(color:Color(0xFFF4DFFB),fontSize:13)),
              ])),
          ])),
      ));
  Future<void> _showFullImage() async {
    if(_challenge||_watchingAd || _attemptId==null)return;
    final choice=await showPuzzleSheet<String>(context:context,backgroundColor:PQColors.surface,
      builder:(ctx)=>SafeArea(child:Column(mainAxisSize:MainAxisSize.min,children:[
        Text(widget.session.tr('عرض الصورة الكاملة','Preview completed image'),
          textAlign:TextAlign.center,style:const TextStyle(
            fontSize:19,fontWeight:FontWeight.bold,color:Colors.white)),
        const SizedBox(height:16),
        _previewChoice(ctx,
          title:widget.session.tr('عرض الصورة لمدة 30 ثانية','Preview for 30 seconds'),
          detail:'${widget.session.fullImages} ${widget.session.tr('استخدام متاح','available')}',
          icon:Icons.image_outlined,choice:'paid'),
        const SizedBox(height:12),
        _previewChoice(ctx,
          title:widget.session.tr('مشاهدة إعلان للحصول على عرض 10 ثوانٍ',
            'Watch an ad for a 10-second preview'),
          detail:widget.session.tr('يتطلب تحقق Google AdMob','Google AdMob verification required'),
          icon:Icons.ondemand_video_rounded,choice:'ad'),
        const SizedBox(height:14),
        OutlinedButton(onPressed:()=>Navigator.pop(ctx),
          style:OutlinedButton.styleFrom(foregroundColor:Colors.white,
            side:const BorderSide(color:Color(0xFFE6B8FF),width:1.5),
            minimumSize:const Size(double.infinity,48)),
          child:Text(widget.session.tr('إلغاء','Cancel'))),
      ])));
    if(choice=='paid'){
      try{
        final result=await widget.session.mutate('attempts/$_attemptId/preview/activate',{});
        await _preview(number(result['remaining_ms'],30000),'${result['id']}');
      }catch(e){_showError(e);}
    }else if(choice=='ad'){
      if(!mounted || _watchingAd)return;
      setState(()=>_watchingAd=true);
      try{
        await _pause(fromLifecycle:true);
        final status=await RewardedAdsService(widget.session)
          .showRewarded(attemptId:_attemptId!,kind:'full_image');
        if(status['test_ad']==true){
          _showError(widget.session.tr('إعلان تجريبي بدون مكافأة معتمدة.',
            'Test ad only; no verified preview entitlement was awarded.'));
          return;
        }
        if(status['verification_pending']==true){
          unawaited(_verifyImageAutomatically(_attemptId!,
            '${status['reward_request_id']}'));
          return;
        }
        if(status['ad_not_completed']==true){
          _showError(widget.session.tr('لم يؤكد Google اكتمال الإعلان؛ حاول مرة أخرى.',
            'Google did not confirm ad completion. You may retry.'));
          return;
        }
        if(status['confirmed']!=true)throw const RewardedAdException('unavailable');
        final entitlements=arr(status['entitlements']);
        final usable=entitlements.where((e)=>
          obj(e)['state']=='granted' && obj(e)['source']=='rewarded');
        if(usable.isEmpty){
          _showError(widget.session.tr('الإعلان معتمد، لكن حق معاينة الصورة لم يصل. حاول التحقق مجددًا.',
            'Ad verified, but preview entitlement is missing. Recheck.'));
          return;
        }
        final entitlementId='${obj(usable.first)['id']}';
        final activated=await widget.session.api.post('attempts/$_attemptId/preview/activate',
          {'entitlement_id':entitlementId});
        // A signed entitlement stays recoverable until activation succeeds.
        await RewardedAdsService(widget.session).clearUsedPreview(_attemptId!);
        if(mounted)setState(()=>_watchingAd=false);
        if(_paused)await _resume();
        await _preview(number(activated['remaining_ms'],10000),entitlementId);
      }catch(e){_showError(e);}
      finally{
        if(mounted && _watchingAd)setState(()=>_watchingAd=false);
        if(_paused)await _resume();
      }
    }
    // The active gameplay clock continues during the image preview itself.
  }
  Future<void> _preview(int remainingMs,String entitlementId) async {
    if(_master==null||!mounted||_attemptId==null)return;
    setState((){
      _practiceImageVisible=false;
      _inlinePreviewEntitlement=entitlementId;
      _inlinePreviewMs=remainingMs;
    });
  }
  Future<void> _showPracticeImage() async {
    if(!mounted || _master==null)return;
    setState((){
      _inlinePreviewEntitlement=null;
      _practiceImageVisible=true;
    });
  }
  void _showError(Object error) {
    if (!mounted) return;
    final message = RewardedErrorMessages.explain(error,arabic:widget.session.arabic);
    unawaited(showPuzzleMessage(context, message, warning: true));
  }
  @override
  Widget build(BuildContext context){
    return Column(children:[
      if(_isLive)ArenaVoicePanel(key:ValueKey(widget.challengeId),session:widget.session,challengeId:widget.challengeId!),
      Expanded(child:_buildGameplay(context)),
    ]);
  }

  Widget _buildGameplay(BuildContext context){
    final s=widget.session;
    if(_loading) {return Center(child:ConstrainedBox(
      constraints:const BoxConstraints(maxWidth:340),
      child:Padding(padding:const EdgeInsets.symmetric(horizontal:24),child:Column(
        mainAxisSize:MainAxisSize.min,children:[
          if(_isLive)FlyingPuzzleLoader(reduceMotion:s.reduceMotion)
          else Image.asset('assets/branding/logo.png',width:120,height:100,fit:BoxFit.contain),

          const SizedBox(height:20),
          Text(_isLive?s.tr('جاري تحميل حلبة اللعب…','Loading live arena…'):s.tr('بنجهّز البازل ليك…','Preparing your puzzle…'),
            textAlign:TextAlign.center,style:Theme.of(context).textTheme.titleMedium),
          const SizedBox(height:12),
          ClipRRect(borderRadius:BorderRadius.circular(12),child:LinearProgressIndicator(
            value:_loadProgress,minHeight:9,color:PQColors.gold)),
          const SizedBox(height:10),
          Text('${(_loadProgress*100).round()}%',
            style:Theme.of(context).textTheme.titleSmall),
          const SizedBox(height:6),
          Text(s.arabic ? _loadingStageArabic(_loadStage) : _loadStage,textAlign:TextAlign.center,
            style:Theme.of(context).textTheme.bodySmall),
          if(_isLive)TextButton(onPressed:_confirmLeaveLive,child:Text(s.tr('إلغاء الانتظار','Leave lobby'))),
        ]),
      ),
    ));}
    if(_error!=null) {return Center(child:Padding(
      padding:const EdgeInsets.symmetric(horizontal:24),
      child:Column(mainAxisSize:MainAxisSize.min,children:[
        const Icon(Icons.wifi_off_rounded,size:48,color:PQColors.gold),
        const SizedBox(height:12),
        Text(s.tr('تعذّر تحميل بعض ملفات المرحلة. تحقق من الاتصال ثم حاول مجددًا.',
          'Some level files could not load. Check your connection and retry.'),
          textAlign:TextAlign.center),
        const SizedBox(height:16),
        FilledButton(onPressed:(){setState((){
          _error=null;_loading=true;_loadProgress=0;
        });unawaited(_initialize());},
          child:Text(s.tr('إعادة المحاولة','Retry download'))),
        TextButton(onPressed:_isLive?_confirmLeaveLive:widget.onExit,child:Text(s.tr('العودة','Back'))),
      ]),
    ));}
    final manifest=_manifest!;final board=_board!;
    final remainingPieces=_remainingPieces;
    return PopScope(canPop:false,onPopInvokedWithResult:(didPop,result){
      if(!didPop && !_watchingAd)_pause();
    },child:Stack(children:[
      AbsorbPointer(absorbing:_watchingAd||_waitingLiveStart,child:Column(children:[
       if(_challenge)Padding(
         padding:const EdgeInsets.symmetric(horizontal:8,vertical:4),
         child:Column(children:[
           Text(s.tr('⚔️ تحدي مباشر • تقدم القطع لحظيًا',
             '⚔️ Live arena • verified puzzle progress'),
             style:const TextStyle(color:PQColors.gold,fontSize:11)),
           const SizedBox(height:3),
           _livePieceProgress(),
         ])),
       if(_practice)Padding(padding:const EdgeInsets.all(6),
         child:Text(s.tr('لعب تدريبي دون إنترنت — لا مكافآت أو نجوم معتمدة',
           'Offline practice — no verified coins or stars'),
           textAlign:TextAlign.center,style:const TextStyle(color:PQColors.gold,fontSize:12))),
      Padding(padding: const EdgeInsets.fromLTRB(8, 8, 16, 6), child: Row(children: [
        BackButton(onPressed: _finished ? null : _isLive?_confirmLeaveLive:_paused?null:()=>_pause()),
        Expanded(child: Text('${s.tr('المرحلة', 'Level')} ${widget.level.code}',
          maxLines: 1, overflow: TextOverflow.ellipsis,
          style: Theme.of(context).textTheme.headlineSmall?.copyWith(fontWeight: FontWeight.bold))),
        Semantics(label: s.tr('القطع المثبتة', 'Placed pieces'),
          child: Text('${_journal!.placed.length}/${manifest.pieces.length}')),
        const SizedBox(width: 6),
        if(!_challenge&&!_practice&&!_offlineTicket)IconButton(
          key:const ValueKey('rewarded-extra-time'),
          visualDensity:VisualDensity.compact,
          tooltip:s.tr('شاهد إعلانًا لإضافة 30 ثانية','Watch ad for 30 seconds'),
          onPressed:_rewardActionBusy||_watchingAd||_finished?null:_watchExtraTime,
          icon:const Icon(Icons.add_alarm_rounded,color:Color(0xFF70EC8A),size:23)),
        ValueListenableBuilder<int>(valueListenable:_hudRemaining,builder:(_,remaining,__)=>PQHUDTimer(
          remaining:Duration(milliseconds:_paused?_remaining:remaining),
          state: _remaining == 0 ? PQTimerState.expired
            : _lifecyclePaused ? PQTimerState.background
            : _paused ? PQTimerState.paused : PQTimerState.running,
          label:s.tr('الوقت المتبقي','Time remaining'))),
      ])),
      Expanded(child:LayoutBuilder(builder:(ctx,constraints){
        final width = math.max(1.0, math.min(constraints.maxWidth - 8, constraints.maxHeight - 4));
        return Center(child:SizedBox(width:width,height:width,child:LayoutBuilder(builder:(boardContext,box){
          return DragTarget<String>(
            key: _boardDropKey,
            onWillAcceptWithDetails:(details)=>_gameForeground&&_sameAttemptAccount&&_draggingPiece==details.data&&!_paused&&!_terminal&&!_placing&&!_waitingLiveStart&&!(_journal?.placed.contains(details.data)??true),
            onAcceptWithDetails:(details){
              final render = _boardDropKey.currentContext?.findRenderObject() as RenderBox?;
              if(render==null||!render.hasSize||render.size.width<=0)return;
              final local=render.globalToLocal(details.offset);
              final matches=manifest.pieces.where((p)=>p.id==details.data);
              if(matches.isNotEmpty)_acceptPiece(matches.first, local, render.size.width, isDrag: true);
            },
            builder:(ctx,candidates,rejected)=>GestureDetector(
              onTapUp:(evt){
                if(_selected==null)return;
                final matches=manifest.pieces.where((p)=>p.id==_selected);
                if(matches.isNotEmpty)_acceptPiece(matches.first,evt.localPosition,box.maxWidth);
              },
              child:ClipRRect(borderRadius:BorderRadius.circular(14),child:Stack(fit:StackFit.expand,children:[
                const ColoredBox(color: Color(0xFF191842)),
                if (_master != null)
                  IgnorePointer(child: Opacity(opacity: .28,
                    child: Image.memory(_master!, fit: BoxFit.fill,
                      gaplessPlayback: true, excludeFromSemantics: true))),
                IgnorePointer(child:CustomPaint(
                  painter:PuzzleBoardGuides(boardSize:manifest.boardSize,
                     contours:_guideContours),
                  child:const SizedBox.expand())),
                GameWidget(game:board),
                if(_inlinePreviewEntitlement!=null && _master!=null)
                  Positioned.fill(child:TimedPreview(
                    key:ValueKey(_inlinePreviewEntitlement),
                    inline:true,session:s,attemptId:_attemptId!,
                    entitlementId:_inlinePreviewEntitlement!,
                    image:_master!,remainingMs:_inlinePreviewMs,
                    onClosed:(){if(mounted)setState(()=>_inlinePreviewEntitlement=null);},
                  )),
                if(_practiceImageVisible && _master!=null)
                  Positioned.fill(child:ColoredBox(color:PQColors.surface,
                    child:Column(children:[
                      Expanded(child:Image.memory(_master!,fit:BoxFit.contain)),
                      FilledButton.icon(
                        onPressed:()=>setState(()=>_practiceImageVisible=false),
                        icon:const Icon(Icons.close_rounded),
                        label:Text(s.tr('إغلاق المعاينة','Close preview'))),
                    ]))),
                if(_boardFlash!=null)
                  Positioned.fill(child:IgnorePointer(child:AnimatedContainer(
                    key:const ValueKey('puzzle-board-result-flash'),
                    duration:const Duration(milliseconds:120),
                    decoration:BoxDecoration(
                      color:_boardFlash!.withValues(alpha:.36),
                      border:Border.all(color:_boardFlash!,width:4),
                    ),
                  ))),
                if(_hintPieceId!=null)...[
                  Builder(builder:(context){
                    final piece=manifest.pieces.where((p)=>p.id==_hintPieceId);
                    if(piece.isEmpty)return const SizedBox();
                    final p=piece.first;
                    final boardCell=manifest.boardSize/math.sqrt(manifest.pieces.length);
                    return Positioned(
                      left:((p.anchor[0]+boardCell/2)/manifest.boardSize)*box.maxWidth-15,
                      top:((p.anchor[1]+boardCell/2)/manifest.boardSize)*box.maxWidth-15,
                      child:IgnorePointer(child:Container(width:30,height:30,
                        decoration:BoxDecoration(shape:BoxShape.circle,border:Border.all(color:PQColors.gold,width:3),
                          boxShadow:const [BoxShadow(color:PQColors.gold,blurRadius:18)]))),
                    );
                  }),
                ],
                IgnorePointer(child: DecoratedBox(decoration: BoxDecoration(
                  borderRadius: BorderRadius.circular(14),
                  border: Border.all(color: candidates.isNotEmpty ? PQColors.gold : PQColors.white, width: 2),
                ))),
                if(_submitting)const Positioned(right:4,top:4,child:CircularProgressIndicator(strokeWidth:2)),
              ])),
            ),
          );
        })));
      })),
      SizedBox(height: 152, child: Directionality(textDirection: TextDirection.ltr, child: Row(children: [
        IconButton(tooltip: s.tr('القطع السابقة', 'Previous pieces'),
          onPressed: () => _moveTray(-1), icon: const Icon(Icons.chevron_left_rounded, size: 32)),
        Expanded(child: GridView.builder(
          key:const ValueKey('puzzle-piece-tray-two-rows'),
          controller:_trayScroll,scrollDirection:Axis.horizontal,
          padding:const EdgeInsets.symmetric(vertical:6,horizontal:4),
          gridDelegate:const SliverGridDelegateWithFixedCrossAxisCount(
            crossAxisCount:2,mainAxisSpacing:4,crossAxisSpacing:4,
            childAspectRatio:1.0),
        findChildIndexCallback:(key){
          if(key is! ValueKey<String>)return null;
          final index=remainingPieces.indexWhere((piece)=>piece.id==key.value);
          return index<0?null:index;
        },
        itemCount:remainingPieces.length,itemBuilder:(ctx,index){
          final piece=remainingPieces[index];
          final image=_pieceImages[piece.id]!;
          final sourceSize = Size(piece.target[2], piece.target[3]);
          double imageScale() {
            final render = _boardDropKey.currentContext?.findRenderObject() as RenderBox?;
            return render == null||!render.hasSize ? 82 / math.max(1.0,sourceSize.longestSide) : render.size.width / manifest.boardSize;
          }
          return Padding(key:ValueKey(piece.id),padding:const EdgeInsets.symmetric(horizontal:5),child:Draggable<String>(
            data: piece.id,
            affinity: Axis.vertical,
            maxSimultaneousDrags: _paused || _terminal || _placing || _waitingLiveStart ||
                !_gameForeground || _returningPiece==piece.id ||
                (_draggingPiece!=null&&_draggingPiece!=piece.id) ? 0 : 1,
            onDragStarted:(){
              if(!mounted||(_draggingPiece!=null&&_draggingPiece!=piece.id))return;
              _clearDragReturn(repaint:false);_acceptedDragPiece=null;
              setState(()=>_draggingPiece=piece.id);
              developer.Timeline.instantSync('pq.drag.start');
            },
            onDragEnd:(details){
              if(mounted&&_draggingPiece==piece.id){
                if(_acceptedDragPiece!=piece.id){
                  _animateInvalidDrop(piece.id,image,sourceSize,details.offset,imageScale());
                }
                _dragSource=null;_acceptedDragPiece=null;
                setState(()=>_draggingPiece=null);
              }
              developer.Timeline.instantSync('pq.drag.end');
            },
            dragAnchorStrategy: (draggable, context, globalPosition) {
              if(_draggingPiece==null||_draggingPiece==piece.id)_dragSource=context;
              final tray = context.findRenderObject();
              if(tray is! RenderBox||!tray.hasSize||tray.size.isEmpty||sourceSize.isEmpty)return Offset.zero;
              final fitted = applyBoxFit(BoxFit.contain, sourceSize, tray.size).destination;
              if(fitted.isEmpty)return Offset.zero;
              final origin = Alignment.center.inscribe(fitted, Offset.zero & tray.size).topLeft;
              final grab = tray.globalToLocal(globalPosition) - origin;
              final scale = imageScale();
              return Offset(grab.dx * sourceSize.width / fitted.width * scale,
                  grab.dy * sourceSize.height / fitted.height * scale);
            },
            feedback: Builder(builder: (context) {
              final scale = imageScale();
              return RepaintBoundary(child:Image.memory(image, width: sourceSize.width * scale,
                height: sourceSize.height * scale, fit: BoxFit.fill, gaplessPlayback:true));
            }),
            childWhenDragging:const SizedBox(width:76,height:76),
            child:Opacity(opacity:_returningPiece==piece.id?0:1,child:SizedBox(width:78,height:76,child:PQPuzzlePieceView(
              image:image,label:'${s.tr('قطعة','Piece')} ${piece.id}',
              state:PQPieceState.idle,selected:_selected==piece.id,
              reduceMotion:s.reduceMotion,
              onSelect:(){if(_returningPiece!=piece.id)setState(()=>_selected=piece.id);}))),
          ));
        })),
        IconButton(tooltip: s.tr('القطع التالية', 'Next pieces'),
          onPressed: () => _moveTray(1), icon: const Icon(Icons.chevron_right_rounded, size: 32)),
      ]))),
      if(_pendingSave && !_offlineTicket)Padding(padding:const EdgeInsets.symmetric(horizontal:14),child:PQActionLocal(
        label:widget.session.tr('إعادة محاولة حفظ القطع','Retry Piece Sync'),onPressed:_retryPendingSave)),
      if(_clockUnverified)Padding(padding:const EdgeInsets.symmetric(horizontal:14),child:Text(s.tr('جارٍ التحقق من وقت المحاولة من السيرفر.','Verifying attempt time with the server.'),textAlign:TextAlign.center,style:const TextStyle(color:PQColors.gold))),
      if(_syncPending)Padding(padding:const EdgeInsets.symmetric(horizontal:14),child:PQActionLocal(
        label:widget.session.tr('إعادة محاولة مزامنة النتيجة','Retry Result Sync'),onPressed:retryCompletion)),
      if(!_challenge)Padding(padding:const EdgeInsets.fromLTRB(8,4,8,5),child:Row(children:[
        Expanded(child:_gameTool(label:s.tr('تلميح','Hint'),
          key:const ValueKey('game-tool-hint'),
          asset:'assets/design/art/rewards/hint_bulb.png',
          onTap:_challenge?null:_practice?()=>_showError(s.tr('التلميحات تتطلب اتصالًا','Hints require an online connection')):_hint,
          badge:s.hints>0?'${s.hints}':null)),
        const SizedBox(width:4),
        Expanded(child:_gameTool(label:s.tr('الصورة','Image'),
          key:const ValueKey('game-tool-full-image'),
          asset:'assets/design/ui/icons/video.png',
          onTap:_challenge?null:_practice?_showPracticeImage:_showFullImage)),
        const SizedBox(width:4),
        Expanded(child:_gameTool(label:_isLive?s.tr('خروج','Leave'):s.tr('إيقاف','Pause'),
          key:const ValueKey('game-tool-pause'),
          asset:'assets/design/ui/icons/pause.png',onTap:()=>_pause())),
        const SizedBox(width:4),
        Expanded(child:_gameTool(label:s.tr('خلط','Shuffle'),
          key:const ValueKey('game-tool-shuffle'),
          asset:'assets/design/art/rewards/puzzle_piece.png',
          overlay:_shufflesUsed==0?Icons.shuffle_rounded:Icons.ondemand_video_rounded,
          badge:_shufflesUsed==0?s.tr('مجاني','FREE'):s.tr('إعلان','AD'),
          onTap:_challenge?null:()=>_shuffleFromTray())),
        const SizedBox(width:4),
        Expanded(child:_gameTool(label:s.tr('تخطي','Skip'),
          key:const ValueKey('game-tool-skip'),
          asset:'assets/design/art/rewards/stars_three.png',
          overlay:Icons.ondemand_video_rounded,
          badge:_practice||_offlineTicket||_challenge?null:'$_skipAdsVerified/$_skipTarget',
          onTap:_practice||_offlineTicket||_challenge?null:_showSkipStageChoice,
          allowWhenExpired:true)),
      ])),
    ])),
      if(_waitingLiveStart)Positioned.fill(child:ColoredBox(
        color:PQColors.surface,
        child:Center(child:Padding(padding:const EdgeInsets.all(22),
          child:Column(mainAxisSize:MainAxisSize.min,children:[
            FlyingPuzzleLoader(reduceMotion:s.reduceMotion),
            const SizedBox(height:16),
            Text(s.tr('جاري تحميل حلبة اللعب…','Loading live arena…'),
              textAlign:TextAlign.center,style:Theme.of(context).textTheme.titleLarge),
            const SizedBox(height:10),
            Text(s.tr('لن يبدأ التحدي حتى تصبح اللوحتان جاهزتين.',
              'The match will not start until both boards are ready.'),textAlign:TextAlign.center),
            LinearProgressIndicator(value:_loadProgress,color:PQColors.gold),
            Text('${(_loadProgress*100).round()}%'),
            ValueListenableBuilder<int>(valueListenable:_lobbySeconds,builder:(_,seconds,__)=>Text(s.tr('المهلة المتبقية: $seconds ثانية','Setup remaining: $seconds seconds'))),
            const SizedBox(height:14),
            for(final item in arr(_liveStatus['participants']).map(obj))
              Padding(padding:const EdgeInsets.symmetric(vertical:3),
                child:Row(mainAxisSize:MainAxisSize.min,children:[
                  Icon(item['ready']==true?Icons.check_circle:Icons.hourglass_top,
                    color:item['ready']==true?Colors.greenAccent:PQColors.gold,size:18),
                  const SizedBox(width:8),
                  Flexible(child:Text('${obj(item['player'])['name']??''} • ${item['ready']==true?s.tr('جاهز','Ready'):s.tr('جاري التحميل','Loading')}'))
                ])),
            if(_startCountdown>0)Text('$_startCountdown',
              style:const TextStyle(fontSize:50,color:PQColors.gold,fontWeight:FontWeight.w900)),
            TextButton(onPressed:_confirmLeaveLive,child:Text(s.tr('إلغاء الانتظار','Leave lobby'))),
          ]))),
      )),
      if(_watchingAd)Positioned.fill(child:ColoredBox(
        color:const Color(0xB30B0526),
        child:Center(child:Column(mainAxisSize:MainAxisSize.min,children:[
          const CircularProgressIndicator(),
          const SizedBox(height:16),
          Padding(padding:const EdgeInsets.symmetric(horizontal:24),
            child:Text(_adLoadingMessage,
              textAlign:TextAlign.center,
              style:const TextStyle(color:Colors.white))),
        ])),
      )),
    ]));
  }

  void _moveTray(int direction) {
    if (!_trayScroll.hasClients) return;
    final position = _trayScroll.position;
    final target = (position.pixels + direction * position.viewportDimension * .85)
        .clamp(position.minScrollExtent, position.maxScrollExtent).toDouble();
    if (widget.session.reduceMotion || MediaQuery.disableAnimationsOf(context)) {
      _trayScroll.jumpTo(target);
    } else {
      unawaited(_trayScroll.animateTo(target,
        duration: const Duration(milliseconds: 220), curve: Curves.easeOut));
    }
  }

  /// Compact, image-backed and accessible controls keep the puzzle larger.
  Widget _gameTool({required String label,required String asset,
      required VoidCallback? onTap,required Key key,String? badge,
      IconData? overlay,bool allowWhenExpired=false}) {
    final active=onTap!=null&&!_finished&&!_watchingAd&&!_rewardActionBusy &&
      (allowWhenExpired||(!_paused&&!_terminal));
    return Semantics(button:true,enabled:active,label:label,
      child:Tooltip(message:label,child:Material(color:Colors.transparent,
        child:InkWell(key:key,onTap:active?onTap:null,
          borderRadius:BorderRadius.circular(12),
          child:Opacity(opacity:active?1:.46,
            child:Container(height:64,
              decoration:BoxDecoration(
                gradient:const LinearGradient(
                  begin:Alignment.topCenter,end:Alignment.bottomCenter,
                  colors:[Color(0xFF63328F),Color(0xFF221247)]),
                border:Border.all(color:const Color(0xFFECC46F),width:1.2),
                borderRadius:BorderRadius.circular(12)),
              child:Stack(clipBehavior:Clip.none,children:[
                Column(mainAxisAlignment:MainAxisAlignment.center,children:[
                  SizedBox(height:38,child:Center(child:Stack(
                    alignment:Alignment.center,children:[
                      Image.asset(asset,width:42,height:36,fit:BoxFit.contain,
                        errorBuilder:(_,__,___)=>const Icon(
                          Icons.extension_rounded,color:Color(0xFFECC46F))),
                      if(overlay!=null)Icon(overlay,size:23,
                        color:const Color(0xFFFFD779),
                        shadows:const [Shadow(blurRadius:5,color:Colors.black)]),
                    ]))),
                  Padding(padding:const EdgeInsets.symmetric(horizontal:1),
                    child:Text(label,textAlign:TextAlign.center,
                      maxLines:1,overflow:TextOverflow.ellipsis,
                      style:const TextStyle(color:Colors.white,
                        fontWeight:FontWeight.w700,fontSize:10))),
                ]),
                if(badge!=null && badge.isNotEmpty)
                  PositionedDirectional(end:1,top:1,child:Container(
                    padding:const EdgeInsets.symmetric(horizontal:3,vertical:1),
                    decoration:BoxDecoration(
                      color:const Color(0xFF105C52),
                      borderRadius:BorderRadius.circular(7)),
                    child:Text(badge,maxLines:1,
                      style:const TextStyle(fontSize:8,color:Colors.white,
                        fontWeight:FontWeight.bold)))),
              ])))))));
  }

}

class PQActionLocal extends StatelessWidget {
  const PQActionLocal({super.key,required this.label,required this.onPressed});
  final String label;final VoidCallback onPressed;
  @override Widget build(BuildContext context)=>FilledButton(onPressed:onPressed,child:Text(label));
}
