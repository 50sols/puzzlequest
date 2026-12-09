<?php
namespace Tests\Feature;
use App\Services\{Identity,Settings};
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{Cache,DB};
use Illuminate\Support\Str;
use Tests\TestCase;
final class OfflineDownloadChallengesTest extends TestCase {
 use RefreshDatabase;
 protected function setUp():void {
  parent::setUp();
  $this->seed(DatabaseSeeder::class);
  app(Settings::class)->set('ad_monetization',[
    'production_live'=>true,'rewarded_enabled'=>true,
    'banner_enabled'=>false,'interstitial_enabled'=>false,
    'units'=>['android_rewarded'=>'ca-app-pub-3218037275900725/0123456789']]);
 }
 public function test_35_signed_ads_unlock_one_download_and_restart_from_zero():void {
  $guest=app(Identity::class)->guest(['device_name'=>'Test','platform'=>'android',
    'device_id'=>(string)Str::uuid()]);
  $uid=$guest['player']['id'];
  $world=DB::table('worlds')->where('published',true)->value('id');
  $this->assertNotEmpty($world);
  $headers=fn()=>['Authorization'=>'Bearer '.$guest['access_token'],
    'Idempotency-Key'=>(string)Str::uuid()];
  $s=$this->getJson("/api/v1/offline-downloads/$world/status",$headers())
     ->assertOk()->assertJsonPath('verified',0)
     ->assertJsonPath('ready',false)->assertJsonPath('required',35)->json();
  $challenge=$s['challenge_id'];
  $this->postJson("/api/v1/offline-downloads/$world/consume",[],$headers())
      ->assertStatus(409);
  $key=openssl_pkey_new(['config'=>__DIR__.'/../Fixtures/openssl.cnf',
    'private_key_type'=>OPENSSL_KEYTYPE_EC,'curve_name'=>'prime256v1']);
  $this->assertNotFalse($key);
  Cache::put('admob:ssv:keys',[[
    'keyId'=>17,'pem'=>openssl_pkey_get_details($key)['key']]],3600);
  $firstUrl=null;
  for($i=1;$i<=35;$i++){
   $reward=$this->postJson('/api/v1/ads/requests',[
      'attempt_id'=>$challenge,'type'=>'offline_download',
      'platform'=>'android'],$headers())
      ->assertCreated()->assertJsonPath('reused',false)->json();
   $query=http_build_query([
     'ad_network'=>'1','ad_unit'=>$reward['ad_unit'],
     'custom_data'=>$reward['reward_request_id'],
     'reward_amount'=>'1','reward_item'=>'offline_download',
     'timestamp'=>(string)(now()->timestamp*1000),
     'transaction_id'=>'signed-offline-'.$i,
     'user_id'=>(string)$uid,
   ],'','&',PHP_QUERY_RFC3986);
   openssl_sign($query,$signature,$key,OPENSSL_ALGO_SHA256);
   $url='/api/v1/ads/ssv?'.$query.'&signature='.
     rtrim(strtr(base64_encode($signature),'+/','-_'),'=').'&key_id=17';
   if($i===1)$firstUrl=$url;
   $this->getJson($url)->assertOk()->assertJsonPath('accepted',true);
   $this->getJson("/api/v1/offline-downloads/$world/status",$headers())
      ->assertJsonPath('verified',$i)->assertJsonPath('ready',$i===35);
  }
  $this->getJson($firstUrl)->assertJsonPath('duplicate',true);
  $this->postJson("/api/v1/offline-downloads/$world/consume",[],$headers())
     ->assertOk()->assertJsonPath('accepted',true);
  $this->postJson("/api/v1/offline-downloads/$world/consume",[],$headers())
     ->assertStatus(409);
  $this->getJson("/api/v1/offline-downloads/$world/status",$headers())
     ->assertJsonPath('verified',0)->assertJsonPath('ready',false);
 }
 public function test_unverified_ad_does_not_advance_counter():void {
  $guest=app(Identity::class)->guest(['device_name'=>'Test','platform'=>'android',
    'device_id'=>(string)Str::uuid()]);
  $world=DB::table('worlds')->where('published',true)->value('id');
  $headers=['Authorization'=>'Bearer '.$guest['access_token'],
    'Idempotency-Key'=>(string)Str::uuid()];
  $status=$this->getJson("/api/v1/offline-downloads/$world/status",$headers)->json();
  $this->postJson('/api/v1/ads/requests',[
    'attempt_id'=>$status['challenge_id'],'type'=>'offline_download',
    'platform'=>'android'],$headers)->assertCreated();
  $this->getJson("/api/v1/offline-downloads/$world/status",$headers)
    ->assertJsonPath('verified',0);
  $this->getJson('/api/v1/ads/ssv?custom_data=forged&signature=bad')->assertStatus(400);
  $this->getJson("/api/v1/offline-downloads/$world/status",$headers)
    ->assertJsonPath('verified',0);
 }
}
