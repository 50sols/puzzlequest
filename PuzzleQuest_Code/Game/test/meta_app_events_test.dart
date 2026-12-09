import 'package:flutter_test/flutter_test.dart';
import 'package:puzzlequest_game/core/meta_app_events.dart';

void main(){
  test('server-confirmed stage event sends no player data',(){
    final data=MetaAppEvents.levelPayload(
      worldId:'green_valley',levelCode:'1-6',stars:3);
    expect(data,{'world_id':'green_valley','level_code':'1-6','stars':3});
    expect(data!.containsKey('user_id'),isFalse);
    expect(data.containsKey('wallet'),isFalse);
  });
  test('invalid level or unfinished stage is not reported',(){
    expect(MetaAppEvents.levelPayload(
      worldId:'green_valley',levelCode:'1-6',stars:0),isNull);
    expect(MetaAppEvents.levelPayload(
      worldId:'user@example.com',levelCode:'1-6',stars:2),isNull);
    expect(MetaAppEvents.levelPayload(
      worldId:'green_valley',levelCode:'1-6',stars:4),isNull);
  });
}
