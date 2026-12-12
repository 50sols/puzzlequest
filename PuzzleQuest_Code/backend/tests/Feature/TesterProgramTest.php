<?php
namespace Tests\Feature;

use App\Services\{Identity,Settings};
use Carbon\CarbonImmutable;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{DB,Hash};
use Illuminate\Support\Str;
use Tests\TestCase;

final class TesterProgramTest extends TestCase {
    use RefreshDatabase;

    protected function setUp(): void {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        $this->travelTo(CarbonImmutable::parse('2026-12-12 10:00:00','UTC'));
        app(Settings::class)->set('ad_monetization',[
            'production_live'=>true,'banner_enabled'=>true,
            'interstitial_enabled'=>true,'rewarded_enabled'=>true,
            'units'=>[
                'android_banner'=>'ca-app-pub-3218037275900725/0123456789',
                'android_interstitial'=>'ca-app-pub-3218037275900725/0123456789',
                'android_rewarded'=>'ca-app-pub-3218037275900725/0123456789',
            ],
        ]);
    }

    private function player(): array {
        $user=app(Identity::class)->guest([
            'device_name'=>'QA Device','platform'=>'android',
            'device_id'=>(string)Str::uuid(),
        ]);
        DB::table('users')->where('id',$user['player']['id'])->update([
            'is_guest'=>false,'status'=>'active','email'=>'qa-tester@example.com',
            'email_verified_at'=>now(),
        ]);
        return $user;
    }
    private function h(array $u): array {
        return ['Authorization'=>'Bearer '.$u['access_token'],
            'Idempotency-Key'=>(string)Str::uuid()];
    }
    private function owner(string $role='owner'): int {
        return DB::table('admins')->insertGetId([
            'name'=>'QA Owner','email'=>(string)Str::uuid().'@example.com',
            'password'=>Hash::make('StrongTestPassword#1'),
            'role'=>$role,'active'=>true,'created_at'=>now(),'updated_at'=>now(),
        ]);
    }
    private function invite(array $user): void {
        DB::table('tester_enrollments')->insert([
            'user_id'=>$user['player']['id'],'state'=>'active',
            'start_date'=>now('UTC')->toDateString(),
            'created_at'=>now(),'updated_at'=>now(),
        ]);
    }

    public function test_only_owner_with_recent_reauthentication_can_enroll(): void {
        $u=$this->player();
        $reader=$this->owner('support');
        $this->withSession(['admin_id'=>$reader,'admin_reauth_at'=>time()])
            ->post('/admin/testers/enroll',['email'=>'qa-tester@example.com'])
            ->assertForbidden();
        $owner=$this->owner();
        $this->withSession(['admin_id'=>$owner,'admin_reauth_at'=>time()-601])
            ->post('/admin/testers/enroll',['email'=>'qa-tester@example.com'])
            ->assertForbidden();
        $this->withSession(['admin_id'=>$owner,'admin_reauth_at'=>time()])
            ->post('/admin/testers/enroll',['email'=>'qa-tester@example.com'])
            ->assertRedirect();
        $this->assertDatabaseHas('tester_enrollments',[
            'user_id'=>$u['player']['id'],'state'=>'active',
        ]);
        $this->get('/admin/testers')->assertOk()
            ->assertSee('qa-tester@example.com');
    }

    public function test_enrolled_accounts_receive_no_paid_ad_config_or_reward_requests(): void {
        $u=$this->player();$this->invite($u);
        $this->getJson('/api/v1/ads/config',$this->h($u))->assertOk()
            ->assertJsonPath('reason','tester_ads_disabled')
            ->assertJsonPath('production_live',false)
            ->assertJsonPath('rewarded_enabled',false)
            ->assertJsonPath('units',[]);
        $this->getJson('/api/v1/testing/status',$this->h($u))->assertOk()
            ->assertJsonPath('ad_free_test_mode',true);
        $attempt=(string)Str::uuid();
        $this->postJson('/api/v1/ads/requests',[
            'attempt_id'=>$attempt,'type'=>'hint',
        ],$this->h($u))->assertStatus(409);
        $this->postJson('/api/v1/ads/interstitial/authorize',[
            'attempt_id'=>$attempt,
        ],$this->h($u))->assertOk()
            ->assertJsonPath('eligible',false);
        $this->assertDatabaseCount('reward_requests',0);
    }

