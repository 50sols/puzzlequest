import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:puzzlequest_game/core/models.dart';
import 'package:puzzlequest_game/widgets/puzzle_board_guides.dart';

const _jigsawSvg = '<svg xmlns="http://www.w3.org/2000/svg" '
    'width="30" height="30" viewBox="0 0 30 30">'
    '<path d="M 0 0 L 20 0 L 20 8 L 28 10 '
    'L 20 12 L 20 20 L 0 20 Z" fill="#fff"/></svg>';

void main() {
  test('uses the exact interlocking contour and padded target coordinates', () {
    final path = PuzzleBoardGuides.pathFromMaskSvg(
      _jigsawSvg, [50, 80, 30, 30],
    );
    expect(path.getBounds(), const Rect.fromLTRB(50, 80, 78, 100));
    expect(path.contains(const Offset(76, 90)), isTrue);
    expect(path.contains(const Offset(77, 82)), isFalse);
    expect(path.contains(const Offset(48, 90)), isFalse);
  });

  test('keeps the immutable mask_path in the piece manifest model', () {
    final piece = PuzzlePieceSpec.fromMap({
      'id': 'piece_000',
      'image_path': '16_pieces/piece_000.png',
      'mask_path': '16_masks_svg/piece_000.svg',
      'target_rect_px': [-65, -65, 370, 370],
      'snap_anchor_px': [0, 0],
    });
    expect(piece.maskPath, '16_masks_svg/piece_000.svg');
    final legacy = PuzzlePieceSpec.fromMap({
      'id': 'piece_000',
      'image_path': '16_pieces/piece_000.png',
      'target_rect_px': [-65, -65, 370, 370],
      'snap_anchor_px': [0, 0],
    });
    expect(legacy.maskPath, isEmpty);
  });

  test('rejects malformed or unsupported SVG rather than drawing wrong grids', () {
    expect(
      () => PuzzleBoardGuides.pathFromMaskSvg(
        '<svg><path d="M 0 0 C 10 10 20 10 30 30 Z"/></svg>',
        [0, 0, 30, 30],
      ),
      throwsFormatException,
    );
    expect(
      () => PuzzleBoardGuides.pathFromMaskSvg(_jigsawSvg, [0, 0, 10, 10]),
      throwsFormatException,
    );
    expect(
      () => PuzzleBoardGuides.pathFromMaskSvg('<svg/>', [0, 0, 30, 30]),
      throwsFormatException,
    );
  });

  testWidgets('exact piece contours paint at all 16/36/64/100 board sizes',
      (tester) async {
    final path = PuzzleBoardGuides.pathFromMaskSvg(
      _jigsawSvg, [0, 0, 30, 30],
    );
    for (final count in [16, 36, 64, 100]) {
      final contours = <String, Path>{
        for (var i = 0; i < count; i++) 'piece_$i': path,
      };
      await tester.pumpWidget(MaterialApp(home: Scaffold(
        body: SizedBox(width: 250, height: 250,
          child: CustomPaint(painter: PuzzleBoardGuides(
            boardSize: 960, contours: contours,
          )),
        ),
      )));
      final painter = tester.widget<CustomPaint>(find.byWidgetPredicate(
        (widget) => widget is CustomPaint &&
            widget.painter is PuzzleBoardGuides,
      )).painter! as PuzzleBoardGuides;
      expect(painter.contours.length, count);
      expect(tester.takeException(), isNull);
    }
  });
}
