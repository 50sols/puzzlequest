import 'dart:async';

import 'package:flutter/foundation.dart';
import 'package:flutter/material.dart';
import 'package:google_mobile_ads/google_mobile_ads.dart';

import '../core/banner_config.dart';
import '../core/banner_lifecycle.dart';
import '../core/ad_policy.dart';
import '../core/session.dart';

/// Server permission is required before every banner lifecycle. Temporary
/// config outages fail closed; failed ad rotations keep the previous ad alive.
class AppFooterBanner extends StatefulWidget {
  const AppFooterBanner({
    super.key, required this.session, this.fetchConfigForTest,
  });
  final PuzzleSession session;
  // Deterministic widget tests must not request live network or native ads.
  @visibleForTesting
  final Future<Map<String, dynamic>> Function()? fetchConfigForTest;

  @override
  State<AppFooterBanner> createState() => AppFooterBannerState();
}

class AppFooterBannerState extends State<AppFooterBanner> with WidgetsBindingObserver {
  late BannerRemoteConfig _remote;
  late final BannerLifecycle _lifecycle;
  int _configEpoch = 0;
  bool _refreshQueued = false;
  final BannerLoadEpoch _epoch = BannerLoadEpoch();
  final BannerRetryBackoff _configBackoff = BannerRetryBackoff();
  final BannerRetryBackoff _adBackoff = BannerRetryBackoff();
  BannerAd? _visible;
  BannerAd? _loading;
  Timer? _retry;
  Timer? _rotation;
  Timer? _policyPoll;
  String? _unit;
  int? _width;
  int _attempt = 0;
  bool _fetching = false;
  bool _starting = false;

  @override
  void initState() {
    super.initState();
    // A native AdWidget can lose its backing Android view after backgrounding.
    _lifecycle = BannerLifecycle(
      initiallyResumed: WidgetsBinding.instance.lifecycleState == null ||
          WidgetsBinding.instance.lifecycleState == AppLifecycleState.resumed,
    );
    WidgetsBinding.instance.addObserver(this);
    _remote = BannerRemoteConfig(widget.fetchConfigForTest ??
        () => widget.session.api.get('ads/config'));
    _policyPoll = Timer.periodic(const Duration(minutes: 2),
        (_) => unawaited(_refreshConfig()));
  }

  @override
  void didUpdateWidget(covariant AppFooterBanner oldWidget) {
    super.didUpdateWidget(oldWidget);
    if (!identical(oldWidget.session, widget.session)) {
      _configEpoch++;
      _resetAds();
      _remote = BannerRemoteConfig(widget.fetchConfigForTest ??
        () => widget.session.api.get('ads/config'));
      unawaited(_refreshConfig());
    }
  }

  @override
  void didChangeAppLifecycleState(AppLifecycleState state) {
    switch (_lifecycle.update(state)) {
      case BannerLifecycleTransition.suspended:
        // Drop the old platform view and invalidate its asynchronous callbacks.
        // Do not make ad requests while the app is in the background.
        _configEpoch++;
        _event('banner_background_suspended');
        _resetAds();
        break;
      case BannerLifecycleTransition.resumed:
        // Revalidate server policy and create a fresh native banner. A cached
        // BannerAd may appear blank even though it was previously loaded.
        _event('banner_foreground_resumed');
        unawaited(_refreshConfig());
        break;
      case BannerLifecycleTransition.none:
        break;
    }
  }

  void _event(String name, {String detail = '', int? code, String? domain}) {
    final at = DateTime.now().toUtc().toIso8601String();
    debugPrint('[PuzzleQuestAds] at=' + at + ' event=' + name +
        ' attempt=' + _attempt.toString() + ' detail=' + detail +
        (code == null ? '' : ' code=' + code.toString()) +
        (domain == null ? '' : ' domain=' + domain));
  }

  void _resetAds() {
    _epoch.invalidate();
    _retry?.cancel();
    _rotation?.cancel();
    final first = _visible;
    final second = _loading;
    _visible = null;
    _loading = null;
    _starting = false;
    _adBackoff.reset();
    if (first != null) unawaited(first.dispose());
    if (second != null && !identical(first, second)) {
      unawaited(second.dispose());
    }
    if (mounted) setState(() {});
  }

  Future<void> _refreshConfig() async {
    if (!mounted || !_lifecycle.isResumed) return;
    if (_fetching) {
      // A pending pre-background request must not swallow the resume refresh.
      _refreshQueued = true;
      return;
    }
    _fetching = true;
    final generation = _configEpoch;
    try {
      final state = await _remote.refresh();
      if (!mounted || !_lifecycle.isResumed ||
          generation != _configEpoch) return;
      _event('remote_config', detail: state == BannerRemoteState.unavailable
          ? 'connection_or_schema_failure'
          : _remote.snapshot!.reason);
      if (state == BannerRemoteState.enabled) {
        _configBackoff.reset();
        final snapshot = _remote.snapshot!;
        final nextUnit = PuzzleAdPolicy.testMode
            ? (PuzzleAdPolicy.instance.unit('banner') ?? '')
            : (defaultTargetPlatform == TargetPlatform.iOS
                ? snapshot.iosUnit : snapshot.androidUnit);
        if (nextUnit.isEmpty) {
          _resetAds();
          _unit = null; // No eligible AdMob unit for this OS.
          return;
        }
        if (_unit != nextUnit) {
          _resetAds();
          _unit = nextUnit;
        }
        if (_width != null && _visible == null && _loading == null &&
            !(_retry?.isActive ?? false)) {
          unawaited(_load());
        }
      } else {
        _resetAds();
        _unit = null;
        if (state == BannerRemoteState.unavailable) {
          final delay = _configBackoff.next();
          _event('remote_config_retry_scheduled',
              detail: delay.inSeconds.toString() + 's');
          _retry = Timer(delay, () => unawaited(_refreshConfig()));
        } else {
          _configBackoff.reset();
        }
      }
    } finally {
      _fetching = false;
      if (_refreshQueued && mounted && _lifecycle.isResumed) {
        _refreshQueued = false;
        unawaited(_refreshConfig());
      }
    }
  }

