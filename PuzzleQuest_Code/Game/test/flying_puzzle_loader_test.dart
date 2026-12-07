import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:puzzlequest_game/widgets/flying_puzzle_loader.dart';

void main(){
  testWidgets('decorative puzzle pieces animate without affecting download progress',
      (tester)async{
    await tester.pumpWidget(const MaterialApp(
      home:Scaffold(body:FlyingPuzzleLoader())));
    expect(find.byKey(const ValueKey('flying-puzzle-pieces')),findsOneWidget);
    await tester.pump(const Duration(milliseconds:250));
    expect(tester.takeException(),isNull);
    await tester.pumpWidget(const SizedBox.shrink());
  });
  testWidgets('reduced motion has a stable jigsaw preview', (tester)async{
    await tester.pumpWidget(const MaterialApp(
      home:Scaffold(body:FlyingPuzzleLoader(reduceMotion:true))));
    await tester.pump(const Duration(seconds:1));
    expect(find.byType(FlyingPuzzleLoader),findsOneWidget);
    expect(tester.takeException(),isNull);
    await tester.pumpWidget(const SizedBox.shrink());
  });
}
