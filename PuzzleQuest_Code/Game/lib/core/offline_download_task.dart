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
    const requiredViews=35;
    final count=(data['verified'] as num?)?.toInt()??0;
    return OfflineDownloadTask(
      id:'${data['challenge_id']??''}',
      worldId:'${data['world_id']??''}',
      verified:count.clamp(0,requiredViews).toInt(),
      required:requiredViews,
      ready:count==requiredViews && data['ready']==true,
    );
  }
}
