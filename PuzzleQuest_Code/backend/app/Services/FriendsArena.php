<?php
namespace App\Services;

use App\Support\Json;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class FriendsArena {
    public function __construct(private Identity $identity, private Notifications $notifications) {}
    private function requirePlayer(object $u): int {
        $this->identity->eligible($u);
        if ($u->is_guest || !$u->email_verified_at || $u->status!=='active')
            Json::fail('friends_requires_verified_account',403);
        return (int)$u->id;
    }
    private function enabled(): void {
        if (app(Settings::class)->get('friends_arena_enabled',true)!==true)
            Json::fail('friends_arena_disabled',503);
    }
    private function pair(int $a,int $b): array {return [min($a,$b),max($a,$b)];}
    private function blocked(int $a,int $b): bool {
        return DB::table('friend_blocks')->where(function($q)use($a,$b){
            $q->where('blocker_id',$a)->where('blocked_id',$b);
        })->orWhere(function($q)use($a,$b){
            $q->where('blocker_id',$b)->where('blocked_id',$a);
        })->exists();
    }
    private function friendship(int $a,int $b): bool {
        [$low,$high]=$this->pair($a,$b);
        return DB::table('friendships')->where('user_low',$low)->where('user_high',$high)->exists()&&!$this->blocked($a,$b);
    }
    private function alert(int $uid,string $key,string $ar,string $en,string $id=''): void {
        $this->notifications->inbox($uid,'arena:'.$key,'events',
            ['ar'=>'ساحة الأصدقاء','en'=>'Friends Arena'],['ar'=>$ar,'en'=>$en],
            ['screen'=>'inbox','challenge_id'=>$id]);
    }
    private function codeFor(int $uid): string {
        $existing=DB::table('friend_codes')->where('user_id',$uid)->value('code');
        if($existing)return $existing;
        for($tries=0;$tries<20;$tries++){
            $code=(string)random_int(1000000000,9999999999);
            try {
                DB::table('friend_codes')->insertOrIgnore([
                    'user_id'=>$uid,'code'=>$code,'created_at'=>now(),'updated_at'=>now()]);
                if(DB::table('friend_codes')->where('user_id',$uid)->where('code',$code)->exists())
                    return $code;
            }catch(\Throwable $e){
                // Concurrent insertion: read back the row owned by this player.
            }
            $existing=DB::table('friend_codes')->where('user_id',$uid)->value('code');
            if($existing)return $existing;
        }
        throw new \RuntimeException('Unable to generate friend code');
    }
    public function me(object $u): array {
        $uid=$this->requirePlayer($u);
        $code=$this->codeFor($uid);
        return ['friend_id'=>$code,'share_url'=>secure_url('f/'.$code),
            'enabled'=>app(Settings::class)->get('friends_arena_enabled',true),
            'online'=>DB::table('player_presence')->where('user_id',$uid)->where('invisible',false)
                ->where('last_seen_at','>=',now()->subSeconds(90))->exists(),
            'invisible'=>(bool)(DB::table('player_presence')->where('user_id',$uid)->value('invisible')??false)];
    }
    private function summary(int $uid): array {
        $u=DB::table('users')->where('id',$uid)->first(['id','name','avatar','status']);
        if(!$u||$u->status!=='active')return [];
        $p=DB::table('player_presence')->where('user_id',$uid)->first();
        return ['player_id'=>$uid,'friend_id'=>$this->codeFor($uid),
            'name'=>$u->name,'avatar'=>$u->avatar,
            'online'=>$p&&!$p->invisible&&$p->last_seen_at&&
                \Carbon\Carbon::parse($p->last_seen_at)->gte(now()->subSeconds(90))];
    }
    public function friends(object $u): array {
        $uid=$this->requirePlayer($u);
        $rows=DB::table('friendships')->where('user_low',$uid)->orWhere('user_high',$uid)
            ->orderByDesc('created_at')->limit(150)->get();
        $friends=[];
        foreach($rows as $r){
            $other=(int)($r->user_low==$uid?$r->user_high:$r->user_low);
            if(!$this->blocked($uid,$other) && ($profile=$this->summary($other)))$friends[]=$profile;
        }
        $requests=DB::table('friend_requests')->where('recipient_id',$uid)
            ->where('state','pending')->orderByDesc('updated_at')->limit(50)->get();
        $pending=[];
        foreach($requests as $r){
            if(!$this->blocked($uid,(int)$r->sender_id) && ($who=$this->summary((int)$r->sender_id)))
                $pending[]=['id'=>$r->id,'from'=>$who,'created_at'=>$r->created_at];
        }
        $sent=DB::table('friend_requests')->where('sender_id',$uid)
            ->where('state','pending')->count();
        return ['friends'=>$friends,'requests'=>$pending,'sent_count'=>$sent];
    }
    public function send(object $u,string $code): array {
        $this->enabled();$uid=$this->requirePlayer($u);
        $target=DB::table('friend_codes')->where('code',$code)->value('user_id');
        if(!$target||$target==$uid)Json::fail('friend_not_found',404);
        $target=(int)$target;
        if($this->blocked($uid,$target))Json::fail('friend_unavailable',403);
        $other=DB::table('users')->where('id',$target)->first();
        if(!$other||$other->status!=='active'||$other->is_guest||!$other->email_verified_at)
            Json::fail('friend_unavailable',404);
        if($this->friendship($uid,$target))return ['state'=>'accepted'];
        if(DB::table('friend_requests')->where('sender_id',$uid)->where('state','pending')->count()>=30)
            Json::fail('too_many_pending_requests',429);
        [$low,$high]=$this->pair($uid,$target);
        return DB::transaction(function()use($uid,$target,$low,$high){
            $row=DB::table('friend_requests')->where('user_low',$low)
                ->where('user_high',$high)->lockForUpdate()->first();
            if($row&&$row->state==='pending')
                return ['id'=>$row->id,'state'=>'pending'];
            if($row&&\Carbon\Carbon::parse($row->updated_at)->gt(now()->subDay()))
                Json::fail('friend_request_cooldown',429);
            $id=$row?->id??(string)Str::uuid();
            $data=['sender_id'=>$uid,'recipient_id'=>$target,'state'=>'pending','updated_at'=>now()];
            if($row)DB::table('friend_requests')->where('id',$id)->update($data);
            else DB::table('friend_requests')->insert($data+[
                'id'=>$id,'user_low'=>$low,'user_high'=>$high,'created_at'=>now()]);
            $this->alert($target,'request:'.$id,'لديك طلب صداقة جديد.','You have a new friend request.');
            return ['id'=>$id,'state'=>'pending'];
        },3);
    }
    public function requestDecision(object $u,string $id,bool $accept): array {
        $this->enabled();$uid=$this->requirePlayer($u);
        return DB::transaction(function()use($uid,$id,$accept){
            $row=DB::table('friend_requests')->where('id',$id)
                ->where('recipient_id',$uid)->lockForUpdate()->first();
            if(!$row)Json::fail('request_not_found',404);
            if($row->state!=='pending')Json::fail('request_no_longer_pending',409);
            if($this->blocked($uid,(int)$row->sender_id))Json::fail('friend_unavailable',403);
            if($accept){
                if(DB::table('friendships')->where('user_low',$uid)->orWhere('user_high',$uid)->count()>=150)
                    Json::fail('friend_limit_reached',409);
                DB::table('friendships')->insertOrIgnore([
                    'user_low'=>$row->user_low,'user_high'=>$row->user_high,
                    'created_at'=>now(),'updated_at'=>now()]);
            }
            DB::table('friend_requests')->where('id',$id)
                ->update(['state'=>$accept?'accepted':'declined','updated_at'=>now()]);
            if($accept)$this->alert((int)$row->sender_id,'accepted:'.$id,
                'تم قبول طلب الصداقة. يمكنك الآن إرسال تحدٍ.','Your friend request was accepted.');
            return ['state'=>$accept?'accepted':'declined'];
        },3);
    }
    public function remove(object $u,int $other): array {
        $uid=$this->requirePlayer($u);[$low,$high]=$this->pair($uid,$other);
        DB::table('friendships')->where('user_low',$low)->where('user_high',$high)->delete();
        DB::table('friend_requests')->where('user_low',$low)->where('user_high',$high)->delete();
        return ['removed'=>true];
    }
    public function block(object $u,int $other): array {
        $uid=$this->requirePlayer($u);if($uid===$other)Json::fail('invalid_friend',422);
        DB::transaction(function()use($uid,$other){
            DB::table('friend_blocks')->insertOrIgnore(['blocker_id'=>$uid,
                'blocked_id'=>$other,'created_at'=>now()]);
            $this->remove($this->user($uid),$other);
            $matches=DB::table('friend_challenges')->where(function($q)use($uid,$other){
                $q->where(function($same)use($uid,$other){
                    $same->where('creator_id',$uid)->where('opponent_id',$other);
                })->orWhere(function($reverse)use($uid,$other){
                    $reverse->where('creator_id',$other)->where('opponent_id',$uid);
                });
            })->whereIn('state',['pending','accepted'])->orderBy('id')->lockForUpdate()->get(['id']);
            foreach($matches as $match){
                DB::table('friend_challenges')->where('id',$match->id)->update([
                    'state'=>'cancelled','winner_id'=>null,'finish_reason'=>'blocked','finished_at'=>now(),'updated_at'=>now()]);
                $this->closeTerminalRuns($match->id);
            }
        },3);
        return ['blocked'=>true];
    }
    private function user(int $uid): object {return DB::table('users')->find($uid);}
    public function unblock(object $u,int $other): array {
        $uid=$this->requirePlayer($u);
        DB::table('friend_blocks')->where('blocker_id',$uid)->where('blocked_id',$other)->delete();
        return ['unblocked'=>true];
    }
    public function heartbeat(object $u,?bool $invisible): array {
        $uid=$this->requirePlayer($u);
        $existing=DB::table('player_presence')->where('user_id',$uid)->value('invisible');
        $visibility=$invisible??(bool)($existing??false);
        DB::table('player_presence')->updateOrInsert(['user_id'=>$uid],[
            'invisible'=>$visibility,'last_seen_at'=>now(),'updated_at'=>now()]);
        return ['online'=>!$visibility,'invisible'=>$visibility];
    }
    /**
     * Only a currently accepted LIVE match may have a forfeit winner.
     * Invitations never count as played matches and expired invitations
     * cannot award a win.
     */
    private function settleForfeit(object $row,int $loser,string $reason): void {
        if($row->state!=='accepted'||$row->mode!=='live')return;
        $winner=(int)$row->creator_id===$loser?(int)$row->opponent_id:(int)$row->creator_id;
        $changed=DB::table('friend_challenges')->where('id',$row->id)
            ->where('state','accepted')->update([
                'winner_id'=>$winner,'state'=>'completed','finish_reason'=>$reason,
                'finished_at'=>now(),'updated_at'=>now()]);
        if($changed){
            $this->closeTerminalRuns($row->id);
            foreach([(int)$row->creator_id,(int)$row->opponent_id] as $recipient)
                $this->alert($recipient,'challenge-forfeit:'.$row->id,
                    'انتهى التحدي بانسحاب أحد اللاعبين.',
                    'The live challenge ended by forfeit.',$row->id);
        }
    }
    public function liveHeartbeat(object $u,string $id): array {
        $uid=$this->requirePlayer($u);
        // Serialize heartbeat with expiry/forfeit/finish.
        $alive=DB::transaction(function()use($uid,$id){
            $row=$this->challenge($uid,$id,true);
            if($row->state!=='accepted'||$row->mode!=='live')return false;
            $run=DB::table('friend_challenge_runs')->where('challenge_id',$id)
                ->where('user_id',$uid)->lockForUpdate()->first();
            if(!$run||!$run->attempt_id||$run->state!=='playing')return false;
            DB::table('friend_challenge_runs')->where('id',$run->id)
                ->update(['last_seen_at'=>now(),'updated_at'=>now()]);
            return true;
        },3);
        $snapshot=$this->detail($u,$id);
        if(!$alive&&$snapshot['state']==='accepted')Json::fail('challenge_not_started',409);
        if($snapshot['mode']!=='live')Json::fail('challenge_not_active',409);
        return $snapshot+['alive'=>$alive&&$snapshot['state']==='accepted'];
    }
    public function forfeit(object $u,string $id,bool $setupAbort=false): array {
        $uid=$this->requirePlayer($u);
        DB::transaction(function()use($uid,$id,$setupAbort){
            $row=$this->challenge($uid,$id,true);
            if($row->state!=='accepted'||$row->mode!=='live')
                Json::fail('challenge_not_active',409);
            $run=DB::table('friend_challenge_runs')->where('challenge_id',$id)
                ->where('user_id',$uid)->first();
            if($setupAbort&&$row->start_confirmed&&(int)$row->start_at_ms<=self::nowMs()){
                $placed=$run?->attempt_id?Json::read(DB::table('attempts')->where('id',$run->attempt_id)->value('placed')):[];
                $completed=DB::table('friend_challenge_runs')->where('challenge_id',$id)->where('state','completed')->exists();
                if(self::nowMs()>(int)$row->start_at_ms+5000||$placed||$completed)Json::fail('setup_abort_window_closed',409);
                DB::table('friend_challenges')->where('id',$id)->update([
                    'state'=>'cancelled','winner_id'=>null,'finish_reason'=>'start_unverified','finished_at'=>now(),'updated_at'=>now()]);
                $this->closeTerminalRuns($id);return;
            }
            if(!$row->start_confirmed||(int)$row->start_at_ms>self::nowMs()){
                DB::table('friend_challenges')->where('id',$id)->update([
                    'state'=>'cancelled','finish_reason'=>'left_lobby','finished_at'=>now(),'updated_at'=>now()]);
                $this->closeTerminalRuns($id);
                return;
            }
            if(!$run?->attempt_id)Json::fail('challenge_not_started',409);
            $this->settleForfeit($row,$uid,'forfeit');
        },3);
        return $this->detail($u,$id);
    }
    public function createChallenge(object $u,int $other,?string $level,string $mode): array {
        $this->enabled();$uid=$this->requirePlayer($u);
        if(!$this->friendship($uid,$other))Json::fail('friendship_required',403);
        $rev=null;
        if($mode!=='general'){
        $stage=DB::table('levels')->join('worlds','levels.world_id','=','worlds.id')
            ->where('levels.id',$level)->where('levels.published',true)->where('worlds.published',true)
            ->select('levels.*')->first();
        if(!$stage||!$stage->active_revision_id)Json::fail('stage_not_published',404);
        $rev=DB::table('content_revisions')->where('id',$stage->active_revision_id)
            ->where('level_id',$level)->whereNotNull('published_at')->first();
        if(!$rev)Json::fail('stage_revision_unavailable',409);
        }else{$level=null;}
        $pending=DB::table('friend_challenges')->where('creator_id',$uid)
            ->whereIn('state',['pending','accepted'])->where('expires_at','>',now())->count();
        if($pending>=15)Json::fail('too_many_open_challenges',429);
        $existing=DB::table('friend_challenges')->where(function($q)use($uid,$other){
            $q->where(fn($p)=>$p->where('creator_id',$uid)->where('opponent_id',$other))
              ->orWhere(fn($p)=>$p->where('creator_id',$other)->where('opponent_id',$uid));
        })->whereIn('state',['pending','accepted'])->where('expires_at','>',now())->exists();
        if($existing)Json::fail('challenge_already_open',409);
        $id=(string)Str::uuid();
        DB::transaction(function()use($id,$uid,$other,$level,$rev,$mode){
            DB::table('users')->whereIn('id',[$uid,$other])->orderBy('id')->lockForUpdate()->get();
            if(!$this->friendship($uid,$other))Json::fail('friendship_required',403);
            if(DB::table('friend_challenges')->where('creator_id',$uid)->whereIn('state',['pending','accepted'])->where('expires_at','>',now())->count()>=15)Json::fail('too_many_open_challenges',429);
            if(DB::table('friend_challenges')->where(fn($q)=>$q->where(fn($p)=>$p->where('creator_id',$uid)->where('opponent_id',$other))->orWhere(fn($p)=>$p->where('creator_id',$other)->where('opponent_id',$uid)))->whereIn('state',['pending','accepted'])->where('expires_at','>',now())->exists())Json::fail('challenge_already_open',409);
            DB::table('friend_challenges')->insert([
                'id'=>$id,'creator_id'=>$uid,'opponent_id'=>$other,
                'level_id'=>$level,'revision_id'=>$rev?->id,'mode'=>$mode,
                'state'=>'pending','expires_at'=>$mode==='live'?now()->addMinute():now()->addDay(),
                'created_at'=>now(),'updated_at'=>now()]);
            foreach([$uid,$other] as $player)DB::table('friend_challenge_runs')->insert([
                'challenge_id'=>$id,'user_id'=>$player,'state'=>'waiting',
                'created_at'=>now(),'updated_at'=>now()]);
            $this->alert($other,'challenge:'.$id,'صديقك أرسل لك تحدي بازل جديد.',
                'Your friend challenged you to a puzzle.',$id);
            $this->notifications->arenaInvite($other,$id);
        },3);
        return $this->detail($u,$id);
    }
    /** Caller holds the challenge row lock. Never delete attempts, journals,
     * completed results, or change the wallet. Freeze only unfinished runs. */
    private function closeTerminalRuns(string $id): void {
        $runs=DB::table('friend_challenge_runs')->where('challenge_id',$id)->lockForUpdate()->get();
        $ids=$runs->pluck('attempt_id')->filter()->values();
        if($ids->isNotEmpty()){
            $attempts=DB::table('attempts')->whereIn('id',$ids)
                ->whereIn('state',['playing','paused','ad_playing'])->orderBy('id')->lockForUpdate()->get();
            foreach($attempts as $a){
                $elapsed=min(Game::standardTimeLimit((int)(Json::read($a->snapshot)['piece_count']??16))*1000,
                    app(Game::class)->elapsed($a));
                DB::table('attempts')->where('id',$a->id)->update([
                    'state'=>'cancelled','active_since'=>null,'elapsed_ms'=>$elapsed,
                    'rank_verified'=>false,'updated_at'=>now()]);
            }
        }
        DB::table('friend_challenge_runs')->where('challenge_id',$id)->whereIn('state',['waiting','playing'])
            ->update(['state'=>'cancelled','finished_at'=>now(),'updated_at'=>now()]);
        DB::table('friend_challenge_runs')->where('challenge_id',$id)
            ->where(fn($q)=>$q->where('voice_joined',true)->orWhere('voice_muted',false))
            ->update(['voice_joined'=>false,'voice_muted'=>true,'updated_at'=>now()]);
        DB::table('friend_challenge_voice_signals')->where('challenge_id',$id)->delete();
    }
    /** Bounded scheduler cleanup; access-time validation remains authoritative. */
    public function expireLiveLobbies(): int {
        $count=0;
        $ids=DB::table('friend_challenges')->where('mode','live')
            ->whereIn('state',['pending','accepted'])->where('start_confirmed',false)
            ->where('expires_at','<=',now())->orderBy('expires_at')->limit(250)->pluck('id');
        foreach($ids as $id){
            $count+=DB::transaction(function()use($id){
                $row=DB::table('friend_challenges')->where('id',$id)->lockForUpdate()->first();
                if(!$row||$row->mode!=='live'||$row->start_confirmed||!in_array($row->state,['pending','accepted'],true)||now()->lt($row->expires_at))return 0;
                $changed=DB::table('friend_challenges')->where('id',$id)->update([
                    'state'=>'expired','winner_id'=>null,'finish_reason'=>'setup_timeout','finished_at'=>now(),'updated_at'=>now()]);
                if($changed)$this->closeTerminalRuns($id);
                return $changed;
            },3);
        }
        return $count;
    }
    /** Bounded reconciliation even if neither participant returns to the app. */
    public function reconcileLiveSessions(): void {
        $rows=DB::table('friend_challenges')->where('mode','live')->where('state','accepted')
            ->where(function($q){
                $q->where('expires_at','<=',now())->orWhere(function($q){
                    $q->where('start_confirmed',true)->where('start_at_ms','<=',self::nowMs())
                        ->whereExists(fn($sub)=>$sub->selectRaw('1')->from('friend_challenge_runs')
                            ->whereColumn('friend_challenge_runs.challenge_id','friend_challenges.id')
                            ->where('state','playing')->where('last_seen_at','<',now()->subSeconds(95)));
                });
            })->orderBy('expires_at')->limit(250)->get(['id','creator_id']);
        foreach($rows as $row)$this->challenge((int)$row->creator_id,$row->id);
        $terminal=DB::table('friend_challenges')->whereIn('state',['completed','expired','cancelled','declined'])
            ->where(function($q){
                $q->whereExists(fn($sub)=>$sub->selectRaw('1')->from('friend_challenge_voice_signals')
                    ->whereColumn('friend_challenge_voice_signals.challenge_id','friend_challenges.id'))
                  ->orWhereExists(fn($sub)=>$sub->selectRaw('1')->from('friend_challenge_runs')
                    ->whereColumn('friend_challenge_runs.challenge_id','friend_challenges.id')
                    ->where(fn($r)=>$r->whereIn('state',['waiting','playing'])->orWhere('voice_joined',true)->orWhere('voice_muted',false)))
                  ->orWhereExists(fn($sub)=>$sub->selectRaw('1')->from('friend_challenge_runs')
                    ->join('attempts','attempts.id','=','friend_challenge_runs.attempt_id')
                    ->whereColumn('friend_challenge_runs.challenge_id','friend_challenges.id')
                    ->whereIn('attempts.state',['playing','paused','ad_playing']));
            })->limit(250)->pluck('id');
        foreach($terminal as $id)DB::transaction(function()use($id){
            $row=DB::table('friend_challenges')->where('id',$id)->lockForUpdate()->first();
            if($row&&in_array($row->state,['completed','expired','cancelled','declined'],true))$this->closeTerminalRuns($id);
        },3);
    }
    /** Same best-per-stage score as the weekly leaderboard, but restricted
     * to server-verified online normal attempts started and finished inside
     * this accepted match window. Replays never accumulate extra score. */
    private function generalScore(object $row,int $uid): array {
        $best=DB::table('attempts')->where('user_id',$uid)->where('state','completed')
            ->where('rank_verified',true)->where('offline',false)
            ->where('created_at','>=',$row->accepted_at)->where('completed_at','>=',$row->accepted_at)
            ->where('completed_at','<=',$row->expires_at)
            ->whereNotExists(fn($q)=>$q->selectRaw('1')->from('friend_challenge_runs')->whereColumn('friend_challenge_runs.attempt_id','attempts.id'))
            ->get(['level_id','score','rating','elapsed_ms','completed_at'])
            ->groupBy('level_id')->map(fn($attempts)=>$attempts->sort(fn($a,$b)=>($b->score<=>$a->score)?:($b->rating<=>$a->rating)?:($a->elapsed_ms<=>$b->elapsed_ms)?:strcmp($a->completed_at,$b->completed_at))->first());
        return ['score'=>(int)$best->sum('score'),'rating'=>(int)$best->sum('rating'),
            'elapsed_ms'=>(int)$best->sum('elapsed_ms'),'stages'=>$best->count()];
    }
    private function settleGeneral(string $id): object {
        return DB::transaction(function()use($id){
            $row=DB::table('friend_challenges')->where('id',$id)->lockForUpdate()->first();
            if($row->mode!=='general'||$row->state!=='accepted'||now()->lt($row->expires_at))return $row;
            $a=$this->generalScore($row,(int)$row->creator_id);
            $b=$this->generalScore($row,(int)$row->opponent_id);
            // Existing score/rating/elapsed ordering, no additional rewards.
            $cmp=($a['score']<=>$b['score'])?:($a['rating']<=>$b['rating'])?:($b['elapsed_ms']<=>$a['elapsed_ms']);
            $winner=$cmp===0?null:($cmp>0?$row->creator_id:$row->opponent_id);
            foreach([$row->creator_id=>$a,$row->opponent_id=>$b] as $uid=>$result){
                DB::table('friend_challenge_runs')->where('challenge_id',$id)->where('user_id',$uid)
                    ->update(['state'=>'completed','score'=>$result['score'],'rating'=>min(255,$result['rating']),
                        'elapsed_ms'=>$result['elapsed_ms'],'general_stages'=>$result['stages'],'general_stars'=>$result['rating'],'finished_at'=>now(),'updated_at'=>now()]);
            }
            DB::table('friend_challenges')->where('id',$id)->update([
                'state'=>'completed','winner_id'=>$winner,'finish_reason'=>'score','finished_at'=>now(),'updated_at'=>now()]);
            foreach([$row->creator_id,$row->opponent_id] as $recipient){
                $this->alert((int)$recipient,'challenge-finished:'.$id,
                    'انتهى التحدي العام. شاهد النتيجة.','The general challenge is complete. View results.',$id);
            }
            return DB::table('friend_challenges')->where('id',$id)->first();
        },3);
    }
    public function expireGeneralChallenges(): void {
        foreach(DB::table('friend_challenges')->where('mode','general')->where('state','accepted')
            ->where('expires_at','<=',now())->orderBy('expires_at')->limit(100)->pluck('id') as $id)$this->settleGeneral($id);
    }
    public function challenge(int $uid,string $id,bool $lock=false): object {
        if(!$lock)return DB::transaction(fn()=>$this->challenge($uid,$id,true),3);
        $q=DB::table('friend_challenges')->where('id',$id)
            ->where(fn($q)=>$q->where('creator_id',$uid)->orWhere('opponent_id',$uid));
        $row=$lock?$q->lockForUpdate()->first():$q->first();
        if(!$row)Json::fail('challenge_not_found',404);
        if($row->mode==='general'&&$row->state==='accepted'&&now()->gte($row->expires_at))return $this->settleGeneral($id);
        if($row->expires_at && now()->gte($row->expires_at) &&
            in_array($row->state,['pending','accepted'],true)){
            // If exactly one competitor completed the verified puzzle before
            // the deadline, settle the race by forfeit. Otherwise expire it.
            $completed=$row->state==='accepted'
                ?DB::table('friend_challenge_runs')->where('challenge_id',$id)
                    ->where('state','completed')->get() : collect();
            $prestart=$row->mode==='live'&&!$row->start_confirmed;
            $winner=!$prestart&&$completed->count()===1?(int)$completed->first()->user_id:null;
            $state=$winner!==null?'completed':'expired';
            DB::table('friend_challenges')->where('id',$id)
                ->whereIn('state',['pending','accepted'])
                ->update(['state'=>$state,'winner_id'=>$winner,
                    'finish_reason'=>$row->mode==='live'&&!$row->start_confirmed?'setup_timeout':$row->finish_reason,
                    'finished_at'=>now(),'updated_at'=>now()]);
            $this->closeTerminalRuns($id);
            $row->state=$state;
            $row->winner_id=$winner;
            if($row->mode==='live'&&!$row->start_confirmed)$row->finish_reason='setup_timeout';
        }
        if($row->state==='accepted'&&$row->mode==='live'&&$row->start_confirmed&&
            (int)$row->start_at_ms<=self::nowMs()){
            // Connection loss is not an instant loss: require one player
            // demonstrably active and the other absent for 95 seconds.
            // Both participants must first start their pinned attempts.
            $runs=DB::table('friend_challenge_runs')->where('challenge_id',$id)->get();
            if($runs->count()===2 && $runs->every(fn($r)=>$r->attempt_id!==null)){
                $stale=$runs->filter(fn($r)=>$r->state==='playing' && $r->last_seen_at &&
                    \Carbon\Carbon::parse($r->last_seen_at)->lt(now()->subSeconds(95)));
                $fresh=$runs->filter(fn($r)=>$r->state==='completed' || (
                    $r->last_seen_at &&
                    \Carbon\Carbon::parse($r->last_seen_at)->gte(now()->subSeconds(35))));
                if($stale->count()===1&&$fresh->count()===1){
                    $this->settleForfeit($row,(int)$stale->first()->user_id,'disconnect');
                    $row->state='completed';
                    $row->finish_reason='disconnect';
                    $row->winner_id=$fresh->first()->user_id;
                }
            }
        }
        return $row;
    }
    public function detail(object $u,string $id): array {
        $uid=$this->requirePlayer($u);$row=$this->challenge($uid,$id);
        $runs=DB::table('friend_challenge_runs')->where('challenge_id',$id)->get();
        $level=DB::table('levels')->where('id',$row->level_id)->first();
        $world=$level?DB::table('worlds')->where('id',$level->world_id)->first():null;
        $revision=$row->revision_id?DB::table('content_revisions')->where('id',$row->revision_id)->where('level_id',$row->level_id)->where('state','published')->first():null;
        $payload=Json::read($revision?->payload?:'{}');
        $totalPieces=(int)($payload['piece_count']??0);
        $players=[];
        $attemptIds=$runs->pluck('attempt_id')->filter()->values();
        $attempts=$attemptIds->isEmpty()?collect():DB::table('attempts')->whereIn('id',$attemptIds)->get(['id','placed'])->keyBy('id');
        foreach($runs as $run){
            $attempt=$run->attempt_id?$attempts->get($run->attempt_id):null;
            $general=$row->mode==='general'&&$row->state==='accepted'?$this->generalScore($row,(int)$run->user_id):null;
            $players[]=[
            'player'=>$this->summary((int)$run->user_id),
            'state'=>$run->state,'score'=>$general['score']??$run->score,
            'elapsed_ms'=>$general['elapsed_ms']??$run->elapsed_ms,'rating'=>$general['rating']??$run->general_stars??$run->rating,
            'stages_completed'=>$general['stages']??$run->general_stages,
            'finished_at'=>$run->finished_at,
            'pieces_placed'=>$attempt?count(Json::read($attempt->placed)):0,
            'pieces_total'=>$totalPieces,
            'ready'=>$run->ready_at!==null,'voice_joined'=>(bool)$run->voice_joined,
            'voice_muted'=>(bool)$run->voice_muted
        ];
        }
        return ['id'=>$row->id,'level_id'=>$row->level_id,
            'world_id'=>$level?->world_id,
            'world_title'=>$world?Json::read($world->title):null,
            'level_title'=>$level?Json::read($level->title):null,
            'display_code'=>$level?->display_code,
            'level_number'=>$level?->position,
            'finish_reason'=>$row->finish_reason,
            'revision_id'=>$row->revision_id,'revision'=>$revision?->revision,'mode'=>$row->mode,
            'state'=>$row->state,'phase'=>$row->state==='accepted'&&$row->mode==='live'
                ?(!$row->start_confirmed?($row->start_at_ms?'countdown_pending':'preparing'):((int)$row->start_at_ms>self::nowMs()?'countdown':'active'))
                :$row->state,'creator_id'=>$row->creator_id,
            'opponent_id'=>$row->opponent_id,'winner_id'=>$row->winner_id,
            'expires_at'=>$row->expires_at,'accepted_at'=>$row->accepted_at,
            'setup_deadline_ms'=>$row->mode==='live'?(int)\Carbon\CarbonImmutable::parse($row->created_at)->addMinute()->getTimestampMs():null,
            'participants'=>$players,'snapshot_version'=>1,
            'start_at_ms'=>$row->start_at_ms===null?null:(int)$row->start_at_ms,
            'start_confirmed'=>(bool)$row->start_confirmed,'server_time_ms'=>self::nowMs()];
    }
    public function challenges(object $u): array {
        $uid=$this->requirePlayer($u);
        $ids=DB::table('friend_challenges')->where(fn($q)=>
            $q->where('creator_id',$uid)->orWhere('opponent_id',$uid))
            ->whereIn('state',['pending','accepted','completed'])
            ->orderByDesc('created_at')
            ->limit(50)->pluck('id');
        return ['challenges'=>$ids->map(fn($id)=>$this->detail($u,$id))->filter(fn($c)=>in_array($c['state'],['pending','accepted','completed'],true))->values()->all()];
    }
    /** Lightweight foreground feed: no completed-match history on every poll. */
    public function liveFeed(object $u): array {
        $uid=$this->requirePlayer($u);
        $ids=DB::table('friend_challenges')->where(function($q)use($uid){
            $q->where(fn($p)=>$p->where('opponent_id',$uid)->where('state','pending'))
              ->orWhere(fn($p)=>$p->where('mode','live')->where('state','accepted')
                  ->where(fn($x)=>$x->where('creator_id',$uid)->orWhere('opponent_id',$uid)));
        })->orderByDesc('created_at')->limit(15)->pluck('id');
        return ['challenges'=>$ids->map(fn($id)=>$this->detail($u,$id))
            ->filter(fn($c)=>in_array($c['state'],['pending','accepted'],true))->values()->all()];
    }
    public function decision(object $u,string $id,string $action): array {
        $this->enabled();$uid=$this->requirePlayer($u);
        DB::transaction(function()use($uid,$id,$action){
            $row=$this->challenge($uid,$id,true);
            if($action==='accept'&&$row->state==='accepted'&&(int)$row->opponent_id===$uid)return;
            if($row->state!=='pending')Json::fail('challenge_not_pending',409);
            if($action==='accept'){
                if((int)$row->opponent_id!==$uid)Json::fail('opponent_only',403);
                if(!$this->friendship((int)$row->creator_id,(int)$row->opponent_id))
                    Json::fail('friendship_required',403);
                if($row->mode==='live'){
                    // Serialize competing acceptances involving either player.
                    $pair=[(int)$row->creator_id,(int)$row->opponent_id];
                    DB::table('users')->whereIn('id',$pair)->orderBy('id')->lockForUpdate()->get();
                    $busy=DB::table('friend_challenges')->where('id','!=',$id)
                        ->where('mode','live')->where('state','accepted')->where('expires_at','>',now())
                        ->where(fn($q)=>$q->whereIn('creator_id',$pair)->orWhereIn('opponent_id',$pair))->exists();
                    if($busy)Json::fail('player_already_in_live_challenge',409);
                }
                DB::table('friend_challenges')->where('id',$id)->update([
                    'state'=>'accepted','accepted_at'=>now(),
                    'expires_at'=>$row->mode==='live'?$row->expires_at:now()->addDays(2),
                    'updated_at'=>now()]);
                $this->alert((int)$row->creator_id,'challenge-accepted:'.$id,
                    'صديقك قبل التحدي. ادخل المرحلة الآن.','Your challenge was accepted. Play now.',$id);
                if($row->mode==='live')$this->notifications->arenaInvite((int)$row->creator_id,$id,true);
            }else{
                if($action==='decline'&&(int)$row->opponent_id!==$uid)Json::fail('opponent_only',403);
                if($action==='cancel'&&(int)$row->creator_id!==$uid)Json::fail('creator_only',403);
                DB::table('friend_challenges')->where('id',$id)->update([
                    'state'=>$action==='decline'?'declined':'cancelled','winner_id'=>null,'finished_at'=>now(),'updated_at'=>now()]);
                $this->closeTerminalRuns($id);
            }
        },3);
        return $this->detail($u,$id);
    }
    public function start(object $u,string $id): array {
        $this->enabled();$uid=$this->requirePlayer($u);
        return DB::transaction(function()use($u,$uid,$id){
            $row=$this->challenge($uid,$id,true);
            if($row->state!=='accepted')Json::fail('challenge_not_ready',409);
            if($row->mode==='general')Json::fail('general_challenge_uses_normal_gameplay',409);
            if(!$this->friendship((int)$row->creator_id,(int)$row->opponent_id))
                Json::fail('friendship_required',403);
            $level=DB::table('levels')->where('id',$row->level_id)->first();
            $revision=DB::table('content_revisions')->where('id',$row->revision_id)->where('level_id',$row->level_id)->where('state','published')->first();
            if(!$level||!$revision||!$level->published||!DB::table('worlds')->where('id',$level->world_id)->where('published',true)->exists())Json::fail('challenge_revision_unavailable',409);
            $payload=Json::read($revision->payload);$files=[];
            foreach($payload['hashes'] as $file=>$hash)$files[$file]=['url'=>secure_url('api/v1/content/'.$level->id.'/'.$revision->revision.'/'.$file),'sha256'=>$hash];
            $run=DB::table('friend_challenge_runs')->where('challenge_id',$id)
                ->where('user_id',$uid)->lockForUpdate()->first();
            if(!$run)Json::fail('challenge_participant_not_found',404);
            if(!$run->attempt_id){
                $attempt=app(Game::class)->start($u,$row->level_id,false,$row->revision_id);
                $attemptId=$attempt['id'];
                if($row->mode==='live'){
                    DB::table('attempts')->where('id',$attemptId)->update([
                        'state'=>'paused','active_since'=>null,'elapsed_ms'=>0,'updated_at'=>now()]);
                }
                DB::table('friend_challenge_runs')->where('id',$run->id)->update([
                    'attempt_id'=>$attemptId,'state'=>$row->mode==='live'?'waiting':'playing',
                    'last_seen_at'=>now(),'updated_at'=>now()]);
            }else $attemptId=$run->attempt_id;
            return array_merge(app(Game::class)->view($uid,$attemptId),[
                'challenge_id'=>$id,'challenge_mode'=>$row->mode,
                'level_spec'=>['id'=>$level->id,'display_code'=>$level->display_code,'world_id'=>$level->world_id,'title'=>Json::read($level->title),'revision'=>$revision->revision,'revision_id'=>$revision->id,'piece_count'=>$payload['piece_count'],'three_star_seconds'=>$payload['three_star_seconds'],'two_star_seconds'=>$payload['two_star_seconds'],'assets'=>$files,'manifest'=>$payload['manifest'],'unlocked'=>true],
                'start_at_ms'=>$row->start_at_ms===null?null:(int)$row->start_at_ms,
                'start_confirmed'=>(bool)$row->start_confirmed,'server_time_ms'=>self::nowMs()
            ]);
        },3);
    }
    public static function nowMs(): int {
        return (int)now()->getTimestampMs();
    }
    /** Both loaded boards must acknowledge the same future UTC epoch.
     * A missed countdown is discarded before any attempt clock starts. */
    public function ready(object $u,string $id,?int $ack): array {
        $this->enabled();$uid=$this->requirePlayer($u);
        return DB::transaction(function()use($u,$uid,$id,$ack){
            $row=$this->challenge($uid,$id,true);
            if($row->state!=='accepted'||$row->mode!=='live')Json::fail('challenge_not_active',409);
            $run=DB::table('friend_challenge_runs')->where('challenge_id',$id)
                ->where('user_id',$uid)->lockForUpdate()->first();
            if(!$run?->attempt_id)Json::fail('challenge_not_prepared',409);
            if($row->start_confirmed){
                DB::table('friend_challenge_runs')->where('id',$run->id)->update(['last_seen_at'=>now(),'updated_at'=>now()]);
            }
            if(!$row->start_confirmed){
                $now=self::nowMs();
                DB::table('friend_challenge_runs')->where('id',$run->id)
                    ->update(['ready_at'=>now(),'last_seen_at'=>now(),'updated_at'=>now()]);
                $proposal=$row->start_at_ms===null?null:(int)$row->start_at_ms;
                if($proposal!==null && $proposal-$now<2500){
                    DB::table('friend_challenges')->where('id',$id)->update(['start_at_ms'=>null]);
                    DB::table('friend_challenge_runs')->where('challenge_id',$id)->update(['start_ack_ms'=>null]);
                    $proposal=null;
                }
                $runs=DB::table('friend_challenge_runs')->where('challenge_id',$id)->get();
                $bothReady=$runs->count()===2 && $runs->every(fn($r)=>$r->attempt_id && $r->ready_at &&
                    \Carbon\Carbon::parse($r->ready_at)->gte(now()->subSeconds(12)));
                if($bothReady && $proposal===null &&
                    $now+9000<\Carbon\CarbonImmutable::parse($row->expires_at)->getTimestampMs()){
                    $proposal=(int)(ceil(($now+8000)/1000)*1000);
                    DB::table('friend_challenges')->where('id',$id)->update([
                        'start_at_ms'=>$proposal,'updated_at'=>now()]);
                }
                if($bothReady && $proposal!==null && $ack===$proposal){
                    DB::table('friend_challenge_runs')->where('id',$run->id)->update(['start_ack_ms'=>$proposal]);
                    $runs=DB::table('friend_challenge_runs')->where('challenge_id',$id)->get();
                    if($runs->every(fn($r)=>(int)$r->start_ack_ms===$proposal)){
                        DB::table('friend_challenges')->where('id',$id)->update([
                            'start_confirmed'=>true,
                            'expires_at'=>\Carbon\CarbonImmutable::createFromTimestampMs($proposal,'UTC')->addSeconds(max(600,Game::standardTimeLimit((int)(Json::read(DB::table('content_revisions')->where('id',$row->revision_id)->value('payload'))['piece_count']??16))+120)),
                            'updated_at'=>now()]);
                        DB::table('friend_challenge_runs')->where('challenge_id',$id)
                            ->update(['state'=>'playing','last_seen_at'=>now(),'updated_at'=>now()]);
                        DB::table('attempts')->whereIn('id',$runs->pluck('attempt_id'))
                            ->update(['state'=>'playing','active_since'=>\Carbon\CarbonImmutable::createFromTimestampMs($proposal,'UTC'),
                                'elapsed_ms'=>0,'updated_at'=>now()]);
                    }
                }
            }
            return $this->detail($u,$id);
        },3);
    }
    public function completedAttempt(string $attemptId,int $uid,int $score,int $elapsed,int $rating): void {
        $run=DB::table('friend_challenge_runs')->where('attempt_id',$attemptId)->where('user_id',$uid)->first();
        if(!$run)return;
        DB::transaction(function()use($run,$score,$elapsed,$rating){
            $challenge=DB::table('friend_challenges')->where('id',$run->challenge_id)->lockForUpdate()->first();
            $mine=DB::table('friend_challenge_runs')->where('id',$run->id)->lockForUpdate()->first();
            if(!$mine||$mine->state==='completed'||!$challenge||
                $challenge->state!=='accepted')return;
            DB::table('friend_challenge_runs')->where('id',$run->id)->update([
                'state'=>'completed','score'=>$score,'elapsed_ms'=>$elapsed,'rating'=>$rating,
                'finished_at'=>now(),'updated_at'=>now()]);
            $runs=DB::table('friend_challenge_runs')->where('challenge_id',$run->challenge_id)->get();
            if($runs->where('state','completed')->count()===2 && $challenge->state==='accepted'){
                $sorted=$runs->sort(function($a,$b){
                    return ($b->score<=>$a->score)?:($a->elapsed_ms<=>$b->elapsed_ms);
                })->values();
                $winner=$sorted[0]->score===$sorted[1]->score &&
                    $sorted[0]->elapsed_ms===$sorted[1]->elapsed_ms?null:$sorted[0]->user_id;
                DB::table('friend_challenges')->where('id',$challenge->id)->update([
                    'winner_id'=>$winner,'state'=>'completed','finish_reason'=>'score',
                    'finished_at'=>now(),'updated_at'=>now()]);
                $this->closeTerminalRuns($challenge->id);
                foreach([$challenge->creator_id,$challenge->opponent_id] as $recipient)
                    $this->alert((int)$recipient,'challenge-finished:'.$challenge->id,
                        'انتهى تحدي الأصدقاء. شاهد النتيجة.','Your friends challenge has finished. View results.',
                        $challenge->id);
            }
        },3);
    }
}
