<?php
namespace App\Http\Controllers;

use App\Services\{Fcm,Notifications,Settings,WorldNotificationImage};
use App\Support\Json;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{DB,Crypt};
use Illuminate\Support\Str;

final class AdminPushTestController extends Controller {
    public function send(Request $r,Fcm $fcm,Notifications $notifications,Settings $settings) {
        $admin=$r->attributes->get('admin');
        abort_unless($admin&&$admin->role==='owner',403);
        $d=$r->validate([
            'user_id'=>'required|integer|exists:users,id',
            'title'=>'required|string|min:2|max:100',
            'body'=>'required|string|min:2|max:300',
            'confirmed'=>'required|accepted',
            'world_id'=>'nullable|string|max:100',
        ]);
        if(time()-(int)$r->session()->get('admin_reauth_at',0)>600)
            return redirect('/admin/module/12')->withErrors(['push'=>'أعد تأكيد كلمة مرور المالك قبل إرسال الاختبار.']);
        $user=DB::table('users')->find($d['user_id']);
        $prefs=Json::read($user->preferences?:'{}');
        if($user->status!=='active'||!($prefs['push']??false))
            return redirect('/admin/module/12')->withErrors(['push'=>'اللاعب غير نشط أو لم يمنح موافقة إشعارات Push.']);
        $device=DB::table('push_devices')->where('user_id',$user->id)
            ->where('active',true)->where('permission',true)->orderByDesc('updated_at')->first();
        if(!$device)
            return redirect('/admin/module/12')->withErrors(['push'=>'لا يوجد جهاز مسجل وافق على استقبال Push لهذا المستخدم.']);
        try{$fcm->credentials();}
        catch(\Throwable $e){return redirect('/admin/module/12')->withErrors(['push'=>'إعداد Firebase FCM غير مكتمل؛ لم يتم الإرسال.']);}
        $image=null;
        if(!empty($d['world_id']))$image=app(WorldNotificationImage::class)->resolve($d['world_id']);
        $logical='admin-push-test:'.Str::uuid();
        $title=['ar'=>$d['title'],'en'=>$d['title']];
        $body=['ar'=>$d['body'],'en'=>$d['body']];
        $notifications->inbox((int)$user->id,$logical,'system',$title,$body,['screen'=>'inbox']);
        $accepted=false;
        $providerHttp=null;
        $providerError=null;
        $providerId=null;
        try{
            // One permitted device only, no retries for ambiguous responses.
            $result=$fcm->send(Crypt::decryptString($device->token),
                ['title'=>$d['title'],'body'=>$d['body']],
                array_filter(['logical_id'=>$logical,'screen'=>'inbox','test'=>'1',
                    'image_url'=>$image],fn($v)=>$v!==null));
            $accepted=(bool)($result['accepted']??false);
            $providerHttp=(int)($result['status']??0);
            $providerError=$result['error']??null;
            if($accepted&&is_string($result['name']??null))
                $providerId=substr($result['name'],-40);
            if(!$accepted&&in_array($result['error']??null,['UNREGISTERED','INVALID_ARGUMENT'],true))
                DB::table('push_devices')->where('id',$device->id)->update(['active'=>false,'updated_at'=>now()]);
        }catch(\Throwable $e){
            $accepted=false;
            // Keep transport errors generic and never expose credentials,
            // private keys, tokens or upstream response bodies.
            $providerError='TRANSPORT_ERROR';
        }
        $settings->audit((int)$admin->id,'admin.push_test',(string)$user->id,[
            'provider_accepted'=>$accepted,'provider_http'=>$providerHttp,
            'provider_error'=>$providerError,'provider_message_id'=>$providerId,
            'device_count'=>1,'device_platform'=>$device->platform,
            'device_registered_at'=>$device->updated_at,
            'device_receipt_verified'=>false,
            'world_id'=>$d['world_id']??null,
        ]);
        return $accepted
            ?redirect('/admin/module/12')->with('success',
                'قبل Firebase طلب الإرسال (HTTP '.$providerHttp.'). هذا لا يثبت وصول الإشعار للهاتف؛ اختبره والتطبيق مفتوح ومغلق وراجع سجل الاختبارات بالأسفل.')
            :redirect('/admin/module/12')->withErrors([
                'push'=>'لم يقبل Firebase اختبار الإرسال ('.($providerHttp?:'خطأ اتصال').
                    ', '.($providerError?:'غير معروف').'). راجع سجل الاختبار، أذونات الجهاز وإعدادات FCM.',
            ]);
    }
}
