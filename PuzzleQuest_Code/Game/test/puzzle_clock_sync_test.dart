import 'dart:async';
import 'package:flutter_test/flutter_test.dart';
import 'package:puzzlequest_game/game/puzzle_clock_sync.dart';

void main() {
  test('clock writes serialize rapid lifecycle changes and recover from failure',()async{
    final actions=PuzzleClockActions(),gate=Completer<void>();
    final sequence=<String>[];
    final pause=actions.run(()async{sequence.add('pause');await gate.future;throw StateError('network');});
    final failure=expectLater(pause,throwsStateError);
    final resume=actions.run(()async{sequence.add('resume');});
    await Future<void>.delayed(Duration.zero);
    expect(sequence,['pause']);
    gate.complete();await failure;await resume;
    expect(sequence,['pause','resume']);
  });
  test('live release requires a fresh bounded RTT sample and exact epoch window',(){
    expect(LiveStartSample.estimate(sentMs:0,receivedMs:1001,epochMs:9000,serverMs:8000),isNull);
    final sample=LiveStartSample.estimate(sentMs:100,receivedMs:300,epochMs:9000,serverMs:8000)!;
    expect(sample.targetMs,1200);
    expect(sample.mayRelease(1199),isFalse);
    expect(sample.mayRelease(1200),isTrue);
    expect(sample.mayRelease(1701),isFalse);
    final stale=LiveStartSample.estimate(sentMs:100,receivedMs:300,epochMs:12000,serverMs:8000)!;
    expect(stale.mayRelease(stale.targetMs),isFalse);
  });
  test('active live re-entry requires exact prior entry or server placement',(){
    expect(canResumeLiveEpoch(epoch:1000,serverNow:5000,confirmed:true,
      enteredEpoch:null,hasServerPlacement:false),isFalse);
    expect(canResumeLiveEpoch(epoch:1000,serverNow:5000,confirmed:true,
      enteredEpoch:999,hasServerPlacement:false),isFalse);
    expect(canResumeLiveEpoch(epoch:1000,serverNow:5000,confirmed:true,
      enteredEpoch:1000,hasServerPlacement:false),isTrue);
    expect(canResumeLiveEpoch(epoch:1000,serverNow:5000,confirmed:true,
      enteredEpoch:null,hasServerPlacement:true),isTrue);
    expect(canResumeLiveEpoch(epoch:1000,serverNow:5000,confirmed:false,
      enteredEpoch:1000,hasServerPlacement:true),isFalse);
  });
  Map<String,dynamic> reply({
    String state='playing',
    int elapsed=146000,
    int remaining=94000,
    int limit=240000,
  }) => {
    'id':'server-attempt',
    'state':state,
    'elapsed_ms':elapsed,
    'remaining_ms':remaining,
    'time_limit_ms':limit,
  };

  test('A normal 36-piece stage retains its server-confirmed 01:34', () {
    final snapshot=PuzzleClockSnapshot.fromServer(reply());
    expect(snapshot.remainingMs,94000);
    expect(snapshot.elapsedMs,146000);
    expect(snapshot.playing,isTrue);
    expect(snapshot.expired,isFalse);
  });

  test('Server expiry corrects a locally stale positive HUD to 00:00', () {
    // Reproduces the reported screenshot: UI once showed 01:34 while a
    // server-expired mutation immediately opened the Time is up dialog.
    final snapshot=PuzzleClockSnapshot.fromServer(
      reply(state:'timed_out',elapsed:240000,remaining:0));
    expect(snapshot.elapsedMs,240000);
    expect(snapshot.remainingMs,0);
    expect(snapshot.expired,isTrue);
  });

  test('A verified thirty-second extension must invalidate a stale timeout', () {
    // After a rewarded ad is actually granted, the server is definitive.
    final refreshed=PuzzleClockSnapshot.fromServer(reply(
      elapsed:240000,remaining:30000,limit:270000));
    expect(refreshed.expired,isFalse);
    expect(refreshed.playing,isTrue);
    expect(refreshed.remainingMs,30000);
  });

  test('Paused server attempt with remaining time is not expired', () {
    final paused=PuzzleClockSnapshot.fromServer(reply(
      state:'paused',elapsed:178000,remaining:62000));
    expect(paused.expired,isFalse);
    expect(paused.playing,isFalse);
  });

  test('Finished puzzle does not trigger an expiry modal', () {
    final finished=PuzzleClockSnapshot.fromServer(reply(
      state:'completed',elapsed:240000,remaining:0));
    expect(finished.completed,isTrue);
    expect(finished.expired,isFalse);
  });

  test('Server remaining time wins over a stale elapsed clock', () {
    final response=PuzzleClockSnapshot.fromServer(reply(
      elapsed:146000,remaining:0));
    expect(response.elapsedMs,240000);
    expect(response.expired,isTrue);
  });

  test('Corrupt and missing server clock metadata are rejected', () {
    expect(()=>PuzzleClockSnapshot.fromServer({'state':'playing'}),
      throwsFormatException);
    expect(()=>PuzzleClockSnapshot.fromServer(reply(
      elapsed:-1)),throwsFormatException);
    expect(()=>PuzzleClockSnapshot.fromServer(reply(
      remaining:-1)),throwsFormatException);
  });
}
