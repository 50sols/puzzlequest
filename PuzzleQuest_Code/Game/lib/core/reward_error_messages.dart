import 'api.dart';
import 'ads_service.dart';

/// User-safe diagnostic mapping. Only a signed server SSV grants rewards.
class RewardedErrorMessages {
  const RewardedErrorMessages._();
  static String explain(Object error,{required bool arabic}) {
    if(error is String)return error;
    if(error is RewardedAdException){
      switch(error.code){
        case 'in_progress':
          return arabic?'في إعلان مكافأة آخر قيد التشغيل.':'Another rewarded ad is in progress.';
        case 'no_fill':
          return arabic?'مفيش إعلان متاح دلوقتي. حاول بعد شوية.':'No ad is available right now. Try later.';
        case 'not_ready':
          return arabic?'إعلانات المكافأة غير مفعّلة أو غير جاهزة حاليًا.':'Rewarded ads are disabled or not ready.';
        default:
          return arabic?'فشل تحميل أو عرض الإعلان. حاول تاني.':'Ad failed to load or display. Try again.';
      }
    }
    if(error is ApiException){
      switch(error.message){
        case 'unsupported_ad_reward':
          return arabic?'سيرفر اللعبة محتاج تحديث لدعم التخطي وزيادة الوقت بالإعلانات.'
            :'Game server update is required to support skip and extra-time ads.';
        case 'paid_ads_not_approved':
        case 'rewarded_disabled':
        case 'admob_not_configured':
          return arabic?'إعلانات المكافأة مش مفعّلة من إعدادات السيرفر حاليًا.'
            :'Rewarded ads are currently disabled in server settings.';
        case 'attempt_not_eligible':
          return arabic?'المحاولة دي مش متاحة لمكافآت الإعلانات. افتح مرحلة جديدة.'
            :'This attempt cannot earn ad rewards. Start an eligible attempt.';
        case 'ad_configuration_changed':
          return arabic?'إعدادات الإعلانات اتغيرت. افتح المرحلة من جديد.'
            :'Ad configuration changed. Reopen the level.';
        case 'skip_already_completed':
          return arabic?'اكتملت بالفعل مشاهدات تخطي المرحلة.'
            :'All stage-skip ads have already been verified.';
        case 'shuffle_ad_required':
          return arabic?'انتهت الخلطة المجانية. شاهد إعلان مكافأة معتمد للخلط مرة أخرى.'
            :'Free shuffle used. Watch a verified rewarded ad for another shuffle.';
        case 'shuffle_free_first':
          return arabic?'أول خلطة في المحاولة مجانية، لا تحتاج إعلانًا.'
            :'The first shuffle is free; no ad needed.';
        case 'shuffle_credit_available':
          return arabic?'عندك خلطة بإعلان معتمد لم تستخدمها.'
            :'A verified shuffle credit is ready to use.';
      }
      if(error.status==422){
        final fields=objJson(error.payload['errors']);
        if(fields.containsKey('type')){
          return arabic
            ?'سيرفر اللعبة مش محدث لدعم نوع إعلان المكافأة ده. ثبّت تحديث الباك إند من لوحة الإدارة قبل تجربة التخطي أو الوقت أو الخلط بإعلان.'
            :'Game server does not support this rewarded ad type yet. Install the backend Admin update.';
        }
        if(fields.containsKey('attempt_id')){
          return arabic?'السيرفر رفض رقم محاولة اللعبة؛ افتح المرحلة مرة أخرى بعد تحديث السيرفر.'
            :'Server rejected this game attempt. Reopen the level after updating the backend.';
        }
        return arabic?'السيرفر رفض بيانات طلب الإعلان (422). راجع إصدار الباك إند وإعدادات الإعلانات.'
          :'Reward request rejected (422). Check deployed backend version and ad settings.';
      }
      if(error.status==429)return arabic?'طلبات كتير في وقت قصير. حاول بعد شوية.'
        :'Too many requests. Please try again shortly.';
      if(error.status==0)return arabic?'تعذّر الاتصال بالسيرفر. راجع الإنترنت وحاول تاني.'
        :'Cannot connect to the server. Check your connection and retry.';
      if(error.status>=500)return arabic?'السيرفر مش قادر يكمل طلب الإعلان حاليًا. حاول بعد شوية.'
        :'The server cannot process this ad request right now.';
      return arabic?'طلب المكافأة فشل (رمز ${error.status}). حاول تاني.'
        :'Reward request failed (HTTP ${error.status}). Please retry.';
    }
    return arabic?'تعذّر إتمام العملية. حاول مرة تانية.'
      :'Couldn’t complete the action. Please try again.';
  }
}
