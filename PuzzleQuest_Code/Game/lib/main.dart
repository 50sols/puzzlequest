import 'dart:async';
import 'package:package_info_plus/package_info_plus.dart';
import 'package:url_launcher/url_launcher.dart';
import 'core/models.dart';
import 'package:flutter/material.dart';
import 'package:flutter/services.dart';
import 'package:shared_preferences/shared_preferences.dart';
import 'core/push_service.dart';
import 'package:flutter_localizations/flutter_localizations.dart';
import 'core/session.dart';
import 'core/theme.dart';
import 'screens/screens.dart';
import 'widgets/pq_widgets.dart';
import 'widgets/app_footer_banner.dart';
import 'widgets/persistent_banner_layout.dart';
import 'core/ad_policy.dart';
import 'core/ads_service.dart';
import 'core/orientation.dart';

Future<void> main() async {
  WidgetsFlutterBinding.ensureInitialized();
  // Apply portrait orientation before rendering the first frame.
  await lockPuzzleQuestPortrait();
  final session=PuzzleSession();
  runApp(PuzzleQuestApp(session:session));
  await session.initialize();
  session.startRecoveryMonitor();
  if(session.authenticated)await PuzzleAdPolicy.instance.ensurePrivacyConsent();
  await PuzzleAdPolicy.instance.refresh(session.api);
}

class PuzzleQuestApp extends StatefulWidget {
  const PuzzleQuestApp({super.key,required this.session});
  final PuzzleSession session;
  @override State<PuzzleQuestApp> createState()=>_PuzzleQuestAppState();
}

class _PuzzleQuestAppState extends State<PuzzleQuestApp> with WidgetsBindingObserver {
  bool _appUpdateStarted=false,_updateChecking=false,_updatePolicyFailed=false;
  bool _updateRequired=false,_showingChallengeRequest=false;
  String _appStoreUrl='';
  DateTime? _lastPolicyAttempt;
  int _policyFailures=0;
  final Set<String> _handledChallengeRequests={};

  Future<void> _checkAppUpdate() async {
    if(_updateChecking||!widget.session.ready||!mounted)return;
    _updateChecking=true;
    _lastPolicyAttempt=DateTime.now();
    try{
      final platform=Theme.of(context).platform==TargetPlatform.iOS?'ios':'android';
      final info=await PackageInfo.fromPlatform();
      widget.session.api.clientVersion='${info.version}+${info.buildNumber}';
      final build=int.tryParse(info.buildNumber);
      if(build==null)throw const FormatException('Invalid installed version code');
      final prefs=await SharedPreferences.getInstance();
      final policyKey='puzzlequest.update_policy.$platform';
      final knownMinimum=prefs.getInt('$policyKey.minimum');
      if(knownMinimum!=null&&mounted){
        setState((){
          _updateRequired=build<knownMinimum;
          _appStoreUrl=prefs.getString('$policyKey.url')??'';
        });
      }
      final policy=await widget.session.api.get('app/update-policy?platform=$platform').timeout(const Duration(seconds:6));
      final rawMinimum=policy['min_version_code'];
      final minBuild=rawMinimum is int?rawMinimum:int.tryParse('$rawMinimum');
      if(minBuild==null||minBuild<0||policy['platform']!=platform){
        throw const FormatException('Invalid update policy');
      }
      final url='${policy['store_url']??''}';
      await prefs.setInt('$policyKey.minimum',minBuild);
      await prefs.setString('$policyKey.url',url.startsWith('https://')?url:'');
      if(!mounted)return;
      setState((){
        _updateRequired=build<minBuild;
        _appStoreUrl=url.startsWith('https://')?url:'';
        _updatePolicyFailed=false;_policyFailures=0;
      });
    }catch(_){
      if(mounted)setState((){_updatePolicyFailed=true;_policyFailures=(_policyFailures+1).clamp(1,5).toInt();});
    }finally{
      _updateChecking=false;
    }
  }

  bool _arenaPolling=false;
  String? _openingLiveId;
  int _arenaPlayerId=0,_seenArenaPushEpoch=0;
  String? _arenaBearer;
  BuildContext? _invitationContext;
  void _invalidateArenaIdentity(){
    final session=widget.session;
    final uid=number(session.player['id']);
    if(_arenaBearer==session.api.token&&_arenaPlayerId==uid&&!session.reauthenticationRequired)return;
    _arenaBearer=session.api.token;_arenaPlayerId=uid;
    _handledChallengeRequests.clear();_openedLiveChallenges.clear();
    final dialog=_invitationContext;
    if(dialog!=null){WidgetsBinding.instance.addPostFrameCallback((_){
      if(dialog.mounted&&(ModalRoute.of(dialog)?.isCurrent??false))Navigator.pop(dialog);
    });}
  }
  final Set<String> _openedLiveChallenges={};

