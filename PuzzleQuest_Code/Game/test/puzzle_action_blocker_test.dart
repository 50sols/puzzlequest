import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:puzzlequest_game/widgets/puzzle_action_blocker.dart';

void main(){
  testWidgets('blocking loader prevents duplicate taps and unlocks afterwards',
    (tester)async{
      var taps=0;
      Widget page(bool busy)=>MaterialApp(home:PuzzleActionBlocker(
        busy:busy,label:'Opening stages...',
        child:Scaffold(body:Center(child:TextButton(
          onPressed:()=>taps++,child:const Text('Play')))),
      ));
      await tester.pumpWidget(page(true));
      expect(find.byType(CircularProgressIndicator),findsOneWidget);
      expect(find.text('Opening stages...'),findsOneWidget);
      await tester.tap(find.text('Play'),warnIfMissed:false);
      expect(taps,0);
      await tester.pumpWidget(page(false));
      expect(find.byType(CircularProgressIndicator),findsNothing);
      await tester.tap(find.text('Play'));
      expect(taps,1);
    });
}
