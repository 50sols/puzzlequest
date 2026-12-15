import 'dart:async';
import 'dart:convert';
import 'dart:math';
import 'dart:io' show HttpDate;
import 'dart:typed_data';
import 'package:http/http.dart' as http;
import 'package:uuid/uuid.dart';
import 'mobile_performance_diagnostics.dart';

/// Transport contract: Laravel /api/v1. Never embed credentials or OAuth secrets.
class ApiException implements Exception {
  const ApiException(this.status, this.message, [this.payload = const {}]);
  final int status;
  final String message;
  final Map<String, dynamic> payload;
  @override
  String toString() => 'API $status: $message';
}

Map<String,dynamic> objJson(dynamic value) => value is Map
  ? Map<String,dynamic>.from(value):<String,dynamic>{};

class _ReadFlight {
  _ReadFlight({required this.backgroundOnly});
  bool backgroundOnly;
  final abort=Completer<void>();
  late final Future<Map<String,dynamic>> future;
  void cancel(){if(!abort.isCompleted)abort.complete();}
}

class ApiClient {
  ApiClient({http.Client? client, Uri? endpoint})
      : _http = client ?? http.Client(),
        endpoint = endpoint ?? Uri.parse('https://puzzlequest.50sols.com/api/v1/');
  final http.Client _http;
  final MobilePerformanceDiagnostics diagnostics=MobilePerformanceDiagnostics();
  final Uri endpoint;
  String? clientVersion;
  String? _token;
  String? get token => _token;
  set token(String? value) {
    if (_token == value) return;
    _token = value;
    _sessionGeneration++;
    _cancelReads();
    _readBackoff.clear();
    _transportCooldown.clear();
    _readFailures.clear();
    _activity = null;
    _activityAt = null;
  }
  int _sessionGeneration = 0;
  // Discard previous-account responses even for mutations. A remote write
  // may already have committed; never retry it here.
  void _ensureCurrent(int generation, {int staleStatus=499}) {
    if (_disposed || generation != _sessionGeneration) {
      throw ApiException(staleStatus, 'Session changed');
    }
  }
  Map<String,dynamic>? _activity;
  DateTime? _activityAt;
  final _random = Random();
  final _uuid = const Uuid();

  Uri url(String path) {
    final clean = path.replaceFirst(RegExp(r'^/+'), '');
    return endpoint.resolve(clean);
  }

  final Map<String,_ReadFlight> _reads={};
  void _cancelReads({bool optionalOnly=false}){
    for(final entry in _reads.entries.toList()){
      if(!optionalOnly||entry.value.backgroundOnly){
        _reads.remove(entry.key);entry.value.cancel();
      }
    }
  }
  static const _backgroundLimit=4;
  int _backgroundInFlight=0;
  bool _backgroundEnabled=true,_disposed=false;
  void setBackgroundEnabled(bool enabled){
    _backgroundEnabled=enabled;
    if(!enabled)_cancelReads(optionalOnly:true);
  }
  final Map<String,DateTime> _readBackoff={};
  final Set<String> _transportCooldown={};
  final Map<String,int> _readFailures={};
  static const _optionalReads = {
    'missions','activity/recent','collections','village','shop','catalog','me','status',
    'social/live','social/me','social/friends','social/challenges','wallet/overview','ads/config','inbox','rewards/daily',
  };

