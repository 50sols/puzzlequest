import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:puzzlequest_game/core/session.dart';
import 'package:puzzlequest_game/core/api.dart';
import 'package:puzzlequest_game/core/models.dart';
import 'package:puzzlequest_game/core/theme.dart';
import 'package:puzzlequest_game/screens/player_wallet_screen.dart';

class _RevocableSession extends PuzzleSession {
  void revoke(){reauthenticationRequired=true;notifyListeners();}
}

class _WalletPictureApi extends ApiClient {
  @override
  Future<Map<String,dynamic>> get(String path,{bool background=false}) async => {
    'pictures':[
      {'level_id':'earned','best_stars':3},
      {'level_id':'unearned','best_stars':0},
    ],
    'pictures_collected':1,
  };
}

void main(){
  testWidgets('wallet offers wallpaper only for an earned picture', (tester) async {
    const earned=LevelSpec(id:'earned',code:'1-1',worldId:'green_valley',
      pieceCount:16,limit:120,three:60,two:90,assetFolder:'level_001',
      published:true,unlocked:true,title:{'en':'Earned picture'});
    const unearned=LevelSpec(id:'unearned',code:'1-2',worldId:'green_valley',
      pieceCount:16,limit:120,three:60,two:90,assetFolder:'level_001',
      published:true,unlocked:true,title:{'en':'Unearned picture'});
    final api=_WalletPictureApi()..token='test-wallet-token';
    final session=PuzzleSession(client:api)..arabic=false..levels=[earned,unearned];
    LevelSpec? selected;
    await tester.pumpWidget(MaterialApp(theme:puzzleTheme(false),
      home:Scaffold(body:PlayerWalletScreen(session:session,
        onOpenPicture:(level) async {selected=level;}))));
    await tester.pump();
    await tester.tap(find.text('Collection'));
    await tester.pump();
    final button=find.byKey(const ValueKey('wallet-wallpaper-earned'));
    await tester.ensureVisible(button);
    await tester.pump();
    expect(button,findsOneWidget);
    expect(find.byKey(const ValueKey('wallet-wallpaper-unearned')),findsNothing);
    await tester.tap(button);
    expect(selected,earned);
    await tester.pumpWidget(const SizedBox.shrink());
    session.dispose();
  });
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
