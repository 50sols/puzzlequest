import 'dart:async';

import 'package:flutter_test/flutter_test.dart';
import 'package:puzzlequest_game/core/reward_confirmation.dart';

void main(){
  test('confirmation is immediate on a signed server grant, no extra poll',()async{
    var calls=0;
    final granted=await const RewardConfirmationPoller().waitForGrant(()async{
      calls++;
      return true;
    },sleep:(_)async{fail('Should not sleep after first grant');});
    expect(granted,isTrue);
    expect(calls,1);
  });

  test('pending reward caps checks and returns control to button',()async{
    var calls=0,pauses=0;
    final granted=await const RewardConfirmationPoller().waitForGrant(()async{
      calls++;
      return false;
    },sleep:(_)async{pauses++;});
    expect(granted,isFalse);
    expect(calls,4);
    expect(pauses,3);
  });

  test('intermittent network errors cannot be mistaken for a grant',()async{
    var calls=0;
    final granted=await const RewardConfirmationPoller().waitForGrant(()async{
      calls++;
      if(calls==1)throw TimeoutException('network unavailable');
      return calls==3;
    },sleep:(_)async{});
    expect(granted,isTrue);
    expect(calls,3);
  });

  test('verified preview includes server entitlement',(){
    final outcome=RewardGrantResult.fromServer('req-7',{
      'request':{'id':'req-7','state':'granted'},
      'entitlements':[{'id':'ent-1','state':'granted','source':'rewarded'}],
    });
    expect(outcome['confirmed'],isTrue);
    expect((outcome['entitlements'] as List).single['id'],'ent-1');
  });

  test('pending SSV cannot mint a local reward',(){
    final outcome=RewardGrantResult.fromServer('req-8',{
      'request':{'id':'req-8','state':'pending',
        'expires_at':'2999-01-01T00:00:00Z'},
    });
    expect(outcome['verification_pending'],isTrue);
    expect(outcome.containsKey('confirmed'),isFalse);
  });

  test('expired pending request may be retried without grant',(){
    final outcome=RewardGrantResult.fromServer('req-9',{
      'request':{'id':'req-9','state':'pending',
        'expires_at':'2000-01-01T00:00:00Z'},
    });
    expect(outcome['ad_not_completed'],isTrue);
    expect(outcome.containsKey('confirmed'),isFalse);
  });

  test('mismatched request cannot be credited',(){
    expect(()=>RewardGrantResult.fromServer('req-10',{
      'request':{'id':'other','state':'granted'},
    }),throwsFormatException);
  });

  test('stuck status request is bounded by per-check timeout',()async{
    var calls=0;
    final p=RewardConfirmationPoller(
      maxChecks:2,interval:Duration.zero,
      requestTimeout:const Duration(milliseconds:1));
    final granted=await p.waitForGrant(() {
      calls++;
      return Completer<bool>().future;
    },sleep:(_)async{});
    expect(granted,isFalse);
    expect(calls,2);
  });
  test('automatic reward watcher retries pending until signed server grant',()async{
    var calls=0;
    final result=await const PendingRewardWatcher(
      maxChecks:4,interval:Duration.zero).watch(()async{
      calls++;
      return calls==3
        ? {'confirmed':true,'reward_request_id':'reward-1'}
        : {'verification_pending':true};
    },requestId:'reward-1',sleep:(_)=>Future<void>.value());
    expect(calls,3);
    expect(result['confirmed'],true);
  });

  test('automatic watcher never turns absent SSV into a grant',()async{
    var calls=0;
    final result=await const PendingRewardWatcher(
      maxChecks:3,interval:Duration.zero).watch(()async{
      calls++;
      throw const FormatException('Network error');
    },requestId:'reward-2',sleep:(_)=>Future<void>.value());
    expect(calls,3);
    expect(result,{'verification_pending':true,'reward_request_id':'reward-2'});
  });

  test('late confirmation cannot escape an inactive route or session',()async{
    var active=true;
    final result=await const PendingRewardWatcher().watch(()async{
      active=false;
      return {'confirmed':true};
    },requestId:'late',isActive:()=>active);
    expect(result['verification_pending'],true);
    expect(result['confirmed'],isNull);
    active=true;
    final immediate=await const RewardConfirmationPoller().waitForGrant(()async{
      active=false;return true;
    },isActive:()=>active);
    expect(immediate,isFalse);
  });

  test('automatic watcher stops after navigation without granting',()async{
    final result=await const PendingRewardWatcher(
      maxChecks:4).watch(()async{
      fail('should not poll disposed route');
    },requestId:'reward-3',isActive:()=>false);
    expect(result['verification_pending'],true);
  });

}
