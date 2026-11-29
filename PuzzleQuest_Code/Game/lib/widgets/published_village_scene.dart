import 'dart:io';
import 'dart:math' as math;
import 'package:flutter/material.dart';
import '../core/models.dart';
import '../core/studio_artwork.dart';

/// Reads only the published village_scene snapshot from the server catalog.
/// All scene positions and images are presentation data: upgrades and rewards
/// are still authorized separately by the game's existing endpoints.
class PublishedVillageScene extends StatefulWidget {
  const PublishedVillageScene({
    super.key,
    required this.scene,
    required this.scenes,
    required this.assets,
    required this.buildings,
    required this.onSelect,
    required this.onBuildingTap,
    this.restoration=const {},
    this.onRestore,
    this.artworkStore,
    this.worldBackgroundAssetId,
  });

  final Map<String,dynamic> scene;
  final List<Map<String,dynamic>> scenes;
  final Map<String,dynamic> assets;
  final List<dynamic> buildings;
  final ValueChanged<String> onSelect;
  final ValueChanged<String> onBuildingTap;
  /// Server-confirmed: completed level -> ready -> player-confirmed restored.
  final Map<String,dynamic> restoration;
  final ValueChanged<String>? onRestore;
  final StudioArtworkStore? artworkStore;
  /// Published world backdrop used if a new village has no own picture.
  final String? worldBackgroundAssetId;

  @override State<PublishedVillageScene> createState() => _PublishedVillageSceneState();
}

class _PublishedVillageSceneState extends State<PublishedVillageScene> {
  late final StudioArtworkStore _store = widget.artworkStore ?? StudioArtworkStore();
  final Map<String, Future<File?>> _loading={};

  @override void didUpdateWidget(covariant PublishedVillageScene oldWidget) {
    super.didUpdateWidget(oldWidget);
    if(oldWidget.assets!=widget.assets) _loading.clear();
  }

  @override void dispose() {
    if(widget.artworkStore==null) _store.dispose();
    super.dispose();
  }

  String _title(Map<String,dynamic> item) {
    final localized=obj(item['title']);
    return '${localized['ar']??localized['en']??item['slug']??''}';
  }

  Widget _art(String? id, {required Widget fallback, BoxFit fit=BoxFit.contain}) {
    if(id==null||id.isEmpty)return fallback;
    final entry=obj(widget.assets[id]);
    // Bundled originals exist in the installed APK and must remain usable
    // without ever calling the network.
    final bundled=id.startsWith('bundled/');
    final localPath=bundled?'assets/${id.substring('bundled/'.length)}':null;
    Widget safeFallback=localPath==null?fallback:Image.asset(localPath,
      fit:fit,errorBuilder:(_,__,___)=>fallback);
    if(entry.isEmpty)return safeFallback;
    final digest='${entry['sha256']??''}';
    final key='$id:$digest';
    final future=_loading.putIfAbsent(key,()=>_store.fileFor(entry));
    return FutureBuilder<File?>(
      future:future,
      builder:(context,snapshot) {
        if(snapshot.hasData && snapshot.data!=null) {
          return Image.file(snapshot.data!,fit:fit,
            errorBuilder:(_,__,___)=>safeFallback);
        }
        return safeFallback;
      },
    );
  }


  Widget _worldFallback({BoxFit fit=BoxFit.cover}) {
    // Never borrow the old Green Valley panorama for a different world.
    final worldId=(widget.scene['world_id']??'green_valley').toString();
    final Widget local=worldId=='green_valley'
      ?Image.asset('assets/design/art/backgrounds/village_clean.png',fit:fit)
      :const ColoredBox(color:Color(0xFF263C62),
        child:Center(child:Icon(Icons.landscape_rounded,
          color:Colors.white70,size:44)));
    final assetId=widget.worldBackgroundAssetId;
    if(assetId==null||assetId.isEmpty)return local;
    return _art(assetId,fallback:local,fit:fit);
  }

