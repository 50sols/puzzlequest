<?php
namespace App\Services;
use App\Support\Json;
use Illuminate\Support\Facades\DB;
final class Rewards {
    public function __construct(private Wallet $wallet){}
    public function shop(int $uid,string $offer,string $operation): array {
        $v=collect(config('puzzlequest.rules.store.offers'))->firstWhere('id',$offer);if(!$v)Json::fail('offer_not_found',404);
        if($v['once_per_player']&&DB::table('claims')->where('user_id',$uid)->where('type','purchase_once')->where('reference',$offer)->exists())Json::fail('already_purchased',409);
        $delta=['coins'=>-(int)$v['price_coins']]+$v['grants'];$result=$this->wallet->change($uid,'purchase:'.$operation,$delta,['offer'=>$offer,'price_coins'=>$v['price_coins'],'grants'=>$v['grants']]);
        if($v['once_per_player'])DB::table('claims')->insert(['user_id'=>$uid,'type'=>'purchase_once','reference'=>$offer,'created_at'=>now()]);return ['wallet'=>$result,'offer'=>$offer];
    }
    public function daily(int $uid,bool $claim=false): array {
        // Durable seven-day cycle is derived from this player's historical DB
        // claims, NOT a device cache, a temporary token or current date alone.
        // One row per UTC day, with an explicit claimed_day for mobile display.
        return DB::transaction(function()use($uid,$claim){
            DB::table('users')->where('id',$uid)->lockForUpdate()->first();
            $today=now('UTC')->toDateString();
            $history=DB::table('claims')->where('user_id',$uid)
                ->where('type','daily')->orderBy('reference')->get();
            $last=$history->last();
            $claimedToday=$history->contains('reference',$today);
            $lastIndex=$last ? (int)(Json::read($last->payload)['day']??0) : 0;
            // A legacy claim may lack a payload: preserve historical count.
            if($lastIndex<1||$lastIndex>7)
                $lastIndex=$history->count()>0?(($history->count()-1)%7)+1:0;
            $next=($lastIndex%7)+1;
            $claimedDay=$claimedToday?$lastIndex:null;
            $calendar=config('puzzlequest.rules.daily_reward.days');
            if($claim){
                if($claimedToday)Json::fail('already_claimed_today',409);
                $reward=$calendar[$next-1];
                $this->wallet->change($uid,'daily:'.$today,
                    ['coins'=>(int)$reward['coins'],'hints'=>(int)$reward['hints']]);
                DB::table('claims')->insert([
                    'user_id'=>$uid,'type'=>'daily','reference'=>$today,
                    'payload'=>Json::encode(['day'=>$next]),
                    'created_at'=>now('UTC'),
                ]);
                $claimedToday=true;
                $claimedDay=$next;
                $next=($next%7)+1;
                $historyCount=$history->count()+1;
            }else $historyCount=$history->count();
            return [
                'claimed_today'=>$claimedToday,
                'claimed_day'=>$claimedDay,
                'last_claimed_date'=>$claim?$today:$last?->reference,
                'total_claims'=>$historyCount,
                'completed_days_in_cycle'=>$claimedToday?$claimedDay:($next===1?0:$next-1),
                'next_day'=>$next,
                'calendar'=>$calendar,
                'next_reset_at'=>now('UTC')->addDay()->startOfDay()->toIso8601String(),
                'wallet'=>$this->wallet->balance($uid),
            ];
        },3);
    }
    /** Display-only projection. Fixed slots, exact owner and cycle; never authorizes rewards. */
    public function missionProjection(int $uid): array {
        if(DB::transactionLevel()>0)return $this->missions($uid);
        $key=self::missionSlot($uid);$cycle=now()->toDateString();
        $rules=hash('sha256',Json::encode(config('puzzlequest.rules.missions')));
        $ttl=match(PerformancePolicy::effective()){'critical'=>90,'high'=>60,default=>30};
        try{
            $cache=\Illuminate\Support\Facades\Cache::store('file');
            // Invalidation can race a read already computing a projection.
            // A bounded per-slot generation prevents that old read from
            // repopulating a valid stale cache after the mutation commits.
            $valid=fn($row)=>is_array($row)&&($row['uid']??null)===$uid&&($row['cycle']??null)===$cycle
                &&($row['rules']??null)===$rules&&is_array($row['missions']??null)
                &&array_key_exists('generation',$row)&&$row['generation']===$cache->get($key.':generation');
            $row=$cache->get($key);
            if($valid($row)){self::markMissionCache(true);return $row['missions'];}
            $lock=$cache->lock($key.':lock',10);
            if(!$lock->get()){self::markMissionCache(false);return $this->missions($uid);}
            try{
                $row=$cache->get($key);if($valid($row)){self::markMissionCache(true);return $row['missions'];}
                $generation=$cache->get($key.':generation');
                $rows=$this->missions($uid);
                if($generation===$cache->get($key.':generation'))
                    $cache->put($key,['uid'=>$uid,'cycle'=>$cycle,'rules'=>$rules,'generation'=>$generation,'missions'=>$rows],$ttl);
                self::markMissionCache(false);return $rows;
            }finally{$lock->release();}
        }catch(\Throwable $e){self::markMissionCache(false);return $this->missions($uid);}
    }
    private static function missionSlot(int $uid): string {return 'pq:mission-display:v1:'.($uid%2048);}
    private static function markMissionCache(bool $hit): void {
        if(app()->bound('request'))app('request')->attributes->set('pq_cache_hit',$hit);
    }
    public static function invalidateMissionProjection(int $uid): void {
        $forget=static function()use($uid){
            try{
                $cache=\Illuminate\Support\Facades\Cache::store('file');
                $key=self::missionSlot($uid);
                // Generation retention exceeds the maximum display TTL;
                // both keys use the same fixed 2048-slot address space.
                $cache->put($key.':generation',bin2hex(random_bytes(16)),600);
                $cache->forget($key);
            }catch(\Throwable $e){}
        };
        if(DB::transactionLevel()>0)DB::afterCommit($forget);else $forget();
    }
    public function missions(int $uid): array {
        // Preserve the server-owned eligibility calculation, but do not
        // hydrate every historical attempt or query claims one at a time.
        $now=now();
        $cycles=['daily'=>$now->copy()->startOfDay(),
            'weekly'=>$now->copy()->startOfWeek(\Carbon\CarbonInterface::MONDAY)];
        $rows=[];$references=[];
        $dailyRules=config('puzzlequest.rules.missions.daily',[]);
        $weeklyRules=config('puzzlequest.rules.missions.weekly',[]);
        if(!$dailyRules&&!$weeklyRules)return [];
        $since=$weeklyRules?$cycles['weekly']:$cycles['daily'];
        // One bounded aggregation per table; daily is a subset of the
        // Monday-based weekly interval. Preserve uncached claim authority.
        $unassisted='COALESCE(hints_used,0) + COALESCE(shuffles_used,0) + COALESCE(full_images_used,0) = 0';
        $totals=DB::table('attempts')->where('user_id',$uid)->where('state','completed')
            ->where('completed_at','>=',$since)
            ->selectRaw('COUNT(*) AS successes, SUM(CASE WHEN '.$unassisted.' THEN 1 ELSE 0 END) AS unassisted')
            ->selectRaw('SUM(CASE WHEN completed_at >= ? THEN 1 ELSE 0 END) AS daily_successes',[$cycles['daily']])
            ->selectRaw('SUM(CASE WHEN completed_at >= ? AND '.$unassisted.' THEN 1 ELSE 0 END) AS daily_unassisted',[$cycles['daily']])
            ->first();
        $pieces=DB::table('game_events')->where('user_id',$uid)->where('type','piece_placed')
            ->where('created_at','>=',$since)
            ->selectRaw('COUNT(*) AS weekly_pieces, SUM(CASE WHEN created_at >= ? THEN 1 ELSE 0 END) AS daily_pieces',[$cycles['daily']])
            ->first();
        foreach($cycles as $period=>$start){
            $rules=$period==='daily'?$dailyRules:$weeklyRules;
            if(!$rules)continue;
            $daily=$period==='daily';
            foreach($rules as $m){
                $progress=match($m['type']){
                    'successful_attempts'=>(int)($daily?$totals->daily_successes:$totals->successes),
                    'unique_correct_piece_placements'=>(int)($daily?$pieces->daily_pieces:$pieces->weekly_pieces),
                    'successful_attempt_without_any_used_assistance'=>(int)($daily?$totals->daily_unassisted:$totals->unassisted),
                    default=>0,
                };
                $ref=$m['id'].':'.$start->toDateString();
                $references[]=$ref;
                $rows[]=$m+['period'=>$period,'cycle'=>$start->toDateString(),
                    'progress'=>$progress,'eligible'=>$progress>=$m['target']];
            }
        }
        if(!$references)return [];
        $claimed=array_fill_keys(DB::table('claims')->where('user_id',$uid)
            ->where('type','mission')->whereIn('reference',$references)->pluck('reference')->all(),true);
        foreach($rows as $index=>&$row){
            $row+=['claimed'=>isset($claimed[$references[$index]])];
        }
        unset($row);
        return $rows;
    }
    public function mission(int $uid,string $id): array {
        $m=collect($this->missions($uid))->firstWhere('id',$id);if(!$m||!$m['eligible'])Json::fail('mission_not_eligible',409);if($m['claimed'])Json::fail('mission_already_claimed',409);$ref=$id.':'.$m['cycle'];$w=$this->wallet->change($uid,'mission:'.$ref,['coins'=>(int)$m['reward_coins']]);DB::table('claims')->insert(['user_id'=>$uid,'type'=>'mission','reference'=>$ref,'created_at'=>now()]);self::invalidateMissionProjection($uid);return ['wallet'=>$w];
    }
    public function chest(int $uid): array {
        $rule=config('puzzlequest.rules.collections.reward_chest');$progress=DB::table('progress')->where('user_id',$uid)->whereIn('level_id',$rule['eligible_only_if']['all_level_ids_completed'])->get();if($progress->count()!==5||$progress->sum('best_stars')<10)Json::fail('chest_not_eligible',409);if(DB::table('claims')->where('user_id',$uid)->where('type','chest')->where('reference',$rule['id'])->exists())Json::fail('chest_already_claimed',409);$w=$this->wallet->change($uid,'chest:'.$rule['id'],['coins'=>300,'hints'=>2]);DB::table('claims')->insert(['user_id'=>$uid,'type'=>'chest','reference'=>$rule['id'],'created_at'=>now()]);return ['wallet'=>$w];
    }
    public function upgrade(int $uid,string $building,int $expectedStage): array {
        $rules=config('puzzlequest.rules.village.buildings.'.$building);if(!$rules)Json::fail('building_not_found',404);
        DB::table('player_buildings')->insertOrIgnore(['user_id'=>$uid,'building_id'=>$building,'stage'=>0,'created_at'=>now(),'updated_at'=>now()]);$b=DB::table('player_buildings')->where('user_id',$uid)->where('building_id',$building)->lockForUpdate()->first();if($b->stage!==$expectedStage)Json::fail('building_stage_changed',409);$transition=collect($rules['transitions'])->firstWhere('from_stage',$b->stage);if(!$transition)Json::fail('building_fully_upgraded',409);$level=DB::table('levels')->where('display_code',$transition['requires_level_completed'])->first();if(!$level||!DB::table('progress')->where('user_id',$uid)->where('level_id',$level->id)->exists())Json::fail('building_goal_not_met',409);
        $wallet=$this->wallet->change($uid,'building:'.$building.':'.$transition['to_stage'],['coins'=>-(int)$transition['price_coins']]);DB::table('player_buildings')->where('id',$b->id)->update(['stage'=>$transition['to_stage'],'updated_at'=>now()]);return ['building'=>$building,'stage'=>$transition['to_stage'],'wallet'=>$wallet];
    }
}
