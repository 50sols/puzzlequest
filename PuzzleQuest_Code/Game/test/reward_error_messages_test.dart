import 'package:flutter_test/flutter_test.dart';
import 'package:puzzlequest_game/core/api.dart';
import 'package:puzzlequest_game/core/ads_service.dart';
import 'package:puzzlequest_game/core/reward_error_messages.dart';
void main(){
  test('HTTP 422 incompatible reward type identifies an outdated backend',(){
    final issue=ApiException(422,'The given data was invalid.',{
      'message':'The given data was invalid.',
      'errors':{'type':['The selected type is invalid.']},
    });
    expect(RewardedErrorMessages.explain(issue,arabic:true),contains('سيرفر'));
    expect(RewardedErrorMessages.explain(issue,arabic:false),contains('backend'));
  });
  test('extra shuffles are never granted from unsigned ad requests',(){
    expect(RewardedErrorMessages.explain(
      const ApiException(409,'shuffle_ad_required'),arabic:true),contains('إعلان'));
    expect(RewardedErrorMessages.explain(
      const ApiException(409,'shuffle_credit_available'),arabic:false),contains('verified'));
  });

  test('outdated server explains update instead of generic failure',(){
    final error=ApiException(400,'unsupported_ad_reward');
    expect(RewardedErrorMessages.explain(error,arabic:true),contains('سيرفر'));
    expect(RewardedErrorMessages.explain(error,arabic:false),contains('server'));
  });
  test('AdMob availability and rate limit errors are actionable',(){
    expect(RewardedErrorMessages.explain(
      const RewardedAdException('no_fill'),arabic:true),contains('إعلان'));
    expect(RewardedErrorMessages.explain(
      const RewardedAdException('in_progress'),arabic:false),contains('in progress'));
    expect(RewardedErrorMessages.explain(
      const ApiException(429,'rate limit'),arabic:false),contains('Too many'));
  });
}
