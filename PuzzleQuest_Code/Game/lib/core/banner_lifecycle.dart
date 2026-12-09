import 'package:flutter/widgets.dart';

/// Allows exactly one policy recheck when a backgrounded app becomes visible.
/// A transient `inactive` (e.g. a full-screen ad or notification shade) is
/// deliberately not treated as a destroyed Android banner.
enum BannerLifecycleTransition { none, suspended, resumed }

class BannerLifecycle {
  BannerLifecycle({bool initiallyResumed = true})
      : _resumed = initiallyResumed;

  bool _resumed;
  bool get isResumed => _resumed;

  BannerLifecycleTransition update(AppLifecycleState state) {
    switch (state) {
      case AppLifecycleState.inactive:
        return BannerLifecycleTransition.none;
      case AppLifecycleState.hidden:
      case AppLifecycleState.paused:
      case AppLifecycleState.detached:
        if (!_resumed) return BannerLifecycleTransition.none;
        _resumed = false;
        return BannerLifecycleTransition.suspended;
      case AppLifecycleState.resumed:
        if (_resumed) return BannerLifecycleTransition.none;
        _resumed = true;
        return BannerLifecycleTransition.resumed;
    }
  }
}
