import 'dart:convert';
import 'package:shared_preferences/shared_preferences.dart';
import 'package:uuid/uuid.dart';
import 'models.dart';

/// Account-specific pointers prevent one player from replacing another's
/// saved attempt. Legacy pointers may only be adopted after a server lookup.
class AttemptStorage {
  static const activePrefix='pq.active_attempt.';
  /// The creation key remains durable until both the offline snapshot and
  /// the attempt pointer are saved. Never orphan a successful server create.
  static Future<void> saveAttempt(SharedPreferences prefs,{required String pointerKey,
      required String id,required Map<String,dynamic> snapshot,String? creationKey})async{
    if(snapshot['offline']==true){
      if(!await prefs.setString('pq.attempt_snapshot.$id',jsonEncode(snapshot)))throw StateError('Unable to persist attempt snapshot');
    }
    if(!await prefs.setString(pointerKey,id))throw StateError('Unable to persist attempt pointer');
    if(creationKey!=null)await prefs.remove(creationKey);
  }
  static String ownerScope(Object? playerId) =>
      playerId==null?'device':Uri.encodeComponent('$playerId');
  static String scoped(String legacyKey,String scope) {
    final separator=legacyKey.lastIndexOf('.');
    return '${legacyKey.substring(0,separator+1)}owner:$scope.${legacyKey.substring(separator+1)}';
  }
  static bool visibleActiveKey(String key,String scope) {
    if(!key.startsWith(activePrefix))return false;
    final suffix=key.substring(activePrefix.length);
    return !suffix.startsWith('owner:')||suffix.startsWith('owner:$scope.');
  }
}

/// Append-only local placement journal; never claims rewards locally.
class PlacementJournal {
  PlacementJournal(this.attemptId, {this.offlineTicket=false});
  final String attemptId;
  final bool offlineTicket;
  final List<Map<String,dynamic>> events = [];
  final Set<String> placed = {};
  static const _uuid = Uuid();
  int elapsedMs = 0;
  bool serverConfirmed = false;
  Future<void> _writes=Future<void>.value();
  /// Events are persisted before submission; an uncertain request may be
  /// retried using the same IDs, never a second wallet/placement operation.
  Future<void> markAcknowledged() async {
    events.clear();
    await persist();
  }
  Future<void> acknowledgePieces(Set<String> pieceIds) async {
    events.removeWhere((event)=>pieceIds.contains('${event['piece_id']}'));
    await persist();
  }
  Future<void> add(PuzzlePieceSpec p) async {
    if (serverConfirmed||!placed.add(p.id)) return;
    final event={'event_id':_uuid.v4(),'piece_id':p.id,'anchor':p.anchor};
    events.add(event);
    try{await persist();}catch(_){
      // A failed durable reservation must not remove the piece from the tray.
      events.remove(event);
      placed.remove(p.id);
      rethrow;
    }
  }
  Future<void> persist() async {
    if(serverConfirmed)return;
    final snapshot=jsonEncode({
      'attempt_id':attemptId,'offline_ticket':offlineTicket,
      'events':events,'placed':placed.toList(),'elapsed_ms':elapsedMs,
    });
    final next=_writes.catchError((Object _){}).then((_)async{
      final prefs=await SharedPreferences.getInstance();
      if(!await prefs.setString('pq.attempt.$attemptId',snapshot))throw StateError('Unable to persist placement journal');
    });
    _writes=next;
    await next;
  }
  static Future<PlacementJournal> restore(String attemptId) async {
    final prefs=await SharedPreferences.getInstance();
    final json=prefs.getString('pq.attempt.$attemptId');
    if (json==null) return PlacementJournal(attemptId);
    final data=obj(jsonDecode(json));
    final journal=PlacementJournal(attemptId, offlineTicket:data['offline_ticket']==true);
    journal.events.addAll(arr(data['events']).map((x)=>obj(x)));
    journal.placed.addAll(arr(data['placed']).map((x)=>'$x'));
    journal.elapsedMs=number(data['elapsed_ms']);
    return journal;
  }
  Future<void> discardAfterServerConfirmation() async {
    serverConfirmed=true;
    await _writes.catchError((Object _){});
    await (await SharedPreferences.getInstance()).remove('pq.attempt.$attemptId');
  }
}