    public function test_active_play_is_counted_once_by_server_time_and_long_gaps_are_ignored(): void {
        $u=$this->player();$this->invite($u);
        $this->postJson('/api/v1/testing/heartbeat',[],$this->h($u))
            ->assertOk()->assertJsonPath('counted_seconds',0);
        DB::table('attempts')->insert([
            'id'=>(string)Str::uuid(),'user_id'=>$u['player']['id'],
            'level_id'=>'green_valley_house_001','revision_id'=>(string)Str::uuid(),
            'state'=>'playing','offline'=>false,'active_since'=>now(),
            'snapshot'=>'{"level_time_limit_seconds":1200}','placed'=>'[]',
            'created_at'=>now(),'updated_at'=>now(),
        ]);
        $this->postJson('/api/v1/testing/heartbeat',[],$this->h($u))
            ->assertJsonPath('active_seconds',0);
        $this->travelTo(now()->addSeconds(20));
        $this->postJson('/api/v1/testing/heartbeat',[],$this->h($u))
            ->assertJsonPath('active_seconds',20);
        $this->postJson('/api/v1/testing/heartbeat',[],$this->h($u))
            ->assertJsonPath('counted_seconds',0);
        $this->travelTo(now()->addMinutes(5));
        $this->postJson('/api/v1/testing/heartbeat',[],$this->h($u))
            ->assertJsonPath('counted_seconds',0)
            ->assertJsonPath('active_seconds',20);
    }

    public function test_weekly_chest_requires_seven_days_and_feedback_and_is_single_issue(): void {
        $u=$this->player();$this->invite($u);
        $this->postJson('/api/v1/testing/chest/claim',[],$this->h($u))
            ->assertStatus(409);
        $start=now('UTC')->startOfDay();
        for($i=0;$i<7;$i++){
            DB::table('tester_days')->insert([
                'user_id'=>$u['player']['id'],
                'day'=>$start->copy()->addDays($i)->toDateString(),
                'active_seconds'=>900,'created_at'=>now(),'updated_at'=>now(),
            ]);
        }
        $this->travelTo(now()->addDays(6));
        $this->postJson('/api/v1/testing/chest/claim',[],$this->h($u))
            ->assertStatus(409);
        $this->postJson('/api/v1/testing/feedback',[
            'feedback'=>'Found a reproducible puzzle scrolling issue on device.',
        ],$this->h($u))->assertOk()
            ->assertJsonPath('feedback_received',true)
            ->assertJsonPath('ready_to_claim',true);
        $code=$this->postJson('/api/v1/testing/chest/claim',[],$this->h($u))
            ->assertOk()->json('chest.code');
        $this->assertMatchesRegularExpression('/^PQ-[0-9A-F]{12}$/',$code);
        $this->postJson('/api/v1/testing/chest/claim',[],$this->h($u))
            ->assertOk()->assertJsonPath('chest.code',$code)
            ->assertJsonPath('chest.already_claimed',true);
        $this->assertDatabaseCount('tester_weeks',1);
        $this->getJson('/api/v1/testing/status',$this->h($u))
            ->assertJsonPath('chest.code',$code);
        $this->assertDatabaseCount('tester_weeks',1);
    }

    public function test_unauthorized_users_cannot_mint_qa_chests(): void {
        $u=$this->player();
        $this->getJson('/api/v1/testing/status',$this->h($u))
            ->assertJsonPath('enrolled',false);
        $this->postJson('/api/v1/testing/feedback',[
            'feedback'=>'I have a suggestion for the game UI and performance.',
        ],$this->h($u))->assertForbidden();
        $this->postJson('/api/v1/testing/chest/claim',[],$this->h($u))
            ->assertForbidden();
    }
}
