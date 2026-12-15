import 'dart:math' as math;

/// A server-issued attempt view is the authoritative clock for online play.
/// Local Stopwatch only interpolates between responses. In particular, a
/// locally positive timer must never be displayed behind a server expiry.
class PuzzleClockSnapshot {
  const PuzzleClockSnapshot({
    required this.state,
    required this.elapsedMs,
    required this.limitMs,
    required this.remainingMs,
  });

  final String state;
  final int elapsedMs;
  final int limitMs;
  final int remainingMs;

  bool get completed => state == 'completed';
  bool get expired => !completed && remainingMs == 0;
  bool get playing => state == 'playing' && !expired;

  static int _int(dynamic value, String name) {
    if (value is int) return value;
    if (value is num && value.isFinite) return value.toInt();
    final parsed = int.tryParse('$value');
    if (parsed == null) throw FormatException('Missing server $name');
    return parsed;
  }

  factory PuzzleClockSnapshot.fromServer(Map<String, dynamic> response) {
    final state = '${response['state'] ?? ''}';
    final limit = _int(response['time_limit_ms'], 'time_limit_ms');
    final elapsed = _int(response['elapsed_ms'], 'elapsed_ms');
    final remaining = _int(response['remaining_ms'], 'remaining_ms');
    if (limit <= 0 || elapsed < 0 || remaining < 0 ||
        !const {'playing','paused','ad_playing','timed_out','completed'}
            .contains(state)) {
      throw const FormatException('Invalid server puzzle clock');
    }
    // Clamp inconsistent metadata conservatively, never mint local time.
    final boundedElapsed = math.min(elapsed, limit);
    final boundedRemaining = state == 'timed_out'
        ? 0 : math.max(0,math.min(remaining,limit-boundedElapsed));
    // The remaining time is what the authoritative response actually grants.
    // Keep the HUD consistent even when a late/duplicate network response
    // arrives from a device with a different local Stopwatch epoch.
    final authoritativeElapsed = limit-boundedRemaining;
    return PuzzleClockSnapshot(
      state:state,elapsedMs:authoritativeElapsed,
      limitMs:limit,remainingMs:boundedRemaining,
    );
  }
}

/// Re-entry into an already running match is distinct from a late first start.
/// A server-owned placement or a recorded exact epoch is evidence of prior
/// entry; neither can start a match or award a result.
bool canResumeLiveEpoch({required int epoch,required int serverNow,
  required bool confirmed,required int? enteredEpoch,required bool hasServerPlacement}){
  return confirmed&&epoch>0&&serverNow>=epoch&&
      (enteredEpoch==epoch||hasServerPlacement);
}

/// Serialize pause/resume writes, including rapid background/foreground changes.
/// A failed action must never poison the next queued action.
class PuzzleClockActions {
  Future<void> _tail=Future<void>.value();
  Future<void> run(Future<void> Function() action){
    final next=_tail.then((_)=>action());
    _tail=next.catchError((Object _){});
    return next;
  }
}

/// Use a monotonic local clock and reject high-uncertainty server samples.
/// This is a bounded estimate, not proof of simultaneous physical displays.
class LiveStartSample {
  const LiveStartSample(this.targetMs,this.receivedMs);
  final int targetMs,receivedMs;
  static LiveStartSample? estimate({required int sentMs,required int receivedMs,
      required int epochMs,required int serverMs}){
    final rtt=receivedMs-sentMs;
    if(rtt<0||rtt>1000||epochMs<=0||serverMs<=0)return null;
    return LiveStartSample(receivedMs+epochMs-serverMs-rtt~/2,receivedMs);
  }
  bool mayRelease(int nowMs)=>nowMs>=targetMs&&nowMs-targetMs<=500&&
    nowMs>=receivedMs&&nowMs-receivedMs<=2200;
}
