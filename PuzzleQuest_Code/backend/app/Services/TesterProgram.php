<?php
namespace App\Services;

use App\Support\Json;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Small, owner-invited, ad-free usability study.
 * Cash thank-you arrangements, if any, are external QA contracts and are never
 * conditioned on AdMob impressions/clicks or credited through the player wallet.
 */
final class TesterProgram {
    public const DAILY_SECONDS=900;
    public const DAYS_PER_WEEK=7;
    public const MAX_WEEKS=4;

    private function enrollment(int $uid): ?object {
        return DB::table('tester_enrollments')->where('user_id',$uid)->first();
    }

    public function isEnrolled(int $uid): bool {
        $e=$this->enrollment($uid);
        return $e!==null && $e->state==='active'
            && now('UTC')->toDateString() >= (string)$e->start_date
            && now('UTC')->toDateString() <
                CarbonImmutable::parse($e->start_date,'UTC')->addDays(28)->toDateString();
    }

    private function currentWeek(object $e): int {
        $days=(int) CarbonImmutable::parse($e->start_date,'UTC')->startOfDay()
            ->diffInDays(now('UTC')->startOfDay(),false);
        return intdiv(max(0,$days),self::DAYS_PER_WEEK)+1;
    }

    private function weekDays(int $uid,object $e,int $week): array {
        $start=CarbonImmutable::parse($e->start_date,'UTC')
            ->addDays(($week-1)*self::DAYS_PER_WEEK);
        $rows=DB::table('tester_days')->where('user_id',$uid)
            ->whereBetween('day',[$start->toDateString(),$start->addDays(6)->toDateString()])
            ->pluck('active_seconds','day')->all();
        $days=[];
        for($i=0;$i<7;$i++){
            $date=$start->addDays($i)->toDateString();
            $seconds=(int)($rows[$date]??0);
            $days[]=['date'=>$date,'active_seconds'=>$seconds,
                'complete'=>$seconds>=self::DAILY_SECONDS];
        }
        return $days;
    }

    private function weekSummary(int $uid,object $e,int $week): array {
        $days=$this->weekDays($uid,$e,$week);
        $w=DB::table('tester_weeks')->where('user_id',$uid)
            ->where('week_number',$week)->first();
        $feedback=trim((string)($w?->feedback??''));
        $completed=count(array_filter($days,static fn($d)=>$d['complete']));
        return [
            'week'=>$week,'days'=>$days,'completed_days'=>$completed,
            'feedback_received'=>mb_strlen($feedback)>=20,
            'ready_to_claim'=>$completed===7 && mb_strlen($feedback)>=20,
            'chest'=>!empty($w?->completion_code)?[
                'name'=>'Tester Chest','code'=>$w->completion_code,
                'completed_at'=>$w->completed_at,
            ]:null,
        ];
    }

    public function status(int $uid): array {
        $e=$this->enrollment($uid);
        if(!$this->isEnrolled($uid))return [
            'enrolled'=>false,'ad_free_test_mode'=>false,
            'message'=>'Invite-only ad-free testing; no ad views are required.',
        ];
        $week=$this->currentWeek($e);
        $history=[];
        for($i=1;$i<$week;$i++){
            $w=DB::table('tester_weeks')->where('user_id',$uid)
                ->where('week_number',$i)->first(['completion_code','completed_at']);
            if($w?->completion_code)$history[]=[
                'week'=>$i,'code'=>$w->completion_code,
                'completed_at'=>$w->completed_at];
        }
        return array_merge([
            'enrolled'=>true,'ad_free_test_mode'=>true,
            'start_date'=>$e->start_date,'required_daily_seconds'=>self::DAILY_SECONDS,
            'max_weeks'=>self::MAX_WEEKS,'history'=>$history,
            'message'=>'Only active gameplay and genuine feedback count. No ads required.',
        ],$this->weekSummary($uid,$e,$week));
    }

