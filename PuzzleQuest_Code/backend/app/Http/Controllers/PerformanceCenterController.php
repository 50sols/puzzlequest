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
        $active=null;
        try{$active=DB::table('api_tokens')->join('users','users.id','=','api_tokens.user_id')
            ->where('users.status','active')->where('api_tokens.expires_at','>',now())
            ->where('api_tokens.last_activity_at','>=',now()->subMinutes(5))->distinct()->count('api_tokens.user_id');}catch(\Throwable $e){}
        $liveRows=$minutes===5?$rows:$metrics->report(5);
        $baseline=$capacityView?$settings->get('capacity_test_baseline',[]):[];
        $capacity=self::capacity(is_array($baseline)?$baseline:[], $liveRows,$active,self::version(),PerformancePolicy::current(),PerformancePolicy::client()['mode'],time());
        $comparison=!$capacityView&&$minutes<=30?self::compareWindows($metrics->report($minutes,$minutes),$rows):null;
        $versions=[];foreach($rows as $row)foreach($row['versions']??[] as $v=>$n){if(!isset($versions[$v])&&count($versions)>=32)$v='other';$versions[$v]=($versions[$v]??0)+$n;}arsort($versions);
        $backlog=PerformanceMetrics::queueBacklog();$queue=$backlog['total']??null;$failed=null;
        try{$failed=DB::table('failed_jobs')->count();}catch(\Throwable $e){}
        return response()->view('admin.performance-center',[
            'rows'=>$rows,'minutes'=>$minutes,'policy'=>PerformancePolicy::current(),
            'capacityView'=>$capacityView,'capacity'=>$capacity,'versions'=>$versions,'comparison'=>$comparison,
            'client'=>PerformancePolicy::client(),'autoState'=>config('puzzlequest.performance_auto',[]),'queue'=>$queue,'ar'=>($d['lang']??'ar')==='ar',
            'opcache'=>function_exists('opcache_get_status')?(bool)(@opcache_get_status(false)['opcache_enabled']??false):null,
            'sampleEvery'=>PerformanceMetrics::SAMPLE_EVERY,
            'failed'=>$failed,'runtime'=>self::runtime(),'scheduled'=>PerformanceMetrics::scheduledReport(),'queueBacklog'=>$backlog,'queueEvents'=>PerformanceMetrics::queueReport($minutes),'history'=>$capacityView?[]:$metrics->history($minutes),
            'resourceSnapshot'=>$capacityView?$settings->get('hosting_resource_snapshot',[]):[],
            'providerSnapshot'=>$capacityView?$settings->get('hosting_provider_snapshot',[]):[],
        ])->header('Cache-Control','private, no-store');
    }

    /** Compare adjacent equal-length completed windows, never missing data as zero. */
    public static function compareWindows(array $before,array $after): array {
        $summarize=static function(array $rows): array {
            $samples=0;$rpm=0.0;$errors=0;$cacheN=0;$hits=0;$sqlN=0;$queries=0.0;$sqlMs=0.0;
            foreach($rows as $row){
                $samples+=(int)($row['n']??0);$rpm+=(float)($row['rpm']??0);$errors+=(int)($row['errors']??0);
                $cacheN+=(int)($row['cache_n']??0);$hits+=(int)($row['cache_hits']??0);
                $n=(int)($row['sql_n']??0);$sqlN+=$n;
                $queries+=$n*(float)($row['sql_avg_count']??0);$sqlMs+=$n*(float)($row['sql_avg_ms']??0);
            }
            return ['samples'=>$samples,'rpm'=>$samples?round($rpm,1):null,
                'errors_pct'=>$samples?round(100*$errors/$samples,2):null,
                'cache_hit_pct'=>$cacheN?round(100*$hits/$cacheN,2):null,
                'sql_avg_count'=>$sqlN?round($queries/$sqlN,1):null,'sql_avg_ms'=>$sqlN?round($sqlMs/$sqlN,1):null];
        };
        $routes=[];
        foreach(array_slice($after,0,10,true) as $route=>$row){
            $old=$before[$route]??[];
            $routes[$route]=['before_n'=>(int)($old['n']??0),'after_n'=>(int)($row['n']??0),
                'before_p95'=>($old['n']??0)>=20?($old['p95']??null):null,
                'after_p95'=>($row['n']??0)>=20?($row['p95']??null):null];
        }
        return ['before'=>$summarize($before),'after'=>$summarize($after),'routes'=>$routes];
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
        if($r->input('kind')==='provider_snapshot')return $this->refreshProviderSnapshot($r,$settings,$admin->id);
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
    /**
     * Read only the effective cPanel account. No shell, sudo, arbitrary
     * command/host, HTTP token, raw provider output or host-wide metrics.
     * Docs: https://docs.cloudlinux.com/cloudlinuxos/command-line_tools/
     * https://api.docs.cpanel.net/cpanel/introduction
     */
    private function refreshProviderSnapshot(Request $r,Settings $settings,int $adminId) {
        $r->validate(['confirm'=>'accepted']);
        $previous=$settings->get('hosting_provider_snapshot',[]);
        if(is_array($previous)&&time()-(int)($previous['checked_at']??0)<60)
            return back()->withErrors(['resource'=>'Refresh is limited to once per minute / التحديث مرة واحدة في الدقيقة']);
        $snapshot=['checked_at'=>time(),'lve'=>null,'quota'=>null,'status'=>'unavailable'];
        $account=self::hostingAccount();
        if($account!==null){
            $lve=self::readProvider(['/usr/sbin/cloudlinux-statistics','--json','--id='.$account['uid'],'--period=5m','--time-unit=1m']);
            if($lve!==null)$snapshot['lve']=self::normalizeLve($lve,time());
            $quota=self::readProvider(['/usr/local/cpanel/bin/uapi','--output=json','--user='.$account['name'],'Quota','get_local_quota_info']);
            if($quota!==null)$snapshot['quota']=self::normalizeQuota($quota,time());
            if($snapshot['lve']!==null||$snapshot['quota']!==null)$snapshot['status']='available';
        }
        DB::transaction(function()use($settings,$adminId,$snapshot){
            $settings->set('hosting_provider_snapshot',$snapshot);
            $settings->audit($adminId,'performance.resources.provider','local-account-readonly',['status'=>$snapshot['status'],
                'lve_available'=>$snapshot['lve']!==null,'quota_available'=>$snapshot['quota']!==null]);
        },3);
        if($snapshot['status']!=='available')return back()->withErrors(['resource'=>'Provider unavailable; use manual account observations / المزود غير متاح؛ استخدم القياس اليدوي']);
        return back()->with('success','Provider observation recorded / تم تسجيل قراءة المزود');
    }
    private static function hostingAccount(): ?array {
        if(PHP_OS_FAMILY!=='Linux'||!function_exists('posix_geteuid')||!function_exists('posix_getpwuid'))return null;
        try{
            $uid=posix_geteuid();
            if($uid<=0)return null;
            $user=posix_getpwuid($uid);
            $base=realpath(base_path());
            $home=is_array($user)?realpath($user['dir']??''):false;
            if(!$home||!$base||$base!==$home.'/puzzlequest_app'||@fileowner($base)!==$uid||
                !preg_match('/^[a-zA-Z0-9_]{1,32}$/D',$user['name']??''))return null;
            return ['uid'=>$uid,'name'=>$user['name']];
        }catch(\Throwable $e){return null;}
    }
    private static function readProvider(array $command): ?array {
        if(!is_executable($command[0])||!function_exists('proc_open'))return null;
        $process=null;
        try{
            $process=new \Symfony\Component\Process\Process($command,null,null,null,4);
            $size=0;
            $process->run(static function($type,$chunk)use(&$size){
                $size+=strlen($chunk);
                if($size>65536)throw new \RuntimeException('Provider response exceeded bound');
            });
            if(!$process->isSuccessful())return null;
            $result=json_decode($process->getOutput(),true,16,JSON_THROW_ON_ERROR);
            return is_array($result)?$result:null;
        }catch(\Throwable $e){return null;}
        finally{if($process!==null&&$process->isRunning())try{$process->stop(0);}catch(\Throwable $e){}}
    }
    private static function providerNumber(mixed $value): ?float {
        if(is_bool($value)||!is_numeric($value))return null;
        $number=(float)$value;
        return is_finite($number)&&$number>=0&&$number<=1e15?$number:null;
    }
    /** Normalize only a recent completed interval from the scoped LVE query. */
    public static function normalizeLve(array $payload,int $now): ?array {
        if(($payload['result']??null)!=='success'||!is_array($payload['user']??null)||count($payload['user'])>20)return null;
        $latest=null;
        foreach($payload['user'] as $row){
            if(!is_array($row)||!is_int($row['from']??null)||!is_int($row['to']??null)||
                $row['from']>$row['to']||$row['to']>$now||$row['to']<$now-600||$row['to']-$row['from']>120)continue;
            if($latest===null||$row['to']>$latest['to'])$latest=$row;
        }
        if($latest===null)return null;
        $values=[];$faults=[];
        foreach(['cpu'=>['cpu',1],'pmem'=>['ram',1048576],'ep'=>['ep',1],'nproc'=>['nproc',1],
            'io'=>['io',1024],'iops'=>['iops',1]] as $field=>[$key,$divisor]){
            foreach(['usage'=>'used','limits'=>'limit'] as $section=>$suffix){
                $n=self::providerNumber($latest[$section][$field]['lve']??null);
                // Zero limit can denote unlimited: do not turn it into a zero capacity.
                if($n!==null&&($suffix!=='limit'||$n>0))$values[$key.'_'.$suffix]=round($n/$divisor,4);
            }
            $n=self::providerNumber($latest['faults'][$field]['lve']??null);
            if($n!==null&&floor($n)===$n)$faults[$key]=(int)$n;
        }
        if(!$values&&!$faults)return null;
        return ['from'=>$latest['from'],'to'=>$latest['to'],'values'=>$values,'faults'=>$faults];
    }
    public static function normalizeQuota(array $payload,int $now): ?array {
        $result=$payload['result']??null;
        if(!is_array($result)||!in_array($result['status']??null,[1,'1'],true)||!is_array($result['data']??null))return null;
        $data=$result['data'];$values=[];
        foreach(['bytes_used'=>'disk_used','byte_limit'=>'disk_limit'] as $field=>$key){
            $n=self::providerNumber($data[$field]??null);
            if($n!==null&&($key!=='disk_limit'||$n>0))$values[$key]=round($n/1048576,4);
        }
        return $values?['observed_at'=>$now,'values'=>$values]:null;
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
