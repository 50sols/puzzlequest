<?php
namespace App\Http\Controllers;

use App\Services\{PerformanceMetrics,PerformancePolicy,Settings};
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class PerformanceCenterController extends Controller {
    public function index(Request $r, PerformanceMetrics $metrics) {
        abort_unless($r->attributes->get('admin')->role==='owner',403);
        $d=$r->validate(['minutes'=>'nullable|in:5,15,30,60','lang'=>'nullable|in:ar,en']);
        $minutes=(int)($d['minutes']??15);
        $rows=$metrics->report($minutes);
        $queue=null;
        try{$queue=DB::table('jobs')->count();}catch(\Throwable $e){}
        return response()->view('admin.performance-center',[
            'rows'=>$rows,'minutes'=>$minutes,'policy'=>PerformancePolicy::current(),
            'client'=>PerformancePolicy::client(),'autoState'=>config('puzzlequest.performance_auto',[]),'queue'=>$queue,'ar'=>($d['lang']??'ar')==='ar',
            'opcache'=>function_exists('opcache_get_status')?(bool)(@opcache_get_status(false)['opcache_enabled']??false):null,
            'sampleEvery'=>PerformanceMetrics::SAMPLE_EVERY,
        ])->header('Cache-Control','private, no-store');
    }

    public function save(Request $r,Settings $settings) {
        $admin=$r->attributes->get('admin');abort_unless($admin->role==='owner',403);
        if(time()-(int)$r->session()->get('admin_reauth_at',0)>600)
            return back()->withErrors(['reauth'=>'Confirm administrator password first / أكد كلمة المرور أولًا']);
        $d=$r->validate(['mode'=>'required|in:normal,high,critical,auto','enforcement'=>'required|in:observe,opt_in,all',
            'confirm'=>'accepted']);
        $before=PerformancePolicy::current();$after=PerformancePolicy::normalize($d);
        DB::transaction(function()use($settings,$admin,$before,$after){
            $settings->set('performance_policy',$after);
            if($before['mode']!==$after['mode'])$settings->set('performance_auto_state',[]);
            $settings->audit($admin->id,'performance.policy','optional-reads',['before'=>$before,'after'=>$after]);
        },3);
        return back()->with('success','Performance policy saved / تم حفظ سياسة الأداء');
    }
}
