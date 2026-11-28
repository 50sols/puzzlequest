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
      final bytes = await file.readAsBytes();
      if (sha256.convert(bytes).toString() == digest) return file;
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
    } finally {
      if (await temp.exists()) await temp.delete();
    }
    return file;
  }

  void dispose() => _http.close();
}
