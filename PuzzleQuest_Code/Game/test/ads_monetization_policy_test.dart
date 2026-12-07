import 'package:flutter_test/flutter_test.dart';
import 'package:puzzlequest_game/core/ad_policy.dart';

void main(){
  test('QA monetization is test-only, with policy defaults',(){
    final policy=PuzzleAdPolicy.instance;
    expect(PuzzleAdPolicy.testMode,isTrue);
    expect(policy.productionLive,isFalse);
    expect(policy.minMinutes,8);
    expect(policy.minLevels,3);
    expect(policy.maxThirtyMinutes,3);
    // Headless Flutter test runners cannot request mobile ads.
    expect(policy.canServe && !PuzzleAdPolicy.testMode,isFalse);
  });
}