  Widget _placedObject(Map<String,dynamic> placement,
      double width,double height,List<Map<String,dynamic>> levels) {
    final assetId='${placement['asset_id']??''}';
    final x=(placement['x'] is num?(placement['x'] as num).toDouble():.5).clamp(0.0,1.0).toDouble();
    final y=(placement['y'] is num?(placement['y'] as num).toDouble():.5).clamp(0.0,1.0).toDouble();
    final scale=(placement['scale'] is num?(placement['scale'] as num).toDouble():1.0).clamp(.1,4.0).toDouble();
    final size=(width*.14*scale).clamp(20.0,width*.45).toDouble();
    final buildingId='${placement['building_id']??''}';
    final upgradeable=buildingId=='cottage'||buildingId=='windmill';
    final owned=levels.firstWhere((b)=>b['id']==buildingId,orElse:()=>{});
    final canUpgrade=upgradeable&&owned.isNotEmpty;
    final stage=canUpgrade?number(owned['stage']).clamp(0,4).toInt()
      :number(placement['stage']).clamp(0,4).toInt();
    return Positioned(
      left:x*width-size/2,top:y*height-size/2,width:size,height:size,
      child:Semantics(
        label:canUpgrade?'$buildingId stage $stage':'Village decoration',
        button:canUpgrade,
        child:Material(type:MaterialType.transparency,child:InkWell(
          key:ValueKey('village-building-'+placement['id'].toString()),
          onTap:canUpgrade?()=>widget.onBuildingTap(buildingId):null,
          child:_art(assetId,fit:BoxFit.contain,
            fallback:upgradeable
              ?Image.asset('assets/design/art/buildings/stages/${buildingId}_stage_$stage.png',
                  fit:BoxFit.contain,
                  errorBuilder:(_,__,___)=>const SizedBox.shrink())
              :const SizedBox.shrink()),
        )),
      ),
    );
  }


  Widget _restorationMap(Map<String,dynamic> payload) {
    final dark=(payload['locked_asset_id']??'').toString();
    final bright=(payload['restored_asset_id']??'').toString();
    final dimensions=obj(widget.assets[dark]);
    final nativeW=math.max(1.0,number(dimensions['width']).toDouble());
    final nativeH=math.max(1.0,number(dimensions['height']).toDouble());
    final zones=arr(payload['zones']).map(obj).toList();
    return LayoutBuilder(builder:(context,viewport){
      final w=viewport.maxWidth,h=viewport.maxHeight;
      // Both panoramas and their polygon masks share ONE original image plane.
      // Cover-cropping happens after composing them so alignment is preserved.
      final scale=math.max(w/nativeW,h/nativeH);
      final sceneW=nativeW*scale,sceneH=nativeH*scale;
      final left=(w-sceneW)/2,top=(h-sceneH)/2;
      return ClipRRect(borderRadius:BorderRadius.circular(18),child:Stack(children:[
        Positioned(left:left,top:top,width:sceneW,height:sceneH,
          child:Stack(children:[
            Positioned.fill(child:_art(dark,fit:BoxFit.fill,
              fallback:_worldFallback(fit:BoxFit.fill))),
            for(final zone in zones)
              if(widget.restoration[(zone['id']??'').toString()]=='restored')
                Positioned.fill(child:ClipPath(
                  clipper:_VillagePolygonClipper(arr(zone['polygon'])),
                  child:_art(bright,fit:BoxFit.fill,
                    fallback:const SizedBox.shrink()))),
            for(final zone in zones)
              if(arr(zone['polygon']).length>=3)
                _landmarkButton(zone,sceneW,sceneH),
          ]),
        ),
        if(widget.scenes.length>1)
          Positioned(top:8,left:8,right:8,
            child:Align(alignment:Alignment.topCenter,
              child:DecoratedBox(
                decoration:BoxDecoration(color:const Color(0xE9211647),
                  borderRadius:BorderRadius.circular(14)),
                child:Padding(padding:const EdgeInsets.symmetric(horizontal:12),
                  child:DropdownButtonHideUnderline(child:DropdownButton<String>(
                    value:widget.scene['id'] as String?,
                    dropdownColor:const Color(0xFF241B49),isDense:true,
                    items:widget.scenes.map((scene)=>DropdownMenuItem<String>(
                      value:scene['id'] as String,
                      child:Text(_title(scene),style:const TextStyle(
                        color:Colors.white,fontSize:13)))).toList(),
                    onChanged:(id){if(id!=null)widget.onSelect(id);},
                  ))))),
          ),
      ]));
    });
  }