  Future<Map<String,dynamic>> get(String path, {bool background=false}) {
    if(_disposed)return Future.error(const ApiException(499,'Client closed'));
    final key = url(path).toString();
    final generation = _sessionGeneration;
    if(background&&!_backgroundEnabled)return Future.error(const ApiException(499,'Background read deferred'));
    final existing = _reads[key];
    if(existing != null){
      // A foreground waiter promotes the shared request; suspension must not
      // cancel a read that is now needed by an interactive operation.
      if(!background)existing.backgroundOnly=false;
      return existing.future;
    }
    final until = _readBackoff[key];
    if(until != null && DateTime.now().isBefore(until) &&
        (background||!_transportCooldown.contains(key))){
      return Future.error(ApiException(429,'Read throttled; retry shortly',{
        'retry_after': until.difference(DateTime.now()).inSeconds + 1,
      }));
    }
    _readBackoff.remove(key);
    _transportCooldown.remove(key);
    // Public activity is presentation-only; never cache live, reward,
    // authorization, update policy or other server-authoritative responses.
    if(path == 'activity/recent' && _activity != null && _activityAt != null &&
        DateTime.now().difference(_activityAt!) < const Duration(seconds:60)){
      return Future.value(objJson(jsonDecode(jsonEncode(_activity))));
    }
    // Do not let optional reads queue behind a slow network and burst later.
    // Foreground operations and writes bypass this optional-only budget.
    if(background&&(!_backgroundEnabled||_backgroundInFlight>=_backgroundLimit)){
      return Future.error(const ApiException(499,'Background read deferred'));
    }
    if(background)_backgroundInFlight++;
    final flight=_ReadFlight(backgroundOnly:background);
    flight.future = _send('GET',path,null,false,null,background,flight).then((data){
      if(_disposed||generation != _sessionGeneration) {
        throw const ApiException(401,'Session changed');
      }
      _readFailures.remove(key);
      if(path == 'activity/recent'){
        _activity = objJson(jsonDecode(jsonEncode(data)));
        _activityAt = DateTime.now();
      }
      return data;
    },onError:(Object error){
      if(generation == _sessionGeneration && error is ApiException &&
          (error.status == 429 || ((_optionalReads.contains(path.split('?').first)||path.startsWith('offline-downloads/')||path.startsWith('ads/requests/')) &&
           (const {502,503,504}.contains(error.status)||(background&&error.status==0))))){
        if(_readBackoff.length >= 256){
          final oldest=_readBackoff.keys.first;
          _readBackoff.remove(oldest);
          _transportCooldown.remove(oldest);
        }
        if(_readFailures.length >= 256 && !_readFailures.containsKey(key)){
          _readFailures.remove(_readFailures.keys.first);
        }
        final failures = ((_readFailures[key] ?? 0) + 1).clamp(1,6).toInt();
        _readFailures[key] = failures;
        final fallback = (5 * (1 << (failures - 1))).clamp(5,180).toInt();
        final rawRetry = '${error.payload["retry_after"] ?? ""}';
        int? retryAfter = int.tryParse(rawRetry);
        if(retryAfter==null){
          try{retryAfter=HttpDate.parse(rawRetry).difference(DateTime.now().toUtc()).inSeconds+1;}catch(_){}
        }
        final seconds = max(fallback + _random.nextInt(4), retryAfter ?? 0);
        _readBackoff[key] = DateTime.now().add(Duration(seconds:seconds.clamp(1,86400).toInt()));
        if(error.status==0){_transportCooldown.add(key);}else{_transportCooldown.remove(key);}
      }
      throw error;
    }).whenComplete((){
      if(background)_backgroundInFlight--;
      if(identical(_reads[key],flight)) _reads.remove(key);
    });
    _reads[key] = flight;
    return flight.future;
  }
  Future<Map<String, dynamic>> post(String path, [Map<String, dynamic> json = const {}, bool idempotent = true]) =>
      _send('POST', path, json, idempotent);
  Future<Map<String, dynamic>> patch(String path, [Map<String, dynamic> json = const {}]) =>
      _send('PATCH', path, json, true);
  /// Reuse the same operation ID for retried economic mutations.
  Future<Map<String, dynamic>> postWithKey(
          String path, Map<String, dynamic> json, String operationKey) =>
      _send('POST', path, json, true, operationKey);

