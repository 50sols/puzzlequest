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
}
