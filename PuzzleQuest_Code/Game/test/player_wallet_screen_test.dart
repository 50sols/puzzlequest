import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:puzzlequest_game/core/session.dart';
import 'package:puzzlequest_game/core/theme.dart';
import 'package:puzzlequest_game/screens/player_wallet_screen.dart';

class _RevocableSession extends PuzzleSession {
  void revoke(){reauthenticationRequired=true;notifyListeners();}
}

void main(){
  testWidgets('revocation clears previously verified wallet display', (tester) async {
    final session=_RevocableSession()..arabic=false..offline=true
      ..player={'wallet':{'coins':412,'hints':7}};
    await tester.pumpWidget(MaterialApp(theme:puzzleTheme(false),
      home:Scaffold(body:PlayerWalletScreen(session:session))));
    await tester.pump();
    expect(find.text('412'),findsOneWidget);
    session.revoke();await tester.pump();await tester.pump();
    expect(find.text('412'),findsNothing);
    await tester.pumpWidget(const SizedBox.shrink());session.dispose();
  });
  testWidgets('offline wallet displays last verified player balances',
      (tester) async {
    final session=PuzzleSession()
      ..arabic=false
      ..offline=true
      ..player={
        'name':'Game Guest',
        'wallet':{'coins':412,'hints':7,'shuffle_uses':2,'full_image_uses':1},
      };
    await tester.pumpWidget(MaterialApp(
      theme:puzzleTheme(false),
      home:Scaffold(body:PlayerWalletScreen(session:session)),
    ));
    await tester.pump();
    expect(find.text('Player Wallet'),findsOneWidget);
    expect(find.text('412'),findsOneWidget);
    expect(find.text('7'),findsOneWidget);
    expect(find.text('2'),findsOneWidget);
    expect(find.text('1'),findsOneWidget);
    expect(find.byIcon(Icons.account_balance_wallet_rounded),findsOneWidget);
    await tester.pumpWidget(const SizedBox());
    session.dispose();
  });
}
