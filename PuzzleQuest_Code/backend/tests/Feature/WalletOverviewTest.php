<?php
namespace Tests\Feature;

use App\Services\Wallet;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

final class WalletOverviewTest extends TestCase {
    use RefreshDatabase;

    protected function setUp(): void {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
    }

    private function guest(): array {
        return $this->postJson('/api/v1/auth/guest',[
            'device_name'=>'Wallet QA','platform'=>'android',
            'device_id'=>(string)Str::uuid(),
        ])->assertCreated()->json();
    }

    private function auth(array $guest): array {
        return ['Authorization'=>'Bearer '.$guest['access_token']];
    }

    public function test_inventory_is_private_and_server_authoritative(): void {
        $first=$this->guest();
        $second=$this->guest();
        $this->getJson('/api/v1/wallet/overview')->assertUnauthorized();
        $uid=$first['player']['id'];
        app(Wallet::class)->change($uid,'qa:wallet-credit',['coins'=>25,'hints'=>2]);

        $mine=$this->getJson('/api/v1/wallet/overview',$this->auth($first))
            ->assertOk()->assertJsonPath('wallet.coins',325)
            ->assertJsonPath('wallet.hints',4);
        $this->assertCount(2,$mine->json('activity'));
        $this->assertStringContainsString('no-store',
            $mine->headers->get('Cache-Control',''));

        $theirs=$this->getJson('/api/v1/wallet/overview',$this->auth($second))
            ->assertOk()->assertJsonPath('wallet.coins',300)
            ->assertJsonPath('wallet.hints',2);
        $this->assertCount(1,$theirs->json('activity'));
        $this->assertSame(0,DB::table('ledger')->where('user_id',
            $second['player']['id'])->where('reference','qa:wallet-credit')->count());
    }

    public function test_activity_is_paginated_without_duplication(): void {
        $user=$this->guest();
        for($i=0;$i<30;$i++){
            app(Wallet::class)->change($user['player']['id'],
                'qa:wallet-'.$i,['coins'=>1]);
        }
        $first=$this->getJson('/api/v1/wallet/overview',
            $this->auth($user))->assertOk()
            ->assertJsonPath('next_page',2)->json('activity');
        $second=$this->getJson('/api/v1/wallet/overview?page=2',
            $this->auth($user))->assertOk()->json('activity');
        $this->assertCount(25,$first);
        $this->assertCount(6,$second);
        $refs=array_merge(array_column($first,'id'),array_column($second,'id'));
        $this->assertCount(31,array_unique($refs));
        $this->getJson('/api/v1/wallet/overview?page=-1',
            $this->auth($user))->assertUnprocessable();
    }
}
