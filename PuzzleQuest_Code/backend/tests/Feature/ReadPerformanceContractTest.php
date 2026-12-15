<?php
namespace Tests\Feature;

use App\Services\{Identity,Rewards,Wallet,PerformancePolicy};
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

final class ReadPerformanceContractTest extends TestCase {
    use RefreshDatabase;

    protected function setUp(): void {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
    }

    private function player(string $name): int {
        $result=app(Identity::class)->guest([
            'device_name'=>'Read contract test','platform'=>'android','device_id'=>(string)Str::uuid()]);
        $id=(int)$result['player']['id'];
        DB::table('users')->where('id',$id)->update([
            'name'=>$name,'is_guest'=>false,'email_verified_at'=>now(),'status'=>'active','visibility'=>'public']);
        return $id;
    }

    public function test_activity_candidate_is_revalidated_for_privacy_and_name_changes(): void {
        $id=$this->player('Public player');
        app(Wallet::class)->change($id,'daily:read-contract',['coins'=>1]);
        $this->getJson('/api/v1/activity/recent')->assertOk()
            ->assertJsonPath('event.player_name','Public player');
        DB::table('users')->where('id',$id)->update(['name'=>'Renamed player']);
        $this->getJson('/api/v1/activity/recent')->assertOk()
            ->assertJsonPath('event.player_name','Renamed player');
        DB::table('users')->where('id',$id)->update(['visibility'=>'private']);
        $this->getJson('/api/v1/activity/recent')->assertOk()->assertJsonPath('event',null);
    }

    public function test_mission_claim_lookup_is_scoped_to_player_and_current_cycle(): void {
        $one=$this->player('First');
        $two=$this->player('Second');
        $rewards=app(Rewards::class);
        $rows=$rewards->missions($one);
        $this->assertNotEmpty($rows);
        foreach($rows as $row) {
            $this->assertSame(0,$row['progress']);
            $this->assertFalse($row['claimed']);
        }
        $first=$rows[0];
        DB::table('claims')->insert([
            'user_id'=>$one,'type'=>'mission',
            'reference'=>$first['id'].':'.$first['cycle'],'created_at'=>now(),
        ]);
        $this->assertTrue($rewards->missions($one)[0]['claimed']);
        $this->assertFalse($rewards->missions($two)[0]['claimed']);
    }

    public function test_optional_limits_are_scoped_and_never_block_coordinated_foreground_or_legacy_in_opt_in(): void {
        config(['puzzlequest.performance'=>['mode'=>'critical','enforcement'=>'opt_in']]);
        $one=app(Identity::class)->guest(['device_name'=>'One','platform'=>'android','device_id'=>(string)Str::uuid()]);
        $two=app(Identity::class)->guest(['device_name'=>'Two','platform'=>'android','device_id'=>(string)Str::uuid()]);
        $h=['Authorization'=>'Bearer '.$one['access_token'],'X-PQ-Read-Coordinator'=>'1','X-PQ-Background-Read'=>'1'];
        for($i=0;$i<6;$i++)$this->getJson('/api/v1/missions',$h)->assertOk();
        $this->getJson('/api/v1/missions',$h)->assertStatus(429)->assertHeader('Retry-After');
        $this->getJson('/api/v1/missions',['Authorization'=>$h['Authorization'],'X-PQ-Read-Coordinator'=>'1'])->assertOk();
        $this->getJson('/api/v1/missions',['Authorization'=>$h['Authorization']])->assertOk();
        $this->getJson('/api/v1/me',$h)->assertOk();
        $h['Authorization']='Bearer '.$two['access_token'];
        $this->getJson('/api/v1/missions',$h)->assertOk();
        $this->getJson('/api/v1/status')->assertOk()->assertJsonPath('performance.visible_seconds',300);
        $this->assertSame(['mode'=>'normal','enforcement'=>'observe'],PerformancePolicy::normalize(['mode'=>'bad','enforcement'=>'bad']));
    }

    public function test_auto_policy_hysteresis_stale_fallback_and_manual_override(): void {
        $high=['api/v1/missions'=>['n'=>35,'rpm'=>350,'p95'=>500]];
        $critical=['api/v1/missions'=>['n'=>65,'rpm'=>650,'p95'=>1000]];
        $quiet=['api/v1/missions'=>['n'=>20,'rpm'=>200,'p95'=>250]];
        $state=[];
        foreach([10,11] as $m)$state=PerformancePolicy::nextAuto($state,$high,$m);
        $this->assertSame('normal',$state['mode']);
        $state=PerformancePolicy::nextAuto($state,$high,12);
        $this->assertSame('high',$state['mode']);
        $state=PerformancePolicy::nextAuto($state,$critical,13);
        $this->assertSame('high',$state['mode']);
        $state=PerformancePolicy::nextAuto($state,$critical,14);
        $this->assertSame('critical',$state['mode']);
        foreach([15,16,17,18] as $m)$state=PerformancePolicy::nextAuto($state,$quiet,$m);
        $this->assertSame('critical',$state['mode']);
        $state=PerformancePolicy::nextAuto($state,$quiet,19);
        $this->assertSame('normal',$state['mode']);
        config(['puzzlequest.performance'=>['mode'=>'auto','enforcement'=>'observe'],
            'puzzlequest.performance_auto'=>['mode'=>'critical','observed'=>20]]);
        $this->assertSame('critical',PerformancePolicy::effective(23));
        $this->assertSame('normal',PerformancePolicy::effective(26));
        config(['puzzlequest.performance'=>['mode'=>'high','enforcement'=>'observe']]);
        $this->assertSame('high',PerformancePolicy::effective(26));
    }
}
