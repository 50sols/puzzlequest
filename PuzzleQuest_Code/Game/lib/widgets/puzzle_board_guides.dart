import 'dart:math' as math;
import 'package:flutter/material.dart';

/// Clear placement boundaries in the original 16/36/64/100 piece grid.
/// Authoritative snap anchors and PNG alpha shapes are unchanged.
class PuzzleBoardGuides extends CustomPainter {
  const PuzzleBoardGuides({required this.pieceCount});
  final int pieceCount;
  int get columns=>math.sqrt(pieceCount).round().clamp(1,100);
  @override void paint(Canvas canvas,Size size){
    if(size.isEmpty || pieceCount<2)return;
    final count=columns;
    final dark=Paint()..color=Colors.black.withValues(alpha:.80)
      ..strokeWidth=3;
    final bright=Paint()..color=Colors.white.withValues(alpha:.83)
      ..strokeWidth=1.35;
    for(var i=1;i<count;i++){
      final x=i*size.width/count,y=i*size.height/count;
      for(final p in [dark,bright]){
        canvas.drawLine(Offset(x,0),Offset(x,size.height),p);
        canvas.drawLine(Offset(0,y),Offset(size.width,y),p);
      }
    }
  }
  @override bool shouldRepaint(covariant PuzzleBoardGuides old)=>
    old.pieceCount!=pieceCount;
}
