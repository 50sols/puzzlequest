import 'package:flutter/material.dart';
import 'package:shared_preferences/shared_preferences.dart';
import 'core/push_service.dart';
import 'package:flutter_localizations/flutter_localizations.dart';
import 'core/session.dart';
import 'core/theme.dart';
import 'screens/screens.dart';
import 'widgets/pq_widgets.dart';
import 'widgets/app_footer_banner.dart';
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
}

class PuzzleQuestApp extends StatefulWidget {
  const PuzzleQuestApp({super.key,required this.session});
  final PuzzleSession session;
  @override State<PuzzleQuestApp> createState()=>_PuzzleQuestAppState();
}

class _PuzzleQuestAppState extends State<PuzzleQuestApp> {
  final _navigator=GlobalKey<NavigatorState>();
  bool _firstLaunchChecked=false;

  Future<void> _offerNotifications() async {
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
    animation:widget.session,
    builder:(context,_){
      final session=widget.session;
      if(session.ready && !_firstLaunchChecked){
        _firstLaunchChecked=true;
        WidgetsBinding.instance.addPostFrameCallback((_){
          if(mounted) _offerNotifications();
        });
      }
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
    builder:(context,child)=>Directionality(textDirection:session.arabic?TextDirection.rtl:TextDirection.ltr,
      child:PQBackdrop(child:Column(children:[
        Expanded(child:child??const SizedBox()),
        if(RewardedAdsService.canPreviewTestAd && !session.offline)
          const SafeArea(top:false,child:AppFooterBanner()),
      ]))),
    home:ScreenPage(
      key: ValueKey(session.ready ? ((session.authenticated || session.offlineGuest) ? 2 : 18) : 1),
      session: session,
      id: session.ready ? ((session.authenticated || session.offlineGuest) ? 2 : 18) : 1,
      extra: const {'startup': true},
    ),
  );
    },
  );
}
