import 'dart:async';
import 'package:flutter/foundation.dart';
import 'content.dart';
import 'models.dart';

/// In-app, nonblocking prefetch. The cache is shared with gameplay and every
/// downloaded byte is authenticated by the published SHA-256 in ContentStore.
/// This is not an OS background-service job: the app must remain running.
class WorldDownloadState {
  const WorldDownloadState({this.done=0,this.total=0,
    this.running=false,this.finished=false,this.error});
  final int done,total;
  final bool running,finished;
  final String? error;
  int get percent=>total<=0?0:((done/total)*100).round().clamp(0,100);
}

class WorldContentDownloads extends ChangeNotifier {
  WorldContentDownloads({ContentStore? store}):_store=store??ContentStore();
  final ContentStore _store;
  final Map<String,WorldDownloadState> _states={};
  final Map<String,Future<void>> _jobs={};
  bool _disposed=false;
  String? _warmedCatalogKey;

  /// Sequentially warm every published remote stage, including masters and
  /// individual pieces. The existing SHA-256 disk cache avoids repeat GETs.
  /// A new revision key triggers fresh bytes. Does not unlock paid stages.
  Future<void> startAll(List<LevelSpec> catalog) {
    if(_disposed)return Future<void>.value();
    final stages=catalog.where((level)=>level.published&&level.downloadable).toList();
    final key=stages.map((l)=>l.id+':'+l.revision).join('|');
    if(_warmedCatalogKey==key)return Future<void>.value();
    final existing=_jobs['__all__'];
    if(existing!=null)return existing;
    final inProgress=_jobs.values.toList();
    final future=() async {
      if(inProgress.isNotEmpty)await Future.wait(inProgress);
      if(_disposed)return;
      await _download('__all__',stages);
      if(stateFor('__all__').finished)_warmedCatalogKey=key;
    }().whenComplete(() { _jobs.remove('__all__'); });
    _jobs['__all__']=future;
    return future;
  }

  WorldDownloadState stateFor(String worldId)=>
      _states[worldId]??const WorldDownloadState();

  void _update(String worldId,WorldDownloadState state) {
    if(_disposed)return;
    _states[worldId]=state;
    notifyListeners();
  }

  /// The same world cannot start duplicate network work, and a second world
  /// waits for the first to finish to avoid hammering shared hosting.
  Future<void> start(String worldId,List<LevelSpec> catalog) {
    if(_disposed)return Future<void>.value();
    final existing=_jobs[worldId];
    if(existing!=null)return existing;
    if(_jobs.isNotEmpty){
      _update(worldId,const WorldDownloadState(
        error:'another_world_in_progress'));
      return Future<void>.value();
    }
    final levels=catalog.where((l)=>l.worldId==worldId&&l.published).toList();
    if(levels.isEmpty){
      _update(worldId,const WorldDownloadState(error:'no_published_levels'));
      return Future<void>.value();
    }
    final future=_download(worldId,levels).whenComplete(() {
      _jobs.remove(worldId);
    });
    _jobs[worldId]=future;
    return future;
  }

  Future<void> _download(String id,List<LevelSpec> levels) async {
    final total=levels.fold<int>(0,(sum,l)=>
      sum+(l.downloadable?l.pieceCount*2+1:1));
    var done=0;
    _update(id,WorldDownloadState(total:total,running:true));
    try {
      for(final level in levels){
        if(!level.downloadable) {
          // Bundled puzzles ship within the APK and are already offline.
          done++;
          _update(id,WorldDownloadState(done:done,total:total,running:true));
          continue;
        }
        final manifest=await _store.manifest(level);
        if(!manifest.valid||manifest.pieces.length!=level.pieceCount){
          throw const FormatException('Published puzzle geometry is invalid');
        }
        // One verified master + every verified playable PNG piece.
        await _store.master(level);
        done++;
        _update(id,WorldDownloadState(done:done,total:total,running:true));
        for(final piece in manifest.pieces){
          await _store.bytes(level,piece.imagePath);
          done++;
          _update(id,WorldDownloadState(done:done,total:total,running:true));
          if(piece.maskPath.isNotEmpty){await _store.bytes(level,piece.maskPath);}
          done++;
          _update(id,WorldDownloadState(done:done,total:total,running:true));
        }
      }
      _update(id,WorldDownloadState(done:total,total:total,finished:true));
    }catch(_){
      // Preserve the verified partial cache for next retry. No false 100%.
      _update(id,WorldDownloadState(done:done,total:total,
        error:'download_failed'));
    }
  }

  @override void dispose(){
    _disposed=true;
    _store.dispose();
    super.dispose();
  }
}
