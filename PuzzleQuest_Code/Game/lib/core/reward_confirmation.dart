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
    bool Function()? isActive,
  }) async {
    final pause=sleep??Future<void>.delayed;
    for(var i=0;i<maxChecks;i++){
      if(isActive?.call()==false)break;
      if(i>0) await pause(interval);
      if(isActive?.call()==false)break;
      try {
        final confirmed=await check().timeout(requestTimeout);
        if(isActive?.call()==false)break;
        if(confirmed)return true;
      }catch(_){
        // Network loss, HTTP errors or timeout must not mint any reward.
      }
    }
    return false;
  }
}

/// Bounded automatic SSV reconciliation. A pending callback is retried
/// without starting another ad and without granting anything client-side.
class PendingRewardWatcher {
  const PendingRewardWatcher({
    this.maxChecks=24,
    this.interval=const Duration(seconds:5),
    this.requestTimeout=const Duration(seconds:7),
  });

  final int maxChecks;
  final Duration interval;
  final Duration requestTimeout;

  Future<Map<String,dynamic>> watch(
    Future<Map<String,dynamic>> Function() check,{
    required String requestId,
    bool Function()? isActive,
    Future<void> Function(Duration)? sleep,
  }) async {
    final pause=sleep??Future<void>.delayed;
    for(var i=0;i<maxChecks;i++){
      if(isActive!=null && !isActive())break;
      if(i>0)await pause(interval);
      if(isActive!=null && !isActive())break;
      try{
        final status=await check().timeout(requestTimeout);
        if(isActive?.call()==false)break;
        if(status['confirmed']==true || status['ad_not_completed']==true)
          return status;
      }catch(_){/* Retry after network/HTTP failure, never fake a grant. */}
    }
    return {'verification_pending':true,'reward_request_id':requestId};
  }
}

/// Only an authenticated SSV status may authorize a reward. In particular the
/// preview entitlement must come from the server, never the ad SDK callback.
class RewardGrantResult {
  static Map<String,dynamic> fromServer(
      String requestId,Map<String,dynamic> response) {
    final raw=response['request'];
    if(raw is! Map || raw['id']?.toString()!=requestId){
      throw const FormatException('Reward status does not match request');
    }
    if(raw['state']=='granted'){
      return {
        'confirmed':true,
        'reward_request_id':requestId,
        'entitlements':response['entitlements'] is List
            ? List<dynamic>.from(response['entitlements'] as List)
            : <dynamic>[],
      };
    }
    if(raw['state']=='pending'){
      final expiry=DateTime.tryParse('${raw['expires_at'] ?? ''}');
      if(expiry==null || expiry.isAfter(DateTime.now())){
        return {'verification_pending':true,'reward_request_id':requestId};
      }
    }
    return {'ad_not_completed':true,'reward_request_id':requestId};
  }
}
