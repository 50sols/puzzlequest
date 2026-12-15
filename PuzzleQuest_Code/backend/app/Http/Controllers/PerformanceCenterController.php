<?php
namespace App\Http\Controllers;

use App\Services\{PerformanceMetrics,PerformancePolicy,Settings};
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class PerformanceCenterController extends Controller {
    public function index(Request $r, PerformanceMetrics $metrics, Settings $settings) {
        abort_unless($r->attributes->get('admin')->role==='owner',403);
        $d=$r->validate(['minutes'=>'nullable|in:5,15,30,60','lang'=>'nullable|in:ar,en']);
        $minutes=(int)($d['minutes']??15);
        $rows=$metrics->report($minutes);
        $capacityView=$r->is('admin/performance-center/capacity');
        $capacity=null;
        if($capacityView){
            $active=null;
            try{$active=DB::table('api_tokens')->join('users','users.id','=','api_tokens.user_id')
                ->where('users.status','active')->where('api_tokens.expires_at','>',now())
                ->where('api_tokens.last_activity_at','>=',now()->subMinutes(5))->distinct()->count('api_tokens.user_id');}catch(\Throwable $e){}
            $liveRows=$minutes===5?$rows:$metrics->report(5);
            $baseline=$settings->get('capacity_test_baseline',[]);
            $capacity=self::capacity(is_array($baseline)?$baseline:[], $liveRows,$active,self::version(),PerformancePolicy::current(),PerformancePolicy::client()['mode'],time());
        }
        $versions=[];foreach($rows as $row)foreach($row['versions']??[] as $v=>$n){if(!isset($versions[$v])&&count($versions)>=32)$v='other';$versions[$v]=($versions[$v]??0)+$n;}arsort($versions);
        $queue=null;$failed=null;
        try{$queue=DB::table('jobs')->count();}catch(\Throwable $e){}
        try{$failed=DB::table('failed_jobs')->count();}catch(\Throwable $e){}
        return response()->view('admin.performance-center',[
            'rows'=>$rows,'minutes'=>$minutes,'policy'=>PerformancePolicy::current(),
            'capacityView'=>$capacityView,'capacity'=>$capacity,'versions'=>$versions,
            'client'=>PerformancePolicy::client(),'autoState'=>config('puzzlequest.performance_auto',[]),'queue'=>$queue,'ar'=>($d['lang']??'ar')==='ar',
            'opcache'=>function_exists('opcache_get_status')?(bool)(@opcache_get_status(false)['opcache_enabled']??false):null,
            'sampleEvery'=>PerformanceMetrics::SAMPLE_EVERY,
            'failed'=>$failed,'runtime'=>self::runtime(),'scheduled'=>PerformanceMetrics::scheduledReport(),'history'=>$capacityView?[]:$metrics->history($minutes),
            'resourceSnapshot'=>$capacityView?$settings->get('hosting_resource_snapshot',[]):[],
        ])->header('Cache-Control','private, no-store');
    }

    /** Web-process measurements, never host-wide load presented as account usage. */
    private static function runtime(): array {
        $last=(int)@file_get_contents(storage_path('framework/pq-scheduler-heartbeat'));
        $age=$last>0&&$last<=time()?time()-$last:null;
        $free=function_exists('disk_free_space')?@disk_free_space(storage_path()):false;
        return ['scheduler_age'=>$age,'scheduler_ready'=>$age!==null&&$age<=180,
            'php_sapi'=>PHP_SAPI,'memory_limit'=>ini_get('memory_limit')?:null,
            'execution_limit'=>ini_get('max_execution_time')!==false?ini_get('max_execution_time'):null,
            'filesystem_free'=>$free===false?null:$free];
    }
    private static function version(): string {return trim((string)@file_get_contents(base_path('VERSION')));}
    /** Conservative tested envelope, not a promise or CPU extrapolation.
     * The baseline is explicitly operator-entered, not automatically verified. */
    public static function capacity(array $baseline,array $rows,?int $active,string $version,array $policy,string $effective,int $now): array {
        $rpm=0.0;$authSamples=0;$samples=0;$errors=0;$throttled=0;$worstP95=null;
        foreach($rows as $row){
            $rpm+=(float)($row['rpm']??0);$authSamples+=(int)($row['auth_n']??0);$samples+=(int)($row['n']??0);
            $errors+=(int)($row['errors']??0);$throttled+=(int)($row['throttled']??0);
            if(($row['n']??0)>=20&&isset($row['p95'])){
                $value=is_numeric($row['p95'])?(int)$row['p95']:30001;
                $worstP95=max($worstP95??0,$value);
            }
        }
        $valid=($baseline['version']??null)===$version&&($baseline['mode']??null)===($policy['mode']??null)
            &&($baseline['effective']??null)===$effective&&($baseline['enforcement']??null)===($policy['enforcement']??null)
            &&($baseline['recorded_at']??0)>=$now-604800&&($baseline['recorded_at']??0)<=$now
            &&($baseline['minutes']??0)>=15&&($baseline['players']??0)>0&&($baseline['rpm']??0)>0;
        $passed=$valid&&($baseline['p95_ms']??999999)<=500&&($baseline['errors_pct']??100)<=1
            &&($baseline['cpu_pct']??100)<=80&&($baseline['memory_pct']??100)<=80
            &&($baseline['entry_pct']??100)<=80&&($baseline['faults']??1)===0;
        $safe=$passed?(int)floor($baseline['players']*0.75):null;
        $budget=$passed?(int)floor($baseline['rpm']*0.75):null;
        $load=$budget&&$samples>=30?round($rpm/$budget*100,1):null;
        $status=!$baseline?'unmeasured':(!$valid?'stale':(!$passed?'failed':($samples<30?'insufficient_samples':
            (($load>=100||$throttled>0||($worstP95??0)>500||$errors/$samples>0.01)?'pressure':'within_tested_envelope'))));
        return ['baseline'=>$baseline,'status'=>$status,'active'=>$active,'rpm'=>$samples?round($rpm,1):null,
            'auth_rpm_per_active'=>$active>0&&$authSamples>0?round($authSamples*PerformanceMetrics::SAMPLE_EVERY/5/$active,1):null,
            'samples'=>$samples,'errors_pct'=>$samples?round(100*$errors/$samples,2):null,'throttled'=>$throttled,
            'worst_p95'=>$worstP95,'safe_players'=>$safe,'safe_rpm'=>$budget,'load_pct'=>$load,
            'headroom_players'=>$safe!==null&&$active!==null?max(0,$safe-$active):null];
    }
    public function saveCapacity(Request $r,Settings $settings) {
        $admin=$r->attributes->get('admin');abort_unless($admin->role==='owner',403);
        if(time()-(int)$r->session()->get('admin_reauth_at',0)>600)
            return back()->withErrors(['reauth'=>'Confirm administrator password first / أكد كلمة المرور أولًا']);
        if($r->input('kind')==='resource_snapshot')return $this->saveResourceSnapshot($r,$settings,$admin->id);
        $d=$r->validate(['players'=>'required|integer|min:1|max:1000000','rpm'=>'required|integer|min:1|max:100000000',
            'minutes'=>'required|integer|min:15|max:1440','p95_ms'=>'required|integer|min:1|max:120000',
            'errors_pct'=>'required|numeric|min:0|max:100','cpu_pct'=>'required|numeric|min:0|max:100',
            'memory_pct'=>'required|numeric|min:0|max:100','entry_pct'=>'required|numeric|min:0|max:100',
            'faults'=>'required|integer|min:0|max:1000000','workload'=>'required|string|max:240','confirm'=>'accepted']);
        unset($d['confirm']);
        foreach(['players','rpm','minutes','p95_ms','faults'] as $k)$d[$k]=(int)$d[$k];
        foreach(['errors_pct','cpu_pct','memory_pct','entry_pct'] as $k)$d[$k]=(float)$d[$k];
        $policy=PerformancePolicy::current();
        $d+=['version'=>self::version(),'mode'=>$policy['mode'],'effective'=>PerformancePolicy::client()['mode'],
            'enforcement'=>$policy['enforcement'],'recorded_at'=>time()];
        DB::transaction(function()use($settings,$admin,$d){
            $settings->set('capacity_test_baseline',$d);
            $settings->audit($admin->id,'performance.capacity.baseline','operator-reported',$d);
        },3);
        return back()->with('success','Capacity baseline recorded / تم تسجيل قياس السعة');
    }
    /** Operator-transcribed account metrics, separate from a verified load baseline. */
    private function saveResourceSnapshot(Request $r,Settings $settings,int $adminId) {
        $rules=['source'=>'required|in:cpanel,cloudlinux','age_minutes'=>'required|integer|min:0|max:1440','confirm'=>'accepted'];
        $fields=['cpu_used','cpu_limit','ram_used','ram_limit','ep_used','ep_limit','nproc_used','nproc_limit',
            'io_used','io_limit','iops_used','iops_limit','disk_used','disk_limit','resource_faults'];
        foreach($fields as $field)$rules[$field]='nullable|numeric|min:0|max:1000000000000';
        $d=$r->validate($rules);
        $values=[];
        foreach($fields as $field)if(isset($d[$field]))$values[$field]=(float)$d[$field];
        if(!$values)return back()->withErrors(['resource'=>'Enter at least one measured value / أدخل قيمة مقاسة واحدة على الأقل']);
        $snapshot=['source'=>$d['source'],'observed_at'=>time()-60*(int)$d['age_minutes'],'recorded_at'=>time(),'values'=>$values];
        DB::transaction(function()use($settings,$adminId,$snapshot){
            $settings->set('hosting_resource_snapshot',$snapshot);
            $settings->audit($adminId,'performance.resources.snapshot','operator-reported',$snapshot);
        },3);
        return back()->with('success','Resource snapshot recorded / تم تسجيل قياس الموارد');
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
