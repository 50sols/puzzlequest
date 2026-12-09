import 'package:flutter/foundation.dart';
import 'package:flutter/services.dart';

/// Native Meta App Events bridge. Meta's automatic install/launch events are
/// registered by Android itself when this build contains the right Meta IDs.
class MetaAppEvents {
  const MetaAppEvents._();
  static const MethodChannel _channel=MethodChannel('puzzlequest/meta_events');

  static Map<String,dynamic>? levelPayload({
    required String worldId, required String levelCode, required int stars,
  }) {
    final valid=RegExp(r'^[a-zA-Z0-9_-]{1,64}$');
    if(!valid.hasMatch(worldId) || !valid.hasMatch(levelCode) ||
       stars<1 || stars>3)return null;
    return {'world_id':worldId,'level_code':levelCode,'stars':stars};
  }

  static Future<bool> levelCompleted({
    required String worldId,required String levelCode,required int stars,
  }) async {
    if(kIsWeb || defaultTargetPlatform!=TargetPlatform.android)return false;
    final payload=levelPayload(worldId:worldId,levelCode:levelCode,stars:stars);
    if(payload==null)return false;
    try{
      return await _channel.invokeMethod<bool>('levelCompleted',payload)
        .timeout(const Duration(seconds:2))??false;
    }catch(_){return false;}
  }
}
