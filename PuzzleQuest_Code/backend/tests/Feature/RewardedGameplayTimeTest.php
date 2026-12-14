<?php
namespace Tests\Feature;

use App\Services\{Game,Identity,Settings,Wallet};
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{Cache,DB};
use Illuminate\Support\Str;
use Tests\TestCase;

final class RewardedGameplayTimeTest extends TestCase {
    use RefreshDatabase;

    protected function setUp(): void {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        app(Settings::class)->set('ad_monetization',[
            'production_live'=>true,'rewarded_enabled'=>true,
            'banner_enabled'=>false,'interstitial_enabled'=>false,
            'units'=>['android_rewarded'=>'ca-app-pub-3218037275900725/0123456789'],
        ]);
    }

    public function test_server_puzzle_times_and_skip_targets(): void {
        $this->assertSame(120,Game::standardTimeLimit(16));
        $this->assertSame(150,Game::standardTimeLimit(32));
        $this->assertSame(240,Game::standardTimeLimit(64));
        $this->assertSame(16,Game::skipAdTarget(16));
        $this->assertSame(30,Game::skipAdTarget(32));
        $this->assertSame(50,Game::skipAdTarget(100));
    }

    public function test_earned_ssv_extends_expired_attempt_and_sixteen_signed_ads_skip(): void {
        $guest=app(Identity::class)->guest([
            'device_name'=>'Time QA','platform'=>'android',
            'device_id'=>(string)Str::uuid(),
        ]);
        $uid=$guest['player']['id'];
        $headers=fn()=>[
            'Authorization'=>'Bearer '.$guest['access_token'],
            'Idempotency-Key'=>(string)Str::uuid(),
        ];
        $attempt=$this->postJson('/api/v1/attempts',[
            'level_id'=>'green_valley_house_001',
        ],$headers())->assertCreated()
            ->assertJsonPath('time_limit_ms',120000)
            ->assertJsonPath('skip_ads_required',16)->json();
        $id=$attempt['id'];
        // Emulate a completed foreground clock: the board stays preserved
        // and paused, while placement remains forbidden until an extension.
        DB::table('attempts')->where('id',$id)->update([
            'elapsed_ms'=>120000,'active_since'=>null,'state'=>'paused',
        ]);
        $this->postJson("/api/v1/attempts/$id/clock",[
            'action'=>'resume',
        ],$headers())->assertStatus(409);

        $key=openssl_pkey_new([
            'config'=>__DIR__.'/../Fixtures/openssl.cnf',
            'private_key_type'=>OPENSSL_KEYTYPE_EC,'curve_name'=>'prime256v1',
        ]);
        $this->assertNotFalse($key);
        Cache::put('admob:ssv:keys',[[
            'keyId'=>17,'pem'=>openssl_pkey_get_details($key)['key'],
        ]],3600);
        $sign=function(array $reward,string $transaction)use($uid,$key): string {
            $query=http_build_query([
                'ad_network'=>'1','ad_unit'=>$reward['ad_unit'],
                'custom_data'=>$reward['reward_request_id'],
                'reward_amount'=>'1','reward_item'=>'gameplay',
                'timestamp'=>(string)(now()->timestamp*1000),
                'transaction_id'=>$transaction,'user_id'=>(string)$uid,
            ],'','&',PHP_QUERY_RFC3986);
            openssl_sign($query,$sig,$key,OPENSSL_ALGO_SHA256);
            return '/api/v1/ads/ssv?'.$query.'&signature='.
                rtrim(strtr(base64_encode($sig),'+/','-_'),'=').'&key_id=17';
        };

        $extra=$this->postJson('/api/v1/ads/requests',[
            'attempt_id'=>$id,'type'=>'extra_time','platform'=>'android',
        ],$headers())->assertCreated()->json();
        $this->getJson("/api/v1/attempts/$id",$headers())
            ->assertJsonPath('extra_time_ads',0);
        $this->getJson($sign($extra,'extension-001'))->assertOk()
            ->assertJsonPath('accepted',true);
        $this->getJson("/api/v1/attempts/$id",$headers())
            ->assertJsonPath('extra_time_ads',1)
            ->assertJsonPath('remaining_ms',30000)
            ->assertJsonPath('time_limit_ms',150000);
        $this->postJson("/api/v1/attempts/$id/clock",[
            'action'=>'resume',
        ],$headers())->assertOk();
        $this->postJson("/api/v1/attempts/$id/clock",[
            'action'=>'pause',
        ],$headers())->assertOk();

        for($i=1;$i<=16;$i++){
            $reward=$this->postJson('/api/v1/ads/requests',[
                'attempt_id'=>$id,'type'=>'skip_level','platform'=>'android',
            ],$headers())->assertCreated()->json();
            $this->getJson("/api/v1/attempts/$id",$headers())
                ->assertJsonPath('skip_ads_verified',$i-1);
            $this->getJson($sign($reward,'skip-'.$i))
                ->assertOk()->assertJsonPath('accepted',true);
            $this->getJson("/api/v1/attempts/$id",$headers())
                ->assertJsonPath('skip_ads_verified',$i)
                ->assertJsonPath('state',$i===16?'completed':'paused');
        }
        $result=$this->getJson("/api/v1/attempts/$id",$headers())
            ->assertJsonPath('rating',1)->assertJsonPath('score',0)
            ->assertJsonPath('rank_verified',false)
            ->assertJsonPath('coins_awarded',500);
        $this->assertFalse(DB::table('claims')->where('user_id',$uid)
            ->where('type','achievement')->where('reference','crown_10000_coins')->exists());
        $this->getJson('/api/v1/wallet/overview',$headers())
            ->assertJsonPath('wallet.coins',800);
    }