  void _resize(int width) {
    if (!mounted || width <= 0 || width == _width) return;
    _width = width;
    if (!_lifecycle.isResumed) return;
    _resetAds();
    if (_remote.state == BannerRemoteState.enabled &&
        _remote.snapshot != null) {
      _unit = PuzzleAdPolicy.testMode
          ? PuzzleAdPolicy.instance.unit('banner')
          : (defaultTargetPlatform == TargetPlatform.iOS
              ? _remote.snapshot!.iosUnit : _remote.snapshot!.androidUnit);
      unawaited(_load());
    } else {
      unawaited(_refreshConfig());
    }
  }

  void _scheduleAdRetry() {
    if (!mounted || !_lifecycle.isResumed || _unit == null ||
        _remote.state != BannerRemoteState.enabled) return;
    _retry?.cancel();
    final delay = _adBackoff.next();
    _event('banner_retry_scheduled', detail: delay.inSeconds.toString() + 's');
    _retry = Timer(delay, () => unawaited(_load()));
  }

  Future<void> _load() async {
    if (!mounted || !_lifecycle.isResumed || _unit == null ||
        _unit!.isEmpty || _width == null || _loading != null || _starting ||
        _remote.state != BannerRemoteState.enabled) return;
    _starting = true;
    final generation = _epoch.next();
    final width = _width!;
    final unit = _unit!;
    _attempt++;
    _event('banner_load_started');
    try {
      await MobileAds.instance.initialize();
      final size = await AdSize.getCurrentOrientationAnchoredAdaptiveBannerAdSize(width);
      if (!mounted || !_lifecycle.isResumed ||
          !_epoch.isCurrent(generation) || _unit != unit) return;
      if (size == null) {
        _event('banner_size_unavailable');
        _scheduleAdRetry();
        return;
      }
      final ad = BannerAd(
        adUnitId: unit,
        size: size,
        request: const AdRequest(nonPersonalizedAds: true),
        listener: BannerAdListener(
          onAdLoaded: (loaded) {
            if (!mounted || !_lifecycle.isResumed ||
                !_epoch.isCurrent(generation) ||
                !identical(_loading, loaded)) return;
            final previous = _visible;
            _loading = null;
            _retry?.cancel();
            _adBackoff.reset();
            setState(() => _visible = loaded as BannerAd);
            _event('banner_loaded');
            if (previous != null) {
              WidgetsBinding.instance.addPostFrameCallback(
                  (_) => unawaited(previous.dispose()));
            }
            _rotation?.cancel();
            // Proactive refresh leaves the old widget mounted until success.
            _rotation = Timer(const Duration(minutes: 9),
                () => unawaited(_load()));
          },
          onAdFailedToLoad: (failed, error) {
            if (!mounted || !_lifecycle.isResumed ||
                !_epoch.isCurrent(generation) ||
                !identical(_loading, failed)) return;
            _loading = null;
            _event('banner_load_failed', code: error.code, domain: error.domain);
            unawaited(failed.dispose());
            _scheduleAdRetry();
          },
          onAdImpression: (_) => _event('banner_impression'),
        ),
      );
      _loading = ad;
      await ad.load();
    } catch (e) {
      if (!mounted || !_epoch.isCurrent(generation)) return;
      final failed = _loading;
      _loading = null;
      if (failed != null) unawaited(failed.dispose());
      _event('banner_load_exception', detail: e.runtimeType.toString());
      _scheduleAdRetry();
    } finally {
      if (_epoch.isCurrent(generation)) _starting = false;
    }
  }

  @override
  void dispose() {
    WidgetsBinding.instance.removeObserver(this);
    _policyPoll?.cancel();
    _retry?.cancel();
    _rotation?.cancel();
    _epoch.invalidate();
    final first = _visible;
    final second = _loading;
    if (first != null) unawaited(first.dispose());
    if (second != null && !identical(first, second)) {
      unawaited(second.dispose());
    }
    super.dispose();
  }

  @override
  Widget build(BuildContext context) => LayoutBuilder(builder: (context, bounds) {
    final width = bounds.maxWidth.floor();
    if (width > 0 && width != _width) {
      WidgetsBinding.instance.addPostFrameCallback((_) {
        if (mounted) _resize(width);
      });
    }
    final ad = _visible;
    if (ad == null || bounds.maxWidth < ad.size.width) {
      return const SizedBox.shrink();
    }
    return Padding(
      padding: const EdgeInsets.only(top: 4),
      child: Center(heightFactor: 1, child: SizedBox(
        width: ad.size.width.toDouble(),
        height: ad.size.height.toDouble(),
        child: AdWidget(ad: ad),
      )),
    );
  });
}
