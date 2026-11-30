import 'dart:convert';
import 'dart:math' as math;
import 'package:crypto/crypto.dart';

/// Free visual randomization of the initial tray, stable for a specific
/// gameplay attempt. Never changes immutable IDs, anchors or purchase state.
List<String> initialPuzzleTrayOrder(List<String> ids,String attemptId){
  final original=List<String>.of(ids);
  if(original.length<2)return original;
  final digest=sha256.convert(utf8.encode(attemptId)).bytes;
  var seed=0;
  for(var i=0;i<4;i++)seed=(seed<<8)|digest[i];
  final randomized=List<String>.of(ids)..shuffle(math.Random(seed));
  if(_sameOrder(randomized,original)){
    randomized.add(randomized.removeAt(0));
  }
  return randomized;
}
bool _sameOrder(List<String> a,List<String> b){
  if(a.length!=b.length)return false;
  for(var i=0;i<a.length;i++)if(a[i]!=b[i])return false;
  return true;
}