    public function test_each_new_skip_or_extension_ad_has_its_own_ssv_id(): void {
        $guest=app(Identity::class)->guest([
            'device_name'=>'SSV id QA','platform'=>'android',
            'device_id'=>(string)Str::uuid(),
        ]);
        $attempt=$this->postJson('/api/v1/attempts',[
            'level_id'=>'green_valley_house_001',
        ],['Authorization'=>'Bearer '.$guest['access_token'],
           'Idempotency-Key'=>(string)Str::uuid()])->assertCreated()->json();
        foreach(['skip_level','extra_time'] as $kind){
            $ids=[];
            for($i=0;$i<2;$i++){
                $response=$this->postJson('/api/v1/ads/requests',[
                    'attempt_id'=>$attempt['id'],'type'=>$kind,'platform'=>'android',
                ],['Authorization'=>'Bearer '.$guest['access_token'],
                   'Idempotency-Key'=>(string)Str::uuid()])->assertCreated()->json();
                $this->assertFalse($response['reused']);
                $ids[]=$response['reward_request_id'];
            }
            $this->assertNotSame($ids[0],$ids[1]);
        }
    }


    public function test_first_shuffle_is_free_and_later_shuffles_consume_distinct_signed_ads(): void {
        $guest=app(Identity::class)->guest([
            'device_name'=>'Shuffle SSV QA','platform'=>'android',
            'device_id'=>(string)Str::uuid(),
        ]);
        $uid=$guest['player']['id'];
        $headers=fn()=>[
            'Authorization'=>'Bearer '.$guest['access_token'],
            'Idempotency-Key'=>(string)Str::uuid(),
        ];
        $attempt=$this->postJson('/api/v1/attempts',[
            'level_id'=>'green_valley_house_001',
        ],$headers())->assertCreated()->assertJsonPath('shuffle_free_available',true)
            ->assertJsonPath('shuffle_ads_available',0)->json();
        $id=$attempt['id'];
        $coins=$attempt['wallet']['coins'];

        // Unnecessary ad must be rejected before the free attempt-level shuffle.
        $this->postJson('/api/v1/ads/requests',[
            'attempt_id'=>$id,'type'=>'shuffle','platform'=>'android',
        ],$headers())->assertStatus(409)->assertJsonPath('error','shuffle_free_first');
        $this->postJson("/api/v1/attempts/$id/clock",[
            'action'=>'pause',
        ],$headers())->assertOk();
        $first=$this->postJson("/api/v1/attempts/$id/assistance",[
            'type'=>'shuffle',
        ],$headers())->assertOk()->assertJsonPath('shuffles_used',1)
          ->assertJsonPath('shuffle_ads_verified',0)->json();
        $this->assertSame($coins,$first['wallet']['coins']);
        $this->postJson("/api/v1/attempts/$id/assistance",[
            'type'=>'shuffle',
        ],$headers())->assertStatus(409)
          ->assertJsonPath('error','shuffle_ad_required');

        $key=openssl_pkey_new([
            'config'=>__DIR__.'/../Fixtures/openssl.cnf',
            'private_key_type'=>OPENSSL_KEYTYPE_EC,'curve_name'=>'prime256v1',
        ]);
        $this->assertNotFalse($key);
        Cache::put('admob:ssv:keys',[[
            'keyId'=>19,'pem'=>openssl_pkey_get_details($key)['key'],
        ]],3600);
        $sign=function(array $reward,string $transaction)use($uid,$key): string {
            $query=http_build_query([
                'ad_network'=>'1','ad_unit'=>$reward['ad_unit'],
                'custom_data'=>$reward['reward_request_id'],
                'reward_amount'=>'1','reward_item'=>'shuffle',
                'timestamp'=>(string)(now()->timestamp*1000),
                'transaction_id'=>$transaction,'user_id'=>(string)$uid,
            ],'','&',PHP_QUERY_RFC3986);
            openssl_sign($query,$signature,$key,OPENSSL_ALGO_SHA256);
            return '/api/v1/ads/ssv?'.$query.'&signature='.
                rtrim(strtr(base64_encode($signature),'+/','-_'),'=').'&key_id=19';
        };
        $one=$this->postJson('/api/v1/ads/requests',[
            'attempt_id'=>$id,'type'=>'shuffle','platform'=>'android',
        ],$headers())->assertCreated()->json();
        $twoPending=$this->postJson('/api/v1/ads/requests',[
            'attempt_id'=>$id,'type'=>'shuffle','platform'=>'android',
        ],$headers())->assertCreated()->json();
        $this->assertNotSame($one['reward_request_id'],$twoPending['reward_request_id']);
        $this->getJson($sign($one,'shuffle-signed-001'))->assertOk();
        $this->getJson("/api/v1/attempts/$id",$headers())
            ->assertJsonPath('shuffle_ads_verified',1)
            ->assertJsonPath('shuffle_ads_available',1);
        $this->postJson('/api/v1/ads/requests',[
            'attempt_id'=>$id,'type'=>'shuffle','platform'=>'android',
        ],$headers())->assertStatus(409)
          ->assertJsonPath('error','shuffle_credit_available');
        $second=$this->postJson("/api/v1/attempts/$id/assistance",[
            'type'=>'shuffle',
        ],$headers())->assertOk()->assertJsonPath('shuffles_used',2)
          ->assertJsonPath('shuffle_ads_available',0)->json();
        $this->assertSame($coins,$second['wallet']['coins']);
        $this->postJson("/api/v1/attempts/$id/assistance",[
            'type'=>'shuffle',
        ],$headers())->assertStatus(409)
          ->assertJsonPath('error','shuffle_ad_required');

        // The second independently signed ad can be redeemed exactly once.
        $this->getJson($sign($twoPending,'shuffle-signed-002'))->assertOk();
        $this->postJson("/api/v1/attempts/$id/assistance",[
            'type'=>'shuffle',
        ],$headers())->assertOk()->assertJsonPath('shuffles_used',3);
        $this->postJson("/api/v1/attempts/$id/assistance",[
            'type'=>'shuffle',
        ],$headers())->assertStatus(409)
          ->assertJsonPath('error','shuffle_ad_required');
        $this->assertSame($coins,DB::table('wallets')->where('user_id',$uid)->value('coins'));
    }

    public function test_coin_crown_is_permanent_after_spending(): void {
        $guest=app(Identity::class)->guest([
            'device_name'=>'Wallet QA','platform'=>'android',
            'device_id'=>(string)Str::uuid(),
        ]);
        $uid=$guest['player']['id'];
        $this->assertFalse(DB::table('claims')->where('user_id',$uid)
            ->where('type','achievement')->where('reference','crown_10000_coins')->exists());
        app(Wallet::class)->change($uid,'qa:crown-earn',['coins'=>10000]);
        app(Wallet::class)->change($uid,'qa:crown-spend',['coins'=>-10300]);
        $this->assertTrue(DB::table('claims')->where('user_id',$uid)
            ->where('type','achievement')->where('reference','crown_10000_coins')->exists());
        $this->getJson('/api/v1/wallet/overview',[
            'Authorization'=>'Bearer '.$guest['access_token'],
        ])->assertJsonPath('wallet.coins',0)
          ->assertJsonFragment(['crown_10000_coins']);
    }
}
