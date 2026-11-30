import 'dart:convert';
import 'dart:io';
import 'package:flutter/services.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:puzzlequest_game/core/api.dart';
import 'package:puzzlequest_game/core/session.dart';

void main() {
  TestWidgetsFlutterBinding.ensureInitialized();

  setUp(() {
    // Only fake encrypted storage plumbing. Never use real credentials in CI.
    TestDefaultBinaryMessengerBinding.instance.defaultBinaryMessenger
      .setMockMethodCallHandler(
        const MethodChannel('plugins.it_nomads.com/flutter_secure_storage'),
        (call) async => null);
  });

  for (final path in ['missions','rewards/daily']) {
    test('$path retries after offline startup and loads authoritative data', () async {
      var online=false;
      var requests=0;
      final expected=path=='missions'
          ? <String,dynamic>{'missions':[{
              'id':'daily_play','progress':0,'target':1,
              'eligible':false,'claimed':false,'reward_coins':50,
            }],'events':[]}
          : <String,dynamic>{'claimed_today':false,'next_day':1,
              'calendar':List.generate(7,(index)=>{'coins':(index+1)*10,'hints':0})};
      final api=ApiClient(client:MockClient((request) async {
        requests++;
        expect(request.url.path,'/api/v1/$path');
        if(!online)throw const SocketException('no internet');
        return http.Response(jsonEncode(expected),200,
          headers:{'content-type':'application/json'});
      }))..token='test-only';
      final session=PuzzleSession(client:api)..offline=true;
      try{
        await expectLater(session.fetch(path,path),throwsA(isA<ApiException>()));
        expect(session.offline,true);
        expect(session.cached(path),isEmpty);
        online=true;
        final result=await session.fetch(path,path);
        expect(result,expected);
        expect(requests,2);
        expect(session.offline,false);
        expect(session.isStale(path),false);
      }finally{session.dispose();}
    });

    test('$path cached data is display-only after transport failure', () async {
      var status=200;
      final content=path=='missions'
          ? <String,dynamic>{'missions':[{'id':'daily_play','eligible':true,'claimed':false}]}
          : <String,dynamic>{'calendar':[{'coins':10}],'next_day':1,'claimed_today':false};
      final api=ApiClient(client:MockClient((request) async {
        if(status==0)throw const SocketException('offline');
        return http.Response(jsonEncode(status==200?content:{'error':'invalid_token'}),status,
          headers:{'content-type':'application/json'});
      }))..token='test-only';
      final session=PuzzleSession(client:api);
      try{
        expect(await session.fetch(path,path),content);
        status=0;
        expect(await session.fetch(path,path),content);
        expect(session.offline,true);
        expect(session.isStale(path),true);
        status=401;
        await expectLater(session.fetch(path,path),
          throwsA(isA<ApiException>().having((e)=>e.status,'status',401)));
        status=200;
        expect(await session.fetch(path,path),content);
        expect(session.offline,false);
        expect(session.isStale(path),false);
      }finally{session.dispose();}
    });
  }
}
