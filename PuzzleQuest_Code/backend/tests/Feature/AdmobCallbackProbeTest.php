<?php
namespace Tests\Feature;

use App\Services\{Ads,Wallet,Identity};
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{Cache,DB};
use Illuminate\Support\Str;
use Tests\TestCase;

final class AdmobCallbackProbeTest extends TestCase {
    use RefreshDatabase;

    protected function setUp(): void {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
    }

    public function test_empty_admob_url_probe_is_http_200_without_reward(): void {
        $this->getJson('/api/v1/ads/ssv')
            ->assertOk()
            ->assertJsonPath('verification_only',true)
            ->assertJsonPath('accepted',false)
            ->assertJsonPath('reward_granted',false);
        $this->assertSame(0,DB::table('reward_requests')->count());
        $this->assertSame(0,DB::table('ledger')->count());
    }

    private function key(): mixed {
        $key=openssl_pkey_new([
            'config'=>__DIR__.'/../Fixtures/openssl.cnf',
            'private_key_type'=>OPENSSL_KEYTYPE_EC,
            'curve_name'=>'prime256v1',
        ]);
        $this->assertNotFalse($key);
        Cache::put('admob:ssv:keys',[[
            'keyId'=>77,'pem'=>openssl_pkey_get_details($key)['key'],
        ]],3600);
        return $key;
    }

    private function signedUrl(mixed $key,array $params): string {
        $query=http_build_query($params,'','&',PHP_QUERY_RFC3986);
        openssl_sign($query,$sig,$key,OPENSSL_ALGO_SHA256);
        return '/api/v1/ads/ssv?'.$query.'&signature='.
            rtrim(strtr(base64_encode($sig),'+/','-_'),'=').'&key_id=77';
    }

    private function params(): array {
        return [
            'ad_network'=>'5450213213286189855',
            'ad_unit'=>'2722383051',
            'reward_amount'=>'1',
            'reward_item'=>'Reward',
            'timestamp'=>(string)(now()->timestamp*1000),
            'transaction_id'=>'console-probe-100',
        ];
    }

    public function test_google_signed_console_sample_without_identity_is_acknowledged_but_not_credited(): void {
        $guest=app(Identity::class)->guest([
            'device_name'=>'Signed probe safety','platform'=>'android',
            'device_id'=>(string)Str::uuid(),
        ]);
        $uid=$guest['player']['id'];
        $before=app(Wallet::class)->balance($uid);
        $key=$this->key();
        $url=$this->signedUrl($key,$this->params());
        $this->getJson($url)->assertOk()
            ->assertJsonPath('verification_only',true)
            ->assertJsonPath('accepted',false)
            ->assertJsonPath('reward_granted',false);
        $this->assertSame($before,app(Wallet::class)->balance($uid));
        $this->assertSame(0,DB::table('reward_requests')->count());
        $this->getJson($url)->assertOk()->assertJsonPath('reward_granted',false);
    }

    public function test_unsigned_or_tampered_callback_never_grants(): void {
        $this->getJson('/api/v1/ads/ssv?reward_amount=1')->assertBadRequest();
        $key=$this->key();
        $url=$this->signedUrl($key,$this->params());
        $this->getJson(str_replace('reward_amount=1','reward_amount=8',$url))
            ->assertBadRequest();
        $this->assertSame(0,DB::table('reward_requests')->count());
    }

    public function test_partially_bound_or_unknown_reward_request_is_rejected(): void {
        $key=$this->key();
        $partial=[...$this->params(),'user_id'=>'1'];
        $this->getJson($this->signedUrl($key,$partial))->assertBadRequest();
        $unknown=[...$this->params(),
            'user_id'=>'1',
            'custom_data'=>(string)Str::uuid(),
        ];
        $this->getJson($this->signedUrl($key,$unknown))->assertNotFound();
        $this->assertSame(0,DB::table('reward_requests')->count());
    }
}
