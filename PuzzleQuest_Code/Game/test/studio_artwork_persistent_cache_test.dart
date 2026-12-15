import 'dart:io';
import 'package:crypto/crypto.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/testing.dart';
import 'package:http/http.dart' as http;
import 'package:puzzlequest_game/core/studio_artwork.dart';

void main() {
  test('Published unchanged artwork uses verified persistent local file after restarts',() async {
    final dir=await Directory.systemTemp.createTemp('pq-artwork-cache-');
    final bytes=List<int>.generate(512,(i)=>i%251);
    final digest=sha256.convert(bytes).toString();
    var calls=0;
    final client=MockClient((request)async{
      calls++;
      return http.Response.bytes(bytes,200);
    });
    final entry=<String,dynamic>{
      'url':'https://puzzlequest.50sols.com/studio-media/12345678-1234-1234-1234-123456789012.png',
      'sha256':digest,
    };
    try{
      final store=StudioArtworkStore(client:client,cacheRoot:dir);
      expect(await store.fileFor(entry),isNotNull);
      expect(await store.fileFor(entry),isNotNull);
      expect(calls,1);
      store.dispose();
      // A fresh widget/session still uses the same on-disk verified digest.
      final restarted=StudioArtworkStore(client:client,cacheRoot:dir);
      expect(await restarted.fileFor(entry),isNotNull);
      expect(calls,1);
      restarted.dispose();
    }finally{await dir.delete(recursive:true);}
  });
  test('same-session damaged artwork is repaired instead of trusted by digest name',()async{
    final dir=await Directory.systemTemp.createTemp('pq-artwork-damaged-');
    addTearDown(()=>dir.delete(recursive:true));
    final bytes=List<int>.filled(32,7);
    final digest=sha256.convert(bytes).toString();
    var calls=0;
    final store=StudioArtworkStore(cacheRoot:dir,client:MockClient((request)async{
      calls++;return http.Response.bytes(bytes,200);
    }));
    addTearDown(store.dispose);
    final entry={'url':'https://puzzlequest.50sols.com/studio-media/asset.png','sha256':digest};
    final first=await store.fileFor(entry);
    expect(first,isNotNull);
    await first!.writeAsString('damaged');
    final repaired=await store.fileFor(entry);
    expect(await repaired!.readAsBytes(),bytes);
    expect(calls,2);
  });
  test('Revised artwork digest downloads another file and never serves stale bytes',() async {
    final dir=await Directory.systemTemp.createTemp('pq-artwork-revision-');
    var calls=0;
    final client=MockClient((request) async {
      calls++;
      return http.Response.bytes(List<int>.filled(20,calls),200);
    });
    final entry={'url':'https://puzzlequest.50sols.com/studio-media/12345678-1234-1234-1234-123456789012.png',
      'sha256':sha256.convert(List<int>.filled(20,1)).toString()};
    try{
      final store=StudioArtworkStore(client:client,cacheRoot:dir);
      expect(await store.fileFor(entry),isNotNull);
      entry['sha256']=sha256.convert(List<int>.filled(20,2)).toString();
      expect(await store.fileFor(entry),isNotNull);
      expect(calls,2);
      store.dispose();
    }finally{await dir.delete(recursive:true);}
  });
}
