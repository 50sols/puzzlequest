import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:puzzlequest_game/core/models.dart';
import 'package:puzzlequest_game/core/session.dart';
import 'package:puzzlequest_game/screens/screens.dart';

LevelSpec stage(String id,{String world='green_valley',bool unlocked=true,bool published=true}) =>
  LevelSpec(id:id,code:id,worldId:world,pieceCount:16,limit:120,
    three:65,two:95,assetFolder:'green_valley_house_001',
    published:published,unlocked:unlocked);

void main(){
  test('next stage is the immediate unlocked published stage in this world',(){
    final first=stage('1');
    final otherWorld=stage('foreign',world:'snow_land');
    final second=stage('2');
    final third=stage('3');
    final levels=[first,otherWorld,second,third];
    expect(nextPlayableStageInWorld(levels,first)?.id,'2');
    expect(nextPlayableStageInWorld(levels,second)?.id,'3');
    expect(nextPlayableStageInWorld(levels,third),isNull);
    expect(nextPlayableStageInWorld([first,stage('2',unlocked:false),third],first),isNull);
    expect(nextPlayableStageInWorld([first,stage('2',published:false),third],first),isNull);
    expect(nextPlayableStageInWorld([second,third],first),isNull);
  });

  testWidgets('completed stage header shows next arrow and opens the next level',
    (tester) async {
    final session=PuzzleSession()..offline=true..arabic=false;
    session.levels=[stage('one'),stage('two')];
    await tester.pumpWidget(MaterialApp(home:ScreenPage(session:session,id:7,
      extra:{'level':'one','result':{'rating':1,'coins_awarded':0}})));
    final arrow=find.byKey(const ValueKey('completed-header-next-stage'));
    expect(arrow,findsOneWidget);
    expect(find.descendant(of:arrow,matching:find.byIcon(Icons.arrow_forward_rounded)),findsOneWidget);
    await tester.tap(arrow);
    await tester.pump();
    await tester.pump(const Duration(milliseconds:350));
    expect(find.byWidgetPredicate((widget)=>widget is ScreenPage &&
      widget.id==6 && widget.extra['level']=='two'),findsOneWidget);
    await tester.pumpWidget(const SizedBox());
    session.dispose();
  });
}