  void _onArenaPush(){
    _invalidateArenaIdentity();
    final epoch=widget.session.arenaNotificationEpoch;
    if(epoch==_seenArenaPushEpoch)return;
    _seenArenaPushEpoch=epoch;
    if(_inForeground)unawaited(_pollChallengeInvitations(priority:true));
  }

  Future<void> _openLiveChallenge(Map<String,dynamic> match) async {
    final session=widget.session;
    final bearer=session.api.token;
    final id='${match['id']??''}',levelId='${match['level_id']??''}';
    if(id.isEmpty||levelId.isEmpty||_openingLiveId!=null||
       _openedLiveChallenges.contains(id)||session.activeGameplayChallenge!=null)return;
    final reservation=Object();
    if(!session.claimArenaNavigation(reservation))return;
    _openingLiveId=id;
    try{
      // A published stage can have changed since login. Fetch the real
      // catalog; never substitute an offline bundled board in a live match.
      if(session.level(levelId)==null||!session.level(levelId)!.downloadable){
        await session.refreshCatalog();
      }
      if(!mounted||!_inForeground||_updateRequired||session.reauthenticationRequired||session.api.token!=bearer||session.level(levelId)==null||session.offline)return;
      final nav=_navigator.currentState;
      if(nav==null)return;
      final replacing=session.gameplayMounted;
      if(!await session.prepareForLiveChallenge()||!mounted||!_inForeground||_updateRequired||session.reauthenticationRequired||session.api.token!=bearer)return;
      _openedLiveChallenges.add(id);
      final route=MaterialPageRoute<void>(builder:(_)=>ScreenPage(
        session:session,id:6,extra:{
          'level':levelId,'challenge':id,'challenge_mode':'live',
          // An already active match gets a bounded local reload budget,
          // not a new server setup deadline. Gameplay verifies prior entry.
          if(match['phase']=='active'&&match['start_confirmed']==true)
            'setup_remaining_ms':45000
          else if(number(match['setup_deadline_ms'])>0&&number(match['server_time_ms'])>0)
            'setup_remaining_ms':number(match['setup_deadline_ms'])-number(match['server_time_ms']),
        }));
      if(replacing&&nav.canPop()){
        await nav.pushReplacement(route);
      }else{
        await nav.push(route);
      }
    }catch(_){
      // Retry the verified match feed; never enter an unverified stage.
    }finally{session.releaseArenaNavigation(reservation);_openingLiveId=null;}
  }

