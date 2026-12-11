import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:puzzlequest_game/widgets/home_action_buttons.dart';

void main() {
  testWidgets('standalone buttons render equal heights and independent actions',
      (tester) async {
    var plays=0,offline=0;
    await tester.pumpWidget(MaterialApp(home: Scaffold(body: SizedBox(
      width: 320,
      child: Row(children: [
        Expanded(child: HomePlayButton(height: 52,label: 'Play',
          onPressed: () => plays++)),
        const SizedBox(width: 8),
        Expanded(child: HomeOfflineButton(
          height: 52,label: 'Play offline',
          verified: 12,requiredViews: 50,
          onPressed: () => offline++,
          tapKey: const ValueKey('test-offline'))),
      ]),
    ))));
    expect(find.text('12/50'), findsOneWidget);
    expect(tester.getSize(find.byType(HomePlayButton)).height, 52);
    expect(tester.getSize(find.byType(HomeOfflineButton)).height, 52);
    await tester.tap(find.byKey(const ValueKey('home-play-cta')));
    await tester.pump();
    expect(plays,1);
    expect(offline,0);
    await tester.tap(find.byKey(const ValueKey('test-offline')));
    await tester.pump();
    expect(offline,1);
  });

  testWidgets('the counter is pure text and fully controlled by state',
      (tester) async {
    Widget button(int count,int goal)=>MaterialApp(home: Scaffold(body: Center(
      child: SizedBox(width: 200,child: HomeOfflineButton(
        height: 70,label: 'Play offline',
        verified: count,requiredViews: goal,onPressed: () {})))));
    await tester.pumpWidget(button(0,35));
    expect(find.text('0/35'),findsOneWidget);
    await tester.pumpWidget(button(19,60));
    expect(find.text('19/60'),findsOneWidget);
    expect(find.text('0/35'),findsNothing);
  });
}
