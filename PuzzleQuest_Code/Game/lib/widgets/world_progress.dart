import '../core/models.dart';

/// Presentation-only stage completion; never mints coins, stars or unlocks.
class WorldProgress {
  const WorldProgress({required this.completed,required this.total,required this.confirmed});
  final int completed,total;
  final bool confirmed;
  static WorldProgress forWorld(List<LevelSpec> levels,String id,Set<Object?> completed,
      {required bool confirmed}) {
    final published=levels.where((level)=>level.worldId==id&&level.published);
    return WorldProgress(
      completed:published.where((l)=>completed.contains(l.id)).length,
      total:published.length,confirmed:confirmed);
  }
  int get percent => confirmed&&total>0
    ?((completed*100)/total).round().clamp(0,100):0;
  double get illuminatedFraction => percent / 100.0;
  double get illumination => confirmed&&total>0 ?0.22+0.78*(percent/100):0.22;
}
