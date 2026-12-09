import 'dart:async';
import 'package:flutter/material.dart';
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
  Timer? _rewardRecoveryTimer;
  bool _inForeground=true;
  @override void initState(){
    super.initState();
    WidgetsBinding.instance.addObserver(this);
    _rewardRecoveryTimer=Timer.periodic(const Duration(seconds:20),(_){
      if(_inForeground)unawaited(
        RewardedAdsService.reconcilePendingInBackground(widget.session));
    });
    WidgetsBinding.instance.addPostFrameCallback((_){
      unawaited(RewardedAdsService.reconcilePendingInBackground(widget.session));
    });
  }
  @override void didChangeAppLifecycleState(AppLifecycleState state){
    _inForeground=state==AppLifecycleState.resumed;
    if(_inForeground)unawaited(
      RewardedAdsService.reconcilePendingInBackground(widget.session));
  }
  @override void dispose(){
    _rewardRecoveryTimer?.cancel();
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
      if(session.ready && _startupComplete && PushService.enabledInBuild && !_firstLaunchChecked){
        _firstLaunchChecked=true;
        WidgetsBinding.instance.addPostFrameCallback((_){
          if(mounted) _offerNotifications();
        });
      }
      final showFooterBanner = session.ready && session.authenticated &&
          !session.offline && PuzzleAdPolicy.instance.bannerEnabled &&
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
      child:PersistentBannerLayout(
        body:PQBackdrop(child:child??const SizedBox()),
        footer:showFooterBanner ? AppFooterBanner(session:session) : null,
      ),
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
