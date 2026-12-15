import 'dart:convert';
import 'dart:io';
import 'dart:async';
import 'dart:math' as math;
import 'dart:typed_data' show BytesBuilder;
import 'package:crypto/crypto.dart';
import 'package:flutter/services.dart';
import 'package:http/http.dart' as http;
import 'package:path_provider/path_provider.dart';
import 'models.dart';

/// Byte-verified content cache. Files are immutable per revision and never
/// loaded from arbitrary URLs: the catalog must supply an HTTPS URL and digest.
class ContentStore {
  ContentStore({http.Client? client,Directory? cacheRoot,this.cacheOnly=false}): _client = client ?? http.Client(),_cacheRoot=cacheRoot;
  final bool cacheOnly;
  static final Map<String,Future<Uint8List>> _pending={};
  final http.Client _client;
  bool _disposed=false;
  static const _maxAssetBytes=20*1024*1024;
  final Directory? _cacheRoot;
  Future<Uint8List> bytes(LevelSpec level, String relativePath, {String? bundledPath}) async {
    if(_disposed)throw StateError('Content store closed');
    final entry = obj(level.assets[relativePath]);
    if (entry.isEmpty) {
      if (bundledPath == null) throw const FormatException('Missing content asset');
      final data = await rootBundle.load(bundledPath);
      return data.buffer.asUint8List(data.offsetInBytes,data.lengthInBytes);
    }
    final rawUrl = '${entry['url'] ?? ''}';
    final digest = '${entry['sha256'] ?? ''}'.toLowerCase();
    var uri = Uri.tryParse(rawUrl);
    // A reverse proxy may advertise HTTP for our own asset host. Always
    // download over HTTPS while retaining the catalog's pinned checksum.
    if (uri?.host == 'puzzlequest.50sols.com' && uri?.scheme == 'http') {
      uri = uri!.replace(scheme:'https');
    }
    if (uri == null || uri.scheme != 'https' ||
        uri.host != 'puzzlequest.50sols.com' || uri.userInfo.isNotEmpty ||
        uri.hasQuery || uri.hasFragment ||
        !RegExp(r'^[a-f0-9]{64}$').hasMatch(digest) ||
        !RegExp(r'^[A-Za-z0-9_./-]+$').hasMatch(relativePath) ||
        relativePath.split('/').any((part) => part.isEmpty || part == '.' || part == '..')) {
      throw const FormatException('Untrusted content manifest');
    }
    final root = _cacheRoot ?? await getApplicationSupportDirectory();
    if(!RegExp(r'^[A-Za-z0-9_-]+$').hasMatch(level.id)||
        !RegExp(r'^[A-Za-z0-9_-]+$').hasMatch(level.revision)) {
      throw const FormatException('Untrusted content identity');
    }
    final dir=Directory('${root.path}/puzzlequest_content_blobs');
    await dir.create(recursive:true);
    final file=File('${dir.path}/$digest');
    final legacy=File('${root.path}/puzzlequest_content/${level.id}/${level.revision}/$digest');
    // Offline reads cannot wait on an in-flight network download.
    if(cacheOnly){
      for(final candidate in [file,legacy]){
        if(await candidate.exists()){
          final bytes=await candidate.readAsBytes();
          if(sha256.convert(bytes).toString()==digest)return bytes;
        }
      }
      throw StateError('Puzzle files are not fully downloaded for offline play');
    }
    final key=file.path;
    final pending=_pending[key];
    if(pending!=null)return pending;
    final future=_fetchVerified(level,relativePath,uri,digest,file,legacy);
    _pending[key]=future;
    try{return await future;}finally{if(identical(_pending[key],future))_pending.remove(key);}
  }
  Future<http.Response> _fetchAsset(Uri uri) async {
    if(_disposed)throw StateError('Content store closed');
    final abort=Completer<void>();
    final request=http.AbortableRequest('GET',uri,abortTrigger:abort.future)
      ..followRedirects=false;
    Future<http.Response> read()async{
      final stream=await _client.send(request);
      if(stream.statusCode!=200){
        await stream.stream.listen((_){ }).cancel();
        return http.Response('',stream.statusCode,headers:stream.headers);
      }
      if((stream.contentLength??0)>_maxAssetBytes){
        await stream.stream.listen((_){ }).cancel();
        throw const FormatException('Puzzle asset exceeds size limit');
      }
      final bytes=BytesBuilder(copy:false);
      await for(final chunk in stream.stream){
        if(_disposed||bytes.length+chunk.length>_maxAssetBytes){
          throw const FormatException('Puzzle asset unavailable or exceeds size limit');
        }
        bytes.add(chunk);
      }
      return http.Response.bytes(bytes.takeBytes(),200,headers:stream.headers);
    }
    return read().timeout(const Duration(seconds:25),onTimeout:(){
      if(!abort.isCompleted)abort.complete();
      throw TimeoutException('Content download timed out');
    });
  }

  Future<void> _publishVerified(File file,List<int> bytes)async{
    final partial=File('${file.path}.partial');
    try{await partial.writeAsBytes(bytes,flush:true);await partial.rename(file.path);}
    finally{if(await partial.exists())await partial.delete();}
  }

