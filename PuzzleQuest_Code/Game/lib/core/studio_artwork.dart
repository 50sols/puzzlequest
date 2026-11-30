import 'dart:async';
import 'dart:io';
import 'package:crypto/crypto.dart';
import 'package:http/http.dart' as http;
import 'package:path_provider/path_provider.dart';

/// Published, SHA-256 pinned images only. Cached images work offline.
class StudioArtworkStore {
  StudioArtworkStore({http.Client? client, Directory? cacheRoot})
      : _http = client ?? http.Client(), _cacheRoot = cacheRoot;

  final http.Client _http;
  final Directory? _cacheRoot;
  final Map<String, Future<File?>> _pending = {};
  final Set<String> _verifiedThisSession={};
  static const int maxArtworkBytes=220*1024*1024; // capped disk use
  static DateTime? _lastPrune;

  Future<File?> fileFor(Map<String,dynamic> entry) {
    final digest = '${entry['sha256'] ?? ''}'.toLowerCase();
    final uri = Uri.tryParse('${entry['url'] ?? ''}');
    if (!RegExp(r'^[a-f0-9]{64}$').hasMatch(digest) ||
        uri == null || uri.host != 'puzzlequest.50sols.com' ||
        (uri.scheme != 'https' && uri.scheme != 'http') ||
        uri.userInfo.isNotEmpty || uri.hasQuery || uri.hasFragment ||
        !(uri.path.startsWith('/studio-media/') ||
          uri.path.startsWith('/bundled-art/')) ||
        uri.path.split('/').any((p) => p == '.' || p == '..')) {
      return Future.value(null);
    }
    // Legacy HTTP metadata is upgraded to TLS, never used as plain HTTP.
    final secure = uri.replace(scheme: 'https');
    return _pending.putIfAbsent(digest, () async {
      try {
        return await _download(secure, digest);
      } catch (_) {
        return null;
      } finally {
        _pending.remove(digest);
      }
    });
  }

  Future<File?> _download(Uri uri, String digest) async {
    final root = _cacheRoot ?? await getApplicationSupportDirectory();
    final dir = Directory('${root.path}/puzzlequest_studio_art');
    await dir.create(recursive: true);
    final file = File('${dir.path}/$digest');
    if (await file.exists()) {
      // A digest is verified again on a new process launch, but never needs
      // another full-file SHA read when opened repeatedly in this session.
      if (_verifiedThisSession.contains(digest) ||
          sha256.convert(await file.readAsBytes()).toString()==digest) {
        _verifiedThisSession.add(digest);
        await file.setLastModified(DateTime.now());
        return file;
      }
      _verifiedThisSession.remove(digest);
      await file.delete();
    }
    final request = http.Request('GET', uri)..followRedirects = false;
    final stream = await _http.send(request).timeout(const Duration(seconds: 20));
    if (stream.statusCode != 200 ||
        (stream.contentLength ?? 0) > 20 * 1024 * 1024) return null;
    final response = await http.Response.fromStream(stream);
    final bytes = response.bodyBytes;
    if (bytes.isEmpty || bytes.length > 20 * 1024 * 1024 ||
        sha256.convert(bytes).toString() != digest) return null;
    final temp = File('${file.path}.partial');
    try {
      await temp.writeAsBytes(bytes, flush: true);
      await temp.rename(file.path);
      _verifiedThisSession.add(digest);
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

  /// Removes only obsolete/oldest published artwork when size exceeds cap.
  /// An image currently being displayed remains readable from Image.file;
  /// the active download is protected from eviction.
  static Future<void> prune({Directory? cacheRoot,Set<String> protectedDigests=const {}}) async {
    final root=cacheRoot??await getApplicationSupportDirectory();
    final dir=Directory('${root.path}/puzzlequest_studio_art');
    if(!await dir.exists())return;
    final items=<FileStatEntry>[];
    var size=0;
    await for(final entity in dir.list(followLinks:false)){
      if(entity is! File)continue;
      final name=entity.uri.pathSegments.last;
      if(!RegExp(r'^[a-f0-9]{64}
      final stat=await entity.stat();
      items.add(FileStatEntry(entity,stat.size,stat.modified));
      size+=stat.size;
    }
    if(size<=maxArtworkBytes)return;
    items.sort((a,b)=>a.accessed.compareTo(b.accessed));
    for(final item in items){
      if(size<=maxArtworkBytes)break;
      if(protectedDigests.contains(item.file.uri.pathSegments.last))continue;
      try{
        await item.file.delete();size-=item.bytes;
      }catch(_){/* A locked/active file will be retried on next cleanup. */}
    }
  }

  void dispose() => _http.close();
}
class FileStatEntry {
  const FileStatEntry(this.file,this.bytes,this.accessed);
  final File file;
  final int bytes;
  final DateTime accessed;
}
}
).hasMatch(name))continue;
      final stat=await entity.stat();
      items.add(FileStatEntry(entity,stat.size,stat.modified));
      size+=stat.size;
    }
    if(size<=maxArtworkBytes)return;
    items.sort((a,b)=>a.accessed.compareTo(b.accessed));
    for(final item in items){
      if(size<=maxArtworkBytes)break;
      if(protectedDigests.contains(item.file.uri.pathSegments.last))continue;
      try{
        await item.file.delete();size-=item.bytes;
      }catch(_){/* A locked/active file will be retried on next cleanup. */}
    }
  }

  void dispose() => _http.close();
}
class FileStatEntry {
  const FileStatEntry(this.file,this.bytes,this.accessed);
  final File file;
  final int bytes;
  final DateTime accessed;
}
