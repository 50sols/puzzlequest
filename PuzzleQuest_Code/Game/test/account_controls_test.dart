import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:shared_preferences/shared_preferences.dart';
import 'package:puzzlequest_game/core/session.dart';
import 'package:puzzlequest_game/core/theme.dart';
import 'package:puzzlequest_game/screens/screens.dart';
import 'package:puzzlequest_game/widgets/component_library.dart';

void main(){
  testWidgets('My Account contains Arabic/English control and guarded logout',
      (tester) async {
    SharedPreferences.setMockInitialValues({});
    final s=PuzzleSession();
    addTearDown(s.dispose);
    await tester.pumpWidget(MaterialApp(theme:puzzleTheme(true),
      home:ScreenPage(session:s,id:26)));
    expect(find.byType(PQLanguageSwitcher),findsOneWidget);
    final logout=find.text('تسجيل الخروج');
    expect(logout,findsOneWidget);
    await tester.ensureVisible(logout);
    await tester.tap(logout);
    await tester.pump();
    expect(find.byType(AlertDialog),findsOneWidget);
    expect(find.text('إلغاء'),findsOneWidget);
    await tester.tap(find.text('إلغاء'));
    await tester.pump();
    expect(find.byType(AlertDialog),findsNothing);
    await tester.pumpWidget(const SizedBox.shrink());
  });
}
