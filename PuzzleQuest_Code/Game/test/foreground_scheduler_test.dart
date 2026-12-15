import 'dart:async';
import 'package:flutter_test/flutter_test.dart';
import 'package:puzzlequest_game/core/foreground_scheduler.dart';

void main(){
  testWidgets('one task per owner/key, no overlap, no background catch-up',(tester)async{
    final scheduler=ForegroundScheduler();
    final owner=Object();
    var calls=0;
    final gate=Completer<void>();
    scheduler.register(owner,'read',seconds:()=>2,run:()async{calls++;await gate.future;});
    await tester.pump(const Duration(seconds:2));
    expect(calls,1);
    await tester.pump(const Duration(seconds:6));
    expect(calls,1);
    gate.complete();await tester.pump();
    scheduler.setForeground(false);
    await tester.pump(const Duration(seconds:30));
    expect(calls,1);
    scheduler.setForeground(true);
    await tester.pump(const Duration(seconds:1));
    expect(calls,1);
    await tester.pump(const Duration(seconds:1));
    expect(calls,2);
    scheduler.remove(owner);
    await tester.pump(const Duration(seconds:10));
    expect(calls,2);
    scheduler.dispose();
  });
  testWidgets('dynamic interval and visibility gate',(tester)async{
    final scheduler=ForegroundScheduler();
    final owner=Object();var calls=0,interval=2;var visible=false;
    scheduler.register(owner,'route',seconds:()=>interval,enabled:()=>visible,run:()async{calls++;});
    await tester.pump(const Duration(seconds:5));
    expect(calls,0);
    visible=true;await tester.pump(const Duration(seconds:1));
    expect(calls,1);
    interval=5;await tester.pump(const Duration(seconds:4));
    expect(calls,1);
    await tester.pump(const Duration(seconds:1));
    expect(calls,2);
    scheduler.dispose();
  });
}
