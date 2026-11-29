<?php
namespace App\Http\Controllers;

use App\Services\{Fcm,Notifications,Settings};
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
        ]);
        if(time()-(int)$r->session()->get('admin_reauth_at',0)>600)
            return redirect('/admin/module/12')->withErrors(['push'=>'أعد تأكيد كلمة مرور المالك قبل إرسال الاختبار.']);
        $user=DB::table('users')->find($d['user_id']);
        $prefs=Json::read($user->preferences?:'{}');
        if($user->status!=='active'||$user->is_guest||!($prefs['push']??false))
            return redirect('/admin/module/12')->withErrors(['push'=>'اللاعب غير نشط أو لم يمنح موافقة إشعارات Push.']);
        $device=DB::table('push_devices')->where('user_id',$user->id)
            ->where('active',true)->where('permission',true)->orderByDesc('updated_at')->first();
        if(!$device)
            return redirect('/admin/module/12')->withErrors(['push'=>'لا يوجد جهاز مسجل وافق على استقبال Push لهذا المستخدم.']);
        try{$fcm->credentials();}
        catch(\Throwable $e){return redirect('/admin/module/12')->withErrors(['push'=>'إعداد Firebase FCM غير مكتمل؛ لم يتم الإرسال.']);}
        $logical='admin-push-test:'.Str::uuid();
        $title=['ar'=>$d['title'],'en'=>$d['title']];
        $body=['ar'=>$d['body'],'en'=>$d['body']];
        $notifications->inbox((int)$user->id,$logical,'system',$title,$body,['screen'=>'inbox']);
        try{
            // One permitted device only, no retries for ambiguous responses.
            $result=$fcm->send(Crypt::decryptString($device->token),
                ['title'=>$d['title'],'body'=>$d['body']],
                ['logical_id'=>$logical,'screen'=>'inbox','test'=>'1']);
            $accepted=(bool)($result['accepted']??false);
            if(!$accepted&&in_array($result['error']??null,['UNREGISTERED','INVALID_ARGUMENT'],true))
                DB::table('push_devices')->where('id',$device->id)->update(['active'=>false,'updated_at'=>now()]);
        }catch(\Throwable $e){$accepted=false;}
        $settings->audit((int)$admin->id,'admin.push_test',(string)$user->id,
            ['provider_accepted'=>$accepted,'device_count'=>1]);
        return $accepted
            ?redirect('/admin/module/12')->with('success','قبل Firebase الإشعار التجريبي للمستخدم المختار. تأكد من وصوله إلى الهاتف فعليًا.')
            :redirect('/admin/module/12')->withErrors(['push'=>'لم يؤكد Firebase قبول الاختبار. لا إعادة إرسال تلقائية؛ افحص إعدادات المزود والجهاز.']);
    }
}
