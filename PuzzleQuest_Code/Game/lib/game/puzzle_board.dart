import 'dart:async';
import 'dart:typed_data';
import 'dart:ui' as ui;
import 'package:flame/components.dart';
import 'package:flame/game.dart';
import 'package:flutter/material.dart';
import '../core/models.dart';

/// Flame owns render order and transparent PNG alpha composition of all placed
/// pieces; input and board-coordinate conversion are owned by Flutter's board
/// DragTarget. No rotation is performed: snap anchors remain in 960px space.
class PuzzleBoardGame extends FlameGame {
  PuzzleBoardGame(this.manifest, this.pieceImages, {this.restoredPieces = const [],this.predecode=false});
  final bool predecode;
  bool _released=false;
  final Map<String,ui.Image> _textures={};
  final Map<String,Future<ui.Image>> _decoding={};
  final Completer<void> _readyForChallenge=Completer<void>();
  Future<void> get readyForChallenge=>_readyForChallenge.future;
  final List<PuzzlePieceSpec> restoredPieces;
  final PuzzleManifest manifest;
  final Map<String, Uint8List> pieceImages;
  final Map<String, SpriteComponent> _components = {};
  final Map<String, PuzzlePieceSpec> _specs = {};
  @override
  Color backgroundColor() => Colors.transparent;

  @override
  Future<void> onLoad() async {
    await super.onLoad();
    try {
      if(predecode){
        for(var offset=0;offset<manifest.pieces.length;offset+=4){
          await Future.wait(manifest.pieces.skip(offset).take(4).map(_texture));
        }
      }
      for(final piece in restoredPieces){await place(piece);}
      if(!_readyForChallenge.isCompleted)_readyForChallenge.complete();
    }catch(error,stack){
      if(predecode&&!_readyForChallenge.isCompleted){_readyForChallenge.completeError(error,stack);}else{rethrow;}
    }
  }

  @override
  void onGameResize(Vector2 size) {
    super.onGameResize(size);
    final scale = size.x / manifest.boardSize;
    for (final entry in _components.entries) {
      final piece = _specs[entry.key]!;
      entry.value.position = Vector2(piece.target[0]*scale,piece.target[1]*scale);
      entry.value.size = Vector2(piece.target[2]*scale,piece.target[3]*scale);
    }
  }

  Future<ui.Image> _texture(PuzzlePieceSpec piece) async {
    final cached=_textures[piece.id];if(cached!=null)return cached;
    final pending=_decoding[piece.id];if(pending!=null)return pending;
    final future=_decode(piece);_decoding[piece.id]=future;
    try{return await future;}finally{_decoding.remove(piece.id);}
  }
  Future<ui.Image> _decode(PuzzlePieceSpec piece) async {
    final bytes = pieceImages[piece.id];
    if (bytes == null) throw StateError('Missing piece image ${piece.id}');
    // dart:ui.decodeImageFromList takes a callback and returns void in Flutter
    // 3.47. Decode a single PNG frame explicitly and keep its Image for Flame.
    final codec = await ui.instantiateImageCodec(bytes);
    late final ui.Image image;
    try {
      image = (await codec.getNextFrame()).image;
    } finally {
      codec.dispose();
    }
    if(_released){image.dispose();throw StateError('Board was closed');}
    _textures[piece.id]=image;return image;
  }
  Future<void> place(PuzzlePieceSpec piece) async {
    if(_released||_components.containsKey(piece.id))return;
    final image=await _texture(piece);
    if(_released||_components.containsKey(piece.id))return;
    final scale = size.x > 0 ? size.x / manifest.boardSize : 1.0;
    final sprite = SpriteComponent(sprite:Sprite(image),
      position:Vector2(piece.target[0]*scale,piece.target[1]*scale),
      size:Vector2(piece.target[2]*scale,piece.target[3]*scale),
      priority:piece.id.hashCode & 0x7fffffff);
    _components[piece.id]=sprite;_specs[piece.id]=piece;
    await add(sprite);
  }
  /// Called after the board widget is removed; no sprite may draw these images again.
  void releaseTextures(){
    if(_released)return;_released=true;
    for(final image in _textures.values){image.dispose();}
    _textures.clear();_components.clear();_specs.clear();
  }
}