    public function heartbeat(int $uid): array {
        if(!$this->isEnrolled($uid))Json::fail('tester_not_enrolled',403);
        // A foreground game screen alone is insufficient: require an actual
        // online, unpaused, recently created gameplay attempt.
        $attempts=DB::table('attempts')->where('user_id',$uid)
            ->where('state','playing')->where('offline',false)
            ->whereNotNull('active_since')->where('created_at','>=',now()->subMinutes(20))
            ->orderByDesc('created_at')->limit(5)
            ->get(['elapsed_ms','active_since','snapshot']);
        $playing=false;
        foreach($attempts as $attempt){
            $snapshot=Json::read($attempt->snapshot);
            $limitMs=(int)($snapshot['level_time_limit_seconds']??0)*1000;
            $activeMs=max(0,(int)CarbonImmutable::parse($attempt->active_since)
                ->diffInMilliseconds(now(),false));
            if($limitMs>0 && ((int)$attempt->elapsed_ms+$activeMs)<$limitMs){
                $playing=true;break;
            }
        }
        if(!$playing)return ['counted_seconds'=>0,'reason'=>'no_active_online_gameplay'];
        return DB::transaction(function()use($uid) {
            // Serialize concurrent heartbeats; first beat never grants time.
            DB::table('tester_enrollments')->where('user_id',$uid)->lockForUpdate()->first();
            if(!$this->isEnrolled($uid))Json::fail('tester_not_enrolled',403);
            $date=now('UTC')->toDateString();
            DB::table('tester_days')->insertOrIgnore([
                'user_id'=>$uid,'day'=>$date,'active_seconds'=>0,
                'created_at'=>now(),'updated_at'=>now(),
            ]);
            $row=DB::table('tester_days')->where('user_id',$uid)
                ->where('day',$date)->lockForUpdate()->first();
            $delta=$row->last_seen_at
                ?max(0,(int)CarbonImmutable::parse($row->last_seen_at)
                    ->diffInSeconds(now(),false)):0;
            // Long gaps indicate background/idle, not active play.
            $counted=$delta<=45?min($delta,30):0;
            $total=min(self::DAILY_SECONDS,(int)$row->active_seconds+$counted);
            DB::table('tester_days')->where('id',$row->id)->update([
                'active_seconds'=>$total,'last_seen_at'=>now(),
                'updated_at'=>now(),
            ]);
            return ['counted_seconds'=>$counted,'active_seconds'=>$total,
                'daily_complete'=>$total>=self::DAILY_SECONDS];
        },3);
    }

    public function feedback(int $uid,string $feedback): array {
        if(!$this->isEnrolled($uid))Json::fail('tester_not_enrolled',403);
        $e=$this->enrollment($uid);
        $week=$this->currentWeek($e);
        DB::table('tester_weeks')->updateOrInsert(
            ['user_id'=>$uid,'week_number'=>$week],
            ['feedback'=>$feedback,'updated_at'=>now()]
        );
        return $this->status($uid);
    }

    public function claim(int $uid): array {
        return DB::transaction(function()use($uid) {
            DB::table('tester_enrollments')->where('user_id',$uid)->lockForUpdate()->first();
            if(!$this->isEnrolled($uid))Json::fail('tester_not_enrolled',403);
            $e=$this->enrollment($uid);
            $week=$this->currentWeek($e);
            $summary=$this->weekSummary($uid,$e,$week);
            if($summary['chest'])return $summary['chest']+['already_claimed'=>true];
            if(!$summary['ready_to_claim'])Json::fail('tester_week_not_complete',409);
            $code='PQ-'.strtoupper(bin2hex(random_bytes(6)));
            DB::table('tester_weeks')->where('user_id',$uid)
                ->where('week_number',$week)->update([
                    'completion_code'=>$code,'completed_at'=>now(),'updated_at'=>now(),
                ]);
            return ['name'=>'Tester Chest','code'=>$code,
                'completed_at'=>now()->toIso8601String(),'already_claimed'=>false];
        },3);
    }
}
