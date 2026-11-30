import 'package:flutter/material.dart';

/// The board overlay uses the *same per-piece SVG cut paths* as the published
/// puzzle assets. Grid lines would be incorrect for interlocking jigsaw tabs.
class PuzzleBoardGuides extends CustomPainter {
  const PuzzleBoardGuides({required this.boardSize, required this.contours});

  /// Board coordinates (960 px for current content), not screen pixels.
  final double boardSize;
  final Map<String, Path> contours;

  /// Read the Studio's validated, polygon-only SVG mask. Its path coordinates
  /// are local to [targetRect] and are translated into authoritative board
  /// coordinates, including the padding around each interlocking piece.
  ///
  /// We intentionally don't render SVG markup or infer geometry from a square
  /// grid. Only M/L/Z paths from the exported content format are accepted.
  static Path pathFromMaskSvg(String svg, List<double> targetRect) {
    if (targetRect.length != 4 || targetRect.any((v) => !v.isFinite) ||
        targetRect[2] <= 0 || targetRect[3] <= 0) {
      throw const FormatException('Invalid puzzle mask target rectangle');
    }
    final matches = RegExp(
      r'<path\b[^>]*\bd\s*=\s*"([^"]+)"', caseSensitive: false,
    ).allMatches(svg).toList();
    if (matches.length != 1) {
      throw const FormatException('Expected one puzzle mask path');
    }
    final data = matches.single.group(1)!;
    final tokenPattern = RegExp(
      r'[MLZ]|[-+]?(?:\d+\.?\d*|\.\d+)(?:[eE][-+]?\d+)?',
    );
    if (data.replaceAll(tokenPattern, '').replaceAll(RegExp(r'[\s,]'), '').isNotEmpty) {
      throw const FormatException('Unsupported puzzle mask path command');
    }
    final tokens = tokenPattern.allMatches(data).map((m) => m.group(0)!).toList();
    final local = Path();
    var i = 0;
    var pointCount = 0;
    var closed = false;
    while (i < tokens.length) {
      final command = tokens[i++];
      if (command == 'Z') {
        if (i != tokens.length) {
          throw const FormatException('Unexpected commands after mask closure');
        }
        local.close();
        closed = true;
        break;
      }
      if (command != 'M' && command != 'L' || i + 1 >= tokens.length) {
        throw const FormatException('Invalid puzzle mask point');
      }
      final x = double.tryParse(tokens[i++]);
      final y = double.tryParse(tokens[i++]);
      if (x == null || y == null || !x.isFinite || !y.isFinite ||
          x < -1 || y < -1 || x > targetRect[2] + 1 ||
          y > targetRect[3] + 1) {
        throw const FormatException('Puzzle mask point is out of bounds');
      }
      if (pointCount == 0 && command == 'M') {
        local.moveTo(x, y);
      } else if (pointCount > 0 && command == 'L') {
        local.lineTo(x, y);
      } else {
        throw const FormatException('Invalid puzzle mask start');
      }
      pointCount++;
      if (pointCount > 4096) {
        throw const FormatException('Puzzle mask has too many points');
      }
    }
    if (!closed || pointCount < 4) {
      throw const FormatException('Incomplete puzzle mask contour');
    }
    return Path()..addPath(local, Offset(targetRect[0], targetRect[1]));
  }

  @override
  void paint(Canvas canvas, Size size) {
    if (boardSize <= 0 || size.isEmpty || contours.isEmpty) return;
    canvas.save();
    canvas.clipRect(Offset.zero & size);
    canvas.scale(size.width / boardSize, size.height / boardSize);
    // Keep the guide readable on the dimmed master image at every board size.
    final strokeScale = boardSize / size.width;
    final shadow = Paint()
      ..style = PaintingStyle.stroke
      ..strokeJoin = StrokeJoin.round
      ..strokeCap = StrokeCap.round
      ..strokeWidth = 3 * strokeScale
      ..color = Colors.black.withValues(alpha: .80);
    final highlight = Paint()
      ..style = PaintingStyle.stroke
      ..strokeJoin = StrokeJoin.round
      ..strokeCap = StrokeCap.round
      ..strokeWidth = 1.35 * strokeScale
      ..color = Colors.white.withValues(alpha: .83);
    for (final path in contours.values) {
      canvas.drawPath(path, shadow);
      canvas.drawPath(path, highlight);
    }
    canvas.restore();
  }

  @override
  bool shouldRepaint(covariant PuzzleBoardGuides old) =>
      old.boardSize != boardSize || !identical(old.contours, contours);
}
