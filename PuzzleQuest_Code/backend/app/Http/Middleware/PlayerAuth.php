<?php
namespace App\Http\Middleware;
use App\Support\Json;
use Closure;
use Illuminate\Support\Facades\DB;
final class PlayerAuth {
    public function handle($request, Closure $next) {
        $plain=$request->bearerToken();
        if (!$plain || strlen($plain)>256) Json::fail('unauthenticated',401);
        $token=DB::table('api_tokens')->where('token_hash',hash('sha256',$plain))->where('expires_at','>',now())->first();
        $user=$token ? DB::table('users')->find($token->user_id) : null;
        if (!$user || $user->status!=='active') Json::fail('unauthenticated',401);
        $request->attributes->set('player',$user); $request->attributes->set('player_token',$token);
        $retry=\App\Services\PerformancePolicy::enforce($request,(int)$user->id);
        if($retry!==null)return response()->json(['error'=>'optional_read_throttled','retry_after'=>$retry],429)
            ->header('Retry-After',(string)$retry)->header('Cache-Control','no-store');
        // Authentication/revocation remains a live database check every time.
        // Coalesce only bookkeeping on frequent, read-only endpoints.
        $optional=$request->isMethod('GET')&&in_array($request->route()?->uri(),[
            'api/v1/missions','api/v1/catalog','api/v1/collections','api/v1/village',
            'api/v1/shop','api/v1/me','api/v1/social/live','api/v1/offline-downloads/{world}/status',
        ],true);
        if(!$optional||!$token->last_activity_at||
            \Carbon\CarbonImmutable::parse($token->last_activity_at)->lte(now()->subSeconds(15))){
            $q=DB::table('api_tokens')->where('id',$token->id);
            if($optional)$q->where(fn($q)=>$q->whereNull('last_activity_at')->orWhere('last_activity_at','<=',now()->subSeconds(15)));
            $q->update(['last_activity_at'=>now()]);
        }
        if(!$optional||!$token->last_activity_at||\Carbon\CarbonImmutable::parse($token->last_activity_at)->lte(now()->subSeconds(15)))
            \App\Services\Ads::touchSession($user->id,$optional);
        return $next($request);
    }
}
