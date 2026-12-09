import 'package:flutter_test/flutter_test.dart';
import 'package:puzzlequest_game/screens/screens.dart';

void main(){
  test('only eligible first clears offer bonus, independent of ad inventory',(){
    final completed={'coins_awarded':500,'bonus_coins_claimed':false};
    expect(shouldOfferStageBonus(completed,
      alreadyClaimed:false,authenticated:true,offline:false),isTrue);
    expect(shouldOfferStageBonus(completed,
      alreadyClaimed:true,authenticated:true,offline:false),isFalse);
    expect(shouldOfferStageBonus({...completed,'bonus_coins_claimed':true},
      alreadyClaimed:false,authenticated:true,offline:false),isFalse);
    expect(shouldOfferStageBonus({...completed,'coins_awarded':0},
      alreadyClaimed:false,authenticated:true,offline:false),isFalse);
    expect(shouldOfferStageBonus(completed,
      alreadyClaimed:false,authenticated:true,offline:true),isFalse);
    expect(shouldOfferStageBonus(completed,
      alreadyClaimed:false,authenticated:false,offline:false),isFalse);
  });
}
