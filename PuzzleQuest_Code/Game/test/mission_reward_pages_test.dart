import 'dart:convert';
import 'package:flutter/material.dart';
import 'package:flutter/services.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:puzzlequest_game/core/api.dart';
import 'package:puzzlequest_game/core/session.dart';
import 'package:puzzlequest_game/core/theme.dart';
import 'package:puzzlequest_game/screens/screens.dart';

void main() {
  TestWidgetsFlutterBinding.ensureInitialized();
  setUp(() {
    TestDefaultBinaryMessengerBinding.instance.defaultBinaryMessenger
      .setMockMethodCallHandler(
        const MethodChannel('plugins.it_nomads.com/flutter_secure_storage'),
        (call) async => null);
  });

  Widget page(PuzzleSession session,int id)=>MaterialApp(
    theme:puzzleTheme(false),
    home:ScreenPage(session:session,id:id));

  testWidgets('offline guest missions show a useful state, not a blank list',
      (tester) async {
    final session=PuzzleSession()
      ..arabic=false
      ..offline=true
      ..offlineGuest=true;
    try{
      await tester.pumpWidget(page(session,8));
      await tester.pump();
      expect(find.textContaining('Official missions and rewards'),findsOneWidget);
      expect(find.text('Sign in or continue as guest'),findsOneWidget);
      await tester.pumpWidget(const SizedBox());
    }finally{session.dispose();}
  });

  testWidgets('missions appear after reconnection even when offline flag was set',
      (tester) async {
    var requested=false;
    final api=ApiClient(client:MockClient((req) async {
      if(req.url.path.endsWith('/missions')){
        requested=true;
        return http.Response(jsonEncode({'missions':[{
          'id':'puzzle_builder','name':{'en':'Puzzle Builder','ar':'مركب البازل'},
          'progress':1,'target':3,'eligible':false,
          'claimed':false,'reward_coins':50,
        }],'events':[]}),200,
          headers:const {'content-type':'application/json; charset=utf-8'});
      }
      return http.Response('{}',200);
    }))..token='qa';
    final session=PuzzleSession(client:api)
      ..arabic=false
      ..offline=true
      ..player={'name':'Reviewer','wallet':{'coins':0,'hints':0}};
    try{
      // Force a real authenticated GET while offline was previously set.
      // Widget tests do not advance mocked HTTP reliably by pumping alone.
      final result=await tester.runAsync(() async => session.fetch('missions','missions'));
      expect(result,isNotNull);
      expect((result!['missions'] as List).length,1);
      expect(requested,true);
      expect(session.offline,false);
      await tester.pumpWidget(page(session,8));
      await tester.pump(const Duration(milliseconds:300));
      // While the page's own GET runs, the last confirmed snapshot is shown.
      expect((session.cached('missions')['missions'] as List).length,1);
      expect(find.text('Puzzle Builder'),findsOneWidget);
      expect(session.offline,false);
      await tester.pumpWidget(const SizedBox());
    }finally{session.dispose();}
  });

  testWidgets('daily calendar renders server-approved seven day rewards',
      (tester) async {
    final api=ApiClient(client:MockClient((req) async =>
      http.Response(jsonEncode({
        'calendar':List.generate(7,(index)=>{'coins':(index+1)*25,'hints':0}),
        'next_day':1,'claimed_today':false,
      }),200)))..token='qa';
    final session=PuzzleSession(client:api)
      ..arabic=false
      ..offline=true
      ..player={'name':'Reviewer','wallet':{'coins':0,'hints':0}};
    try{
      await tester.pumpWidget(page(session,33));
      await tester.pump(const Duration(milliseconds:500));
      await tester.pump();
      expect(find.text('7-Day Reward Calendar'),findsOneWidget);
      expect(find.text('Claim 25 Coins'),findsOneWidget);
      await tester.pumpWidget(const SizedBox());
    }finally{session.dispose();}
  });
}
