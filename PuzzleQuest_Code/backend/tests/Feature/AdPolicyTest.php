<?php
namespace Tests\Feature;
use App\Services\{AdConfiguration,Identity};
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{DB,Hash,Cache};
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

 public function test_pending_reward_on_other_attempt_does_not_block_stage_bonus_and_both_ssv_callbacks_remain_valid(): void {
   $g=app(Identity::class)->guest(['device_name'=>'Stage transitions','platform'=>'android','device_id'=>(string)Str::uuid()]);
   $uid=$g['player']['id'];
   $oldAttempt=(string)Str::uuid();
   $newAttempt=(string)Str::uuid();
   foreach([[$oldAttempt,'playing'],[$newAttempt,'completed']] as [$id,$state]){
     DB::table('attempts')->insert([
       'id'=>$id,'user_id'=>$uid,'level_id'=>'green_valley_house_001',
       'revision_id'=>(string)Str::uuid(),'state'=>$state,
       'snapshot'=>'{}','placed'=>'[]',
       'completed_at'=>$state==='completed'?now():null,
       'created_at'=>now(),'updated_at'=>now(),
     ]);
   }
   app(\App\Services\Wallet::class)->change($uid,'first:green_valley_house_001',
     ['coins'=>500],['attempt_id'=>$newAttempt]);
   app(\App\Services\Settings::class)->set('ad_monetization',[
     'production_live'=>true,'banner_enabled'=>false,
     'interstitial_enabled'=>false,'rewarded_enabled'=>true,
     'units'=>['android_rewarded'=>'ca-app-pub-3218037275900725/0123456789'],
   ]);
   $headers=fn()=>['Authorization'=>'Bearer '.$g['access_token'],
     'Idempotency-Key'=>(string)Str::uuid()];
   $old=$this->postJson('/api/v1/ads/requests',
     ['attempt_id'=>$oldAttempt,'type'=>'hint','platform'=>'android'],$headers())
     ->assertCreated()->assertJsonPath('reused',false)->json();
   $bonus=$this->postJson('/api/v1/ads/requests',
     ['attempt_id'=>$newAttempt,'type'=>'bonus_coins','platform'=>'android'],$headers())
     ->assertCreated()->assertJsonPath('reused',false)->json();
   $this->assertNotSame($old['reward_request_id'],$bonus['reward_request_id']);
   $this->postJson('/api/v1/ads/requests',
     ['attempt_id'=>$newAttempt,'type'=>'bonus_coins','platform'=>'android'],$headers())
     ->assertCreated()->assertJsonPath('reward_request_id',$bonus['reward_request_id'])
     ->assertJsonPath('reused',true);
   $secondHint=$this->postJson('/api/v1/ads/requests',
     ['attempt_id'=>$oldAttempt,'type'=>'hint','platform'=>'android'],$headers())
     ->assertCreated()->assertJsonPath('reused',false)->json();
   $this->assertNotSame($old['reward_request_id'],$secondHint['reward_request_id']);
   $this->assertSame(3,DB::table('reward_requests')->where('user_id',$uid)
     ->where('state','pending')->count());
   $this->assertSame(800,app(\App\Services\Wallet::class)->balance($uid)['coins']);

   // Each genuine SSV callback can still arrive in any order. Neither API
   // request nor retry credits resources or invalidates the older receipt.
   $key=openssl_pkey_new(['config'=>__DIR__.'/../Fixtures/openssl.cnf',
     'private_key_type'=>OPENSSL_KEYTYPE_EC,'curve_name'=>'prime256v1']);
   $this->assertNotFalse($key);
   Cache::put('admob:ssv:keys',[['keyId'=>17,'pem'=>openssl_pkey_get_details($key)['key']]],3600);
   $callback=function(array $reward,string $type,string $transaction) use($key,$uid): string {
     $query=http_build_query([
       'ad_network'=>'1','ad_unit'=>$reward['ad_unit'],
       'custom_data'=>$reward['reward_request_id'],'reward_amount'=>'1',
       'reward_item'=>$type,'timestamp'=>(string)(now()->timestamp*1000),
       'transaction_id'=>$transaction,'user_id'=>(string)$uid,
     ],'','&',PHP_QUERY_RFC3986);
     openssl_sign($query,$signature,$key,OPENSSL_ALGO_SHA256);
     return '/api/v1/ads/ssv?'.$query.'&signature='.
       rtrim(strtr(base64_encode($signature),'+/','-_'),'=').'&key_id=17';
   };
   $bonusCallback=$callback($bonus,'bonus_coins','cross-attempt-bonus-1');
   $oldCallback=$callback($old,'hint','cross-attempt-hint-1');
   $this->getJson($bonusCallback)->assertOk()->assertJsonPath('accepted',true);
   $this->getJson($oldCallback)->assertOk()->assertJsonPath('accepted',true);
   $this->getJson($bonusCallback)->assertOk()->assertJsonPath('duplicate',true);
   $this->getJson($oldCallback)->assertOk()->assertJsonPath('duplicate',true);
   $this->assertSame(1300,app(\App\Services\Wallet::class)->balance($uid)['coins']);
   $this->assertSame(3,app(\App\Services\Wallet::class)->balance($uid)['hints']);
   $this->assertSame(2,DB::table('reward_requests')->where('user_id',$uid)
     ->where('state','granted')->count());
 }

 public function test_pending_bonus_on_previous_completed_level_does_not_block_next_completed_level(): void {
   $g=app(Identity::class)->guest(['device_name'=>'Level bonus sequence',
     'platform'=>'android','device_id'=>(string)Str::uuid()]);
   $uid=$g['player']['id'];
   $attempts=[];
   foreach(['green_valley_house_001','level_002_windmill_spring'] as $level){
     $id=(string)Str::uuid();$attempts[]=$id;
     DB::table('attempts')->insert([
       'id'=>$id,'user_id'=>$uid,'level_id'=>$level,
       'revision_id'=>(string)Str::uuid(),'state'=>'completed',
       'snapshot'=>'{}','placed'=>'[]','completed_at'=>now(),
       'created_at'=>now(),'updated_at'=>now(),
     ]);
     app(\App\Services\Wallet::class)->change(
       $uid,'first:'.$level,['coins'=>500],['attempt_id'=>$id]);
   }
   app(\App\Services\Settings::class)->set('ad_monetization',[
     'production_live'=>true,'banner_enabled'=>false,
     'interstitial_enabled'=>false,'rewarded_enabled'=>true,
     'units'=>['android_rewarded'=>'ca-app-pub-3218037275900725/0123456789'],
   ]);
   $headers=fn()=>['Authorization'=>'Bearer '.$g['access_token'],
     'Idempotency-Key'=>(string)Str::uuid()];
   $first=$this->postJson('/api/v1/ads/requests',
     ['attempt_id'=>$attempts[0],'type'=>'bonus_coins'],$headers())
     ->assertCreated()->assertJsonPath('reused',false)->json();
   $second=$this->postJson('/api/v1/ads/requests',
     ['attempt_id'=>$attempts[1],'type'=>'bonus_coins'],$headers())
     ->assertCreated()->assertJsonPath('reused',false)->json();
   $this->assertNotSame($first['reward_request_id'],$second['reward_request_id']);
   $this->postJson('/api/v1/ads/requests',
     ['attempt_id'=>$attempts[1],'type'=>'bonus_coins'],$headers())
     ->assertCreated()->assertJsonPath('reward_request_id',$second['reward_request_id'])
     ->assertJsonPath('reused',true);
   $this->assertSame(2,DB::table('reward_requests')->where('user_id',$uid)
     ->where('state','pending')->count());
   $this->assertSame(1300,app(\App\Services\Wallet::class)->balance($uid)['coins']);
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
