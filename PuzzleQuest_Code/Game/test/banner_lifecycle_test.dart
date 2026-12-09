import 'package:flutter/widgets.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:puzzlequest_game/core/banner_lifecycle.dart';

void main() {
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
