/// A verified enabled=false is a deliberate stop, unlike a transport failure.
/// For safety a failed check never reuses a stale permission to serve an ad.
enum BannerRemoteState { enabled, disabled, unavailable }

class BannerConfigSnapshot {
  const BannerConfigSnapshot({
    required this.enabled, required this.reason,
    required this.androidUnit, required this.iosUnit,
  });

  final bool enabled;
  final String reason;
  final String androidUnit;
  final String iosUnit;

  static final RegExp _unit = RegExp(r'^ca-app-pub-[0-9]{16}/[0-9]+$');

  factory BannerConfigSnapshot.fromJson(Map<String, dynamic> value) {
    if (value['schema_version'] != 1 || value['enabled'] is! bool ||
        value['reason'] is! String) {
      throw const FormatException('Unsupported banner remote configuration');
    }
    final enabled = value['enabled'] as bool;
    final android = value['android_unit'];
    final ios = value['ios_unit'];
    // A missing iOS placement must not block legitimate Android banners.
    bool validOrEmpty(dynamic unit) => unit is String &&
        (unit.isEmpty || (_unit.hasMatch(unit) &&
          !unit.startsWith('ca-app-pub-3940256099942544/')));
    if (enabled && (value['reason'] != 'enabled' ||
        !validOrEmpty(android) || !validOrEmpty(ios) ||
        ((android as String).isEmpty && (ios as String).isEmpty))) {
      throw const FormatException('Live banner configuration is unsafe');
    }
    return BannerConfigSnapshot(
      enabled: enabled,
      reason: value['reason'] as String,
      androidUnit: enabled ? android as String : '',
      iosUnit: enabled ? ios as String : '',
    );
  }
}

class BannerRemoteConfig {
  BannerRemoteConfig(this.fetch);
  final Future<Map<String, dynamic>> Function() fetch;
  BannerRemoteState state = BannerRemoteState.unavailable;
  BannerConfigSnapshot? snapshot;

  Future<BannerRemoteState> refresh() async {
    try {
      final next = BannerConfigSnapshot.fromJson(await fetch());
      snapshot = next;
      state = next.enabled ? BannerRemoteState.enabled : BannerRemoteState.disabled;
    } catch (_) {
      snapshot = null;
      state = BannerRemoteState.unavailable;
    }
    return state;
  }
}

class BannerRetryBackoff {
  int _failures = 0;
  Duration next() {
    const seconds = [15, 30, 60, 120, 300];
    final index = _failures < seconds.length ? _failures : seconds.length - 1;
    _failures++;
    return Duration(seconds: seconds[index]);
  }
  void reset() => _failures = 0;
}

class BannerLoadEpoch {
  int _current = 0;
  int next() => ++_current;
  bool isCurrent(int generation) => _current == generation;
  void invalidate() => _current++;
}
