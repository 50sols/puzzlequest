import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:puzzlequest_game/widgets/puzzle_board_guides.dart';

void main(){
  testWidgets('Board guides match 16/36/64/100 stages',(tester)async{
    for(final count in [16,36,64,100]){
      await tester.pumpWidget(MaterialApp(home:Scaffold(body:SizedBox(
        width:250,height:250,
        child:CustomPaint(painter:PuzzleBoardGuides(pieceCount:count))))));
      final painter=tester.widget<CustomPaint>(find.byWidgetPredicate(
        (widget)=>widget is CustomPaint && widget.painter is PuzzleBoardGuides));
      expect((painter.painter as PuzzleBoardGuides).columns,
        switch(count){16=>4,36=>6,64=>8,_=>10});
      expect(tester.takeException(),isNull);
    }
  });
}