  Future<Uint8List> _fetchVerified(LevelSpec level,String relativePath,Uri uri,String digest,File file,File legacy) async {
    if(await file.exists()){
      final bytes=await file.readAsBytes();
      if(sha256.convert(bytes).toString()==digest)return bytes;
      await file.delete();
    }
    if(await legacy.exists()){
      final old=await legacy.readAsBytes();
      if(sha256.convert(old).toString()==digest){
        await _publishVerified(file,old);
        return old;
      }
    }
    // Retry transient socket resets/timeouts without changing the pinned revision.
    // A failed response never reaches the verified on-disk cache.
    final gatewayAllowed = RegExp(r'^[a-z0-9_]{3,100}$').hasMatch(level.id) &&
        RegExp(r'^[a-f0-9-]{20,128}$').hasMatch(level.revision);
    final gateway = gatewayAllowed ? Uri.https('puzzlequest.50sols.com',
        '/api/v1/content/${level.id}/${level.revision}/$relativePath') : null;
    Object? lastFailure;
    for (var attempt=0; attempt<4; attempt++) {
      if(_disposed)throw StateError('Content store closed');
      var retryDelay=400*math.pow(2,attempt).toInt();
      final target = attempt == 0 || gateway == null || gateway == uri ? uri : gateway;
      try {
        final response = await _fetchAsset(target);
        if (response.statusCode == 200) {
          final b = response.bodyBytes;
          if (sha256.convert(b).toString() != digest) {
            throw const FormatException('Content integrity check failed');
          }
          await _publishVerified(file,b);
          return b;
        }
        lastFailure = HttpException('Content download failed: $relativePath (HTTP ${response.statusCode})');
        if(response.statusCode==429||response.statusCode==503){
          final header=response.headers['retry-after'];
          int? seconds=int.tryParse(header??'');
          if(seconds==null&&header!=null){try{seconds=HttpDate.parse(header).difference(DateTime.now().toUtc()).inSeconds+1;}catch(_){}}
          // Respect explicit server throttling; a long wait is surfaced to
          // the caller instead of holding an asset worker or hammering cPanel.
          if(seconds!=null&&seconds>5)break;
          if(seconds!=null&&seconds>0)retryDelay=math.max(retryDelay,seconds*1000);
        }
        if (response.statusCode != 408 && response.statusCode != 429 &&
            response.statusCode < 500 && (gateway == null || target == gateway)) break;
      } on FormatException {
        rethrow;
      } on SocketException catch (e) { lastFailure=e;
      } on http.ClientException catch (e) { lastFailure=e;
      } on TimeoutException catch (e) { lastFailure=e; }
      if (attempt<3&&!_disposed) await Future<void>.delayed(Duration(milliseconds:retryDelay));
    }
    throw StateError('Content download failed: $relativePath ($lastFailure)');
  }
  Future<Uint8List> master(LevelSpec level) async {
    if (!level.downloadable) return bytes(level,'master.png',bundledPath:level.bundledMaster);
    if (level.assets.containsKey('master.png')) return bytes(level,'master.png');
    var metadata = level.remoteManifest;
    if (metadata.isEmpty && level.assets.containsKey('manifest.json')) {
      metadata = obj(jsonDecode(utf8.decode(await bytes(level,'manifest.json'))));
    }
    final path = '${metadata['master_image_path'] ?? ''}';
    if (path.isEmpty || !level.assets.containsKey(path)) {
      throw const FormatException('Puzzle master image is missing from its catalog');
    }
    return bytes(level,path);
  }
  Future<PuzzleManifest> manifest(LevelSpec level) async {
    if (!level.downloadable) {
      return PuzzleManifest.fromMap(obj(jsonDecode(await rootBundle.loadString(level.bundledManifest))));
    }
    // Backend catalog exposes the content files, but launch-content stores the
    // puzzle manifest in the revision payload instead of publishing a JSON URL.
    // Runtime requires a manifest asset for newly published levels.
    if (level.remoteManifest.isNotEmpty) {
      final manifest = PuzzleManifest.fromMap(level.remoteManifest);
      if (!manifest.valid || manifest.pieces.length != level.pieceCount) throw const FormatException('Invalid content geometry');
      return manifest;
    }
    final entry = level.assets['manifest.json'];
    if (entry == null) throw const FormatException('Published level has no verifiable manifest.json');
    final b = await bytes(level, 'manifest.json');
    final manifest = PuzzleManifest.fromMap(obj(jsonDecode(utf8.decode(b))));
    if (!manifest.valid || manifest.pieces.length != level.pieceCount) {
      throw const FormatException('Invalid puzzle manifest');
    }
    return manifest;
  }
  /// Check a saved pack without any HTTP request, even if an online download
  /// is currently in flight. Check actual playable geometry and every used
  /// master/piece/mask digest; bundled content does not need disk cache.
  Future<bool> verifyDownloadedLevel(LevelSpec level) async {
    if(!level.downloadable)return true;
    final local=ContentStore(cacheRoot:_cacheRoot,cacheOnly:true);
    try{
      final geometry=await local.manifest(level);
      await local.master(level);
      for(final piece in geometry.pieces){
        await local.bytes(level,piece.imagePath);
        if(piece.maskPath.isNotEmpty)await local.bytes(level,piece.maskPath);
      }
      return true;
    }catch(_){return false;}
    finally{local.dispose();}
  }
  void dispose(){if(_disposed)return;_disposed=true;_client.close();}
}
