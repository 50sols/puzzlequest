<?php
namespace App\Services;

use Illuminate\Support\Facades\RateLimiter;

/** Opt-in staged limits for noncritical reads only. No writes or match
 * heartbeats are governed by this policy; the existing global limits remain. */
final class PerformancePolicy {
    public const MODES=['normal','high','critical','auto'];
    public const ENFORCEMENT=['observe','opt_in','all'];
    public const READS=[
        'api/v1/missions'=>6,'api/v1/catalog'=>4,'api/v1/collections'=>6,
        'api/v1/village'=>10,'api/v1/shop'=>10,
        'api/v1/offline-downloads/{world}/status'=>12,
    ];
    public static function normalize(mixed $raw): array {
        $raw=is_array($raw)?$raw:[];
        $mode=$raw['mode']??'normal';$enforcement=$raw['enforcement']??'observe';
        return [
            'mode'=>in_array($mode,self::MODES,true)?$mode:'normal',
            'enforcement'=>in_array($enforcement,self::ENFORCEMENT,true)?$enforcement:'observe',
        ];
    }
    public static function current(): array {return self::normalize(config('puzzlequest.performance',[]));}
    public static function effective(?int $minute=null): string {
        $mode=self::current()['mode'];
        if($mode!=='auto')return $mode;
        $state=config('puzzlequest.performance_auto',[]);
        $minute??=intdiv(time(),60);
        if(!is_array($state)||!is_int($state['observed']??null)||
            $state['observed']>$minute||$minute-$state['observed']>5)return 'normal';
        return in_array($state['mode']??null,['normal','high','critical'],true)?$state['mode']:'normal';
    }

    /** Pure transition over completed one-minute samples. No CPU inference.
     * Increase after sustained traffic AND latency; decrease more slowly.
     * Missing/low-confidence samples never trigger an escalation. */
    public static function nextAuto(array $state,array $rows,int $minute): array {
        if(($state['minute']??-1)>=$minute)return $state;
        $mode=in_array($state['mode']??null,['normal','high','critical'],true)?$state['mode']:'normal';
        $previous=(int)($state['minute']??-1);
        $observed=(int)($state['observed']??-1);
        if($minute-$observed>5||$observed>$minute){$mode='normal';$observed=-1;}
        $n=0;$rpm=0;$slow=0;
        foreach($rows as $name=>$row){
            // Ignore static asset delivery and policy probes; measure the
            // API routes for which optional-read pressure can be reduced.
            if(!isset(self::READS[$name])&&!in_array($name,['api/v1/activity/recent','api/v1/social/live'],true))continue;
            $n+=(int)($row['n']??0);$rpm+=(float)($row['rpm']??0);
            if((int)($row['n']??0)>=10){
                $p95=$row['p95']??0;
                $slow=max($slow,is_numeric($p95)?(int)$p95:($p95==='>30000'?30001:0));
            }
        }
        $target=$mode;$candidate=null;
        if($n>=20){
            $observed=$minute;
            if($rpm>=600&&$slow>=1000)$target='critical';
            elseif($rpm>=300&&$slow>=500)$target='high';
            elseif($rpm<220||($slow>0&&$slow<=250))$target='normal';
            // Do not oscillate in the gap between entry and exit thresholds.
            if($mode==='critical'&&$target==='high'&&$rpm>=480&&$slow>=750)$target='critical';
            if($target!==$mode)$candidate=$target;
        }
        $streak=$candidate!==null&&$previous===$minute-1&&($state['candidate']??null)===$candidate
            ?(int)($state['streak']??0)+1:($candidate!==null?1:0);
        $ranks=['normal'=>0,'high'=>1,'critical'=>2];
        if($candidate!==null){
            $needed=$ranks[$candidate]>$ranks[$mode]?($candidate==='critical'?2:3):5;
            if($streak>=$needed){$mode=$candidate;$candidate=null;$streak=0;}
        }
        return ['mode'=>$mode,'candidate'=>$candidate,'streak'=>$streak,'minute'=>$minute,
            'observed'=>$observed,'samples'=>$n,'rpm'=>round($rpm,1),'slow_bucket_ms'=>$slow];
    }

    public static function tick(Settings $settings,PerformanceMetrics $metrics): void {
        // Re-read the operator's choice; manual mode always wins.
        $configured=self::normalize($settings->get('performance_policy',[]));
        if($configured['mode']!=='auto')return;
        $old=$settings->get('performance_auto_state',[]);
        $old=is_array($old)?$old:[];
        $minute=intdiv(time(),60)-1;
        $next=self::nextAuto($old,$metrics->report(1),$minute);
        if($next!==$old)$settings->set('performance_auto_state',$next);
    }

    public static function client(): array {
        $mode=self::effective();
        return ['schema_version'=>1,'mode'=>$mode]+match($mode){
            'high'=>['visible_seconds'=>120,'activity_seconds'=>180,'catalog_seconds'=>900,'presence_seconds'=>60],
            'critical'=>['visible_seconds'=>300,'activity_seconds'=>300,'catalog_seconds'=>1800,'presence_seconds'=>60],
            default=>['visible_seconds'=>60,'activity_seconds'=>60,'catalog_seconds'=>600,'presence_seconds'=>30],
        };
    }
    public static function enforce($request,int $uid): ?int {
        $route=$request->route()?->uri();
        if(!$request->isMethod('GET')||!isset(self::READS[$route]))return null;
        $policy=self::current();
        if($policy['enforcement']==='observe')return null;
        $coordinated=$request->header('X-PQ-Read-Coordinator')==='1';
        // Coordinated foreground reads include manual refresh and live-board
        // preparation. Do not throttle those under the optional-read policy.
        if($coordinated&&$request->header('X-PQ-Background-Read')!=='1')return null;
        if(!$coordinated&&$policy['enforcement']==='opt_in')return null;
        $key='pq:optional-read:v1:'.$uid.':'.$route;
        try {
            if(RateLimiter::tooManyAttempts($key,self::READS[$route]))
                return max(1,RateLimiter::availableIn($key));
            RateLimiter::hit($key,60);
        }catch(\Throwable $e){/* Optional traffic optimization fails open. */}
        return null;
    }
}
