import 'dart:convert';
import 'package:flutter/material.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:puzzlequest_game/core/api.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:shared_preferences/shared_preferences.dart';
import 'package:puzzlequest_game/core/session.dart';
import 'package:puzzlequest_game/core/models.dart';
import 'package:puzzlequest_game/core/theme.dart';
import 'package:puzzlequest_game/screens/screens.dart';
import 'package:puzzlequest_game/widgets/published_village_scene.dart';
import 'package:puzzlequest_game/widgets/home_action_buttons.dart';

void main() {
  TestWidgetsFlutterBinding.ensureInitialized();

  PuzzleSession makeSession() => PuzzleSession()
    ..worlds = [
      {'id':'green_valley','published':true},
      {'id':'snow_land','published':true},
    ]
    ..catalogData = {
      'studio_content':[
        {'id':'green-scene','kind':'village_scene','world_id':'green_valley',
          'title':{'ar':'الوادي','en':'Valley'},
          'payload':{'background_asset_id':'bundled/design/art/backgrounds/village_clean.png','objects':[]}},
        {'id':'snow-scene','kind':'village_scene','world_id':'snow_land',
          'title':{'ar':'قرية الثلج','en':'Snow Village'},
          'payload':{'background_asset_id':'bundled/design/art/worlds/snow_land.png','objects':[]}},
        {'id':'legacy-scene','kind':'village_scene',
          'title':{'ar':'القديمة','en':'Legacy'},'payload':{'objects':[]}},
      ],
      'studio_assets':{},
    };

  testWidgets('published world can be browsed when an earlier world is unpublished',
      (tester) async {
    SharedPreferences.setMockInitialValues({});
    final s=makeSession()..arabic=false;
    s.worlds=[
      {'id':'green_valley','published':false,'position':1,
        'title':{'ar':'الوادي الأخضر','en':'Green Valley'}},
      {'id':'snow_land','published':true,'position':2,
        'title':{'ar':'أرض الثلج','en':'Snow Land'}},
    ];
    // All stages temporarily locked: the *world* must still open, but the
    // server-authoritative stage UI must keep their Play buttons disabled.
    s.levels=[
      const LevelSpec(id:'snow_level_1',code:'2-1',worldId:'snow_land',
        pieceCount:16,limit:360,three:150,two:270,
        assetFolder:'',published:true,unlocked:false),
    ];
    addTearDown(s.dispose);
    await tester.pumpWidget(MaterialApp(theme:puzzleTheme(false),
      home:ScreenPage(session:s,id:3)));
    await tester.pump();
    expect(find.text('Complete all levels in the previous world'),findsNothing);
    expect(find.text('Snow Land'),findsOneWidget);
    // Worlds are now grouped as two category tiles per row. Open the
    // winter category before selecting the actual published world card.
    await tester.tap(find.byKey(const ValueKey('world-category-winter')));
    await tester.pump();
    await tester.pump(const Duration(milliseconds:550));
    final snow=find.text('Snow Land').last;
    await tester.ensureVisible(snow);
    await tester.tap(snow);
    await tester.pump();
    await tester.pump(const Duration(milliseconds:450));
    expect(s.selectedWorldId,'snow_land');
    final opened=tester.widgetList<ScreenPage>(find.byType(ScreenPage))
        .where((page)=>page.id==4).toList();
    expect(opened,hasLength(1));
    expect(opened.single.extra['world'],'snow_land');
    await tester.pumpWidget(const SizedBox.shrink());
  });

  test('Published village scenes are strictly scoped to a world', () async {
    SharedPreferences.setMockInitialValues({});
    final s=makeSession();
    addTearDown(s.dispose);
    expect(s.villagesForWorld('green_valley').map((v)=>v['id']),
      containsAll(['green-scene','legacy-scene']));
    expect(s.villagesForWorld('snow_land').map((v)=>v['id']),
      equals(['snow-scene']));
    await s.chooseVillage('snow-scene');
    expect(s.selectedVillageId,isNull);
    await s.chooseWorld('snow_land');
    expect(s.selectedWorldId,'snow_land');
    await s.chooseVillage('green-scene');
    expect(s.selectedVillageId,isNull);
    await s.chooseVillage('snow-scene');
    expect(s.selectedVillageId,'snow-scene');
    final preferences=await SharedPreferences.getInstance();
    expect(preferences.getString('puzzlequest.selected_world'),'snow_land');
    await s.chooseWorld('green_valley');
    expect(s.selectedVillageId,isNull);
  });

  testWidgets('Home displays Snow Land village only when Snow Land selected',
      (tester) async {
    SharedPreferences.setMockInitialValues({});
    final s=makeSession();
    addTearDown(s.dispose);
    await s.chooseWorld('snow_land');
    await tester.pumpWidget(MaterialApp(theme:puzzleTheme(true),
      home:ScreenPage(session:s,id:2)));
    await tester.pump();
    final widget=tester.widget<PublishedVillageScene>(
      find.byType(PublishedVillageScene));
    expect(widget.scene['id'],'snow-scene');
    expect(widget.scenes.map((e)=>e['id']),equals(['snow-scene']));
    expect(widget.showSceneSelector,isFalse);
    expect(find.byType(DropdownButton<String>),findsNothing);
    expect(find.text('أرض الثلج'),findsOneWidget);
    expect(find.byKey(const ValueKey('home-world-carousel')),findsOneWidget);
    expect(find.byKey(const ValueKey('home-world-progress-percent')),findsOneWidget);
    await tester.pumpWidget(const SizedBox.shrink());
  });

  testWidgets('Swiping home changes the picture and selected published world',
      (tester) async {
    SharedPreferences.setMockInitialValues({});
    final s=makeSession()..arabic=false;
    addTearDown(s.dispose);
    await tester.pumpWidget(MaterialApp(theme:puzzleTheme(false),
      home:ScreenPage(session:s,id:2)));
    await tester.pump();
    expect(s.selectedWorldId,'green_valley');
    expect(find.text('Green Valley'),findsOneWidget);
    await tester.fling(find.byKey(const ValueKey('home-world-carousel')),
      const Offset(-650,0),1500);
    await tester.pump(const Duration(milliseconds:500));
    await tester.pump();
    expect(s.selectedWorldId,'snow_land');
    expect(find.text('Snow Land'),findsOneWidget);
    await tester.pumpWidget(const SizedBox.shrink());
  });

  testWidgets('home Play opens current world stage grid, not Worlds hub',
      (tester) async {
    SharedPreferences.setMockInitialValues({});
    final s=makeSession()..arabic=false;
    addTearDown(s.dispose);
    await s.chooseWorld('snow_land');
    await tester.pumpWidget(MaterialApp(theme:puzzleTheme(false),
      home:ScreenPage(session:s,id:2)));
    await tester.pump();
    final play=find.byWidgetPredicate((widget)=>
      widget is HomePlayButton && widget.label=='Play');
    expect(play,findsOneWidget);
    await tester.tap(play);
    await tester.pump();
    await tester.pump(const Duration(milliseconds:450));
    final pages=tester.widgetList<ScreenPage>(find.byType(ScreenPage)).toList();
    expect(pages.where((page)=>page.id==4),hasLength(1));
    expect(pages.where((page)=>page.id==3),isEmpty);
    expect(pages.singleWhere((page)=>page.id==4).extra['world'],'snow_land');
    await tester.pumpWidget(const SizedBox.shrink());
  });

  testWidgets('tapping a published world picture opens that world stages',
      (tester) async {
    SharedPreferences.setMockInitialValues({});
    final s=makeSession()..arabic=false;
    addTearDown(s.dispose);
    await tester.pumpWidget(MaterialApp(theme:puzzleTheme(false),
      home:ScreenPage(session:s,id:2)));
    await tester.pump();
    await tester.tap(find.byKey(const ValueKey('home-open-world-green_valley')));
    await tester.pump();
    await tester.pump(const Duration(milliseconds:450));
    // Assert route + world argument, not the placeholder text shown only when
    // the mock catalogue has zero published stage artwork.
    final stageRoutes=tester.widgetList<ScreenPage>(find.byType(ScreenPage))
        .where((page)=>page.id==4).toList();
    expect(stageRoutes,hasLength(1));
    expect(stageRoutes.single.extra['world'],'green_valley');
    await tester.pumpWidget(const SizedBox.shrink());
  });

  testWidgets('Missing Snow Land scene shows its map, never the Green Valley village',
      (tester) async {
    SharedPreferences.setMockInitialValues({});
    final s=makeSession();
    s.catalogData['studio_content']=[
      {'id':'green-scene','kind':'village_scene','world_id':'green_valley',
        'title':{'ar':'الوادي','en':'Valley'},
        'payload':{'background_asset_id':'bundled/design/art/backgrounds/village_clean.png','objects':[]}},
    ];
    addTearDown(s.dispose);
    await s.chooseWorld('snow_land');
    await tester.pumpWidget(MaterialApp(theme:puzzleTheme(true),
      home:ScreenPage(session:s,id:2)));
    await tester.pump();
    expect(find.byType(PublishedVillageScene),findsNothing);
    expect(find.byKey(const ValueKey('village-world-map-snow_land')),findsOneWidget);
    expect(find.text('خريطة ترميم هذا العالم لم تُنشر بعد'),findsNothing);
    expect(find.byType(PublishedVillageScene),findsNothing);
    await tester.pumpWidget(const SizedBox.shrink());
  });
  test('A new world from a freshly published API catalog needs no bundled asset',
      () async {
    SharedPreferences.setMockInitialValues({});
    final onlineCatalog={
      'schema_version':1,
      'levels':[{
        'id':'green_valley_house_001','world_id':'green_valley',
        'display_code':'1-1','piece_count':16,
        'level_time_limit_seconds':360,'three_star_seconds':150,
        'two_star_seconds':270,'unlocked':true,
      }],
      'worlds':[
        {'id':'green_valley','published':true,'position':1},
        {'id':'aurora_realm','published':true,'position':2,
          'title':{'ar':'عالم الشفق','en':'Aurora Realm'}},
      ],
      'studio_content':[
        {'id':'aurora-art','kind':'world_art','world_id':'aurora_realm',
          'payload':{'background_asset_id':'server-aurora-background',
            'cover_asset_id':'server-aurora-cover'}},
        {'id':'aurora-village','kind':'village_scene','world_id':'aurora_realm',
          'title':{'ar':'قلعة الشفق','en':'Aurora Castle'},
          'payload':{'background_asset_id':'server-village','objects':[]}},
      ],
      'studio_assets':{
        'server-village':{
          'url':'https://puzzlequest.50sols.com/studio-media/village.png',
          'sha256':List.filled(64,'a').join()
        },
      },
    };
    final client=ApiClient(client:MockClient((request) async {
      expect(request.url.path,endsWith('/api/v1/catalog'));
      return http.Response(jsonEncode({'catalog':onlineCatalog}),200,
        headers:{'content-type':'application/json'});
    }));
    final s=PuzzleSession(client:client)..api.token='test-session';
    addTearDown(s.dispose);
    await s.refreshCatalog();
    expect(s.worlds.any((world)=>world['id']=='aurora_realm'),isTrue);
    await s.chooseWorld('aurora_realm');
    expect(s.selectedWorldId,'aurora_realm');
    expect(s.villagesForWorld('aurora_realm').single['id'],'aurora-village');
    expect(s.publishedStudioAssets.containsKey('server-village'),isTrue);
    expect((await SharedPreferences.getInstance())
      .getString('puzzlequest.selected_world'),'aurora_realm');
  });

  testWidgets('A published village revision changes on the running Home screen',
      (tester) async {
    SharedPreferences.setMockInitialValues({});
    final s=makeSession();
    addTearDown(s.dispose);
    await s.chooseWorld('snow_land');
    await tester.pumpWidget(MaterialApp(theme:puzzleTheme(true),
      home:ScreenPage(session:s,id:2)));
    await tester.pump();
    expect(tester.widget<PublishedVillageScene>(
      find.byType(PublishedVillageScene)).scene['id'],'snow-scene');

    // Simulate Laravel's next published catalog snapshot, not a client update.
    s.catalogData['studio_content']=[
      {'id':'snow-village-v2','kind':'village_scene','world_id':'snow_land',
        'title':{'ar':'قرية الثلج الجديدة','en':'New Snow Village'},
        'payload':{'background_asset_id':'new-server-photo','objects':[]}},
    ];
    s.catalogEpoch++;
    s.notifyListeners();
    await tester.pump();
    expect(tester.widget<PublishedVillageScene>(
      find.byType(PublishedVillageScene)).scene['id'],'snow-village-v2');
    await tester.pumpWidget(const SizedBox.shrink());
  });

  testWidgets('Unknown worlds do not show the Green Valley backdrop on error',
      (tester) async {
    const scene={
      'id':'aurora-scene','world_id':'aurora_realm','kind':'village_scene',
      'title':{'ar':'عالم الشفق','en':'Aurora Realm'},
      'payload':{'background_asset_id':'server-image-not-available',
        'objects':[]},
    };
    await tester.pumpWidget(MaterialApp(home:Scaffold(
      body:SizedBox(width:360,height:300,child:PublishedVillageScene(
        scene:scene,scenes:const [scene],assets:const {},buildings:const [],
        onSelect:(_){},onBuildingTap:(_){},
      )),
    )));
    expect(find.byIcon(Icons.landscape_rounded),findsOneWidget);
  });
}
