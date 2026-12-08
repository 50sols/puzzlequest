import 'dart:async';

/// Polls authenticated *server* state, never credits anything on the client.
/// Each network check has a short timeout; errors are treated as "not verified"
/// rather than "reward revoked". The caller can expose a manual recheck.
class RewardConfirmationPoller {
  const RewardConfirmationPoller({
    this.maxChecks=4,
    this.interval=const Duration(seconds:1),
    this.requestTimeout=const Duration(seconds:2),
  });

  final int maxChecks;
  final Duration interval;
  final Duration requestTimeout;

  Future<bool> waitForGrant(Future<bool> Function() check, {
    Future<void> Function(Duration)? sleep,
  }) async {
    final pause=sleep??Future<void>.delayed;
    for(var i=0;i<maxChecks;i++){
      if(i>0) await pause(interval);
      try {
        if(await check().timeout(requestTimeout))return true;
      }catch(_){
        // Network loss, HTTP errors or timeout must not mint any reward.
      }
    }
    return false;
  }
}
