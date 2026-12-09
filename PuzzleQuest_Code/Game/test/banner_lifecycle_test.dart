import 'package:flutter/material.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:puzzlequest_game/core/api.dart';
import 'package:puzzlequest_game/core/session.dart';
import 'package:puzzlequest_game/widgets/app_footer_banner.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:puzzlequest_game/core/banner_lifecycle.dart';

void main() {
  testWidgets('actual resume rechecks disabled banner policy only once',
      (tester) async {
    var remoteChecks = 0;
    final client = ApiClient(client: MockClient((request) async {
      expect(request.url.path, endsWith('/ads/config'));
      remoteChecks++;
      return http.Response(
        '{"schema_version":1,"enabled":false,"reason":"disabled_by_admin",'
        '"android_unit":"","ios_unit":""}', 200);
    }));
    final session = PuzzleSession(client: client);
    // Width zero deliberately prevents native SDK banner construction in test.
    await tester.pumpWidget(MaterialApp(home: SizedBox(
      width: 0, child: AppFooterBanner(session: session),
    )));
    await tester.pump();

    final before = remoteChecks;
    tester.binding.handleAppLifecycleStateChanged(AppLifecycleState.inactive);
    tester.binding.handleAppLifecycleStateChanged(AppLifecycleState.hidden);
    tester.binding.handleAppLifecycleStateChanged(AppLifecycleState.paused);
    tester.binding.handleAppLifecycleStateChanged(AppLifecycleState.resumed);
    await tester.pump();
    await tester.pump();
    expect(remoteChecks, before + 1);

    tester.binding.handleAppLifecycleStateChanged(AppLifecycleState.resumed);
    await tester.pump();
    expect(remoteChecks, before + 1,
        reason: 'Duplicate resume events must not request another banner');

    await tester.pumpWidget(const SizedBox.shrink());
    client.dispose();
  });

  test('background and resume each produce exactly one transition', () {
    final lifecycle = BannerLifecycle();
    expect(lifecycle.isResumed, isTrue);
    expect(lifecycle.update(AppLifecycleState.inactive),
        BannerLifecycleTransition.none);
    expect(lifecycle.update(AppLifecycleState.hidden),
        BannerLifecycleTransition.suspended);
    expect(lifecycle.isResumed, isFalse);
    expect(lifecycle.update(AppLifecycleState.paused),
        BannerLifecycleTransition.none);
    expect(lifecycle.update(AppLifecycleState.resumed),
        BannerLifecycleTransition.resumed);
    expect(lifecycle.isResumed, isTrue);
    expect(lifecycle.update(AppLifecycleState.resumed),
        BannerLifecycleTransition.none);
  });

  test('launching from background refreshes on first resume', () {
    final lifecycle = BannerLifecycle(initiallyResumed: false);
    expect(lifecycle.update(AppLifecycleState.resumed),
        BannerLifecycleTransition.resumed);
    expect(lifecycle.update(AppLifecycleState.detached),
        BannerLifecycleTransition.suspended);
    expect(lifecycle.update(AppLifecycleState.resumed),
        BannerLifecycleTransition.resumed);
  });

  test('temporary inactive state must not dispose a rewarded ad view', () {
    final lifecycle = BannerLifecycle();
    expect(lifecycle.update(AppLifecycleState.inactive),
        BannerLifecycleTransition.none);
    expect(lifecycle.isResumed, isTrue);
    expect(lifecycle.update(AppLifecycleState.resumed),
        BannerLifecycleTransition.none);
  });
}
