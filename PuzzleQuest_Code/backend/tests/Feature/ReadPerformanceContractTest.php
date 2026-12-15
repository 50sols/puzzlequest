<?php
namespace Tests\Feature;

use App\Services\{Identity,Rewards,Wallet};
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
}
