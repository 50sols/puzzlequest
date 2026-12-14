import 'package:flutter_test/flutter_test.dart';
import 'package:puzzlequest_game/core/models.dart';

void main() {
  test('time limits are normalized for 16, 32 and larger puzzles', () {
    expect(PuzzleGameplayPolicy.durationSeconds(16), 120);
    expect(PuzzleGameplayPolicy.durationSeconds(32), 150);
    expect(PuzzleGameplayPolicy.durationSeconds(36), 240);
    expect(PuzzleGameplayPolicy.durationSeconds(64), 240);
    expect(PuzzleGameplayPolicy.durationSeconds(100), 240);
    expect(LevelSpec.fromBundle({
      'level_id':'demo','display_code':'1-1','world_id':'green_valley',
      'level_folder':'demo','selected_piece_count':16,
      'level_time_limit_seconds':360,'published_at_launch':true,
    }).limit,120);
  });

  test('rewarded stage skip targets and crown eligibility are deterministic', () {
    expect(PuzzleGameplayPolicy.skipAdsRequired(16),16);
    expect(PuzzleGameplayPolicy.skipAdsRequired(32),30);
    expect(PuzzleGameplayPolicy.skipAdsRequired(64),50);
    expect(PuzzleGameplayPolicy.hasCoinCrown(9999),isFalse);
    expect(PuzzleGameplayPolicy.hasCoinCrown(10000),isTrue);
  });
}
