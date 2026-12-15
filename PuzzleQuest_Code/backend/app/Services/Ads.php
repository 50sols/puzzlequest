<?php
namespace App\Services;
use App\Support\Json;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\{DB,Http,Cache};
use Illuminate\Support\Str;
final class Ads {
    public function __construct(private Wallet $wallet,private Game $game,private AdConfiguration $adConfig){}
    public static function touchSession(int $uid,bool $optionalRead=false): void {
        // A recently recorded optional read cannot create a new ad session.
        // Keep all ad authorization and mutations on the original locked path.
        if($optionalRead){
            $last=DB::table('ad_sessions')->where('user_id',$uid)->value('last_activity_at');
            if($last&&CarbonImmutable::parse($last)->gt(now()->subSeconds(15)))return;
        }
        DB::transaction(function()use($uid,$optionalRead){DB::table('users')->where('id',$uid)->lockForUpdate()->first();$s=DB::table('ad_sessions')->where('user_id',$uid)->first();
            if(!$s)DB::table('ad_sessions')->insert(['user_id'=>$uid,'session_id'=>(string)Str::uuid(),'started_at'=>now(),'last_activity_at'=>now()]);
            elseif(CarbonImmutable::parse($s->last_activity_at)->diffInSeconds(now())>=1800)DB::table('ad_sessions')->where('user_id',$uid)->update(['session_id'=>(string)Str::uuid(),'started_at'=>now(),'last_activity_at'=>now(),'completions'=>0,'interstitials'=>0,'last_interstitial_at'=>null]);
            elseif(!$optionalRead||CarbonImmutable::parse($s->last_activity_at)->lte(now()->subSeconds(15)))DB::table('ad_sessions')->where('user_id',$uid)->update(['last_activity_at'=>now()]);
        },3);
    }
    public function request(int $uid,string $attempt,string $type,string $platform='android'): array {
        if(!in_array($type,['hint','full_image','bonus_coins','offline_download','extra_time','skip_level','shuffle'],true))Json::fail('unsupported_ad_reward');$settings=$this->adConfig->get();if(!$settings['rewarded_enabled'])Json::fail('rewarded_disabled',409);if(!$settings['production_live'])Json::fail('paid_ads_not_approved',503);$configured=$this->adConfig->unit($platform,'rewarded');if(!$configured)Json::fail('admob_not_configured',503);$units=[$configured];
        if($type==='offline_download'){
            $challenge=DB::table('offline_download_challenges')->where('id',$attempt)
                ->where('user_id',$uid)->first();
            if(!$challenge || $challenge->state!=='collecting' ||
                $challenge->progress>=35)Json::fail('offline_challenge_not_active',409);
            $latest=DB::table('offline_download_challenges')
                ->where('user_id',$uid)->where('world_id',$challenge->world_id)
                ->where('state','!=','consumed')->orderByDesc('created_at')->orderByDesc('id')->first();
            if(!$latest || $latest->id!==$challenge->id)
                Json::fail('offline_challenge_not_active',409);
        }else{
            $a=$this->game->owned($uid,$attempt);
            if(DB::table('friend_challenge_runs')->where('attempt_id',$attempt)->exists())Json::fail('challenge_rewarded_ads_disabled',409);
            if($a->offline||($type==='bonus_coins'?$a->state!=='completed':!in_array($a->state,['playing','paused'],true)))Json::fail('attempt_not_eligible',409);
            if($type==='shuffle'){
                $used=(int)$a->shuffles_used;
                $verified=DB::table('reward_requests')->where('attempt_id',$attempt)
                    ->where('user_id',$uid)->where('type','shuffle')
                    ->where('state','granted')->count();
                if($used===0)Json::fail('shuffle_free_first',409);
                if($verified>=$used)Json::fail('shuffle_credit_available',409);
                $snapshot=Json::read($a->snapshot);
                if($this->game->elapsed($a)>=$this->game->effectiveLimitMs($a,$snapshot))
                    Json::fail('attempt_timed_out',409);
            }
            if($type==='skip_level'){
                $snapshot=Json::read($a->snapshot);
                $count=DB::table('reward_requests')->where('attempt_id',$attempt)
                    ->where('type','skip_level')->where('state','granted')->count();
                if($count>=Game::skipAdTarget((int)$snapshot['piece_count']))
                    Json::fail('skip_already_completed',409);
            }
        }
        if($type==='bonus_coins'){
            $original=DB::table('ledger')->where('user_id',$uid)->where('reference','first:'.$a->level_id)->first();
            if(!$original||(Json::read($original->metadata)['attempt_id']??null)!==$attempt)Json::fail('bonus_only_for_first_completion',409);
            if(DB::table('reward_requests')->where('attempt_id',$attempt)->where('type','bonus_coins')->where('state','granted')->exists())Json::fail('bonus_already_claimed',409);
        }
        // A 24-hour SSV confirmation window is NOT a 24-hour global ad lock.
        // Reuse only the same pending attempt AND reward type on explicit retry.
        // Other stages / reward types may request their own ads while older SSV
        // callbacks remain valid; no reward is ever granted without Google SSV.
        // Idempotent middleware locks this user's row for the full transaction,
        // preventing concurrent duplicate requests across devices.
        // Every deliberately watched hint/offline/extra-time/skip ad has its OWN signed ID.
        // Reusing an old request would prevent counting a new real impression.
        $pending=in_array($type,['hint','offline_download','extra_time','skip_level','shuffle'],true)?null:
            DB::table('reward_requests')->where('user_id',$uid)
            ->where('attempt_id',$attempt)->where('type',$type)
            ->where('state','pending')->where('expires_at','>',now())
            ->orderByDesc('created_at')->first();
        if($pending && $pending->ad_unit!==$configured)
            Json::fail('ad_configuration_changed',409);
        if($type==='full_image'&&DB::table('preview_entitlements')->where('attempt_id',$attempt)->whereIn('state',['granted','active','paused'])->exists())Json::fail('preview_already_available',409);
        if($pending)return [
            'reward_request_id'=>$pending->id,'ad_unit'=>$pending->ad_unit,
            'ssv'=>['user_id'=>(string)$uid,'custom_data'=>$pending->id],
            'state'=>'pending','expires_at'=>CarbonImmutable::parse($pending->expires_at)->toIso8601String(),
            'reused'=>true,
        ];
        $id=(string)Str::uuid();DB::table('reward_requests')->insert(['id'=>$id,'user_id'=>$uid,'attempt_id'=>$attempt,'type'=>$type,'ad_unit'=>$units[0],'expires_at'=>now()->addDay(),'created_at'=>now(),'updated_at'=>now()]);
        return ['reward_request_id'=>$id,'ad_unit'=>$units[0],'ssv'=>['user_id'=>(string)$uid,'custom_data'=>$id],'state'=>'pending','expires_at'=>now()->addDay()->toIso8601String(),'reused'=>false];
    }
    public function verifyCallback(string $rawQuery): array {
        // The AdMob console Verify URL probe can be an empty GET. An empty
        // request is a health check ONLY and cannot credit a player.
        // Nonempty unsigned/malformed callback requests still fail closed.
        if($rawQuery==='')return [
            'accepted'=>false,'verification_only'=>true,'reward_granted'=>false,
        ];
        $position=strrpos($rawQuery,'&signature=');if($position===false)Json::fail('invalid_ssv_signature',400);
        $signed=substr($rawQuery,0,$position);parse_str(substr($rawQuery,$position+1),$tail);parse_str($rawQuery,$query);
        if(!isset($tail['signature'],$tail['key_id'])||count($tail)!==2||!preg_match('/^signature=[^&]+&key_id=[^&]+$/D',substr($rawQuery,$position+1)))Json::fail('invalid_ssv_query',400);
        try{$keys=Cache::remember('admob:ssv:keys',1800,fn()=>Http::timeout(8)->get('https://www.gstatic.com/admob/reward/verifier-keys.json')->throw()->json('keys'));$key=collect($keys)->first(fn($k)=>(string)$k['keyId']===(string)$tail['key_id']);if(!$key)Json::fail('unknown_ssv_key',400);$signature=base64_decode(strtr($tail['signature'],'-_','+/'),true);if(!$signature||openssl_verify($signed,$signature,$key['pem'],OPENSSL_ALGO_SHA256)!==1)Json::fail('invalid_ssv_signature',400);}catch(\Illuminate\Http\Client\ConnectionException $e){Json::fail('ssv_verifier_unavailable',503);}
        // Google-signed console probes normally omit these optional SDK
        // parameters, because there is no real player or request involved.
        // Authenticate the Google ECDSA signature FIRST. Then acknowledge a
        // valid probe without minting coins/hints/offline progress or storing a
        // transaction. Real grants still require BOTH identifiers.
        foreach(['transaction_id','ad_unit','reward_amount','reward_item','timestamp']as$field)
            if(!isset($query[$field])||!is_string($query[$field]))
                Json::fail('invalid_ssv_payload',400);
        if(strlen($query['transaction_id'])>190||!ctype_digit($query['timestamp']))
            Json::fail('invalid_ssv_payload',400);
        if(!isset($query['user_id'])&&!isset($query['custom_data'])){
            // The signature is valid and the sample has no reward identity.
            // This exact response is never a successful player reward.
            return ['accepted'=>false,'verification_only'=>true,'reward_granted'=>false];
        }
        if(!isset($query['user_id'],$query['custom_data'])||
            !is_string($query['user_id'])||!is_string($query['custom_data'])||
            $query['user_id']===''||$query['custom_data']==='')
            Json::fail('invalid_ssv_payload',400);
        $request=DB::table('reward_requests')->where('id',$query['custom_data'])->first();if(!$request)Json::fail('unknown_reward_request',404);
        return DB::transaction(function()use($request,$query){
            DB::table('users')->where('id',$request->user_id)->lockForUpdate()->first();$r=DB::table('reward_requests')->where('id',$request->id)->lockForUpdate()->first();
            if($r->state==='granted'){if($r->provider_transaction_id!==$query['transaction_id'])Json::fail('ssv_transaction_conflict',409);return ['accepted'=>true,'duplicate'=>true];}
            $u=DB::table('users')->find($r->user_id);if(!$u||$u->status!=='active')Json::fail('reward_identity_unavailable',409);
            $normalize=fn($id)=>str_contains($id,'/')?substr($id,strrpos($id,'/')+1):$id;
            $time=(int)$query['timestamp']/1000;$issued=CarbonImmutable::parse($r->created_at)->getTimestamp();
            // Reward amount and item describe the *AdMob console unit configuration*,
            // not this game's fixed economic award. Google's ECDSA signature,
            // SSV request ID, user, ad unit and transaction ID establish trust.
            // Never reject a real completed view because the publisher calls
            // its reward "coins"/"Reward" instead of our internal reward type.
            $rewardAmount=filter_var($query['reward_amount'],FILTER_VALIDATE_INT,
                ['options'=>['min_range'=>1,'max_range'=>1000000]]);
            $rewardItem=trim($query['reward_item']);
            if($r->state!=='pending'||now()->gte($r->expires_at)||$query['user_id']!==(string)$r->user_id||$normalize($query['ad_unit'])!==$normalize($r->ad_unit)||$rewardAmount===false||$rewardItem===''||strlen($rewardItem)>128||$time<$issued-300||$time>now()->getTimestamp()+300)Json::fail('invalid_ssv_binding',400);
            if(DB::table('reward_requests')->where('provider_transaction_id',$query['transaction_id'])->exists())Json::fail('ssv_transaction_reused',409);
            if($r->type==='hint'){
                $this->wallet->change($r->user_id,'ad:'.$r->id,['hints'=>1]);
            }elseif($r->type==='offline_download'){
                // Ignore late signed views from a CONSUMED generation.
                $challenge=DB::table('offline_download_challenges')
                    ->where('id',$r->attempt_id)->where('user_id',$r->user_id)
                    ->lockForUpdate()->first();
                if($challenge && $challenge->state==='collecting'){
                    $progress=min(35,(int)$challenge->progress+1);
                    DB::table('offline_download_challenges')->where('id',$challenge->id)
                        ->update(['progress'=>$progress,
                            'state'=>$progress===35?'ready':'collecting','updated_at'=>now()]);
                }
            }elseif($r->type==='extra_time'){
                // The verified request itself is the durable +30s entitlement.
                // No local timer callback can extend the server clock.
            }elseif($r->type==='shuffle'){
                // One distinct Google-signed credit. Game::assist consumes
                // credits in order, never granting from SDK or app state.
            }elseif($r->type==='skip_level'){
                // Finish only after the FINAL independently signed AdMob SSV.
                // The grant is marked first to make the count atomic.
                DB::table('reward_requests')->where('id',$r->id)->update([
                    'state'=>'granted','provider_transaction_id'=>$query['transaction_id'],'updated_at'=>now()]);
                $attempt=DB::table('attempts')->where('id',$r->attempt_id)->first();
                $snapshot=Json::read($attempt->snapshot);
                $views=DB::table('reward_requests')->where('attempt_id',$r->attempt_id)
                    ->where('type','skip_level')->where('state','granted')->count();
                if($views>=Game::skipAdTarget((int)$snapshot['piece_count']))
                    $this->game->finishWithSkipAds($r->user_id,$r->attempt_id);
                return ['accepted'=>true];
            }elseif($r->type==='bonus_coins'){
                $attempt=DB::table('attempts')->where('id',$r->attempt_id)->where('user_id',$r->user_id)->first();
                $first=$attempt?DB::table('ledger')->where('user_id',$r->user_id)->where('reference','first:'.$attempt->level_id)->first():null;
                if(!$first||(Json::read($first->metadata)['attempt_id']??null)!==$r->attempt_id||DB::table('reward_requests')->where('attempt_id',$r->attempt_id)->where('type','bonus_coins')->where('state','granted')->exists())Json::fail('bonus_already_claimed',409);
                $this->wallet->change($r->user_id,'ad:'.$r->id,['coins'=>500],['reward'=>'first_completion_bonus']);
            }else DB::table('preview_entitlements')->insert(['id'=>(string)Str::uuid(),'user_id'=>$r->user_id,'attempt_id'=>$r->attempt_id,'source'=>'rewarded','remaining_ms'=>10000,'created_at'=>now(),'updated_at'=>now()]);
            DB::table('reward_requests')->where('id',$r->id)->update(['state'=>'granted','provider_transaction_id'=>$query['transaction_id'],'updated_at'=>now()]);return ['accepted'=>true];
        },3);
    }
    public function activate(int $uid,string $attempt,?string $entitlement,string $operation): array {
        if(DB::table('friend_challenge_runs')->where('attempt_id',$attempt)->exists())Json::fail('challenge_assistance_disabled',409);
        $a=$this->game->owned($uid,$attempt);if($a->offline||!in_array($a->state,['playing','paused'],true))Json::fail('attempt_not_eligible',409);
        if(DB::table('preview_entitlements')->where('attempt_id',$attempt)->where('state','active')->exists())Json::fail('preview_overlap',409);
        if($entitlement){$e=DB::table('preview_entitlements')->where('id',$entitlement)->where('user_id',$uid)->where('attempt_id',$attempt)->whereIn('state',['granted','paused'])->lockForUpdate()->first();if(!$e||!$e->remaining_ms)Json::fail('preview_not_available',409);$id=$e->id;}
        else{
            if(DB::table('preview_entitlements')->where('attempt_id',$attempt)->whereIn('state',['granted','paused'])->exists()||DB::table('reward_requests')->where('attempt_id',$attempt)->where('type','full_image')->where('state','pending')->where('expires_at','>',now())->exists())Json::fail('preview_already_pending',409);
            $id=(string)Str::uuid();$this->wallet->change($uid,'preview:'.$operation,['full_image_uses'=>-1]);DB::table('preview_entitlements')->insert(['id'=>$id,'user_id'=>$uid,'attempt_id'=>$attempt,'source'=>'paid','remaining_ms'=>30000,'created_at'=>now(),'updated_at'=>now()]);$e=null;
        }
        // Count assistance at first activation, not on acquisition or a lifecycle resume.
        if(!$e||$e->state==='granted')DB::table('attempts')->where('id',$attempt)->increment('full_images_used');
        DB::table('preview_entitlements')->where('id',$id)->update(['state'=>'active','active_since'=>now(),'updated_at'=>now()]);return (array)DB::table('preview_entitlements')->where('id',$id)->first();
    }
    public function previewTick(int $uid,string $id,int $visibleMs,string $action): array {
        $e=DB::table('preview_entitlements')->where('id',$id)->where('user_id',$uid)->lockForUpdate()->first();if(!$e||$e->state!=='active')Json::fail('preview_not_active',409);
        $wall=max(0,CarbonImmutable::parse($e->active_since)->diffInMilliseconds(now()));if($visibleMs<0||$visibleMs>$wall+2000)Json::fail('invalid_preview_elapsed');
        if(!in_array($action,['tick','pause','close'],true))Json::fail('invalid_preview_action');$left=max(0,$e->remaining_ms-$visibleMs);$state=$action==='close'||$left===0?'ended':($action==='pause'?'paused':'active');
        DB::table('preview_entitlements')->where('id',$id)->update(['remaining_ms'=>$state==='ended'?0:$left,'state'=>$state,'active_since'=>$state==='active'?now():null,'updated_at'=>now()]);return (array)DB::table('preview_entitlements')->where('id',$id)->first();
    }
    public function interstitial(int $uid,string $attempt): array {
        if(DB::table('friend_challenge_runs')->where('attempt_id',$attempt)->exists())return ['eligible'=>false,'reason'=>'challenge_no_ads'];
        $a=$this->game->owned($uid,$attempt);$s=DB::table('ad_sessions')->where('user_id',$uid)->lockForUpdate()->first();
        $policy=$this->adConfig->get();
        if(!$policy['production_live'] || !$this->adConfig->unit('android','interstitial'))return ['eligible'=>false,'reason'=>'paid_ads_not_approved'];
        $history=DB::table('interstitial_authorizations')->where('user_id',$uid);
        $last=$s?($s->last_interstitial_at?CarbonImmutable::parse($s->last_interstitial_at):null):null;
        $finishedSince=$last?DB::table('attempts')->where('user_id',$uid)->where('state','completed')->where('completed_at','>',$last)->count():($s?($s->completions):0);
        $reason=match(true){
            !$policy['interstitial_enabled']=>'disabled',
            !$s||$a->state!=='completed'=>'completion_required',
            $s->completions<(int)$policy['min_levels']=>'min_levels',
            $finishedSince<(int)$policy['min_levels']=>'min_levels_since_ad',
            $s->interstitials>=(int)$policy['max_session']=>'session_cap',
            (clone $history)->where('created_at','>=',now()->startOfDay())->count()>=(int)$policy['max_utc_day']=>'daily_cap',
            (clone $history)->where('created_at','>=',now()->subMinutes(30))->count()>=(int)$policy['max_30min']=>'rolling_30min_cap',
            !$last&&CarbonImmutable::parse($s->started_at)->diffInSeconds(now())<(int)$policy['min_minutes']*60=>'first_ad_cooldown',
            $last&&$last->diffInSeconds(now())<(int)$policy['min_minutes']*60=>'cooldown',
            DB::table('interstitial_authorizations')->where('attempt_id',$attempt)->exists()=>'already_authorized',
            CarbonImmutable::parse($a->completed_at)->lt($s->started_at)=>'different_session',
            default=>null
        };
        if($reason)return ['eligible'=>false,'reason'=>$reason];$id=(string)Str::uuid();DB::table('interstitial_authorizations')->insert(['id'=>$id,'user_id'=>$uid,'attempt_id'=>$attempt,'session_id'=>$s->session_id,'created_at'=>now()]);DB::table('ad_sessions')->where('user_id',$uid)->update(['interstitials'=>$s->interstitials+1,'last_interstitial_at'=>now()]);return ['eligible'=>true,'authorization_id'=>$id,'economic_reward'=>false,'expires_in'=>30];
    }
}
