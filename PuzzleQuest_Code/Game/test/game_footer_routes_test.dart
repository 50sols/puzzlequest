import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:puzzlequest_game/core/session.dart';
import 'package:puzzlequest_game/screens/screens.dart';

void main() {
  testWidgets('game footer stays present across village, worlds, levels, '
      'gameplay, collections, missions, shop and wallet', (tester) async {
    final session=PuzzleSession()..arabic=false;
    for (final id in [2,3,4,5,6,7,8,9,11,41]) {
      await tester.pumpWidget(MaterialApp(
        home:ScreenPage(key:ValueKey('route-$id'),session:session,id:id)));
      expect(find.byKey(const ValueKey('game-footer')),findsOneWidget,
        reason:'Missing game footer on screen $id');
      final footer=find.byKey(const ValueKey('game-footer'));
      expect(find.descendant(of:footer,
        matching:find.text('Home')),findsOneWidget);
      expect(find.descendant(of:footer,
        matching:find.text('Worlds')),findsOneWidget);
      expect(find.descendant(of:footer,
        matching:find.text('Wallet')),findsOneWidget);
    }
    await tester.pumpWidget(const SizedBox());
    session.dispose();
  });

  testWidgets('onboarding and authentication do not display game navigation',
      (tester) async {
    final session=PuzzleSession()..arabic=false;
    for (final id in [1,18,19,20,21,22,23,24]) {
      await tester.pumpWidget(MaterialApp(
        home:ScreenPage(key:ValueKey('auth-$id'),session:session,id:id)));
      expect(find.byKey(const ValueKey('game-footer')),findsNothing,
        reason:'Footer must not obscure login/onboarding screen $id');
    }
    await tester.pumpWidget(const SizedBox());
    session.dispose();
  });
}
