import 'dart:async';
import 'dart:io';
import 'dart:typed_data';
import 'package:crypto/crypto.dart';
import 'package:http/http.dart' as http;
import 'package:path_provider/path_provider.dart';

/// Published, SHA-256 pinned images only. Cached images work offline.
class StudioArtworkStore {
  StudioArtworkStore({http.Client? client, Directory? cacheRoot})
      : _http = client ?? http.Client(), _cacheRoot = cacheRoot;

  final http.Client _http;
  final Directory? _cacheRoot;
  static final Map<String, Future<File?>> _pending = {};
  final Map<String,FileStat> _verifiedThisSession={};
  bool _disposed=false;
  static const _maxSingleArtworkBytes=20*1024*1024;
  void _remember(String digest,FileStat stat){
    _verifiedThisSession.remove(digest);
    if(_verifiedThisSession.length>=512)_verifiedThisSession.remove(_verifiedThisSession.keys.first);
    _verifiedThisSession[digest]=stat;
  }
  static const int maxArtworkBytes=220*1024*1024; // capped disk use
  static DateTime? _lastPrune;

  Future<File?> fileFor(Map<String,dynamic> entry) {
    if(_disposed)return Future.value(null);
    final digest = '${entry['sha256'] ?? ''}'.toLowerCase();
    final uri = Uri.tryParse('${entry['url'] ?? ''}');
    if (!RegExp(r'^[a-f0-9]{64}$').hasMatch(digest) ||
        uri == null || uri.host != 'puzzlequest.50sols.com' ||
        (uri.scheme != 'https' && uri.scheme != 'http') ||
        uri.userInfo.isNotEmpty || uri.hasQuery || uri.hasFragment ||
        !(uri.path.startsWith('/studio-media/') ||
          uri.path.startsWith('/bundled-art/')||
          RegExp(r'^/world-categories/[a-z0-9_-]+/image$').hasMatch(uri.path)) ||
        uri.path.split('/').any((p) => p == '.' || p == '..')) {
      return Future.value(null);
    }
    // Legacy HTTP metadata is upgraded to TLS, never used as plain HTTP.
    final secure = uri.replace(scheme: 'https');
    final key='${_cacheRoot?.path??"default"}/$digest';
    return _pending.putIfAbsent(key, () async {
      try {
        return await _download(secure, digest);
      } catch (_) {
        return null;
      } finally {
        _pending.remove(key);
      }
    });
  }

  Future<File?> _download(Uri uri, String digest) async {
    final root = _cacheRoot ?? await getApplicationSupportDirectory();
    final dir = Directory('${root.path}/puzzlequest_studio_art');
    await dir.create(recursive: true);
    final file = File('${dir.path}/$digest');
    if (await file.exists()) {
      // Re-hash on process restart or any observed file metadata change.
      final stat=await file.stat();
      final previous=_verifiedThisSession[digest];
      final unchanged=previous!=null&&previous.size==stat.size&&
        previous.modified==stat.modified&&previous.changed==stat.changed;
      if(stat.size>0&&stat.size<=_maxSingleArtworkBytes&&
          (unchanged||sha256.convert(await file.readAsBytes()).toString()==digest)){
        await file.setLastModified(DateTime.now());
        _remember(digest,await file.stat());
        return file;
      }
      _verifiedThisSession.remove(digest);
      await file.delete();
    }
    if(_disposed)return null;
    final abort=Completer<void>();
    final request=http.AbortableRequest('GET',uri,abortTrigger:abort.future)..followRedirects=false;
    Future<Uint8List?> read()async{
      final stream=await _http.send(request);
      if(stream.statusCode!=200||(stream.contentLength??0)>_maxSingleArtworkBytes){
        await stream.stream.listen((_){ }).cancel();
        return null;
      }
      final buffer=BytesBuilder(copy:false);
      await for(final chunk in stream.stream){
        if(_disposed||buffer.length+chunk.length>_maxSingleArtworkBytes)return null;
        buffer.add(chunk);
      }
      return buffer.takeBytes();
    }
    final bytes=await read().timeout(const Duration(seconds:20),onTimeout:(){
      if(!abort.isCompleted)abort.complete();return null;
    });
    if(_disposed||bytes==null||bytes.isEmpty||sha256.convert(bytes).toString()!=digest)return null;
    final temp = File('${file.path}.partial');
    try {
      await temp.writeAsBytes(bytes, flush: true);
      await temp.rename(file.path);
      _remember(digest,await file.stat());
      // At most once an hour. Unused older artwork goes first; no network
      // validation requests are made for images whose digest is unchanged.
      final last=_lastPrune;
      if(last==null||DateTime.now().difference(last)>const Duration(hours:1)){
        _lastPrune=DateTime.now();
        await prune(cacheRoot:root,protectedDigests:{digest});
      }
    } finally {
      if (await temp.exists()) await temp.delete();
    }
    return file;
  }

  /// Trim old immutable images by last use when disk usage reaches 220 MB.
  static Future<void> prune({
    Directory? cacheRoot,
    Set<String> protectedDigests=const {},
  }) async {
    final root=cacheRoot??await getApplicationSupportDirectory();
    final dir=Directory(root.path+'/puzzlequest_studio_art');
    if(!await dir.exists())return;
    final entries=<FileStatEntry>[];
    var size=0;
    await for(final entity in dir.list(followLinks:false)){
      if(entity is! File)continue;
      final name=entity.uri.pathSegments.last;
      if(name.length!=64||name.contains(RegExp('[^a-f0-9]')))continue;
      final stat=await entity.stat();
      entries.add(FileStatEntry(entity,stat.size,stat.modified));
      size+=stat.size;
    }
    if(size<=maxArtworkBytes)return;
    entries.sort((a,b)=>a.accessed.compareTo(b.accessed));
    for(final item in entries){
      if(size<=maxArtworkBytes)break;
      if(protectedDigests.contains(item.file.uri.pathSegments.last))continue;
      try {
        await item.file.delete();
        size-=item.bytes;
      }catch(_){ /* Retry after next successful download. */ }
    }
  }

  void dispose(){if(_disposed)return;_disposed=true;_verifiedThisSession.clear();_http.close();}
}

class FileStatEntry {
  const FileStatEntry(this.file,this.bytes,this.accessed);
  final File file;
  final int bytes;
  final DateTime accessed;
}
