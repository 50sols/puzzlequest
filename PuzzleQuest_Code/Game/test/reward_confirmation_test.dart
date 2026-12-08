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
      if(calls==1)throw const TimeoutException('network unavailable');
      return calls==3;
    },sleep:(_)async{});
    expect(granted,isTrue);
    expect(calls,3);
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
}
