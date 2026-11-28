import 'dart:io';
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
    this.artworkStore,
  });

  final Map<String,dynamic> scene;
  final List<Map<String,dynamic>> scenes;
  final Map<String,dynamic> assets;
  final List<dynamic> buildings;
  final ValueChanged<String> onSelect;
  final ValueChanged<String> onBuildingTap;
  final StudioArtworkStore? artworkStore;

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

  @override Widget build(BuildContext context) {
    final payload=obj(widget.scene['payload']);
    final background='${payload['background_asset_id']??''}';
    final objects=arr(payload['objects']).map(obj).toList()
      ..sort((a,b)=>number(a['z']).compareTo(number(b['z'])));
    final levels=widget.buildings.map(obj).toList();
    int stageFor(String buildingId) {
      for(final b in levels) {
        if(b['id']==buildingId)return number(b['stage']).clamp(0,4).toInt();
      }
      return 0;
    }

    return LayoutBuilder(builder:(context,layout) {
      final width=layout.maxWidth, height=layout.maxHeight;
      return ClipRRect(borderRadius:BorderRadius.circular(18),child: Stack(
        clipBehavior:Clip.hardEdge,
        children:[
          Positioned.fill(child: _art(background,
            fit:BoxFit.cover,
            fallback:Image.asset('assets/design/art/backgrounds/village_clean.png',
              fit:BoxFit.cover))),
          for(final placement in objects)
            if(placement['asset_id'] is String)
              Builder(builder:(context) {
                final key='${placement['asset_id']}';
                final x=(placement['x'] is num?(placement['x'] as num).toDouble():.5)
                    .clamp(0.0,1.0).toDouble();
                final y=(placement['y'] is num?(placement['y'] as num).toDouble():.5)
                    .clamp(0.0,1.0).toDouble();
                final scale=(placement['scale'] is num?(placement['scale'] as num).toDouble():1.0)
                    .clamp(.1,4.0).toDouble();
                final size=(width*.14*scale).clamp(20.0,width*.45).toDouble();
                final buildingId='${placement['building_id']??''}';
                final upgradeable=buildingId=='cottage'||buildingId=='windmill';
                final known=levels.any((b)=>b['id']==buildingId);
                final stage=upgradeable&&known?stageFor(buildingId):number(placement['stage']);
                return Positioned(
                  left:x*width-size/2,top:y*height-size/2,
                  width:size,height:size,
                  child:Semantics(
                    label: upgradeable?'$buildingId stage $stage':'Village decoration',
                    button:upgradeable&&known,
                    child:InkWell(
                      onTap:upgradeable&&known?()=>widget.onBuildingTap(buildingId):null,
                      child:_art(key,fit:BoxFit.contain,
                        fallback:upgradeable
                        ?Image.asset('assets/design/art/buildings/stages/${buildingId}_stage_$stage.png',
                            fit:BoxFit.contain,
                            errorBuilder:(_,__,___)=>const SizedBox.shrink())
                        :const SizedBox.shrink()),
                    ),
                  ),
                );
              }),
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