  Widget _landmarkButton(Map<String,dynamic> zone,double width,double height) {
    final coords=arr(zone['polygon']);
    if(coords.length<3)return const SizedBox.shrink();
    double x=0,y=0;
    for(final point in coords){
      final pair=arr(point);
      if(pair.length!=2)return const SizedBox.shrink();
      x+=_villagePoint(pair[0])/coords.length;
      y+=_villagePoint(pair[1])/coords.length;
    }
    final id=(zone['id']??'').toString();
    final state=(widget.restoration[id]??'locked').toString();
    final label=(zone['label']??zone['level_id']??id).toString();
    final text=state=='restored'?'✨ تم الترميم':
      state=='ready'?'🔨 رمّم المبنى':'🔒 أكمل المرحلة';
    return Positioned(
      left:(x*width-52).clamp(0.0,math.max(0.0,width-104)).toDouble(),
      top:(y*height-26).clamp(0.0,math.max(0.0,height-52)).toDouble(),
      width:104,height:52,
      child:Semantics(
        label:label+' / '+state,button:state=='ready',
        child:Material(color:const Color(0xD91C1738),borderRadius:BorderRadius.circular(10),
          child:InkWell(
            key:ValueKey('restore-landmark-'+id),
            borderRadius:BorderRadius.circular(10),
            onTap:state=='ready'?()=>widget.onRestore?.call(id):null,
            child:Padding(padding:const EdgeInsets.symmetric(horizontal:3),
              child:Column(mainAxisAlignment:MainAxisAlignment.center,children:[
                Text(label,maxLines:1,overflow:TextOverflow.ellipsis,
                  style:const TextStyle(fontSize:10,color:Colors.white)),
                Text(text,maxLines:1,overflow:TextOverflow.ellipsis,
                  style:TextStyle(fontSize:10,fontWeight:FontWeight.bold,
                    color:state=='ready'?const Color(0xFF9EFC9E):Colors.white)),
              ])),
          )),
      ),
    );
  }

  @override Widget build(BuildContext context) {
    final payload=obj(widget.scene['payload']);
    if(payload['mode']=='restoration_map')return _restorationMap(payload);
    final background='${payload['background_asset_id']??''}';
    final objects=arr(payload['objects']).map(obj).toList()
      ..sort((a,b)=>number(a['z']).compareTo(number(b['z'])));
    final levels=widget.buildings.map(obj).toList();
    return LayoutBuilder(builder:(context,layout) {
      final width=layout.maxWidth, height=layout.maxHeight;
      return ClipRRect(borderRadius:BorderRadius.circular(18),child: Stack(
        clipBehavior:Clip.hardEdge,
        children:[
          Positioned.fill(child: _art(background,
            fit:BoxFit.cover,
            fallback:_worldFallback())),
          for(final placement in objects)
            if(placement['asset_id'] is String)
              _placedObject(placement,width,height,levels),
          if(widget.scenes.length>1)
            Positioned(
              top:8,left:8,right:8,
              child:Align(
                alignment:Alignment.topCenter,
                child:DecoratedBox(
                  decoration:BoxDecoration(color:const Color(0xE9211647),
                    borderRadius:BorderRadius.circular(14)),
                  child:Padding(padding:const EdgeInsets.symmetric(horizontal:12),
                    child:DropdownButtonHideUnderline(child:DropdownButton<String>(
                      value:widget.scene['id'] as String?,
                      dropdownColor:const Color(0xFF241B49),
                      isDense:true,
                      items:widget.scenes.map((s)=>DropdownMenuItem<String>(
                        value:s['id'] as String,child:Text(_title(s),
                          style:const TextStyle(color:Colors.white,fontSize:13)),
                      )).toList(),
                      onChanged:(id){if(id!=null)widget.onSelect(id);},
                    ))),
                ),
              ),
            ),
        ],
      ));
    });
  }
}

class _VillagePolygonClipper extends CustomClipper<Path> {
  _VillagePolygonClipper(this.points);
  final List<dynamic> points;

  @override Path getClip(Size size) {
    final path=Path();
    var first=true;
    for(final value in points){
      final point=arr(value);
      if(point.length!=2)continue;
      final x=_villagePoint(point[0])*size.width;
      final y=_villagePoint(point[1])*size.height;
      if(first){path.moveTo(x,y);first=false;}else{path.lineTo(x,y);}
    }
    path.close();
    return path;
  }

  @override bool shouldReclip(covariant _VillagePolygonClipper oldClipper) =>
    !identical(oldClipper.points,points);
}

double _villagePoint(dynamic value) =>
    (value is num ? value.toDouble() : double.tryParse(value.toString())??0.0)
        .clamp(0.0,1.0).toDouble();
