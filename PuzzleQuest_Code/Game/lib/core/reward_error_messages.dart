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
