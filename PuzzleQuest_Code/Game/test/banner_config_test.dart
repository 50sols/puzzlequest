import 'dart:io';

import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:puzzlequest_game/core/api.dart';
import 'package:puzzlequest_game/core/banner_config.dart';

void main() {
  TestWidgetsFlutterBinding.ensureInitialized();

  Map<String, dynamic> config({bool enabled = false,
    String reason = 'disabled_by_admin'}) => {
      'schema_version': 1, 'enabled': enabled, 'reason': reason,
      'android_unit': enabled ? 'ca-app-pub-1234567890123456/1234567890' : '',
      'ios_unit': enabled ? 'ca-app-pub-1234567890123456/9876543210' : '',
    };

  test('outage is unavailable, not disabled or stale-enabled', () async {
    var response = 0;
    final api = ApiClient(client: MockClient((_) async {
      response++;
      if (response == 2) throw const SocketException('network disconnected');
      return http.Response(response == 1
        ? '{"schema_version":1,"enabled":true,"reason":"enabled","android_unit":"ca-app-pub-1234567890123456/1234567890","ios_unit":"ca-app-pub-1234567890123456/9876543210"}'
        : '{"schema_version":1,"enabled":false,"reason":"emergency_stop","android_unit":"","ios_unit":""}', 200);
    }));
    final remote = BannerRemoteConfig(() => api.get('ads/config'));
    expect(await remote.refresh(), BannerRemoteState.enabled);
    expect(remote.snapshot!.enabled, true);
    expect(await remote.refresh(), BannerRemoteState.unavailable);
    expect(remote.snapshot, isNull);
    expect(await remote.refresh(), BannerRemoteState.disabled);
    expect(remote.snapshot!.reason, 'emergency_stop');
    api.dispose();
  });

  test('explicit admin disable cannot be overridden by invalid config or retry', () async {
    var i = 0;
    final responses = [
      config(),
      config(enabled: true, reason: 'enabled'),
      {'schema_version': 1, 'enabled': true, 'reason': 'enabled'},
      config(reason: 'child_policy'),
    ];
    final remote = BannerRemoteConfig(() async => responses[i++]);
    expect(await remote.refresh(), BannerRemoteState.disabled);
    expect(await remote.refresh(), BannerRemoteState.enabled);
    expect(await remote.refresh(), BannerRemoteState.unavailable);
    expect(await remote.refresh(), BannerRemoteState.disabled);
    expect(remote.snapshot!.reason, 'child_policy');
  });

  test('renewal retries are capped and old callbacks invalidated', () {
    final retry = BannerRetryBackoff();
    expect([for (var i = 0; i < 7; i++) retry.next().inSeconds],
        [15, 30, 60, 120, 300, 300, 300]);
    retry.reset();
    expect(retry.next(), const Duration(seconds: 15));
    final generations = BannerLoadEpoch();
    final first = generations.next();
    final second = generations.next();
    expect(generations.isCurrent(first), isFalse);
    expect(generations.isCurrent(second), isTrue);
    generations.invalidate();
    expect(generations.isCurrent(second), isFalse);
  });

  test('Android publisher unit works when iOS has no ad inventory', () {
    final snapshot = BannerConfigSnapshot.fromJson({
      ...config(enabled: true, reason: 'enabled'),
      'ios_unit': '',
    });
    expect(snapshot.enabled, isTrue);
    expect(snapshot.iosUnit, isEmpty);
    expect(snapshot.androidUnit, 'ca-app-pub-1234567890123456/1234567890');
  });

  test('Google sample banner IDs cannot be production units', () {
    expect(() => BannerConfigSnapshot.fromJson({
      ...config(enabled: true, reason: 'enabled'),
      'android_unit': 'ca-app-pub-3940256099942544/9214589741',
    }), throwsFormatException);
  });
}
