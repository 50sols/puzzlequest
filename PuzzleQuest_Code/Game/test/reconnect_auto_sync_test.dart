import 'dart:convert';
import 'package:crypto/crypto.dart';
import 'dart:io';
import 'package:flutter/services.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:shared_preferences/shared_preferences.dart';
import 'package:puzzlequest_game/core/api.dart';
import 'package:puzzlequest_game/core/models.dart';
import 'package:puzzlequest_game/core/offline_journal.dart';
import 'package:puzzlequest_game/core/session.dart';

void main() {
  TestWidgetsFlutterBinding.ensureInitialized();
  setUp(() {
    SharedPreferences.setMockInitialValues({});
    TestDefaultBinaryMessengerBinding.instance.defaultBinaryMessenger
      .setMockMethodCallHandler(
        const MethodChannel('plugins.it_nomads.com/flutter_secure_storage'),
        (call) async => null);
  });

  test('network return refreshes player, missions and daily rewards without restart',
      () async {
    var online=false;
    final seen=<String>[];
    final api=ApiClient(client:MockClient((request) async {
      seen.add(request.url.path);
      if(!online)throw const SocketException('offline');
      final path=request.url.path;
      if(path.endsWith('/me')){
        return http.Response(jsonEncode({'id':7,'name':'Puzzle Player',
          'wallet':{'coins':100},'stars':3}),200);
      }
      if(path.endsWith('/missions')){
        return http.Response(jsonEncode({'missions':[{'id':'daily_complete',
          'name':{'en':'Finish a Puzzle'},'progress':1,'target':1,
          'eligible':true,'claimed':false,'reward_coins':50}],'events':[]}),200);
      }
      if(path.endsWith('/rewards/daily')){
        return http.Response(jsonEncode({'next_day':2,'claimed_today':false,
          'calendar':List.generate(7,(day)=>{'coins':(day+1)*25,'hints':0})}),200);
      }
      if(path.endsWith('/catalog')){
        // A damaged catalog cannot hold back other independent pages.
        return http.Response('{}',200);
      }
      return http.Response('{}',200);
    }))..token='review-token';
    final session=PuzzleSession(client:api)..offline=true;
    try{
      expect(await session.recoverOnline(),false);
      expect(session.offline,true);
      online=true;
      expect(await session.recoverOnline(),true);
      expect(session.offline,false);
      expect(session.recoveryEpoch,1);
      expect(session.player['name'],'Puzzle Player');
      expect(arr(session.cached('missions')['missions']).length,1);
      expect(arr(session.cached('rewards/daily')['calendar']).length,7);
      expect(seen,contains('/api/v1/missions'));
      expect(seen,contains('/api/v1/rewards/daily'));
    }finally{session.dispose();}
  });

  test('pending server-owned placement replays once using stored event IDs', () async {
    const attemptId='17bd6e38-7184-4b49-982e-2204490ff409';
    final prefs=await SharedPreferences.getInstance();
    await prefs.setString('pq.active_attempt.level_001',attemptId);
    final journal=PlacementJournal(attemptId);
    await journal.add(const PuzzlePieceSpec(
      id:'piece_000',imagePath:'16_pieces/piece_000.png',
      target:[0,0,240,240],anchor:[0,0]));
    final originalEventId=journal.events.single['event_id'];
    var sends=0;
    final api=ApiClient(client:MockClient((request) async {
      final path=request.url.path;
      if(path.endsWith('/me')){
        return http.Response(jsonEncode({'id':5,'name':'Player','wallet':{'coins':10}}),200);
      }
      if(path.endsWith('/attempts/$attemptId') && request.method=='GET'){
        return http.Response(jsonEncode({'id':attemptId,'state':'playing'}),200);
      }
      if(path.endsWith('/attempts/$attemptId/events')){
        sends++;
        final payload=jsonDecode(request.body) as Map<String,dynamic>;
        final event=(payload['events'] as List).single as Map<String,dynamic>;
        expect(event['event_id'],originalEventId);
        expect(request.headers['Idempotency-Key'],isNotEmpty);
        return http.Response(jsonEncode({
          'state':'completed','placed_piece_ids':['piece_000']}),200);
      }
      return http.Response('{}',200);
    }))..token='review-token';
    final session=PuzzleSession(client:api)..offline=true;
    try{
      expect(await session.recoverOnline(),true);
      expect(sends,1);
      expect(prefs.containsKey('pq.active_attempt.level_001'),false);
      expect(prefs.containsKey('pq.attempt.$attemptId'),false);
      expect(session.recoveryEpoch,1);
      expect(await session.recoverOnline(),true);
      expect(sends,1,reason:'confirmed journal must not replay again');
    }finally{session.dispose();}
  });

  test('arena navigation reservation is exclusive and owner-bound',(){
    final session=PuzzleSession();
    final auto=Object(),manual=Object();
    try{
      expect(session.claimArenaNavigation(auto),isTrue);
      expect(session.claimArenaNavigation(manual),isFalse);
      session.releaseArenaNavigation(manual);
      expect(session.claimArenaNavigation(manual),isFalse);
      session.releaseArenaNavigation(auto);
      expect(session.claimArenaNavigation(manual),isTrue);
    }finally{session.dispose();}
  });

  test('reconnect does not inspect another account scoped attempt', () async {
    final prefs=await SharedPreferences.getInstance();
    final foreignKey=AttemptStorage.scoped('pq.active_attempt.level_001','9');
    await prefs.setString(foreignKey,'foreign-attempt');
    final calls=<String>[];
    final api=ApiClient(client:MockClient((request) async {
      calls.add(request.url.path);
      return http.Response(request.url.path.endsWith('/me')?'{"id":5}':'{}',200);
    }))..token='review-token';
    final session=PuzzleSession(client:api)..offline=true;
    try{
      await session.recoverOnline();
      expect(calls.where((path)=>path.contains('/attempts/')),isEmpty);
      expect(prefs.getString(foreignKey),'foreign-attempt');
    }finally{session.dispose();}
  });

  test('offline practice never posts fictitious progress on reconnect', () async {
    final prefs=await SharedPreferences.getInstance();
    await prefs.setString('pq.practice_attempt.level_001','practice_level_001');
    await (PlacementJournal('practice_level_001')).persist();
    final calls=<String>[];
    final api=ApiClient(client:MockClient((request) async {
      calls.add(request.url.path);
      if(request.url.path.endsWith('/me')){
        return http.Response(jsonEncode({'id':3,'name':'Player'}),200);
      }
      return http.Response('{}',200);
    }))..token='review-token';
    final session=PuzzleSession(client:api)..offline=true;
    try{
      expect(await session.recoverOnline(),true);
      expect(calls.where((path)=>path.contains('/attempts/')),isEmpty);
      expect(prefs.containsKey('pq.practice_attempt.level_001'),true);
    }finally{session.dispose();}
  });
  testWidgets('foreground reconnect timer recovers without closing the app',
      (tester) async {
    var online=false;
    var tries=0;
    final api=ApiClient(client:MockClient((request) async {
      if(request.url.path.endsWith('/me')){
        tries++;
        if(!online)throw const SocketException('offline');
        return http.Response(jsonEncode({'id':9,'name':'Recovered Player'}),200);
      }
      return http.Response('{}',200);
    }))..token='review-token';
    final session=PuzzleSession(client:api)..offline=true;
    try {
      session.startRecoveryMonitor();
      await tester.pump();
      await tester.pump(const Duration(milliseconds:100));
      expect(tries,greaterThanOrEqualTo(1));
      online=true;
      // The scheduled probe is independent of screen navigation or restart.
      await tester.pump(const Duration(seconds:11));
      await tester.pump(const Duration(milliseconds:100));
      expect(session.offline,false);
      expect(session.player['name'],'Recovered Player');
      expect(session.recoveryEpoch,greaterThanOrEqualTo(1));
    } finally {
      session.dispose();
    }
  });


  test('conditional catalog keeps projection and skips persistence until changed',()async{
    final revision=List.filled(64,'a').join();
    final nextRevision=List.filled(64,'b').join();
    var changed=false;final validators=<String?>[];
    final api=ApiClient(client:MockClient((request)async{
      if(!request.url.path.endsWith('/catalog'))return http.Response('{}',200);
      final known=request.url.queryParameters['known_revision'];validators.add(known);
      if(known==revision&&!changed)return http.Response(jsonEncode({
        'catalog_sync':1,'unchanged':true,'catalog_revision':revision}),200);
      return http.Response(jsonEncode({'catalog_sync':1,'catalog_revision':changed?nextRevision:revision,
        'catalog':{'schema_version':1,'worlds':[],'levels':[],
          'studio_content':[],'studio_assets':{},'generated_at':changed?'second':'first',
          'categories':changed?[{'id':'new'}]:[]}}),200);
    }))..token='owner-a';
    final session=PuzzleSession(client:api);
    try{
      await session.refreshCatalog();
      final epoch=session.catalogEpoch;
      final prefs=await SharedPreferences.getInstance();
      final snapshot=prefs.getString('puzzlequest.catalog');
      await session.refreshCatalog();
      expect(validators,[null,revision]);
      expect(session.catalogEpoch,epoch);
      expect(prefs.getString('puzzlequest.catalog'),snapshot);
      changed=true;
      await session.refreshCatalog();
      expect(session.catalogEpoch,epoch+1);
      expect(validators.last,revision);
      api.token='owner-b';
      await session.refreshCatalog();
      expect(validators.last,isNull);
    }finally{session.dispose();}
  });

  test('versioned delta applies only to its base; bad checksum requests full resync',()async{
    final a=List.filled(64,'a').join(),b=List.filled(64,'b').join(),c=List.filled(64,'c').join();
    var requestCount=0;
    final api=ApiClient(client:MockClient((request)async{
      if(!request.url.path.endsWith('/catalog'))return http.Response('{}',200);
      final known=request.url.queryParameters['known_revision'];
      requestCount++;
      Map<String,dynamic> full(String revision)=>{'catalog_sync':1,'catalog_revision':revision,
        'catalog':{'schema_version':1,'worlds':[],'levels':[],'categories':[],
          'studio_content':[],'studio_assets':{},'generated_at':'full'}};
      if(known==null)return http.Response(jsonEncode(full(requestCount==1?a:c)),200);
      final delta={'base_revision':known,'catalog_revision':known==a?b:c,'schema_version':1,
        'generated_at':'delta','level_upserts':[],'level_removed':[],'level_order':[],
        'replace':{'categories':[{'id':'new'}]}};
      final bytes=utf8.encode(jsonEncode(delta));
      return http.Response(jsonEncode({'catalog_sync':2,'catalog_revision':delta['catalog_revision'],
        'delta':delta,'canonical_base64':base64Encode(bytes),
        'sha256':known==a?sha256.convert(bytes).toString():'wrong'}),200);
    }))..token='delta-account';
    final session=PuzzleSession(client:api);
    try{
      await session.refreshCatalog();
      await session.refreshCatalog();
      expect(arr(session.catalogData['categories']).single['id'],'new');
      final prefs=await SharedPreferences.getInstance();
      expect(obj(jsonDecode(prefs.getString('puzzlequest.catalog')!))['projection_from_delta'],true);
      await session.refreshCatalog();
      expect(requestCount,4);
      expect(arr(session.catalogData['categories']),isEmpty);
    }finally{session.dispose();}
  });
}
