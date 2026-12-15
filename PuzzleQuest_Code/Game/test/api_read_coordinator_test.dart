import 'dart:async';
import 'dart:io';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:puzzlequest_game/core/api.dart';

void main() {
  test('concurrent reads coalesce; activity only is cached per account', () async {
    var count = 0;
    final api = ApiClient(client: MockClient((request) async {
      count++;
      return http.Response('{"event":{"player_name":"public"}}', 200);
    }));
    addTearDown(api.dispose);
    api.token = 'account-a';
    await Future.wait([api.get('activity/recent'), api.get('activity/recent')]);
    await api.get('activity/recent');
    expect(count, 1);
    api.token = 'account-b';
    await api.get('activity/recent');
    expect(count, 2);
    await api.get('missions');
    await api.get('missions');
    expect(count, 4);
  });

  test('old account response is rejected after token change', () async {
    final response = Completer<http.Response>();
    final api = ApiClient(client: MockClient((request) => response.future));
    addTearDown(api.dispose);
    api.token = 'account-a';
    final pending = api.get('missions');
    final assertion = expectLater(pending, throwsA(isA<ApiException>().having((e) => e.status, 'status', 401)));
    api.token = 'account-b';
    response.complete(http.Response('{"missions":[]}', 200));
    await assertion;
  });

  test('late mutation and private export responses cannot cross account generations', () async {
    final mutation=Completer<http.Response>();
    final export=Completer<http.Response>();
    final api=ApiClient(client:MockClient((request) =>
      request.method=='POST'?mutation.future:export.future));
    addTearDown(api.dispose);
    api.token='account-a';
    final write=api.post('missions/claim');
    final download=api.downloadPrivateZip('12345678-1234-1234-1234-123456789abc');
    final stale=isA<ApiException>().having((e)=>e.status,'status',499);
    final writeCheck=expectLater(write,throwsA(stale));
    final exportCheck=expectLater(download,throwsA(stale));
    api.token='account-b';
    mutation.complete(http.Response('{"wallet":{"coins":100}}',200));
    export.complete(http.Response.bytes([0x50,0x4b,0,0],200));
    await Future.wait([writeCheck,exportCheck]);
  });

  test('background cancellation does not cancel a foreground waiter', () async {
    final pending=<Completer<http.Response>>[];
    final api=ApiClient(client:MockClient((request){
      final gate=Completer<http.Response>();pending.add(gate);return gate.future;
    }));
    addTearDown(api.dispose);
    final optional=api.get('missions',background:true);
    final required=api.get('missions');
    await Future<void>.delayed(Duration.zero);
    expect(pending.length,1);
    api.setBackgroundEnabled(false);
    pending.single.complete(http.Response('{}',200));
    await Future.wait([optional,required]);

    api.setBackgroundEnabled(true);
    final cancelled=api.get('collections',background:true);
    final check=expectLater(cancelled,
      throwsA(isA<ApiException>().having((e)=>e.status,'status',499)));
    await Future<void>.delayed(Duration.zero);
    api.setBackgroundEnabled(false);
    pending.last.complete(http.Response('{}',200));
    await check;
  });

  test('disposed transport rejects new mutations without sending', () async {
    var calls=0;
    final api=ApiClient(client:MockClient((request) async {
      calls++;return http.Response('{}',200);
    }));
    api.dispose();
    await expectLater(api.post('missions/claim'),
      throwsA(isA<ApiException>().having((e)=>e.status,'status',499)));
    expect(calls,0);
  });

  test('503 optional read honors backoff; writes remain independent', () async {
    var count = 0;
    final api = ApiClient(client: MockClient((request) async {
      count++;
      if (request.method == 'POST') return http.Response('{}', 200);
      return http.Response('busy', 503, headers: {'retry-after':'120'});
    }));
    addTearDown(api.dispose);
    await expectLater(api.get('missions'), throwsA(isA<ApiException>()));
    await expectLater(api.get('missions'), throwsA(isA<ApiException>().having((e) => e.status, 'status', 429)));
    expect(count, 1);
    await api.post('missions/claim');
    expect(count, 2);
  });

  test('explicit reconnect bypasses local outage cooldown, not server throttling', () async {
    var count=0;
    var online=false;
    final api=ApiClient(client:MockClient((request) async {
      count++;
      if(!online)throw const SocketException('offline');
      expect(request.headers['X-PQ-Read-Coordinator'],'1');
      expect(request.headers['X-PQ-Background-Read'],isNull);
      return http.Response('{}',200);
    }));
    addTearDown(api.dispose);
    await expectLater(api.get('missions',background:true),throwsA(isA<ApiException>()));
    await expectLater(api.get('missions',background:true),throwsA(isA<ApiException>()));
    expect(count,1);
    online=true;
    await api.get('missions');
    expect(count,2);
  });

  test('optional concurrency is bounded and writes are never queued', () async {
    final pending=<Completer<http.Response>>[];
    var writes=0;
    final api=ApiClient(client:MockClient((request) async {
      if(request.method=='POST'){writes++;return http.Response('{}',200);}
      final gate=Completer<http.Response>();pending.add(gate);return gate.future;
    }));
    addTearDown(api.dispose);
    final reads=List.generate(4,(i)=>api.get('optional/$i',background:true));
    await expectLater(api.get('optional/overflow',background:true),
      throwsA(isA<ApiException>().having((e)=>e.status,'status',499)));
    await api.post('missions/claim');
    expect(writes,1);
    expect(pending.length,4);
    for(final gate in pending){gate.complete(http.Response('{}',200));}
    await Future.wait(reads);
    api.setBackgroundEnabled(false);
    await expectLater(api.get('optional/paused',background:true),
      throwsA(isA<ApiException>().having((e)=>e.status,'status',499)));
    final foreground=api.get('me');
    await Future<void>.delayed(Duration.zero);
    pending.last.complete(http.Response('{}',200));
    await foreground;
    expect(pending.length,5);
  });
}
