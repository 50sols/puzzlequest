<?php
namespace App\Http\Middleware;
use Closure;
final class SecurityHeaders {
    public function handle($request, Closure $next) {
        if(config('puzzlequest.enforce_tls') && app()->environment('production') && !$request->secure()) return response('HTTPS required',426);
        $started=hrtime(true);
        $requestId=(string)\Illuminate\Support\Str::uuid();
        $sampled=false;$sql=null;
        try{
            $sampled=$request->is('api/v1/*')&&random_int(1,\App\Services\PerformanceMetrics::SAMPLE_EVERY)===1;
            if($sampled)$request->attributes->set('pq_sql_sample',['count'=>0,'ms'=>0.0,'slow'=>0]);
        }catch(\Throwable $e){$sampled=false;}
        try{$r=$next($request);}
        finally{
            if($sampled)$sql=$request->attributes->get('pq_sql_sample');
            $request->attributes->remove('pq_sql_sample');
        }
        $r->headers->set('X-Request-ID',$requestId);
        $elapsed=(hrtime(true)-$started)/1000000;
        if($sampled){
            try{app(\App\Services\PerformanceMetrics::class)->record($request->route()?->uri()??'', $r->getStatusCode(),$elapsed,is_array($sql)?$sql:null,true,$request->attributes->has('player'),$request->header('X-PQ-App-Version'),$request->attributes->get('pq_cache_hit'));}
            catch(\Throwable $e){/* Optional telemetry must never fail a request. */}
        }
        if($request->is('api/*')&&(($sampled&&$elapsed>=500)||$r->getStatusCode()>=500)){
            // Log only the route template, status and timing; never log request
            // bodies, authorization headers, user IDs, SDP or provider secrets.
            \Illuminate\Support\Facades\Log::warning('pq.api.performance',[
                'request_id'=>$requestId,'route'=>$request->route()?->uri()??'unknown',
                'status'=>$r->getStatusCode(),'duration_ms'=>(int)round($elapsed),
            ]);
        }
        $r->headers->set('X-Content-Type-Options','nosniff'); $r->headers->set('X-Frame-Options','DENY'); $r->headers->set('Referrer-Policy','no-referrer');
        $r->headers->set('Content-Security-Policy',"default-src 'self'; img-src 'self' data:; style-src 'self' 'unsafe-inline'; script-src 'self'; frame-ancestors 'none'; base-uri 'self'; form-action 'self'");
        if($request->secure()) $r->headers->set('Strict-Transport-Security','max-age=31536000');
        if($request->is('api/*')||$request->is('admin*'))$r->headers->set('Cache-Control','no-store');
        return $r;
    }
}
