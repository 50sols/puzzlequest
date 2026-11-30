import 'package:flutter_test/flutter_test.dart';
import 'package:puzzlequest_game/core/ad_policy.dart';

void main() {
  test('production AAB uses no demo units and gates requests on UMP and backend', () {
    final policy=PuzzleAdPolicy.instance;
    expect(PuzzleAdPolicy.testMode,isFalse);
    expect(PuzzleAdPolicy.productionBuildConfigured,isTrue);
    expect(policy.productionLive,isFalse);
    expect(policy.unit('banner'),isNull);
    expect(policy.unit('interstitial'),isNull);
    expect(policy.unit('rewarded'),isNull);
    expect(policy.canServe,isFalse);
  });
}
