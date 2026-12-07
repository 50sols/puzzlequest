import 'package:flutter/material.dart';
import 'package:flutter/foundation.dart';
import 'package:flutter/services.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:shared_preferences/shared_preferences.dart';
import 'package:puzzlequest_game/core/push_service.dart';
import 'package:puzzlequest_game/core/session.dart';
import 'package:puzzlequest_game/main.dart';

void main() {
  TestWidgetsFlutterBinding.ensureInitialized();

  test('Not now never asks the OS, while Allow stores the actual OS answer', () async {
    SharedPreferences.setMockInitialValues({});
    var requestCount=0;
    const channel=MethodChannel('puzzlequest/notifications');
    TestDefaultBinaryMessengerBinding.instance.defaultBinaryMessenger
        .setMockMethodCallHandler(channel,(call) async {
          if(call.method=='request'){requestCount++;return true;}
          if(call.method=='status')return true;
          return false;
        });
    addTearDown(() => TestDefaultBinaryMessengerBinding.instance
        .defaultBinaryMessenger.setMockMethodCallHandler(channel,null));
    final session=PuzzleSession();
    addTearDown(session.dispose);
    if(!PushService.enabledInBuild){
      expect(session.pushRegistrationState,'build_not_configured');
      expect(await session.setNotificationChoice(false),isFalse);
      expect(await session.setNotificationChoice(true),isFalse);
      expect(requestCount,0);
      expect((await SharedPreferences.getInstance()).containsKey(PushService.choiceKey),isFalse);
    }else{
      expect(await session.setNotificationChoice(false),isFalse);
      expect(requestCount,0);
      expect((await SharedPreferences.getInstance()).getBool(PushService.choiceKey),isFalse);
      expect(await session.setNotificationChoice(true),isTrue);
      expect(requestCount,1);
      expect((await SharedPreferences.getInstance()).getBool(PushService.choiceKey),isTrue);
    }
  });

  test('foreground message uses native channel only in production', () async {
    SharedPreferences.setMockInitialValues({});
    debugDefaultTargetPlatformOverride=TargetPlatform.android;
    addTearDown((){debugDefaultTargetPlatformOverride=null;});
    var shown=0;
    const channel=MethodChannel('puzzlequest/notifications');
    TestDefaultBinaryMessengerBinding.instance.defaultBinaryMessenger
        .setMockMethodCallHandler(channel,(call) async {
          if(call.method=='status')return true;
          if(call.method=='showForeground'){
            shown++;
            expect(call.arguments,containsPair('title','PuzzleQuest'));
            return true;
          }
          return false;
        });
    addTearDown(() => TestDefaultBinaryMessengerBinding.instance
        .defaultBinaryMessenger.setMockMethodCallHandler(channel,null));
    final result=await PushService.showForegroundOnAndroid(
      title:'PuzzleQuest',body:'Test alert');
    expect(result,PushService.enabledInBuild);
    expect(shown,PushService.enabledInBuild?1:0);
  });

  testWidgets('only production app offers first-launch notification opt-in',
      (tester) async {
    SharedPreferences.setMockInitialValues({});
    final session=PuzzleSession()..ready=true;
    addTearDown(session.dispose);
    await tester.pumpWidget(PuzzleQuestApp(session:session));
    await tester.pump();
    // Real splash completion is shown at 100% before entering the app and
    // (production only) offering notification permission.
    expect(find.text('100%'),findsOneWidget);
    await tester.pump(const Duration(milliseconds:350));
    await tester.pump();
    if(PushService.enabledInBuild){
      expect(find.text('فعّل الإشعارات'),findsOneWidget);
      expect(find.text('السماح بالإشعارات'),findsOneWidget);
      await tester.tap(find.text('ليس الآن'));
      await tester.pump();
      await tester.pump();
      expect((await SharedPreferences.getInstance()).getBool(PushService.choiceKey),false);
      expect(find.text('فعّل الإشعارات'),findsNothing);
    }else{
      expect(find.text('فعّل الإشعارات'),findsNothing);
      expect(find.text('السماح بالإشعارات'),findsNothing);
      expect((await SharedPreferences.getInstance()).containsKey(PushService.choiceKey),false);
    }
    await tester.pumpWidget(const SizedBox.shrink());
    await tester.pumpWidget(PuzzleQuestApp(session:session));
    await tester.pump();
    await tester.pump(const Duration(milliseconds:350));
    await tester.pump();
    expect(find.text('فعّل الإشعارات'),findsNothing);
    await tester.pumpWidget(const SizedBox.shrink());
  });
}
