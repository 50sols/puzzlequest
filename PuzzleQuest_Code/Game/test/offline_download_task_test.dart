import 'package:flutter_test/flutter_test.dart';
import 'package:puzzlequest_game/core/offline_download_task.dart';

void main(){
  test('34/35 signed views keep the offline download button dimmed',(){
    final task=OfflineDownloadTask.fromServer({
      'challenge_id':'a','world_id':'green_valley',
      'verified':34,'required':35,'ready':false});
    expect(task.ready,false);
    expect(task.verified,34);
  });
  test('35/35 signed views unlock the button exactly once',(){
    final task=OfflineDownloadTask.fromServer({
      'challenge_id':'a','world_id':'green_valley',
      'verified':35,'required':35,'ready':true});
    expect(task.ready,true);
    final afterConsumption=OfflineDownloadTask.fromServer({
      'challenge_id':'b','world_id':'green_valley',
      'verified':0,'required':35,'ready':false});
    expect(afterConsumption.ready,false);
    expect(afterConsumption.verified,0);
  });
  test('untrusted ready flag without 35 approvals cannot unlock',(){
    expect(OfflineDownloadTask.fromServer({
      'challenge_id':'a','world_id':'green_valley',
      'verified':12,'required':35,'ready':true}).ready,false);
  });
}