  Future<void> _pollChallengeInvitations({bool priority=false}) async {
    final session=widget.session;
    if(_arenaPolling||_showingChallengeRequest||_updateRequired||
       !session.ready||!_startupComplete||!session.authenticated||
       session.guest||session.offline||session.reauthenticationRequired||!mounted||!_inForeground||
       session.activeGameplayChallenge!=null||_navigator.currentContext==null)return;
    _arenaPolling=true;
    try{
      final bearer=session.api.token;
      final uid=number(session.player['id']);
      _invalidateArenaIdentity();
      final result=await session.api.get('social/live',background:!priority);
      if(!mounted||!_inForeground||session.api.token!=bearer||uid!=number(session.player['id']))return;
      final feed=arr(result['challenges']).map(obj).toList();
      final activeIds=feed.map((entry)=>'${entry['id']}').toSet();
      _handledChallengeRequests.retainAll(activeIds);
      _openedLiveChallenges.retainAll(activeIds);
      final live=feed.where((entry)=>entry['state']=='accepted'&&entry['mode']=='live'&&
        !_openedLiveChallenges.contains('${entry['id']}')).toList();
      if(live.isNotEmpty){await _openLiveChallenge(live.first);return;}
      final pending=feed.where((entry)=>entry['state']=='pending'&&
        number(entry['opponent_id'])==uid&&
        !_handledChallengeRequests.contains('${entry['id']}')).toList();
      if(pending.isEmpty)return;
      final invite=pending.first;
      final id='${invite['id']}';
      _handledChallengeRequests.add(id);
      _showingChallengeRequest=true;
      Timer? expiryTimer;
      final choice=await showDialog<bool>(
        context:_navigator.currentContext!,barrierDismissible:false,
        builder:(ctx){
          _invitationContext=ctx;
          final deadline=number(invite['setup_deadline_ms']);
          final server=number(invite['server_time_ms']);
          if(invite['mode']=='live'&&deadline>0&&server>0&&expiryTimer==null){
            expiryTimer=Timer(Duration(milliseconds:(deadline-server).clamp(0,60000).toInt()),(){
              if(ctx.mounted&&(ModalRoute.of(ctx)?.isCurrent??false))Navigator.pop(ctx);
            });
          }
          return AlertDialog(
          title:Text(session.tr('⚔️ تحدي بازل جديد','⚔️ New puzzle challenge')),
          content:Column(mainAxisSize:MainAxisSize.min,children:[
            Text(invite['mode']=='general'?session.tr('تحدي عام لمدة 48 ساعة؛ العب المراحل العادية.','General challenge for 48 hours; play normal stages.'):session.tr('لا يبدأ التحدي المباشر قبل جاهزية الجهازين.',
              'Live matches start only after both devices are ready.')),
            const SizedBox(height:8),
            if(invite['mode']!='general')Text('${localized(invite['world_title'],session.arabic)} • '
              '${session.tr('المرحلة','Stage')} ${number(invite['level_number'])}',
              textAlign:TextAlign.center),
          ]),
          actions:[
            TextButton(onPressed:()=>Navigator.pop(ctx,false),
              child:Text(session.tr('رفض وحذف','Decline and remove'))),
            FilledButton(onPressed:()=>Navigator.pop(ctx,true),
              child:Text(session.tr('قبول','Accept'))),
          ],
        );});
      expiryTimer?.cancel();_invitationContext=null;
      if(choice==null){_handledChallengeRequests.remove(id);return;}
      if(mounted&&_inForeground&&!session.reauthenticationRequired&&session.api.token==bearer&&uid==number(session.player['id'])){
        try{
          final accepted=await session.api.post('social/challenges/$id/${choice?'accept':'decline'}');
          if(!mounted||session.api.token!=bearer)return;
          if(choice&&accepted['mode']=='live'&&accepted['state']=='accepted'){
            await _openLiveChallenge(accepted);
          }else if(choice&&mounted){
            unawaited(_navigator.currentState?.push(
              MaterialPageRoute<void>(builder:(_)=>ScreenPage(session:session,id:42)))??Future<void>.value());
          }
        }catch(_){
          _handledChallengeRequests.remove(id);
        }
      }
    }catch(_){
      // No fabricated invitations while offline or on an older backend.
    }finally{_invitationContext=null;_showingChallengeRequest=false;_arenaPolling=false;}
  }

