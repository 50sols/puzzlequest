<?php
namespace Tests\Feature;
use App\Services\{AdConfiguration,Identity};
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{DB,Hash};
use Illuminate\Support\Str;
use Tests\TestCase;
final class AdPolicyTest extends TestCase {
 use RefreshDatabase;
 protected function setUp(): void {parent::setUp();$this->seed(DatabaseSeeder::class);}
 private function owner(): int {return DB::table('admins')->insertGetId(['name'=>'Owner','email'=>'ads-owner@example.com','password'=>Hash::make('OwnerPassword-12345678'),'role'=>'owner','active'=>true,'created_at'=>now(),'updated_at'=>now()]);}
 public function test_policy_is_owner_controlled_and_production_stays_off(): void {
   $g=app(Identity::class)->guest(['device_name'=>'Test','platform'=>'android','device_id'=>(string)Str::uuid()]);
   $this->getJson('/api/v1/ads/config',['Authorization'=>'Bearer '.$g['access_token']])->assertOk()->assertJsonPath('min_minutes',8)->assertJsonPath('min_levels',3)->assertJsonPath('production_live',false);
   $input=['action'=>'ad_policy','min_minutes'=>11,'min_levels'=>4,'max_30min'=>2,'max_session'=>2,'max_utc_day'=>5,'banner_enabled'=>'1','interstitial_enabled'=>'1','rewarded_enabled'=>'1','android_banner'=>'ca-app-pub-3218037275900725/0123456789'];
   $this->withSession(['admin_id'=>$this->owner(),'admin_reauth_at'=>time()-601])->post('/admin/module/9',$input)->assertSessionHasErrors('reauth');
   $this->withSession(['admin_reauth_at'=>time()])->post('/admin/module/9',$input)->assertRedirect();
   $this->getJson('/api/v1/ads/config',['Authorization'=>'Bearer '.$g['access_token']])->assertJsonPath('min_minutes',11)->assertJsonPath('units.android_banner',$input['android_banner'])->assertJsonPath('production_live',false);
   $input['android_banner']=AdConfiguration::ANDROID_APP_ID;
   $this->post('/admin/module/9',$input)->assertSessionHasErrors();
   $this->assertSame('ca-app-pub-3218037275900725/0123456789',app(AdConfiguration::class)->unit('android','banner'));
 }
 public function test_production_go_live_requires_legal_approval_real_units_and_owner(): void {
   $owner=$this->owner();
   $request=['action'=>'ad_live','live'=>'1','confirm'=>'1','ssv_confirmed'=>'1','privacy_confirmed'=>'1'];
   $this->withSession(['admin_id'=>$owner,'admin_reauth_at'=>time()-601])->post('/admin/module/9',$request)->assertSessionHasErrors('reauth');
   $this->withSession(['admin_reauth_at'=>time()])->post('/admin/module/9',$request)->assertSessionHasErrors();
   app(\App\Services\Settings::class)->set('legal_approved',true);
   $this->post('/admin/module/9',$request)->assertSessionHasErrors();
   app(\App\Services\Settings::class)->set('ad_monetization',[
      'banner_enabled'=>true,'interstitial_enabled'=>false,'rewarded_enabled'=>false,
      'units'=>['android_banner'=>'ca-app-pub-3218037275900725/0123456789'],
   ]);
   $this->post('/admin/module/9',$request)->assertRedirect();
   $this->assertTrue(app(AdConfiguration::class)->get()['production_live']);
   $this->post('/admin/module/9',['action'=>'ad_live','live'=>'0','confirm'=>'1'])->assertRedirect();
   $this->assertFalse(app(AdConfiguration::class)->get()['production_live']);
 }
 public function test_rewarded_bonus_reuses_pending_request_without_double_grant(): void {
   $g=app(Identity::class)->guest(['device_name'=>'Reward retry','platform'=>'android','device_id'=>(string)Str::uuid()]);
   $uid=$g['player']['id'];
   $attempt=(string)Str::uuid();
   DB::table('attempts')->insert([
     'id'=>$attempt,'user_id'=>$uid,'level_id'=>'green_valley_house_001',
     'revision_id'=>(string)Str::uuid(),'state'=>'completed','snapshot'=>'{}',
     'placed'=>'[]','completed_at'=>now(),'created_at'=>now(),'updated_at'=>now(),
   ]);
   app(\App\Services\Wallet::class)->change($uid,'first:green_valley_house_001',
     ['coins'=>500],['attempt_id'=>$attempt]);
   app(\App\Services\Settings::class)->set('ad_monetization',[
     'production_live'=>true,'banner_enabled'=>false,
     'interstitial_enabled'=>false,'rewarded_enabled'=>true,
     'units'=>['android_rewarded'=>'ca-app-pub-3218037275900725/0123456789'],
   ]);
   $headers=['Authorization'=>'Bearer '.$g['access_token'],
     'Idempotency-Key'=>(string)Str::uuid()];
   $payload=['attempt_id'=>$attempt,'type'=>'bonus_coins','platform'=>'android'];
   $first=$this->postJson('/api/v1/ads/requests',$payload,$headers)
     ->assertCreated()->assertJsonPath('reused',false);
   $id=$first->json('reward_request_id');
   $headers['Idempotency-Key']=(string)Str::uuid();
   $this->postJson('/api/v1/ads/requests',$payload,$headers)->assertCreated()
     ->assertJsonPath('reward_request_id',$id)->assertJsonPath('reused',true)
     ->assertJsonPath('ssv.custom_data',$id);
   $this->assertSame(1,DB::table('reward_requests')->where('user_id',$uid)->count());
   $this->assertSame(0,DB::table('reward_requests')->where('user_id',$uid)
     ->where('state','granted')->count());
   $this->assertSame(500,app(\App\Services\Wallet::class)->balance($uid)['coins']-300);
 }

