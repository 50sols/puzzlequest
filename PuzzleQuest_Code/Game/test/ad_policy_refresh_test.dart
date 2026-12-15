import 'dart:async';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:puzzlequest_game/core/api.dart';
import 'package:puzzlequest_game/core/ad_policy.dart';

void main(){
  test('ad refresh coalesces but never applies stale account policy',()async{
    final old=Completer<http.Response>();var calls=0;
    final api=ApiClient(client:MockClient((request)async{
      calls++;
      if(request.headers['Authorization']=='Bearer first')return old.future;
      return http.Response('{"production_live":false,"units":{}}',200);
    }))..token='first';
    addTearDown(api.dispose);
    final policy=PuzzleAdPolicy.instance;
    final first=policy.refresh(api);
    final duplicate=policy.refresh(api);
    expect(identical(first,duplicate),isTrue);
    api.token='second';
    await policy.refresh(api);
    old.complete(http.Response('{"production_live":true,"units":{"android_rewarded":"old"}}',200));
    await first;
    expect(calls,2);
    expect(policy.productionLive,isFalse);
    expect(policy.units,isEmpty);
  });
}