  Widget _updateOverlay(PuzzleSession session){
    // An unreachable policy is not proof that this installed build is obsolete.
    // Retain a previously confirmed mandatory update, but allow local play.
    final blocked=_updateRequired;
    if(!blocked)return const SizedBox.shrink();
    return Positioned.fill(child:ColoredBox(
      color:const Color(0xEF100C28),
      child:SafeArea(child:Center(child:ConstrainedBox(
        constraints:const BoxConstraints(maxWidth:390),
        child:Card(
          margin:const EdgeInsets.all(24),
          child:Padding(padding:const EdgeInsets.all(22),
            child:Column(mainAxisSize:MainAxisSize.min,children:[
              const Icon(Icons.system_update_rounded,color:Color(0xFFFFD166),size:58),
              const SizedBox(height:12),
              Text(_updateRequired?session.tr('تحديث إجباري للعبة',
                    'Game update required'):
                    session.tr('تعذر التحقق من إصدار اللعبة',
                      'Unable to verify the game version'),
                textAlign:TextAlign.center,style:const TextStyle(
                  fontSize:20,fontWeight:FontWeight.bold)),
              const SizedBox(height:10),
              Text(_updateRequired?session.tr(
                  'حدث PuzzleQuest من المتجر الرسمي للمتابعة.',
                  'Update PuzzleQuest from the official store to continue playing.'):
                  session.tr('الاتصال بالخادم مطلوب للتأكد من أن النسخة محدثة.',
                    'Connect to the server to verify that your version is current.'),
                textAlign:TextAlign.center),
              const SizedBox(height:16),
              if(_updateRequired&&_appStoreUrl.isNotEmpty)
                FilledButton.icon(
                  onPressed:()=>launchUrl(Uri.parse(_appStoreUrl),
                    mode:LaunchMode.externalApplication),
                  icon:const Icon(Icons.open_in_new),
                  label:Text(session.tr('التحديث من المتجر','Update from store'))),
              const SizedBox(height:7),
              OutlinedButton.icon(
                onPressed:_updateChecking?null:()=>_checkAppUpdate(),
                icon:const Icon(Icons.refresh),
                label:Text(session.tr('تحقق مجددًا','Check again'))),
            ])),
        ))))),
    );
  }
  static const MethodChannel _friendsChannel =
      MethodChannel('puzzlequest/friend_invites');
  String? _pendingFriendId;
  bool _openingInvite=false;
  void _acceptFriendInvite(String code) {
    if(!RegExp(r'^[0-9]{10}$').hasMatch(code))return;
    _pendingFriendId=code;
    _openFriendInvite();
  }
  void _openFriendInvite() {
    if(_openingInvite||_pendingFriendId==null||!mounted||
       !widget.session.ready||!_startupComplete||
       !widget.session.authenticated||widget.session.guest)return;
    final nav=_navigator.currentState;
    if(nav==null)return;
    final code=_pendingFriendId!;
    _openingInvite=true;
    _pendingFriendId=null;
    nav.push(MaterialPageRoute<void>(builder:(_)=>ScreenPage(
      session:widget.session,id:42,extra:{'friend_code':code}))).whenComplete((){
        _openingInvite=false;
      });
  }
  bool _inForeground=true;
  @override void initState(){
    super.initState();
    WidgetsBinding.instance.addObserver(this);
    widget.session.addListener(_onArenaPush);
    _friendsChannel.setMethodCallHandler((call) async {
      if(call.method=='friendInvite'&&call.arguments is String){
        _acceptFriendInvite(call.arguments as String);
      }
    });
    unawaited(_friendsChannel.invokeMethod<String>('initialInvite').then((code){
      if(code!=null)_acceptFriendInvite(code);
    }).catchError((Object _) {}));
    _registerBackgroundTasks();
    WidgetsBinding.instance.addPostFrameCallback((_){
      unawaited(RewardedAdsService.reconcilePendingInBackground(widget.session));
    });
  }
  void _registerBackgroundTasks(){
    final scheduler=widget.session.scheduler;
    scheduler.register(this,'invitations',seconds:()=>5,
      enabled:()=>_inForeground&&!_arenaPolling&&widget.session.authenticated&&!widget.session.offline,
      run:()=>_pollChallengeInvitations());
    scheduler.register(this,'update-policy',seconds:()=>15,
      enabled:(){
        final interval=_updatePolicyFailed?Duration(seconds:(15*(1<<(_policyFailures-1).clamp(0,4).toInt())).clamp(15,240).toInt()):const Duration(minutes:10);
        return _inForeground&&(_lastPolicyAttempt==null||DateTime.now().difference(_lastPolicyAttempt!)>=interval);
      },run:_checkAppUpdate);
    scheduler.register(this,'pending-rewards',seconds:()=>30,
      enabled:()=>_inForeground&&widget.session.authenticated&&!widget.session.offline,
      run:()=>RewardedAdsService.reconcilePendingInBackground(widget.session));
  }
  @override void didUpdateWidget(covariant PuzzleQuestApp oldWidget){
    super.didUpdateWidget(oldWidget);
    if(!identical(oldWidget.session,widget.session)){
      oldWidget.session.scheduler.remove(this);
      oldWidget.session.removeListener(_onArenaPush);
      widget.session.addListener(_onArenaPush);
      _registerBackgroundTasks();
    }
  }
  @override void didChangeAppLifecycleState(AppLifecycleState state){
    _inForeground=state==AppLifecycleState.resumed;
    widget.session.scheduler.setForeground(_inForeground);
    if(_inForeground){
      unawaited(RewardedAdsService.reconcilePendingInBackground(widget.session));
      unawaited(_checkAppUpdate());
      unawaited(_pollChallengeInvitations());
    }
  }
  @override void dispose(){
    widget.session.scheduler.remove(this);
    _friendsChannel.setMethodCallHandler(null);
    widget.session.removeListener(_onArenaPush);
    WidgetsBinding.instance.removeObserver(this);
    super.dispose();
  }

