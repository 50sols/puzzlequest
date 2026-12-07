import 'package:flutter_test/flutter_test.dart';
import 'package:puzzlequest_game/core/models.dart';
import 'package:puzzlequest_game/widgets/world_progress.dart';

LevelSpec level(String id,String world,{bool published=true})=>LevelSpec(
  id:id,code:'1-1',worldId:world,assetFolder:'',pieceCount:16,
  limit:600,three:180,two:360,published:published,unlocked:true);
void main(){
  test('World picture brightness scales with confirmed completion only',(){
    final levels=[
      level('a','green_valley'),level('b','green_valley'),
      level('c','snow_land'),level('d','snow_land'),
      level('draft','snow_land',published:false),
    ];
    final zero=WorldProgress.forWorld(levels,'snow_land',{},confirmed:true);
    final half=WorldProgress.forWorld(levels,'snow_land',{'c','draft','a'},confirmed:true);
    final full=WorldProgress.forWorld(levels,'snow_land',{'c','d'},confirmed:true);
    final stale=WorldProgress.forWorld(levels,'snow_land',{'c','d'},confirmed:false);
    expect([zero.percent,half.percent,full.percent],[0,50,100]);
    expect([zero.illuminatedFraction,half.illuminatedFraction,full.illuminatedFraction,stale.illuminatedFraction],[0,.5,1,0]);
    expect(zero.illumination,lessThan(half.illumination));
    expect(half.illumination,lessThan(full.illumination));
    expect(full.illumination,1);
    expect(stale.illumination,zero.illumination);
    expect(WorldProgress.forWorld(levels,'unknown',{'a'},confirmed:true).percent,0);
  });
}
