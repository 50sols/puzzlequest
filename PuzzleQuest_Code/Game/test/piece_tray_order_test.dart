import 'package:flutter_test/flutter_test.dart';
import 'package:puzzlequest_game/game/piece_tray_order.dart';

void main(){
  test('Initial tray uses a non-sequential deterministic order per attempt',(){
    final pieces=List.generate(36,(i)=>'piece_${i.toString().padLeft(3,'0')}');
    final first=initialPuzzleTrayOrder(pieces,'attempt-123');
    expect(first,isNot(equals(pieces)));
    expect(first.toSet(),equals(pieces.toSet()));
    expect(initialPuzzleTrayOrder(pieces,'attempt-123'),equals(first));
    expect(initialPuzzleTrayOrder(pieces,'another-attempt'),isNot(equals(first)));
    expect(pieces.first,'piece_000');
  });
  test('Empty and single-piece tray are unchanged',(){
    expect(initialPuzzleTrayOrder([], 'a'),isEmpty);
    expect(initialPuzzleTrayOrder(['piece_000'],'b'),['piece_000']);
  });
}
