import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:shared_preferences/shared_preferences.dart';
import 'package:puzzlequest_game/core/session.dart';
import 'package:puzzlequest_game/core/theme.dart';
import 'package:puzzlequest_game/screens/screens.dart';
import 'package:puzzlequest_game/widgets/published_village_scene.dart';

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
    expect(find.text('رمّم عالمك'),findsOneWidget);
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
    expect(find.text('خريطة ترميم هذا العالم لم تُنشر بعد'),findsOneWidget);
    await tester.pumpWidget(const SizedBox.shrink());
  });
}
