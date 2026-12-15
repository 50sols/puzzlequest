import 'dart:convert';
import 'package:shared_preferences/shared_preferences.dart';
import 'package:uuid/uuid.dart';
import 'models.dart';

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
    if (!placed.add(p.id)) return;
    events.add({'event_id':_uuid.v4(),'piece_id':p.id,'anchor':p.anchor});
    await persist();
  }
  Future<void> persist() async {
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
