import 'dart:async';
import 'package:flutter/foundation.dart';
import 'package:shared_preferences/shared_preferences.dart';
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
  int get percent=>finished?100:total<=0?0:((done/total)*100).floor().clamp(0,99);
}

class WorldContentDownloads extends ChangeNotifier {
  WorldContentDownloads({ContentStore? store}):_store=store??ContentStore();
  final ContentStore _store;
  final Map<String,WorldDownloadState> _states={};
  final Map<String,Future<void>> _jobs={};
  int _restoreEpoch=0;
  final Map<String,String> _verifiedPacks={};
  bool _disposed=false,_foreground=true;
  Completer<void>? _resumeGate;
  void _wakeWaiters(){final gate=_resumeGate;_resumeGate=null;if(gate!=null&&!gate.isCompleted)gate.complete();}
  void setForeground(bool value){
    if(_disposed||_foreground==value)return;
    _foreground=value;
    if(value)_wakeWaiters();
  }
  Future<bool> _awaitForeground(int generation)async{
    while(!_disposed&&generation==_ownerGeneration&&!_foreground){
      final gate=_resumeGate??=Completer<void>();
      await gate.future;
    }
    return !_disposed&&generation==_ownerGeneration;
  }
  String? _owner;
  int _ownerGeneration=0;
  String _stamp(List<LevelSpec> levels){
    final ids=levels.map((l)=>'${l.id}:${l.revision}').toList()..sort();
    return ids.join('|');
  }
  String _packKey(String owner,String world)=>'pq.offline_pack.$owner.$world';
  Future<void> restore(String? owner,List<LevelSpec> catalog) async {
    if(_owner!=owner){_owner=owner;_ownerGeneration++;_wakeWaiters();_states.clear();_verifiedPacks.clear();_warmedCatalogKey=null;}
    if(_disposed||owner==null)return;
    final generation=_ownerGeneration;
    final epoch=++_restoreEpoch;
    final prefs=await SharedPreferences.getInstance();
    bool current()=>!_disposed&&generation==_ownerGeneration&&epoch==_restoreEpoch;
    if(!current())return;
    var changed=false;
    final worlds=catalog.where((l)=>l.published).map((l)=>l.worldId).toSet();
    for(final world in List<String>.of(_states.keys)){
      if(world!='__all__'&&!worlds.contains(world)&&!_jobs.containsKey(world)){
        _states.remove(world);_verifiedPacks.remove(world);changed=true;
      }
    }
    for(final world in worlds){
      if(!current())return;
      if(_jobs.containsKey(world))continue;
      final levels=catalog.where((l)=>l.published&&l.worldId==world).toList();
      final stored=prefs.getString(_packKey(owner,world));
      final stamp=_stamp(levels);
      var finished=stored==stamp;
      final old=_states[world];
      if(finished&&_verifiedPacks[world]!=stamp){
        for(final level in levels){
          if(!current())return;
          if(!await _store.verifyDownloadedLevel(level)){finished=false;break;}
        }
        if(!current()||_jobs.containsKey(world))continue;
        if(finished)_verifiedPacks[world]=stamp;
        else {
          // Do not erase the user's saved pack marker or fetch paid content
          // automatically. A later legitimate repair can restore the pack.
          _states[world]=const WorldDownloadState(error:'pack_incomplete');changed=true;
        }
      }
      if(finished&&old?.finished!=true){_states[world]=const WorldDownloadState(done:1,total:1,finished:true);changed=true;}
      if(!finished){_verifiedPacks.remove(world);if(old?.finished==true&&_states[world]?.finished==true){_states.remove(world);changed=true;}}
    }
    if(changed&&current())notifyListeners();
  }
  void clearOwner(){_owner=null;_ownerGeneration++;_restoreEpoch++;_wakeWaiters();_states.clear();_verifiedPacks.clear();_warmedCatalogKey=null;}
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
    final generation=_ownerGeneration;
    final inProgress=_jobs.values.toList();
    final future=() async {
      if(inProgress.isNotEmpty)await Future.wait(inProgress);
      if(_disposed||generation!=_ownerGeneration)return;
      await _download('__all__',stages);
      if(!_disposed&&generation==_ownerGeneration&&stateFor('__all__').finished)_warmedCatalogKey=key;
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
    final generation=_ownerGeneration;
    final owner=_owner;
    bool current()=>!_disposed&&generation==_ownerGeneration;
    final total=levels.fold<int>(0,(sum,l)=>
      sum+(l.downloadable?l.pieceCount*2+1:1));
    var done=0;
    _update(id,WorldDownloadState(total:total,running:true));
    try {
      for(final level in levels){
        if(!await _awaitForeground(generation))return;
        if(!level.downloadable) {
          // Bundled puzzles ship within the APK and are already offline.
          done++;
          _update(id,WorldDownloadState(done:done,total:total,running:true));
          continue;
        }
        final manifest=await _store.manifest(level);
        if(!current())return;
        if(!manifest.valid||manifest.pieces.length!=level.pieceCount){
          throw const FormatException('Published puzzle geometry is invalid');
        }
        // One verified master + every verified playable PNG piece.
        if(!await _awaitForeground(generation))return;
        await _store.master(level);
        if(!current())return;
        done++;
        _update(id,WorldDownloadState(done:done,total:total,running:true));
        for(final piece in manifest.pieces){
          if(!await _awaitForeground(generation))return;
          await _store.bytes(level,piece.imagePath);
          if(!current())return;
          done++;
          _update(id,WorldDownloadState(done:done,total:total,running:true));
          if(piece.maskPath.isNotEmpty){
            if(!await _awaitForeground(generation))return;
            await _store.bytes(level,piece.maskPath);
          }
          if(!current())return;
          done++;
          _update(id,WorldDownloadState(done:done,total:total,running:true));
        }
      }
      if(_disposed||generation!=_ownerGeneration)return;
      if(owner!=null&&id!='__all__'){
        final prefs=await SharedPreferences.getInstance();
        if(!current())return;
        if(!await prefs.setString(_packKey(owner,id),_stamp(levels)))throw StateError('Offline inventory could not be saved');
      }
      if(_disposed||generation!=_ownerGeneration)return;
      if(id!='__all__')_verifiedPacks[id]=_stamp(levels);
      _update(id,WorldDownloadState(done:total,total:total,finished:true));
    }catch(_){
      // Preserve the verified partial cache for next retry. No false 100%.
      if(generation==_ownerGeneration)_update(id,WorldDownloadState(done:done,total:total,
        error:'download_failed'));
    }
  }

  @override void dispose(){
    _disposed=true;_wakeWaiters();
    _store.dispose();
    super.dispose();
  }
}
