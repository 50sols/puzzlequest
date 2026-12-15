import 'dart:async';
import 'dart:io';
import 'dart:convert';
import 'package:crypto/crypto.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:shared_preferences/shared_preferences.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:puzzlequest_game/core/content.dart';
import 'package:puzzlequest_game/core/models.dart';
import 'package:puzzlequest_game/core/world_downloads.dart';

const revision='aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa-bbbbbbbbbbbb';
LevelSpec sample(String id,{bool published=true, bool valid=true}){
  final master=utf8.encode('master');
  final piece=utf8.encode('piece');
  return LevelSpec(id:id,code:'8-1',worldId:'animals',assetFolder:'',
    pieceCount:1,limit:600,three:180,two:360,published:published,unlocked:false,
    revision:revision,
    remoteManifest:{
      'board_size_px':[960,960],
      'snap_threshold_board_px':12,
      'pieces':[{
        'id':'piece_000','image_path':'1_pieces/piece_000.png',
        'target_rect_px':[0,0,20,20],'snap_anchor_px':[10,10],
      }],
    },
    assets:{
      'master.png':{'url':'https://puzzlequest.50sols.com/content/$id/$revision/master.png',
        'sha256':sha256.convert(master).toString()},
      '1_pieces/piece_000.png':{
        'url':'https://puzzlequest.50sols.com/content/$id/$revision/1_pieces/piece_000.png',
        'sha256':valid?sha256.convert(piece).toString():
          sha256.convert(utf8.encode('other')).toString()},
    },
  );
}
void main(){
  TestWidgetsFlutterBinding.ensureInitialized();
  test('preloads locked published stage from verified bytes without unlocking it',()async{
    final dir=await Directory.systemTemp.createTemp('pq-world-cache-');
    addTearDown(()=>dir.delete(recursive:true));
    var requests=0;
    final store=ContentStore(cacheRoot:dir,client:MockClient((req)async{
      requests++;
      return http.Response.bytes(req.url.path.endsWith('master.png')
        ?utf8.encode('master'):utf8.encode('piece'),200);
    }));
    final downloads=WorldContentDownloads(store:store);
    addTearDown(downloads.dispose);
    final first=sample('animal_one');
    await downloads.start('animals',[first,sample('unpublished',published:false)]);
    expect(first.unlocked,isFalse);
    expect(downloads.stateFor('animals').finished,isTrue);
    expect(downloads.stateFor('animals').percent,100);
    expect(requests,2);
    // A second explicit download request gets cache hits, not another network fetch.
    await downloads.start('animals',[first]);
    expect(requests,2);
  });
  test('backgrounded download starts no additional asset until foreground',()async{
    final dir=await Directory.systemTemp.createTemp('pq-paused-transfer-');
    addTearDown(()=>dir.delete(recursive:true));
    final entered=Completer<void>(),gate=Completer<http.Response>();
    var requests=0;
    final downloads=WorldContentDownloads(store:ContentStore(cacheRoot:dir,
      client:MockClient((req)async{
        requests++;
        if(requests==1){entered.complete();return gate.future;}
        return http.Response.bytes(utf8.encode('piece'),200);
      })));
    addTearDown(downloads.dispose);
    final running=downloads.start('animals',[sample('animal_one')]);
    await entered.future;
    downloads.setForeground(false);
    gate.complete(http.Response.bytes(utf8.encode('master'),200));
    // The active transfer can publish verified bytes, but the next transfer
    // is suspended, without a timer or a retry loop.
    for(var i=0;i<100&&downloads.stateFor('animals').done==0;i++){
      await Future<void>.delayed(const Duration(milliseconds:10));
    }
    expect(downloads.stateFor('animals').done,1);
    expect(requests,1);
    expect(downloads.stateFor('animals').finished,isFalse);
    downloads.setForeground(true);
    await running;
    expect(requests,2);
    expect(downloads.stateFor('animals').finished,isTrue);
  });
  test('account switch during a transfer never publishes old progress',()async{
    SharedPreferences.setMockInitialValues({});
    final dir=await Directory.systemTemp.createTemp('pq-owner-transfer-');
    addTearDown(()=>dir.delete(recursive:true));
    final entered=Completer<void>(),gate=Completer<http.Response>();
    var requests=0;
    final downloads=WorldContentDownloads(store:ContentStore(cacheRoot:dir,
      client:MockClient((req)async{requests++;entered.complete();return gate.future;})));
    addTearDown(downloads.dispose);
    final stages=[sample('animal_one')];
    await downloads.restore('player-one',stages);
    final running=downloads.start('animals',stages);
    await entered.future;
    await downloads.restore('player-two',stages);
    gate.complete(http.Response.bytes(utf8.encode('master'),200));
    await running;
    expect(requests,1);
    expect(downloads.stateFor('animals').running,isFalse);
    expect(downloads.stateFor('animals').finished,isFalse);
    final prefs=await SharedPreferences.getInstance();
    expect(prefs.getKeys().where((k)=>k.startsWith('pq.offline_pack.')),isEmpty);
  });
  test('checksum mismatch never reports completed or 100%',()async{
    final dir=await Directory.systemTemp.createTemp('pq-world-cache-');
    addTearDown(()=>dir.delete(recursive:true));
    final store=ContentStore(cacheRoot:dir,client:MockClient((req)async=>
      http.Response.bytes(req.url.path.endsWith('master.png')
        ?utf8.encode('master'):utf8.encode('piece'),200)));
    final downloads=WorldContentDownloads(store:store);
    addTearDown(downloads.dispose);
    await downloads.start('animals',[sample('animal_two',valid:false)]);
    expect(downloads.stateFor('animals').error,'download_failed');
    expect(downloads.stateFor('animals').finished,isFalse);
    expect(downloads.stateFor('animals').percent,lessThan(100));
  });
  test('warm-all downloads every published stage once, then reuses cache',()async{
    final dir=await Directory.systemTemp.createTemp('pq-all-levels-');
    addTearDown(()=>dir.delete(recursive:true));
    var requests=0;
    final store=ContentStore(cacheRoot:dir,client:MockClient((req)async{
      requests++;
      return http.Response.bytes(req.url.path.endsWith('master.png')
        ?utf8.encode('master'):utf8.encode('piece'),200);
    }));
    final prefetch=WorldContentDownloads(store:store);
    addTearDown(prefetch.dispose);
    final stages=[sample('animal_one'),sample('animal_two'),
      sample('unpublished',published:false)];
    // Print individual checkpoints so CI surfaces network vs. queue deadlocks.
    // Avoid waiting for Flutter's generic 30-second test timeout.
    await prefetch.startAll(stages).timeout(const Duration(seconds:8),
      onTimeout:()=>throw StateError('startAll first run timed out; requests=$requests, state=${prefetch.stateFor('__all__').done}/${prefetch.stateFor('__all__').total}'));
    expect(prefetch.stateFor('__all__').finished,isTrue);
    expect(prefetch.stateFor('__all__').percent,100);
    expect(requests,2,reason:'identical verified SHA-256 assets are downloaded once across stages');
    await prefetch.startAll(stages).timeout(const Duration(seconds:8),
      onTimeout:()=>throw StateError('startAll same catalog retry timed out'));
    expect(requests,2,reason:'identical verified SHA-256 assets are downloaded once across stages');
    // Process recreation uses the same immutable verified files.
    final another=WorldContentDownloads(store:ContentStore(cacheRoot:dir,
      client:MockClient((req)async{
        requests++;
        return http.Response.bytes(req.url.path.endsWith('master.png')
          ?utf8.encode('master'):utf8.encode('piece'),200);
      })));
    addTearDown(another.dispose);
    await another.startAll(stages).timeout(const Duration(seconds:8),
      onTimeout:()=>throw StateError('startAll after fresh session timed out; requests=$requests'));
    expect(requests,2,reason:'identical verified SHA-256 assets are downloaded once across stages');
    expect(stages.last.unlocked,isFalse);
  });


  test('cold restore verifies saved pack locally and rejects missing or damaged bytes',()async{
    SharedPreferences.setMockInitialValues({});
    final dir=await Directory.systemTemp.createTemp('pq-restore-pack-');
    addTearDown(()=>dir.delete(recursive:true));
    var requests=0;
    ContentStore store()=>ContentStore(cacheRoot:dir,client:MockClient((req)async{
      requests++;
      return http.Response.bytes(req.url.path.endsWith('master.png')?utf8.encode('master'):utf8.encode('piece'),200);
    }));
    final stages=[sample('animal_one')];
    final first=WorldContentDownloads(store:store());
    await first.restore('player-one',stages);
    await first.start('animals',stages);
    expect(first.stateFor('animals').finished,isTrue);
    first.dispose();
    final second=WorldContentDownloads(store:store());
    await second.restore('player-one',stages);
    expect(second.stateFor('animals').finished,isTrue);
    expect(requests,2);
    second.dispose();
    final blob=File('${dir.path}/puzzlequest_content_blobs/${sha256.convert(utf8.encode('piece'))}');
    await blob.writeAsString('corrupt');
    final third=WorldContentDownloads(store:store());
    addTearDown(third.dispose);
    await third.restore('player-one',stages);
    expect(third.stateFor('animals').finished,isFalse);
    expect(third.stateFor('animals').error,'pack_incomplete');
    expect(requests,2,reason:'verification must be cache-only');
    await third.restore('player-two',stages);
    expect(third.stateFor('animals').finished,isFalse);
  });
}
