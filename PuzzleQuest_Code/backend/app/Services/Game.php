<?php
namespace App\Services;
use App\Support\Json;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class Game {
    public function __construct(private Wallet $wallet,private Identity $identity){}
    // Gameplay durations are product rules, not mutable puzzle-ZIP metadata.
    public static function standardTimeLimit(int $pieces): int {
        return $pieces<=16?120:($pieces<=32?150:240);
    }
    public static function skipAdTarget(int $pieces): int {
        return $pieces<=16?16:($pieces<=32?30:50);
    }
    public function effectiveLimitMs(object $a,array $snapshot): int {
        $extensions=DB::table('reward_requests')->where('attempt_id',$a->id)
            ->where('type','extra_time')->where('state','granted')->count();
        return self::standardTimeLimit((int)$snapshot['piece_count'])*1000+30000*$extensions;
    }
    public function finishWithSkipAds(int $uid,string $id): void {
        $a=$this->owned($uid,$id);
        if($a->state==='completed')return;
        if(DB::table('friend_challenge_runs')->where('attempt_id',$id)->exists())Json::fail('challenge_ads_disabled',409);
        if($a->offline||!in_array($a->state,['playing','paused','ad_playing'],true))
            Json::fail('attempt_not_eligible',409);
        $v=Json::read($a->snapshot);
        $required=self::skipAdTarget((int)$v['piece_count']);
        $verified=DB::table('reward_requests')->where('attempt_id',$id)
            ->where('type','skip_level')->where('state','granted')->count();
        if($verified<$required)Json::fail('skip_ads_not_verified',409);
        $elapsed=min($this->elapsed($a),$this->effectiveLimitMs($a,$v));
        DB::table('attempts')->where('id',$id)->update([
            'state'=>'completed','elapsed_ms'=>$elapsed,'active_since'=>null,
            'rating'=>1,'score'=>0,'rank_verified'=>false,
            'completed_at'=>now(),'updated_at'=>now()]);
        DB::table('ad_sessions')->where('user_id',$uid)->increment('completions');
        $progress=DB::table('progress')->where('user_id',$uid)
            ->where('level_id',$a->level_id)->lockForUpdate()->first();
        if($progress)DB::table('progress')->where('id',$progress->id)->update([
            'best_stars'=>max(1,$progress->best_stars),
            'best_elapsed_ms'=>min($progress->best_elapsed_ms,$elapsed),'updated_at'=>now()]);
        else DB::table('progress')->insert([
            'user_id'=>$uid,'level_id'=>$a->level_id,'best_stars'=>1,
            'best_elapsed_ms'=>$elapsed,'first_completed_at'=>now(),
            'created_at'=>now(),'updated_at'=>now()]);
        $this->wallet->change($uid,'first:'.$a->level_id,['coins'=>500],['attempt_id'=>$id]);
        $this->awardBadges($uid);
    }
    public function unlocked(int $uid,object $level): bool {
        $world=DB::table('worlds')->where('id',$level->world_id)->first();
        if(!$level->published||!$level->active_revision_id||!$world?->published)return false;
        // Published worlds are independent choices, not a single linear
        // campaign. World position is display ordering only.
        if(!$level->previous_level_id)return true;
        $previous=DB::table('levels')->where('id',$level->previous_level_id)->first();
        if(!$previous)return false; // Do not silently unlock broken stage links.
        // Legacy imports may point the FIRST stage at a level in a different
        // world. That must never create a cross-world unlock requirement.
        if($previous->world_id!==$level->world_id)return (int)$level->position===1;
        // Within the selected world, keep existing one-star stage progression.
        return DB::table('progress')->where('user_id',$uid)
            ->where('level_id',$previous->id)->where('best_stars','>=',1)->exists();
    }
    public function catalog(?int $uid,?string $knownRevision=null,bool $deltaEnabled=false): array {
        $displayOrder=app(WorldDisplayOrder::class);
        $hasCustomWorldOrder=$displayOrder->savedIds()!==[];
        $publishedRank=0;
        $worldRows=$displayOrder->sorted(DB::table('worlds')->orderBy('position')->get());
        $allLevels=DB::table('levels')->orderBy('world_id')->orderBy('position')->get();
        $levelById=$allLevels->keyBy('id');
        $worldById=$worldRows->keyBy('id');
        $revisions=DB::table('content_revisions')->whereIn('id',$allLevels->pluck('active_revision_id')->filter()->unique()->values())
            ->where('state','published')->get()->keyBy('id');
        $progress=$uid?DB::table('progress')->where('user_id',$uid)->where('best_stars','>=',1)->pluck('level_id')->flip():collect();
        $levels=[];$included=[];$counts=[];
        foreach($allLevels as $l){
            if(!$l->published||!$worldById->get($l->world_id)?->published)continue;
            $rev=$revisions->get($l->active_revision_id);
            if(!$rev||$rev->level_id!==$l->id)continue;
            $v=Json::read($rev->payload);
            $hashes=$v['hashes']??null;
            if(!is_array($hashes)||!$hashes||empty($v['piece_count'])||!isset($v['three_star_seconds'],$v['two_star_seconds']))continue;
            $files=[];
            foreach($hashes as $f=>$hash){
                if(!is_string($f)||!is_string($hash)||!preg_match('/^[a-f0-9]{64}$/D',$hash))continue 2;
                $files[$f]=['url'=>secure_url('api/v1/content/'.$l->id.'/'.$rev->revision.'/'.$f),'sha256'=>$hash];
            }
            $previous=$l->previous_level_id?$levelById->get($l->previous_level_id):null;
            $unlocked=$uid!==null&&(!$l->previous_level_id||($previous&&(
                $previous->world_id!==$l->world_id?(int)$l->position===1:$progress->has($previous->id))));
            $limit=self::standardTimeLimit((int)$v['piece_count']);
            $levels[]=['id'=>$l->id,'world_id'=>$l->world_id,'display_code'=>$l->display_code,
                'position'=>$l->position,'title'=>Json::read($l->title),'revision'=>$rev->revision,
                'revision_id'=>$rev->id,'piece_count'=>$v['piece_count'],'level_time_limit_seconds'=>$limit,
                'three_star_seconds'=>min((int)$v['three_star_seconds'],(int)($limit*.6)),
                'two_star_seconds'=>min((int)$v['two_star_seconds'],(int)($limit*.8)),
                'schema_version'=>1,'assets'=>$files,'unlocked'=>$unlocked];
            $included[$l->id]=true;$counts[$l->world_id]=($counts[$l->world_id]??0)+1;
        }
        $firstByWorld=$allLevels->where('position',1)->keyBy('world_id');
        $worlds=$worldRows->map(function($w)use($hasCustomWorldOrder,&$publishedRank,$firstByWorld,$included,$counts){
            $rank=$w->published?++$publishedRank:null;
            $clientPosition=$hasCustomWorldOrder?($w->published?$rank:100000+(int)$w->position):(int)$w->position;
            $first=$firstByWorld->get($w->id);
            return ['id'=>$w->id,'title'=>Json::read($w->title),'category_id'=>$w->category_id,
                'position'=>$clientPosition,'canonical_position'=>(int)$w->position,'published'=>(bool)$w->published,
                'playable_level_count'=>$counts[$w->id]??0,
                'first_level'=>$w->published&&$first?['id'=>$first->id,'display_code'=>$first->display_code,
                    'title'=>Json::read($first->title),'playable'=>isset($included[$first->id])]:null];
        });
        $studio=app(\App\Services\StudioDocuments::class)->publicCatalog();
        $categories=DB::table('world_categories')->where('published',true)
            ->orderBy('position')->get()->map(function($category){
                $url=$category->image_path?secure_url('world-categories/'.$category->id.'/image'):null;
                $sha=null;
                if($category->image_path&&preg_match('~^world-categories/[A-Za-z0-9_.-]+$~D',$category->image_path)){
                    $disk=\Illuminate\Support\Facades\Storage::disk('local');
                    if($disk->exists($category->image_path)){
                        $path=$disk->path($category->image_path);
                        $key='world-category-image:'.hash('sha256',$category->image_path.'|'.$disk->lastModified($category->image_path).'|'.$disk->size($category->image_path));
                        $sha=\Illuminate\Support\Facades\Cache::remember($key,3600,fn()=>hash_file('sha256',$path));
                    }
                }
                return ['id'=>$category->id,'title'=>Json::read($category->title),'position'=>(int)$category->position,
                    'image_url'=>$url,'image'=>$url&&$sha?['url'=>$url,'sha256'=>$sha]:null];
            });
        $catalog=['schema_version'=>1,'worlds'=>$worlds,'categories'=>$categories,
            'levels'=>$levels,'generated_at'=>now()->toIso8601String(),
            'studio_content'=>$studio['items'],'studio_assets'=>$studio['assets']];
        // A stable, player-bound representation revision excludes only the
        // volatile generation timestamp. Include signing configuration changes.
        $key=config('puzzlequest.catalog_signing_key');
        $stable=$catalog;unset($stable['generated_at']);
        $revision=hash('sha256',Json::encode(['protocol'=>1,'player'=>$uid,
            'signer'=>$key?hash('sha256',$key):null,'catalog'=>$stable]));
        if($deltaEnabled&&$uid!==null){
            $delta=$this->catalogDelta($uid,$catalog,$knownRevision,$revision,$key);
            if($delta!==null)return $delta;
        }
        if($knownRevision!==null&&hash_equals($revision,$knownRevision)){
            return ['catalog_sync'=>1,'unchanged'=>true,'catalog_revision'=>$revision];
        }
        $bytes=Json::encode($catalog);
        return ['catalog_sync'=>1,'catalog_revision'=>$revision,'catalog'=>$catalog,'canonical_base64'=>base64_encode($bytes),'sha256'=>hash('sha256',$bytes),'signature'=>$key?base64_encode(sodium_crypto_sign_detached($bytes,base64_decode($key))):null,'signature_algorithm'=>$key?'Ed25519':null,'public_key'=>$key?base64_encode(sodium_crypto_sign_publickey_from_secretkey(base64_decode($key))):null];
    }
    /** Bounded local hash inventory, never a cached authorization decision.
     * One latest revision per shard. Eviction, collisions, signer changes or
     * cache errors result in a full catalog, not a partial/stale response. */
    private function catalogDelta(int $uid,array $catalog,?string $known,string $revision,?string $key): ?array {
        if(count($catalog['levels'])>512)return null;
        $hashes=[];$rows=[];
        foreach($catalog['levels'] as $row){
            $id=$row['id'];
            if(!is_string($id)||!preg_match('/^[A-Za-z0-9_-]{1,100}$/D',$id)||isset($hashes[$id]))return null;
            $hashes[$id]=hash('sha256',Json::encode($row));$rows[$id]=$row;
        }
        $sections=[];
        foreach(['worlds','categories','studio_content','studio_assets'] as $name)
            $sections[$name]=hash('sha256',Json::encode($catalog[$name]));
        $signer=$key?hash('sha256',$key):null;
        $next=['owner'=>$uid,'revision'=>$revision,'signer'=>$signer,'levels'=>$hashes,'sections'=>$sections];
        try{
            $cache=\Illuminate\Support\Facades\Cache::store('file');
            $slot='pq:catalog-delta:v2:'.($uid%256);
            $old=$cache->get($slot);
            if(($old['revision']??null)!==$revision)$cache->put($slot,$next,2700);
        }catch(\Throwable $e){return null;}
        if($known===null||$known===$revision||!is_array($old)||
            ($old['owner']??null)!==$uid||($old['revision']??null)!==$known||($old['signer']??null)!==$signer||
            !is_array($old['levels']??null)||!is_array($old['sections']??null))return null;
        $upserts=[];
        foreach($hashes as $id=>$hash)if(($old['levels'][$id]??null)!==$hash)$upserts[]=$rows[$id];
        $replace=[];
        foreach($sections as $name=>$hash)if(($old['sections'][$name]??null)!==$hash)$replace[$name]=$catalog[$name];
        $delta=['base_revision'=>$known,'catalog_revision'=>$revision,'schema_version'=>1,
            'generated_at'=>$catalog['generated_at'],'level_upserts'=>$upserts,
            'level_removed'=>array_values(array_diff(array_keys($old['levels']),array_keys($hashes))),
            'level_order'=>array_keys($hashes),'replace'=>(object)$replace];
        $bytes=Json::encode($delta);
        if(strlen($bytes)>=strlen(Json::encode($catalog)))return null;
        return ['catalog_sync'=>2,'catalog_revision'=>$revision,'delta'=>$delta,
            'canonical_base64'=>base64_encode($bytes),'sha256'=>hash('sha256',$bytes),
            'signature'=>$key?base64_encode(sodium_crypto_sign_detached($bytes,base64_decode($key))):null,
            'signature_algorithm'=>$key?'Ed25519':null,
            'public_key'=>$key?base64_encode(sodium_crypto_sign_publickey_from_secretkey(base64_decode($key))):null];
    }

    public function start(object $user,string $levelId,bool $offline=false,?string $challengeRevisionId=null): array {
        $this->identity->eligible($user);$l=DB::table('levels')->where('id',$levelId)->first();if(!$l||($challengeRevisionId===null&&!$this->unlocked($user->id,$l)))
            Json::fail('level_locked',403);
        if($challengeRevisionId!==null){
            if($offline||!$l->published||!DB::table('worlds')->where('id',$l->world_id)
                ->where('published',true)->exists())Json::fail('challenge_stage_unavailable',409);
            $rev=DB::table('content_revisions')->where('id',$challengeRevisionId)
                ->where('level_id',$l->id)->whereNotNull('published_at')->first();
        }else $rev=DB::table('content_revisions')->where('id',$l->active_revision_id)->first();
        if(!$rev)Json::fail('revision_not_available',409);$snapshot=Json::read($rev->payload);
        $snapshot['level_time_limit_seconds']=self::standardTimeLimit((int)$snapshot['piece_count']);
        $snapshot['three_star_seconds']=min((int)$snapshot['three_star_seconds'],(int)($snapshot['level_time_limit_seconds']*.6));
        $snapshot['two_star_seconds']=min((int)$snapshot['two_star_seconds'],(int)($snapshot['level_time_limit_seconds']*.8));
        $id=(string)Str::uuid();
        DB::table('attempts')->insert(['id'=>$id,'user_id'=>$user->id,'level_id'=>$l->id,'revision_id'=>$rev->id,'snapshot'=>Json::encode($snapshot),'placed'=>'[]','offline'=>$offline,'active_since'=>$offline?null:now(),'ticket_expires_at'=>$offline?now()->addDay():null,'created_at'=>now(),'updated_at'=>now()]);
        return $this->view($user->id,$id);
    }
    public function owned(int $uid,string $id): object { $a=DB::table('attempts')->where('id',$id)->where('user_id',$uid)->lockForUpdate()->first();if(!$a)Json::fail('attempt_not_found',404);return $a; }
    public function elapsed(object $a): int { return (int)$a->elapsed_ms+($a->active_since?(int)max(0,CarbonImmutable::parse($a->active_since)->diffInMilliseconds(now())):0); }
    public function view(int $uid,string $id): array {
        $a=$this->owned($uid,$id);$v=Json::read($a->snapshot);$elapsed=$this->elapsed($a);
        $coins=0;$bonusClaimed=false;
        $arenaRun=DB::table('friend_challenge_runs')->where('attempt_id',$id)->first();
        $granted=DB::table('reward_requests')->where('attempt_id',$id)
            ->where('state','granted')->whereIn('type',['extra_time','skip_level','shuffle','bonus_coins'])
            ->selectRaw('type, COUNT(*) as total')->groupBy('type')->pluck('total','type');
        $extensionAds=(int)($granted['extra_time']??0);
        $skipAds=(int)($granted['skip_level']??0);
        $shuffleAds=(int)($granted['shuffle']??0);
        $limitMs=self::standardTimeLimit((int)$v['piece_count'])*1000+30000*$extensionAds;
        if($a->state==='completed'){
            $first=DB::table('ledger')->where('user_id',$uid)->where('reference','first:'.$a->level_id)->first();
            $coins=$first&&(Json::read($first->metadata)['attempt_id']??null)===$id?500:0;
            $bonusClaimed=(int)($granted['bonus_coins']??0)>0;
        }
        return ['id'=>$a->id,'level_id'=>$a->level_id,'revision_id'=>$a->revision_id,'state'=>($a->state==='playing'&&$elapsed>=$limitMs)?'timed_out':$a->state,'offline'=>(bool)$a->offline,'placed_piece_ids'=>Json::read($a->placed),'elapsed_ms'=>$elapsed,'remaining_ms'=>max(0,$limitMs-$elapsed),'time_limit_ms'=>$limitMs,'extra_time_ads'=>$extensionAds,'skip_ads_verified'=>$skipAds,'skip_ads_required'=>self::skipAdTarget((int)$v['piece_count']),'shuffle_ads_verified'=>$shuffleAds,'shuffle_free_available'=>(int)$a->shuffles_used===0,'shuffle_ads_available'=>(int)$a->shuffles_used===0?0:max(0,$shuffleAds-(int)$a->shuffles_used+1),'hints_used'=>$a->hints_used,'shuffles_used'=>$a->shuffles_used,'full_image_uses'=>$a->full_images_used,'rating'=>$a->rating,'score'=>$a->score,'coins_awarded'=>$coins,'bonus_coins_claimed'=>$bonusClaimed,'rank_verified'=>(bool)$a->rank_verified,'ticket_expires_at'=>$a->ticket_expires_at,'wallet'=>$this->wallet->balance($uid),
            'challenge_id'=>$arenaRun?->challenge_id,'challenge_mode'=>$arenaRun
                ?DB::table('friend_challenges')->where('id',$arenaRun->challenge_id)->value('mode'):null];
    }
    public function clock(int $uid,string $id,string $action): array {
        $a=$this->owned($uid,$id);
        $live=DB::table('friend_challenge_runs')->join('friend_challenges','friend_challenges.id','=','friend_challenge_runs.challenge_id')
            ->where('friend_challenge_runs.attempt_id',$id)->where('friend_challenges.mode','live')->exists();
        if($live)Json::fail('live_challenge_clock_is_shared',409);
        if($action==='ad-start'&&DB::table('friend_challenge_runs')->where('attempt_id',$id)->exists())Json::fail('challenge_ads_disabled',409);
        if($a->offline||!in_array($a->state,['playing','paused','ad_playing'],true))Json::fail('invalid_attempt_state',409);
        $elapsed=$this->elapsed($a);$v=Json::read($a->snapshot);if($elapsed>=$this->effectiveLimitMs($a,$v) && $action==='resume')Json::fail('attempt_timed_out',409);
        if($action==='pause')$elapsed=min($elapsed,$this->effectiveLimitMs($a,$v));
        if($action==='resume'){if($a->state==='playing')return $this->view($uid,$id);$state='playing';$active=now();}
        elseif($action==='pause'){$state='paused';$active=null;}
        elseif($action==='ad-start'){
            if(!DB::table('reward_requests')->where('attempt_id',$id)->where('state','pending')->where('expires_at','>',now())->exists())Json::fail('no_pending_ad',409);$state='ad_playing';$active=null;
        }else Json::fail('invalid_clock_action');
        DB::table('attempts')->where('id',$id)->update(['state'=>$state,'elapsed_ms'=>$elapsed,'active_since'=>$active,'updated_at'=>now()]);return $this->view($uid,$id);
    }
    public function eventBatch(int $uid,string $id,array $events): array {
        $challengeId=DB::table('friend_challenge_runs')->where('attempt_id',$id)->where('user_id',$uid)->value('challenge_id');
        if($challengeId){
            $challenge=DB::table('friend_challenges')->where('id',$challengeId)->lockForUpdate()->first();
            if(!$challenge||$challenge->state!=='accepted'||now()->gte($challenge->expires_at))Json::fail('challenge_already_finished',409);
            if($challenge->mode==='live'&&(!$challenge->start_confirmed ||
                FriendsArena::nowMs()<(int)$challenge->start_at_ms))
                Json::fail('challenge_waiting_for_both_players',409);
        }
        $a=$this->owned($uid,$id);if($a->offline||$a->state!=='playing')Json::fail('attempt_not_playing',409);
        $snapshot=Json::read($a->snapshot);$elapsed=$this->elapsed($a);
        if($elapsed>=$this->effectiveLimitMs($a,$snapshot)){
            // Freeze the attempt at its limit so the player can purchase extra
            // time or finish a verified ad milestone instead of losing progress.
            DB::table('attempts')->where('id',$id)->update([
                'state'=>'paused','elapsed_ms'=>$this->effectiveLimitMs($a,$snapshot),
                'active_since'=>null,'updated_at'=>now()]);
            return $this->view($uid,$id)+['clock_expired'=>true];
        }
        $placedCount=$this->place($a,$events);
        if($placedCount===$snapshot['piece_count'])$this->finish($uid,$id,$elapsed,true);
        return $this->view($uid,$id);
    }
    private function place(object $a,array $events): int {
        // The operation/attempt locks remain authoritative. Fetch event IDs
        // once using the existing primary index; validate the whole batch
        // before a bounded multi-row INSERT, including duplicates in this batch.
        $v=Json::read($a->snapshot);$known=collect($v['manifest']['pieces'])->keyBy('id');
        $placed=Json::read($a->placed);
        $ids=array_values(array_unique(array_column($events,'event_id')));
        $prior=DB::table('game_events')->whereIn('id',$ids)->get(['id','user_id','attempt_id','piece_id'])
            ->keyBy(fn($row)=>strtolower($row->id))->all();
        $inserts=[];$now=now();
        foreach($events as $event){
            $piece=$known[$event['piece_id']]??null;if(!$piece)Json::fail('unknown_piece');
            $anchor=$event['anchor'];
            $distance=hypot($anchor[0]-$piece['snap_anchor_px'][0],$anchor[1]-$piece['snap_anchor_px'][1]);
            if($distance>$v['manifest']['snap_threshold_board_px'])Json::fail('invalid_snap');
            $key=strtolower($event['event_id']);
            if(isset($prior[$key])){
                $old=$prior[$key];
                if($old->user_id!==$a->user_id||$old->attempt_id!==$a->id||$old->piece_id!==$event['piece_id'])
                    Json::fail('event_id_conflict',409);
                continue;
            }
            if(in_array($event['piece_id'],$placed,true))continue;
            $row=['id'=>$event['event_id'],'user_id'=>$a->user_id,'attempt_id'=>$a->id,'type'=>'piece_placed',
                'piece_id'=>$event['piece_id'],'payload'=>Json::encode($event),'created_at'=>$now];
            $inserts[]=$row;$prior[$key]=(object)$row;$placed[]=$event['piece_id'];
        }
        // Route validation caps the batch at 100. Unique constraints still
        // reject an event ID raced by another account and roll back atomically.
        foreach(array_chunk($inserts,100) as $chunk)DB::table('game_events')->insert($chunk);
        DB::table('attempts')->where('id',$a->id)->update(['placed'=>Json::encode($placed),'updated_at'=>now()]);
        Rewards::invalidateMissionProjection((int)$a->user_id);
        return count($placed);
    }
    public function finish(int $uid,string $id,int $elapsed,bool $verified): void {
        $a=$this->owned($uid,$id);if($a->state==='completed')return;$v=Json::read($a->snapshot);$helps=$a->hints_used+$a->shuffles_used+$a->full_images_used;
        if($elapsed>=$this->effectiveLimitMs($a,$v))Json::fail('attempt_timed_out',409);
        $rating=$elapsed<=$v['three_star_seconds']*1000&&$helps===0?3:($elapsed<=$v['two_star_seconds']*1000&&$helps<=1?2:1);
        $score=(int)max(0,min(1500,1000+floor(500*max(0,1-$elapsed/$this->effectiveLimitMs($a,$v)))-100*$helps));
        DB::table('attempts')->where('id',$id)->update(['state'=>'completed','elapsed_ms'=>$elapsed,'active_since'=>null,'rating'=>$rating,'score'=>$score,'completed_at'=>now(),'rank_verified'=>$verified,'updated_at'=>now()]);
        Rewards::invalidateMissionProjection($uid);
        $arena=DB::table('friend_challenge_runs')->where('attempt_id',$id)->exists();
        if($arena){
            app(FriendsArena::class)->completedAttempt($id,$uid,$score,$elapsed,$rating);
            return; // Challenges never unlock levels, increase rank or mint wallet rewards.
        }
        DB::table('ad_sessions')->where('user_id',$uid)->increment('completions');
        $progress=DB::table('progress')->where('user_id',$uid)->where('level_id',$a->level_id)->lockForUpdate()->first();
        if($progress)DB::table('progress')->where('id',$progress->id)->update(['best_stars'=>max($progress->best_stars,$rating),'best_elapsed_ms'=>min($progress->best_elapsed_ms,$elapsed),'updated_at'=>now()]);
        else DB::table('progress')->insert(['user_id'=>$uid,'level_id'=>$a->level_id,'best_stars'=>$rating,'best_elapsed_ms'=>$elapsed,'first_completed_at'=>now(),'created_at'=>now(),'updated_at'=>now()]);
        $this->wallet->change($uid,'first:'.$a->level_id,['coins'=>500],['attempt_id'=>$id]);
        $this->awardBadges($uid);
    }
    public function assist(int $uid,string $id,string $type,bool $buy,string $operation,?string $pieceId=null): array {
        $a=$this->owned($uid,$id);
        if(DB::table('friend_challenge_runs')->where('attempt_id',$id)->exists())Json::fail('challenge_assistance_disabled',409);
        $v=Json::read($a->snapshot);if($a->offline||!in_array($a->state,['playing','paused'],true)||$this->elapsed($a)>=$this->effectiveLimitMs($a,$v))Json::fail('attempt_not_eligible',409);
        $remaining=array_values(array_diff(array_column($v['manifest']['pieces'],'id'),Json::read($a->placed)));
        if($type==='shuffle'&&count($remaining)<2)Json::fail('not_enough_unplaced_pieces',409);
        if($type==='hint'&&!$remaining)Json::fail('no_unplaced_piece',409);
        if($type==='hint'&&($pieceId===null||!in_array($pieceId,$remaining,true)))
            Json::fail('hint_piece_must_be_selected_and_unplaced',422);
        if($type==='shuffle'){
            if($a->state!=='paused')Json::fail('shuffle_requires_pause',409);
            // The first user-triggered mix is free for this attempt. Each
            // subsequent mix consumes a unique Google-signed rewarded grant.
            // The attempt row is locked by owned() inside the transaction.
            $used=(int)$a->shuffles_used;
            $verified=DB::table('reward_requests')->where('attempt_id',$id)
                ->where('user_id',$uid)->where('type','shuffle')
                ->where('state','granted')->count();
            if($used>0 && $verified<$used)Json::fail('shuffle_ad_required',409,[
                'shuffles_used'=>$used,'shuffle_ads_verified'=>$verified]);
            shuffle($remaining);
            DB::table('attempts')->where('id',$id)->increment('shuffles_used');
            return ['tray_order'=>$remaining,'shuffles_used'=>$used+1,
                'shuffle_ads_verified'=>$verified,
                'shuffle_free_available'=>false,
                'shuffle_ads_available'=>max(0,$verified-$used),
                'wallet'=>$this->wallet->balance($uid)];
        }
        if($type==='hint'){$this->wallet->change($uid,'hint:'.$operation,['hints'=>-1]);DB::table('attempts')->where('id',$id)->increment('hints_used');$piece=collect($v['manifest']['pieces'])->firstWhere('id',$pieceId);return ['piece_id'=>$piece['id'],'target_anchor'=>$piece['snap_anchor_px'],'wallet'=>$this->wallet->balance($uid)];}
        Json::fail('unsupported_assistance');
    }
    public function reserve(int $uid,string $attempt,string $resource,int $quantity): array {
        $a=$this->owned($uid,$attempt);if(!$a->offline||$a->state!=='playing'||now()->gte($a->ticket_expires_at))Json::fail('offline_ticket_invalid',409);
        if(!in_array($resource,['hints','shuffle_uses','full_image_uses'],true)||$quantity<1||$quantity>10)Json::fail('invalid_allocation');
        $id=(string)Str::uuid();$this->wallet->change($uid,'reserve:'.$id,[$resource=>-$quantity]);DB::table('offline_allocations')->insert(['id'=>$id,'user_id'=>$uid,'attempt_id'=>$attempt,'resource'=>$resource,'quantity'=>$quantity,'expires_at'=>$a->ticket_expires_at,'created_at'=>now(),'updated_at'=>now()]);return ['allocation_id'=>$id,'resource'=>$resource,'quantity'=>$quantity,'expires_at'=>$a->ticket_expires_at];
    }
    public function sync(int $uid,string $id,array $journal,int $elapsed,array $uses): array {
        $a=$this->owned($uid,$id);if(!$a->offline)Json::fail('not_offline_attempt');if($a->state==='completed')return $this->view($uid,$id);
        if($a->state!=='playing'||now()->gte($a->ticket_expires_at))Json::fail('offline_ticket_expired',409,['preserve_local_progress'=>true]);
        $wall=(int)max(0,CarbonImmutable::parse($a->created_at)->diffInMilliseconds(now()));if($elapsed<0||$elapsed>$wall+2000)Json::fail('invalid_offline_elapsed');
        $counts=['hints'=>0,'shuffle_uses'=>0,'full_image_uses'=>0];foreach($uses as$use){$allocation=DB::table('offline_allocations')->where('id',$use['allocation_id'])->where('user_id',$uid)->where('attempt_id',$id)->lockForUpdate()->first();if(!$allocation||$use['used']<0||$use['used']>$allocation->quantity)Json::fail('unauthorized_offline_booster');$counts[$allocation->resource]+=$use['used'];DB::table('offline_allocations')->where('id',$allocation->id)->update(['used'=>$use['used'],'updated_at'=>now()]);}
        if(count(array_unique(array_column($uses,'allocation_id')))!==count($uses))Json::fail('duplicate_allocation');
        $placedCount=$this->place($a,$journal);$v=Json::read($a->snapshot);if($placedCount!==$v['piece_count'])Json::fail('incomplete_offline_journal');
        DB::table('attempts')->where('id',$id)->update(['hints_used'=>$counts['hints'],'shuffles_used'=>$counts['shuffle_uses'],'full_images_used'=>$counts['full_image_uses']]);
        foreach(DB::table('offline_allocations')->where('attempt_id',$id)->get()as$allocation){$remaining=$allocation->quantity-$allocation->used;if($remaining){$m=Json::read(DB::table('ledger')->where('user_id',$uid)->where('reference','reserve:'.$allocation->id)->value('metadata'));$this->wallet->change($uid,'reserve-refund:'.$allocation->id,[$allocation->resource=>$remaining],[],(bool)$m['spent_transferable'],$m['spent_origins']);}}
        $this->finish($uid,$id,$elapsed,false);return $this->view($uid,$id)+['verification'=>'journal_validated_no_weekly_rank','client_journal_not_human_play_attestation'=>true];
    }
    private function awardBadges(int $uid): void {
        $p=DB::table('progress')->where('user_id',$uid)->get();$n=$p->count();$stars=$p->sum('best_stars');$threes=$p->where('best_stars',3)->count();$all=collect(config('puzzlequest.rules.collections.launch_level_image_ids'))->diff($p->pluck('level_id'))->isEmpty();
        foreach(['first_steps'=>$n>0,'green_valley_explorer'=>$all,'perfect_solver'=>$threes>0,'star_collector'=>$stars>=10,'puzzle_master'=>$threes>=3]as$id=>$eligible)if($eligible)DB::table('claims')->insertOrIgnore(['user_id'=>$uid,'type'=>'achievement','reference'=>$id,'created_at'=>now()]);
    }
    public function leaderboard(int $uid): array {
        $start=now()->startOfWeek(\Carbon\CarbonInterface::MONDAY);$users=DB::table('users')->where('is_guest',false)->whereNotNull('email_verified_at')->where('visibility','public')->where('status','active')->get(['id','name','avatar'])->keyBy('id');$groups=DB::table('attempts')->where('state','completed')->where('rank_verified',true)->where('completed_at','>=',$start)->whereIn('user_id',$users->keys())
            ->whereNotIn('id',DB::table('friend_challenge_runs')->whereNotNull('attempt_id')->select('attempt_id'))
            ->get(['user_id','level_id','score','rating','elapsed_ms','completed_at'])->groupBy('user_id');$rows=[];
        foreach($groups as$playerId=>$attempts){$best=$attempts->groupBy('level_id')->map(fn($a)=>$a->sort(function($a,$b){return ($b->score<=>$a->score)?:($b->rating<=>$a->rating)?:($a->elapsed_ms<=>$b->elapsed_ms)?:strcmp($a->completed_at,$b->completed_at);})->first());$u=$users[$playerId];$rows[]=['player_id'=>$playerId,'name'=>$u->name,'avatar'=>$u->avatar,'score'=>$best->sum('score'),'stars'=>$best->sum('rating'),'elapsed_ms'=>$best->sum('elapsed_ms'),'reached_at'=>$best->max('completed_at')];}
        usort($rows,fn($a,$b)=>($b['score']<=>$a['score'])?:($b['stars']<=>$a['stars'])?:($a['elapsed_ms']<=>$b['elapsed_ms'])?:strcmp($a['reached_at'],$b['reached_at'])?:($a['player_id']<=>$b['player_id']));foreach($rows as$i=>&$row)$row['rank']=$i+1;unset($row);
        return ['period'=>'weekly_global','starts_at'=>$start->toIso8601String(),'ends_at'=>$start->copy()->addWeek()->toIso8601String(),'rows'=>array_slice($rows,0,100),'me'=>collect($rows)->firstWhere('player_id',$uid)];
    }
}
