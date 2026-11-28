import 'dart:io';
import 'dart:convert';
import 'package:crypto/crypto.dart';
import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:puzzlequest_game/core/studio_artwork.dart';
import 'package:puzzlequest_game/widgets/published_village_scene.dart';

void main() {
  test('Studio art is downloaded once, SHA checked, then available offline', () async {
    final directory=await Directory.systemTemp.createTemp('pq-studio-cache-');
    addTearDown(() async => directory.delete(recursive:true));
    final image=utf8.encode('example-image-byte-payload');
    final digest=sha256.convert(image).toString();
    var requests=0, online=true;
    final httpClient=MockClient((request) async {
      requests++;
      if(!online)throw const SocketException('offline');
      return http.Response.bytes(image,200,headers:{'content-type':'image/png'});
    });
    final store=StudioArtworkStore(client:httpClient,cacheRoot:directory);
    addTearDown(store.dispose);
    final entry={'url':'https://puzzlequest.50sols.com/studio-media/fixture.png','sha256':digest};
    final initial=await store.fileFor(entry);
    expect(initial,isNotNull);
    expect(await initial!.readAsBytes(),image);
    online=false;
    final cached=await store.fileFor(entry);
    expect(cached,isNotNull);
    expect(requests,1);
    expect(await cached!.readAsBytes(),image);
    final bad=await store.fileFor({...entry,'sha256':List.filled(64,'0').join()});
    expect(bad,isNull);
    expect(requests,2);
    expect(await store.fileFor({...entry,'url':'https://evil.invalid/photo.png'}),isNull);
    expect(await store.fileFor({...entry,'url':'http://evil.invalid/photo.png'}),isNull);
  });

  testWidgets('Published villages render placed building images and change selection',
      (tester) async {
    final first={
      'id':'village-east','kind':'village_scene',
      'title':{'ar':'قرية الشرق','en':'East Village'},
      'payload':{
        'background_asset_id':'bundled/design/art/backgrounds/village_clean.png',
        'objects':[{
          'id':'cottage_1',
          'asset_id':'bundled/design/art/buildings/stages/cottage_stage_0.png',
          'building_id':'cottage','x':0.25,'y':0.65,'scale':1,'z':2,'stage':1,
        }],
      },
    };
    final second={
      'id':'village-west','kind':'village_scene',
      'title':{'ar':'قرية الغرب','en':'West Village'},
      'payload':{
        'background_asset_id':'bundled/design/art/backgrounds/village_clean.png',
        'objects':[{
          'id':'mill_1',
          'asset_id':'bundled/design/art/buildings/stages/windmill_stage_0.png',
          'building_id':'windmill','x':0.75,'y':0.25,'scale':1.3,'z':3,'stage':2,
        }],
      },
    };
    String? selection,building;
    await tester.pumpWidget(MaterialApp(home:Scaffold(
      body:SizedBox(height:500,width:420,child:PublishedVillageScene(
        scene:first,scenes:[first,second],assets:const {},buildings:const [
          {'id':'cottage','stage':3},{'id':'windmill','stage':1},
        ],
        onSelect:(id)=>selection=id,
        onBuildingTap:(id)=>building=id,
      )),
    )));
    expect(find.text('قرية الشرق'),findsOneWidget);
    expect(find.byType(DropdownButton<String>),findsOneWidget);
    await tester.tap(find.byType(DropdownButton<String>));
    await tester.pumpAndSettle();
    await tester.tap(find.text('قرية الغرب').last);
    expect(selection,'village-west');
    // Unmount the previous Navigator/Dropdown overlay completely before
    // testing a tap on the new scene's building (not on an old route barrier).
    await tester.pumpWidget(const SizedBox.shrink());
    await tester.pumpAndSettle();
    await tester.pumpWidget(MaterialApp(home:Scaffold(
      body:SizedBox(height:500,width:420,child:PublishedVillageScene(
        scene:second,scenes:[first,second],assets:const {},buildings:const [
          {'id':'cottage','stage':3},{'id':'windmill','stage':1},
        ],
        onSelect:(id)=>selection=id,onBuildingTap:(id)=>building=id,
      )),
    )));
    await tester.pumpAndSettle();
    expect(tester.widget<DropdownButton<String>>(
      find.byType(DropdownButton<String>)).value,'village-west');
    // Economy upgrades remain controlled by the original building ID.
    final buildingTap=find.byKey(const ValueKey('village-building-mill_1'));
    expect(buildingTap,findsOneWidget);
    await tester.tap(buildingTap);
    await tester.pump();
    expect(building,'windmill');
  });
}
