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
  test('remote goal changes both digits and the unlock threshold without new art',(){
    final pending=OfflineDownloadTask.fromServer({
      'challenge_id':'x','world_id':'green_valley',
      'verified':35,'required':50,'ready':true});
    expect(pending.verified,35);
    expect(pending.required,50);
    expect(pending.ready,false);
    final ready=OfflineDownloadTask.fromServer({
      'challenge_id':'x','world_id':'green_valley',
      'verified':50,'required':50,'ready':true});
    expect(ready.required,50);
    expect(ready.verified,50);
    expect(ready.ready,true);
  });
  test('legacy response without required uses 35 for backwards compatibility',(){
    final task=OfflineDownloadTask.fromServer({
      'challenge_id':'a','world_id':'green_valley','verified':0,'ready':false});
    expect(task.required,35);
  });
}