  Future<Map<String, dynamic>> _send(String method, String path,
      [Map<String, dynamic>? body, bool idempotent = false, String? operationKey, bool background=false,_ReadFlight? flight]) async {
    final generation = _sessionGeneration;
    _ensureCurrent(generation);
    final headers = <String, String>{
      'Accept': 'application/json',
      'X-PQ-Read-Coordinator': '1',
      if(clientVersion!=null) 'X-PQ-App-Version':clientVersion!,
      if(background && method=='GET') 'X-PQ-Background-Read':'1',
      'Content-Type': 'application/json',
      if (token != null) 'Authorization': 'Bearer $token',
      if (idempotent && method != 'GET') 'Idempotency-Key': operationKey ?? _uuid.v4(),
    };
    final requestClock=Stopwatch()..start();
    bool success=false,cancelled=false;
    int responseBytes=0;
    try {
      final request = flight==null?http.Request(method,url(path)):
        http.AbortableRequest(method,url(path),abortTrigger:flight.abort.future);
      request.headers.addAll(headers);
      if (body != null) request.body = jsonEncode(body);
      final response = await _http.send(request).then(http.Response.fromStream).timeout(const Duration(seconds:20),onTimeout:(){
        flight?.cancel();throw const ApiException(0,'Connection unavailable');
      });
      responseBytes=response.bodyBytes.length;
      _ensureCurrent(generation, staleStatus: method=='GET'?401:499);
      if(flight?.abort.isCompleted==true)throw const ApiException(499,'Read cancelled');
      Map<String, dynamic> decoded;
      try {
        final value = jsonDecode(response.body);
        decoded = value is Map ? Map<String, dynamic>.from(value) : {'data': value};
      } catch (_) {
        throw ApiException(response.statusCode, 'Invalid server response', {
          if (response.statusCode == 429 || response.statusCode == 503)
            'retry_after': response.headers['retry-after'],
        });
      }
      if (response.statusCode < 200 || response.statusCode >= 300) {
        final detail = decoded['error'] ?? decoded['message'] ?? decoded['code'] ?? 'Request failed';
        if(response.statusCode==429||response.statusCode==503)decoded['retry_after']=response.headers['retry-after'];
        throw ApiException(response.statusCode, '$detail', decoded);
      }
      success=true;
      return decoded;
    } on ApiException catch(error) {
      cancelled=error.status==499;
      rethrow;
    } catch (_) {
      _ensureCurrent(generation, staleStatus: method=='GET'?401:499);
      if(flight?.abort.isCompleted==true){cancelled=true;throw const ApiException(499,'Read cancelled');}
      throw const ApiException(0, 'Connection unavailable');
    }finally{
      diagnostics.recordRequest(microseconds:requestClock.elapsedMicroseconds,background:background,
        success:success,cancelled:cancelled,responseBytes:responseBytes);
    }
  }
  /// Fetch personal exports with the player's bearer token. Never move the
  /// token to a browser, redirect, or untrusted domain.
  Future<Uint8List> downloadPrivateZip(String exportId) async {
    final generation = _sessionGeneration;
    _ensureCurrent(generation);
    if (!RegExp(r'^[0-9a-fA-F-]{36}$').hasMatch(exportId)) {
      throw const ApiException(400,'Invalid export identifier');
    }
    final request=http.Request('GET',url('account/exports/$exportId/download'));
    request.followRedirects=false;
    request.headers['Accept']='application/zip';
    if(token!=null)request.headers['Authorization']='Bearer $token';
    final result=await _http.send(request).then(http.Response.fromStream).timeout(const Duration(seconds:50));
    _ensureCurrent(generation);
    if(result.statusCode!=200)throw ApiException(result.statusCode,'Export is not yet available');
    final bytes=result.bodyBytes;
    if(bytes.length<4 || bytes[0]!=0x50 || bytes[1]!=0x4B) {
      throw const FormatException('Server did not return a ZIP archive');
    }
    return bytes;
  }

  /// User-chosen support image, attached using authenticated multipart data.
  Future<Map<String,dynamic>> multipartSupport({
    required Map<String,String> fields, Uint8List? image, String? filename,
  }) async {
    final generation = _sessionGeneration;
    _ensureCurrent(generation);
    final req=http.MultipartRequest('POST',url('support/tickets'));
    req.followRedirects=false;
    req.headers['Accept']='application/json';
    if(token!=null)req.headers['Authorization']='Bearer $token';
    req.headers['Idempotency-Key']=_uuid.v4();
    req.fields.addAll(fields);
    if(image!=null){
      if(image.length>2*1024*1024)throw const ApiException(413,'Image must be below 2 MB');
      final ext=(filename??'image.jpg').split('.').last.toLowerCase();
      if(!['png','jpg','jpeg','webp'].contains(ext))throw const ApiException(400,'Unsupported image format');
      req.files.add(http.MultipartFile.fromBytes('image',image,filename:'support.$ext'));
    }
    final response=await _http.send(req).then(http.Response.fromStream).timeout(const Duration(seconds:40));
    _ensureCurrent(generation);
    Map<String,dynamic> data;
    try{data=objJson(jsonDecode(response.body));}
    catch(_){throw ApiException(response.statusCode,'Invalid support response');}
    if(response.statusCode<200||response.statusCode>=300){
      throw ApiException(response.statusCode,'${data['error']??data['message']??'Support request failed'}',data);
    }
    return data;
  }
  void dispose(){
    if(_disposed)return;
    _disposed=true;_backgroundEnabled=false;
    _sessionGeneration++;_cancelReads();_readBackoff.clear();_transportCooldown.clear();_readFailures.clear();
    _activity=null;_activityAt=null;
    _http.close();
  }
}
