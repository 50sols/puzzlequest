import 'dart:convert';
import 'dart:math' as math;
import 'package:flutter/services.dart';

Map<String, dynamic> obj(dynamic input) => input is Map
    ? Map<String, dynamic>.from(input) : <String, dynamic>{};
List<dynamic> arr(dynamic input) => input is List ? input : const [];
int number(dynamic input, [int fallback = 0]) => input is num ? input.toInt() : int.tryParse('$input') ?? fallback;
String localized(dynamic value, bool arabic) {
  if (value is Map) return '${value[arabic ? 'ar' : 'en'] ?? value['en'] ?? value['ar'] ?? ''}';
  return '${value ?? ''}';
}

class PuzzlePieceSpec {
  const PuzzlePieceSpec({required this.id, required this.imagePath,
    required this.target, required this.anchor, this.maskPath = ''});
  final String id;
  final String imagePath;
  final String maskPath;
  final List<double> target;
  final List<double> anchor;
  factory PuzzlePieceSpec.fromMap(Map<String,dynamic> data) => PuzzlePieceSpec(
    id: '${data['id']}',
    imagePath: '${data['image_path']}',
    maskPath: '${data['mask_path'] ?? ''}',
    target: arr(data['target_rect_px']).map((x)=>(x as num).toDouble()).toList(),
    anchor: arr(data['snap_anchor_px']).map((x)=>(x as num).toDouble()).toList(),
  );
}

class PuzzleManifest {
  const PuzzleManifest({required this.boardSize, required this.threshold, required this.pieces});
  final double boardSize;
  final double threshold;
  final List<PuzzlePieceSpec> pieces;
  factory PuzzleManifest.fromMap(Map<String,dynamic> data) => PuzzleManifest(
    boardSize: (arr(data['board_size_px']).first as num).toDouble(),
    threshold: (data['snap_threshold_board_px'] as num).toDouble(),
    pieces: arr(data['pieces']).map((x)=>PuzzlePieceSpec.fromMap(obj(x))).toList(),
  );
  bool get valid => pieces.isNotEmpty && boardSize > 0 && threshold > 0 &&
      pieces.every((p)=>p.id.isNotEmpty && !p.imagePath.contains('..') &&
        (p.maskPath.isEmpty || (p.maskPath.endsWith('.svg') &&
          !p.maskPath.contains('..') && !p.maskPath.startsWith('/') &&
          !p.maskPath.contains('\\'))) &&
        p.target.length == 4 && p.target[2] > 0 && p.target[3] > 0 &&
        p.anchor.length == 2 && p.anchor.every((v)=>v.isFinite && v>=0 && v<boardSize) &&
        p.target.every((v)=>v.isFinite)) &&
      pieces.map((e)=>e.id).toSet().length == pieces.length;
}

/// Display helpers; server enforces the same policies independently.
class PuzzleGameplayPolicy {
  static int durationSeconds(int pieces) => pieces<=16?120:pieces<=32?150:240;
  static int skipAdsRequired(int pieces) => pieces<=16?16:pieces<=32?30:50;
  static bool hasCoinCrown(int verifiedCoins) => verifiedCoins>=10000;
}

class LevelSpec {
  const LevelSpec({required this.id,required this.code,required this.worldId,
    required this.pieceCount,required this.limit,required this.three,required this.two,
    required this.assetFolder,required this.published,required this.unlocked,
    this.assets = const {}, this.revision = '', this.title = const {},this.remoteManifest = const {}});
  final String id, code, worldId, assetFolder, revision;
  final int pieceCount, limit, three, two;
  final bool published, unlocked;
  final Map<String,dynamic> title;
  /// Each content revision pins URL + SHA-256 for every file.
  final Map<String,dynamic> assets;
  final Map<String,dynamic> remoteManifest;
  factory LevelSpec.fromCatalog(Map<String,dynamic> data) => LevelSpec(
    id: '${data['id']}',code: '${data['display_code']}', worldId: '${data['world_id']}',
    assetFolder: '', pieceCount: number(data['piece_count']),
    limit: PuzzleGameplayPolicy.durationSeconds(number(data['piece_count'])),
    three: number(data['three_star_seconds']), two: number(data['two_star_seconds']),
    published: true, unlocked: data['unlocked'] == true,
    assets: obj(data['assets']), revision: '${data['revision'] ?? ''}',title: obj(data['title']),remoteManifest: obj(data['manifest']),
  );
  factory LevelSpec.fromBundle(Map<String,dynamic> data) => LevelSpec(
    id:'${data['level_id']}',code:'${data['display_code']}',worldId:'${data['world_id']}',
    assetFolder:'${data['level_folder']}',pieceCount:number(data['selected_piece_count']),
    limit:PuzzleGameplayPolicy.durationSeconds(number(data['selected_piece_count'])),
    three: math.min(number(obj(data['rating_time_thresholds_seconds'])['three_stars']),
      (PuzzleGameplayPolicy.durationSeconds(number(data['selected_piece_count']))*.6).floor()),
    two: math.min(number(obj(data['rating_time_thresholds_seconds'])['two_stars']),
      (PuzzleGameplayPolicy.durationSeconds(number(data['selected_piece_count']))*.8).floor()),
    published:data['published_at_launch']==true,
    unlocked:number(data['world_level_number'])==1,
    title:{'en':'Level ${data['display_code']}','ar':'المرحلة ${data['display_code']}'},
  );
  String get bundledManifest => 'assets/puzzles/$assetFolder/$pieceCount.manifest.v1.json';
  String get bundledMaster => 'assets/puzzles/$assetFolder/master.png';
  String bundledPiece(PuzzlePieceSpec piece) => 'assets/puzzles/$assetFolder/${piece.imagePath}';
  bool get downloadable => assets.isNotEmpty;

  /// Local practice uses only bundled files and does not alter any server
  /// catalogue revision, signature, or verified unlock state.
  LevelSpec withUnlocked(bool value) => LevelSpec(
    id: id, code: code, worldId: worldId,
    pieceCount: pieceCount, limit: limit, three: three, two: two,
    assetFolder: assetFolder, published: published, unlocked: value,
    assets: assets, revision: revision, title: title, remoteManifest: remoteManifest,
  );
}

class LocalCatalog {
  static Future<List<LevelSpec>> load() async {
    final data = obj(jsonDecode(await rootBundle.loadString('assets/config/level_catalog.json')));
    return arr(data['levels']).map((x)=>LevelSpec.fromBundle(obj(x))).toList();
  }
}

class PuzzleRating {
  static int calculate({required int activeSeconds,required int limit,
    required int three,required int two,required int aids,required bool completed}) {
    if (!completed || activeSeconds >= limit) return 0;
    if (aids == 0 && activeSeconds <= three) return 3;
    if (aids <= 1 && activeSeconds <= two) return 2;
    return 1;
  }
  static int score({required int activeSeconds,required int limit,required int aids,required bool completed}) {
    if (!completed || activeSeconds >= limit) return 0;
    final speed = (500 * (1 - activeSeconds / limit)).clamp(0, 500).floor();
    return (1000 + speed - aids * 100).clamp(0,1500);
  }
}
