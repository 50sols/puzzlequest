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
    public function test_lifetime_coins_exclude_starter_spending_and_private_profiles(): void {
        $me=$this->guest();$friend=$this->guest();$private=$this->guest();
        foreach([$me,$friend,$private] as $player){
            DB::table('users')->where('id',$player['player']['id'])->update([
                'is_guest'=>false,'email_verified_at'=>now(),'visibility'=>'public',
                'country_code'=>'KW']);
        }
        $mine=$me['player']['id'];
        $second=$friend['player']['id'];
        $hidden=$private['player']['id'];
        DB::table('users')->where('id',$hidden)->update([
            'visibility'=>'private','country_code'=>'US']);
        app(Wallet::class)->change($mine,'qa:earn:me',['coins'=>1200]);
        app(Wallet::class)->change($second,'qa:earn:friend',['coins'=>300]);
        app(Wallet::class)->change($hidden,'qa:earn:hidden',['coins'=>20000]);
        app(Wallet::class)->change($mine,'qa:spend:me',['coins'=>-900]);
        $this->assertSame(1200,app(Wallet::class)->earnedCoins($mine));
        $this->getJson('/api/v1/wallet/overview',$this->auth($me))
            ->assertOk()->assertJsonPath('lifetime_coins',1200);
        $global=$this->getJson('/api/v1/leaderboard/coins?scope=global',
            $this->auth($me))->assertOk()
            ->assertJsonPath('me.rank',1)
            ->assertJsonPath('me.coins',1200)
            ->assertJsonCount(2,'rows');
        $this->assertSame($mine,$global->json('rows.0.player_id'));
        $this->assertSame($second,$global->json('rows.1.player_id'));
        $this->getJson('/api/v1/leaderboard/coins?scope=country',
            $this->auth($me))->assertOk()->assertJsonCount(2,'rows');
        $this->getJson('/api/v1/leaderboard/coins?scope=friends',
            $this->auth($me))->assertOk()->assertJsonCount(1,'rows')
            ->assertJsonPath('me.rank',1);
        $this->getJson('/api/v1/leaderboard/coins?scope=other',
            $this->auth($me))->assertUnprocessable();
        $this->assertDatabaseMissing('claims',['user_id'=>$mine,
            'type'=>'achievement','reference'=>'crown_10000_coins']);
    }
    public function test_crown_is_awarded_only_at_ten_thousand_earned_coins(): void {
        $user=$this->guest();$uid=$user['player']['id'];
        app(Wallet::class)->change($uid,'qa:early',['coins'=>9999]);
        $this->assertDatabaseMissing('claims',['user_id'=>$uid,
            'type'=>'achievement','reference'=>'crown_10000_coins']);
        app(Wallet::class)->change($uid,'qa:threshold',['coins'=>1]);
        app(Wallet::class)->change($uid,'qa:spend',['coins'=>-10000]);
        $this->assertDatabaseHas('claims',['user_id'=>$uid,
            'type'=>'achievement','reference'=>'crown_10000_coins']);
        $this->assertSame(10000,app(Wallet::class)->earnedCoins($uid));
        $this->getJson('/api/v1/wallet/overview',$this->auth($user))
            ->assertOk()->assertJsonPath('wallet.coins',300)
            ->assertJsonPath('lifetime_coins',10000);
    }
    public function test_default_six_categories_and_remote_update_policy(): void {
        $this->assertEquals(6,DB::table('world_categories')->count());
        $this->assertSame('nature',
            DB::table('worlds')->where('id','green_valley')->value('category_id'));
        $guest=$this->guest();
        $catalog=$this->getJson('/api/v1/catalog',$this->auth($guest))
            ->assertOk();
        $this->assertCount(6,$catalog->json('catalog.categories'));
        $this->getJson('/api/v1/app/update-policy?platform=android')->assertOk()
            ->assertJsonPath('min_version_code',0);
    }
}