 public function test_interstitial_respects_three_levels_and_eight_minute_gate(): void {
   $g=app(Identity::class)->guest(['device_name'=>'Test','platform'=>'android','device_id'=>(string)Str::uuid()]);
   $uid=$g['player']['id'];
   $attempt=(string)Str::uuid();
   DB::table('attempts')->insert(['id'=>$attempt,'user_id'=>$uid,'level_id'=>'green_valley_house_001','revision_id'=>(string)Str::uuid(),'state'=>'completed','snapshot'=>'{}','placed'=>'[]','completed_at'=>now(),'created_at'=>now(),'updated_at'=>now()]);
   DB::table('ad_sessions')->insert(['user_id'=>$uid,'session_id'=>(string)Str::uuid(),'started_at'=>now()->subMinutes(20),'last_activity_at'=>now(),'completions'=>1,'interstitials'=>0]);
   $headers=['Authorization'=>'Bearer '.$g['access_token'],'Idempotency-Key'=>(string)Str::uuid()];
   $this->postJson('/api/v1/ads/interstitial/authorize',['attempt_id'=>$attempt],$headers)->assertOk()->assertJsonPath('eligible',false)->assertJsonPath('reason','paid_ads_not_approved');
   app(\App\Services\Settings::class)->set('legal_approved',true);
   app(\App\Services\Settings::class)->set('ad_monetization',[
     'production_live'=>false,'banner_enabled'=>false,
     'interstitial_enabled'=>true,'rewarded_enabled'=>false,
     'min_minutes'=>8,'min_levels'=>3,'max_30min'=>3,
     'max_session'=>3,'max_utc_day'=>6,
     'units'=>['android_interstitial'=>'ca-app-pub-3218037275900725/0123456789'],
   ]);
   $this->assertTrue(app(AdConfiguration::class)->setProductionLive(true)['production_live']);
   DB::table('ad_sessions')->where('user_id',$uid)->update(['completions'=>3]);
   $headers['Idempotency-Key']=(string)Str::uuid();
   $this->postJson('/api/v1/ads/interstitial/authorize',['attempt_id'=>$attempt],$headers)->assertOk()->assertJsonPath('eligible',true);
 }
}