  final _navigator=GlobalKey<NavigatorState>();
  bool _firstLaunchChecked=false;
  bool _startupComplete=false;
  bool _startupFinishScheduled=false;

  Future<void> _offerNotifications() async {
    if(!PushService.enabledInBuild)return; // Never prompt in the QA APK.
    final prefs=await SharedPreferences.getInstance();
    if(prefs.containsKey(PushService.choiceKey))return;
    if(!mounted || _navigator.currentContext==null)return;
    final session=widget.session;
    final allowed=await showDialog<bool>(
      context:_navigator.currentContext!,
      barrierDismissible:false,
      builder:(ctx)=>AlertDialog(
        title:Text(session.tr('فعّل الإشعارات','Enable notifications')),
        content:Text(session.tr(
          'اسمح بإشعارات PuzzleQuest لتعرف بالمراحل الجديدة والمكافآت والتحديثات المهمة. يمكنك اللعب بدونها وتغيير اختيارك لاحقًا من الإعدادات.',
          'Allow PuzzleQuest notifications for new levels, rewards and important updates. You can play without them and change your choice later in Settings.')),
        actions:[
          TextButton(onPressed:()=>Navigator.pop(ctx,false),
            child:Text(session.tr('ليس الآن','Not now'))),
          FilledButton(onPressed:()=>Navigator.pop(ctx,true),
            child:Text(session.tr('السماح بالإشعارات','Allow notifications'))),
        ],
      ),
    );
    if(allowed==null)return;
    // Only an explicit Allow tap can open the OS permission sheet.
    await session.setNotificationChoice(allowed);
  }

  @override Widget build(BuildContext context)=>AnimatedBuilder(
    animation:Listenable.merge([widget.session,PuzzleAdPolicy.instance]),
    builder:(context,_){
      final session=widget.session;
      // Show the actually completed 100% state briefly before showing Home.
      if(session.ready && !_startupComplete && !_startupFinishScheduled){
        _startupFinishScheduled=true;
        WidgetsBinding.instance.addPostFrameCallback((_){
          Future<void>.delayed(const Duration(milliseconds:320),(){
            if(mounted)setState(()=>_startupComplete=true);
          });
        });
      }
      if(session.ready&&!_appUpdateStarted){
        _appUpdateStarted=true;
        WidgetsBinding.instance.addPostFrameCallback((_){
          if(mounted)unawaited(_checkAppUpdate());
        });
      }
      if(session.ready && _startupComplete && PushService.enabledInBuild && !_firstLaunchChecked){
        _firstLaunchChecked=true;
        WidgetsBinding.instance.addPostFrameCallback((_){
          if(mounted) _offerNotifications();
        });
      }
      if(_pendingFriendId!=null && session.ready && _startupComplete){
        WidgetsBinding.instance.addPostFrameCallback((_){
          if(mounted)_openFriendInvite();
        });
      }
      final showFooterBanner = session.ready && session.authenticated &&
          session.activeGameplayChallenge==null && !session.offline && PuzzleAdPolicy.instance.bannerEnabled &&
          PuzzleAdPolicy.instance.unit('banner') != null;
      return MaterialApp(
    navigatorKey:_navigator,
    title:'PuzzleQuest',debugShowCheckedModeBanner:false,
    theme:puzzleTheme(session.arabic),
    locale:Locale(session.arabic?'ar':'en'),
    supportedLocales:const [Locale('ar'),Locale('en')],
    localizationsDelegates:const [
      GlobalMaterialLocalizations.delegate,
      GlobalWidgetsLocalizations.delegate,
      GlobalCupertinoLocalizations.delegate,
    ],
    // Keep one banner outside Navigator so route changes, gameplay and dialogs
    // never unmount the paid ad. The layout reserves space below every route.
    builder:(context,child)=>Directionality(
      textDirection:session.arabic?TextDirection.rtl:TextDirection.ltr,
      child:Stack(children:[
        PersistentBannerLayout(
          body:PQBackdrop(child:child??const SizedBox()),
          footer:showFooterBanner ? AppFooterBanner(session:session) : null,
        ),
        _updateOverlay(session),
      ]),
    ),
    home:ScreenPage(
      key: ValueKey(session.ready && _startupComplete
        ? ((session.authenticated || session.offlineGuest) ? 2 : 18) : 1),
      session: session,
      id: session.ready && _startupComplete
        ? ((session.authenticated || session.offlineGuest) ? 2 : 18) : 1,
      extra: const {'startup': true},
    ),
  );
    },
  );
}
