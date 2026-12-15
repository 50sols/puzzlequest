<?php
namespace App\Services;

use Illuminate\Support\Facades\RateLimiter;

/** Opt-in staged limits for noncritical reads only. No writes or match
 * heartbeats are governed by this policy; the existing global limits remain. */
final class PerformancePolicy {
    public const MODES=['normal','high','critical'];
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
    public static function client(): array {
        $mode=self::current()['mode'];
        return ['schema_version'=>1,'mode'=>$mode]+match($mode){
            'high'=>['visible_seconds'=>120,'activity_seconds'=>180,'catalog_seconds'=>900],
            'critical'=>['visible_seconds'=>300,'activity_seconds'=>300,'catalog_seconds'=>1800],
            default=>['visible_seconds'=>60,'activity_seconds'=>60,'catalog_seconds'=>600],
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
