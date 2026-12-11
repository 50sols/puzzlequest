/// Server-derived per-world one-time offline download ticket.
/// The UI never treats SDK ad callbacks or local progress as an unlock.
class OfflineDownloadTask {
  const OfflineDownloadTask({
    required this.id,required this.worldId,
    required this.verified,required this.required,required this.ready,
  });
  final String id,worldId;
  final int verified,required;
  final bool ready;

  factory OfflineDownloadTask.fromServer(Map<String,dynamic> data){
    // The backend controls the requirement; 35 is the legacy API fallback.
    // Never use a value supplied by an ad callback as the required amount.
    final supplied=data['required'];
    final parsed=supplied is num ?supplied.toInt()
      :int.tryParse('${supplied??''}');
    final requiredViews=parsed!=null && parsed>=1 && parsed<=1000 ?parsed:35;
    final rawCount=(data['verified'] as num?)?.toInt()??0;
    return OfflineDownloadTask(
      id:'${data['challenge_id']??''}',
      worldId:'${data['world_id']??''}',
      verified:rawCount.clamp(0,requiredViews).toInt(),
      required:requiredViews,
      ready:rawCount==requiredViews && data['ready']==true,
    );
  }
}
