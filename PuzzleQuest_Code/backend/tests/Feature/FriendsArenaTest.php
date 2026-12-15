<?php
namespace Tests\Feature;

use App\Services\{Identity,Settings};
use App\Support\Json;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

final class FriendsArenaTest extends TestCase {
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

    private function player(string $name): array {
        $result=app(Identity::class)->guest([
            'device_name'=>'Arena test','platform'=>'android','device_id'=>(string)Str::uuid()]);
        DB::table('users')->where('id',$result['player']['id'])->update([
            'name'=>$name,'is_guest'=>false,'email_verified_at'=>now(),'status'=>'active']);
        return $result;
    }
    private function h(array $p): array {
        return ['Authorization'=>'Bearer '.$p['access_token'],
            'Idempotency-Key'=>(string)Str::uuid()];
    }
    private function makeFriends(array $a,array $b): string {
        $code=$this->getJson('/api/v1/social/me',$this->h($b))
            ->assertOk()->json('friend_id');
        $req=$this->postJson('/api/v1/social/requests',
            ['friend_id'=>$code],$this->h($a))->assertOk()->json('id');
        $this->getJson('/api/v1/social/friends',$this->h($b))
            ->assertJsonCount(1,'requests');
        $this->postJson("/api/v1/social/requests/$req/accept",[],$this->h($b))
            ->assertOk()->assertJsonPath('state','accepted');
        return $code;
    }

    public function test_unique_friend_code_mutual_consent_and_privacy_preserving_presence(): void {
        $a=$this->player('Alpha');$b=$this->player('Beta');
        $this->assertMatchesRegularExpression('/^[0-9]{10}$/',
            $this->getJson('/api/v1/social/me',$this->h($a))
                ->assertOk()->json('friend_id'));
        $code=$this->makeFriends($a,$b);
        $this->assertNotEquals($code,$this->getJson('/api/v1/social/me',$this->h($a))->json('friend_id'));
        $this->assertDatabaseCount('friendships',1);
        $this->postJson('/api/v1/social/presence',[],$this->h($b))->assertOk();
        $this->getJson('/api/v1/social/friends',$this->h($a))
            ->assertJsonPath('friends.0.online',true);
        $this->postJson('/api/v1/social/presence',['invisible'=>true],$this->h($b))
            ->assertJsonPath('online',false);
        $this->postJson('/api/v1/social/presence',[],$this->h($b))
            ->assertJsonPath('invisible',true);
        $this->getJson('/api/v1/social/friends',$this->h($a))
            ->assertJsonPath('friends.0.online',false);
        $this->assertArrayNotHasKey('email',
            $this->getJson('/api/v1/social/friends',$this->h($a))->json('friends.0'));
    }

    public function test_only_friends_can_challenge_and_opponent_must_accept(): void {
        $a=$this->player('Alpha');$b=$this->player('Beta');
        $other=$this->player('Other');
        $this->postJson('/api/v1/social/challenges',[
            'friend_user_id'=>$other['player']['id'],
            'level_id'=>'green_valley_house_001','mode'=>'async'
        ],$this->h($a))->assertForbidden();
        $this->makeFriends($a,$b);
        $id=$this->postJson('/api/v1/social/challenges',[
            'friend_user_id'=>$b['player']['id'],'level_id'=>'green_valley_house_001',
            'mode'=>'live'
        ],$this->h($a))->assertOk()->assertJsonPath('state','pending')->json('id');
        $this->postJson("/api/v1/social/challenges/$id/start",[],$this->h($a))
            ->assertStatus(409);
        $this->postJson("/api/v1/social/challenges/$id/accept",[],$this->h($a))
            ->assertForbidden();
        $this->postJson("/api/v1/social/challenges/$id/accept",[],$this->h($b))
            ->assertOk()->assertJsonPath('state','accepted');
        $one=$this->postJson("/api/v1/social/challenges/$id/start",[],$this->h($a))
            ->assertOk()->json();
        $two=$this->postJson("/api/v1/social/challenges/$id/start",[],$this->h($b))
            ->assertOk()->json();
        $this->assertNotSame($one['id'],$two['id']);
        $this->assertSame($one['revision_id'],$two['revision_id']);
        $this->assertSame($id,$one['challenge_id']);
        $this->assertSame('live',$one['challenge_mode']);
        $this->postJson('/api/v1/ads/requests',[
            'attempt_id'=>$one['id'],'type'=>'hint','platform'=>'android'
        ],$this->h($a))->assertStatus(409);
        $this->postJson('/api/v1/attempts/'.$one['id'].'/assistance',[
            'type'=>'shuffle'
        ],$this->h($a))->assertStatus(409);
        $this->postJson("/api/v1/social/challenges/$id/start",[],$this->h($a))
            ->assertJsonPath('id',$one['id']);
    }

    public function test_challenge_result_is_authoritative_and_never_mints_economy(): void {
        $a=$this->player('Alpha');$b=$this->player('Beta');
        $this->makeFriends($a,$b);
        $id=$this->postJson('/api/v1/social/challenges',[
            'friend_user_id'=>$b['player']['id'],'level_id'=>'green_valley_house_001',
            'mode'=>'async'
        ],$this->h($a))->assertOk()->json('id');
        $this->postJson("/api/v1/social/challenges/$id/accept",[],$this->h($b))->assertOk();
        foreach([$a,$b] as $player) {
            $attempt=$this->postJson("/api/v1/social/challenges/$id/start",[],$this->h($player))
                ->assertOk()->json();
            $snapshot=Json::read(DB::table('attempts')->where('id',$attempt['id'])->value('snapshot'));
            $events=array_map(static fn($p)=>[
                'event_id'=>(string)Str::uuid(),
                'piece_id'=>$p['id'],'anchor'=>$p['snap_anchor_px'],
            ],$snapshot['manifest']['pieces']);
            $complete=$this->postJson('/api/v1/attempts/'.$attempt['id'].'/events',
                ['events'=>$events],$this->h($player))->assertOk()->json();
            $this->assertSame('completed',$complete['state']);
            $this->assertSame($id,$complete['challenge_id']);
            $this->assertEquals(0,$complete['coins_awarded']);
            $this->assertDatabaseMissing('progress',['user_id'=>$player['player']['id'],
                'level_id'=>'green_valley_house_001']);
        }
        $this->getJson("/api/v1/social/challenges/$id",$this->h($a))
            ->assertOk()->assertJsonPath('state','completed');
        $this->assertDatabaseCount('friend_challenge_runs',2);
        $this->assertDatabaseCount('friendships',1);
        $this->assertEquals(0,DB::table('ledger')->where('reference','like','first:%')->count());
    }

    public function test_block_removes_friendship_prevents_new_invites_and_guests_are_denied(): void {
        $a=$this->player('Alpha');$b=$this->player('Beta');
        $this->makeFriends($a,$b);
        $this->postJson('/api/v1/social/friends/'.$b['player']['id'].'/block',
            [],$this->h($a))->assertOk();
        $this->assertDatabaseCount('friendships',0);
        $this->postJson('/api/v1/social/challenges',[
            'friend_user_id'=>$b['player']['id'],'level_id'=>'green_valley_house_001',
            'mode'=>'live'
        ],$this->h($a))->assertForbidden();
        $guest=app(Identity::class)->guest([
            'device_name'=>'Guest','platform'=>'android','device_id'=>(string)Str::uuid()]);
        $this->getJson('/api/v1/social/me',$this->h($guest))->assertForbidden();
    }
    public function test_declined_challenges_disappear_and_do_not_create_winner(): void {
        $a=$this->player('Alpha');$b=$this->player('Beta');
        $this->makeFriends($a,$b);
        $id=$this->postJson('/api/v1/social/challenges',[
            'friend_user_id'=>$b['player']['id'],
            'level_id'=>'green_valley_house_001','mode'=>'live'
        ],$this->h($a))->assertOk()->json('id');
        $this->postJson("/api/v1/social/challenges/$id/decline",[],$this->h($b))
            ->assertOk()->assertJsonPath('state','declined');
        $this->getJson('/api/v1/social/challenges',$this->h($a))
            ->assertJsonCount(0,'challenges');
        $this->getJson('/api/v1/social/challenges',$this->h($b))
            ->assertJsonCount(0,'challenges');
        $this->assertNull(DB::table('friend_challenges')->where('id',$id)->value('winner_id'));
        $this->assertSame(0,DB::table('friend_challenge_runs')
            ->where('challenge_id',$id)->whereNotNull('attempt_id')->count());
    }

    public function test_live_exit_ends_with_a_server_verified_forfeit(): void {
        $a=$this->player('Alpha');$b=$this->player('Beta');
        $this->makeFriends($a,$b);
        $id=$this->postJson('/api/v1/social/challenges',[
            'friend_user_id'=>$b['player']['id'],
            'level_id'=>'green_valley_house_001','mode'=>'live'
        ],$this->h($a))->assertOk()->json('id');
        $this->postJson("/api/v1/social/challenges/$id/accept",[],$this->h($b))
            ->assertOk();
        $this->postJson("/api/v1/social/challenges/$id/start",[],$this->h($a))->assertOk();
        $this->postJson("/api/v1/social/challenges/$id/start",[],$this->h($b))->assertOk();
        $this->postJson("/api/v1/social/challenges/$id/ready",[],$this->h($a))->assertOk()->assertJsonPath('start_at_ms',null);
        $proposal=$this->postJson("/api/v1/social/challenges/$id/ready",[],$this->h($b))->assertOk()->json('start_at_ms');
        $this->postJson("/api/v1/social/challenges/$id/ready",['ack_start_at_ms'=>$proposal],$this->h($a))->assertOk()->assertJsonPath('start_confirmed',false);
        $this->postJson("/api/v1/social/challenges/$id/ready",['ack_start_at_ms'=>$proposal],$this->h($b))->assertOk()->assertJsonPath('start_confirmed',true);
        $this->travelTo(\Carbon\CarbonImmutable::createFromTimestampMs($proposal,'UTC')->addSecond());
        $this->postJson("/api/v1/social/challenges/$id/forfeit",[],$this->h($a))
            ->assertOk()->assertJsonPath('state','completed')
            ->assertJsonPath('finish_reason','forfeit')
            ->assertJsonPath('winner_id',$b['player']['id']);
        $this->postJson("/api/v1/social/challenges/$id/forfeit",[],$this->h($a))
            ->assertStatus(409);
        $this->postJson("/api/v1/social/challenges/$id/start",[],$this->h($b))
            ->assertStatus(409);
        $this->getJson("/api/v1/social/challenges/$id",$this->h($b))
            ->assertJsonPath('participants.0.pieces_placed',0)
            ->assertJsonPath('participants.0.pieces_total',16);
        $this->assertSame(2,DB::table('attempts')->whereIn('id',DB::table('friend_challenge_runs')->where('challenge_id',$id)->pluck('attempt_id'))->where('state','cancelled')->whereNull('active_since')->count());
        $this->assertDatabaseCount('ledger',2); // only starting grants
    }

    private function livePair(): array {
        $a=$this->player('Alpha');$b=$this->player('Beta');
        $this->makeFriends($a,$b);
        $id=$this->postJson('/api/v1/social/challenges',[
            'friend_user_id'=>$b['player']['id'],'level_id'=>'green_valley_house_001','mode'=>'live'
        ],$this->h($a))->assertOk()->json('id');
        $this->getJson('/api/v1/social/live',$this->h($b))->assertOk()->assertJsonPath('challenges.0.id',$id);
        $this->postJson("/api/v1/social/challenges/$id/accept",[],$this->h($b))->assertOk();
        foreach([$a,$b] as $p)$this->getJson('/api/v1/social/live',$this->h($p))->assertOk()
            ->assertJsonPath('challenges.0.id',$id)->assertJsonPath('challenges.0.state','accepted');
        return [$a,$b,$id];
    }

    public function test_ready_barrier_never_starts_until_both_boards_acknowledge_same_epoch(): void {
        [$a,$b,$id]=$this->livePair();
        $other=$this->player('Outside');
        $one=$this->postJson("/api/v1/social/challenges/$id/start",[],$this->h($a))->assertOk()->json();
        $this->getJson("/api/v1/social/challenges/$id/voice",$this->h($other))->assertNotFound();
        $this->postJson("/api/v1/social/challenges/$id/ready",[],$this->h($other))->assertNotFound();
        $this->postJson("/api/v1/social/challenges/$id/ready",[],$this->h($a))->assertOk()
            ->assertJsonPath('start_at_ms',null)->assertJsonPath('start_confirmed',false);
        $this->assertNull(DB::table('attempts')->where('id',$one['id'])->value('active_since'));
        $two=$this->postJson("/api/v1/social/challenges/$id/start",[],$this->h($b))->assertOk()->json();
        $proposal=$this->postJson("/api/v1/social/challenges/$id/ready",[],$this->h($b))->assertOk()->json('start_at_ms');
        $this->assertGreaterThan(now()->getTimestampMs(),$proposal);
        $this->postJson("/api/v1/social/challenges/$id/ready",['ack_start_at_ms'=>$proposal],$this->h($a))
            ->assertOk()->assertJsonPath('start_confirmed',false);
        $this->assertNull(DB::table('attempts')->where('id',$two['id'])->value('active_since'));
        $this->postJson("/api/v1/social/challenges/$id/ready",['ack_start_at_ms'=>$proposal],$this->h($b))
            ->assertOk()->assertJsonPath('start_confirmed',true)->assertJsonPath('start_at_ms',$proposal);
        $starts=DB::table('attempts')->whereIn('id',[$one['id'],$two['id']])->pluck('active_since');
        $this->assertNotNull($starts[0]);
        $this->assertSame($starts[0],$starts[1]);
        $snapshot=Json::read(DB::table('attempts')->where('id',$one['id'])->value('snapshot'));
        $piece=$snapshot['manifest']['pieces'][0];
        $events=['events'=>[['event_id'=>(string)Str::uuid(),'piece_id'=>$piece['id'],'anchor'=>$piece['snap_anchor_px']]]];
        $this->postJson('/api/v1/attempts/'.$one['id'].'/events',$events,$this->h($a))->assertStatus(409);
        $this->travelTo(\Carbon\CarbonImmutable::createFromTimestampMs($proposal,'UTC')->addSecond());
        $this->postJson('/api/v1/attempts/'.$one['id'].'/events',$events,$this->h($a))->assertOk();
    }

    public function test_general_challenge_uses_normal_verified_best_per_stage_without_extra_rewards(): void {
        $a=$this->player('Alpha');$b=$this->player('Beta');
        $this->makeFriends($a,$b);
        $id=$this->postJson('/api/v1/social/challenges',[
            'friend_user_id'=>$b['player']['id'],'mode'=>'general'
        ],$this->h($a))->assertOk()->assertJsonPath('level_id',null)->json('id');
        $this->postJson("/api/v1/social/challenges/$id/accept",[],$this->h($b))->assertOk();
        $this->postJson("/api/v1/social/challenges/$id/start",[],$this->h($a))->assertStatus(409);
        $this->travel(2)->seconds();
        foreach([1,2] as $repeat){
            $attempt=$this->postJson('/api/v1/attempts',['level_id'=>'green_valley_house_001'],$this->h($a))->assertCreated()->json();
            $snapshot=Json::read(DB::table('attempts')->where('id',$attempt['id'])->value('snapshot'));
            $events=array_map(static fn($p)=>['event_id'=>(string)Str::uuid(),'piece_id'=>$p['id'],'anchor'=>$p['snap_anchor_px']],$snapshot['manifest']['pieces']);
            $complete=$this->postJson('/api/v1/attempts/'.$attempt['id'].'/events',['events'=>$events],$this->h($a))->assertOk()->assertJsonPath('state','completed')->json();
        }
        $detail=$this->getJson("/api/v1/social/challenges/$id",$this->h($a))->assertOk()->json();
        $mine=collect($detail['participants'])->first(fn($p)=>(int)$p['player']['player_id']===(int)$a['player']['id']);
        $this->assertSame(1,$mine['stages_completed']);
        $this->assertGreaterThan(0,$mine['score']);
        $this->assertLessThanOrEqual(1500,$mine['score']);
        $this->travel(49)->hours();
        app(\App\Services\FriendsArena::class)->expireGeneralChallenges();
        $this->getJson("/api/v1/social/challenges/$id",$this->h($b))->assertOk()->assertJsonPath('state','completed')->assertJsonPath('winner_id',$a['player']['id']);
        $this->assertSame(1,DB::table('ledger')->where('reference','like','first:%')->count());
    }

    public function test_live_lobby_expires_at_original_invitation_deadline_without_winner(): void {
        [$a,$b,$id]=$this->livePair();
        $this->postJson("/api/v1/social/challenges/$id/start",[],$this->h($a))->assertOk();
        $this->travel(61)->seconds();
        $this->getJson("/api/v1/social/challenges/$id",$this->h($a))
            ->assertOk()->assertJsonPath('state','expired')
            ->assertJsonPath('finish_reason','setup_timeout')->assertJsonPath('winner_id',null);
        $this->postJson("/api/v1/social/challenges/$id/start",[],$this->h($b))->assertStatus(409);
        $this->assertSame(1,DB::table('attempts')->whereIn('id',DB::table('friend_challenge_runs')->where('challenge_id',$id)->pluck('attempt_id'))->where('state','cancelled')->whereNull('active_since')->count());
        $this->assertDatabaseCount('ledger',2);
    }

    public function test_live_lobby_exit_cancels_without_awarding_a_win(): void {
        [$a,$b,$id]=$this->livePair();
        $this->postJson("/api/v1/social/challenges/$id/start",[],$this->h($a))->assertOk();
        $this->postJson("/api/v1/social/challenges/$id/forfeit",[],$this->h($a))->assertOk()
            ->assertJsonPath('state','cancelled')->assertJsonPath('winner_id',null);
        $this->assertDatabaseCount('ledger',2);
    }

    public function test_voice_requires_mutual_consent_and_propagates_mute_privately(): void {
        [$a,$b,$id]=$this->livePair();
        $url="/api/v1/social/challenges/$id/voice";
        $this->postJson($url,['action'=>'mute','muted'=>false],$this->h($a))->assertStatus(409);
        $this->postJson($url,['action'=>'join'],$this->h($a))->assertOk()
            ->assertJsonPath('local_muted',true)->assertJsonPath('peer_joined',false);
        $gen=$this->postJson($url,['action'=>'join'],$this->h($b))->assertOk()
            ->assertJsonPath('peer_joined',true)->json('generation');
        $this->postJson($url,['action'=>'mute','muted'=>false],$this->h($a))->assertOk();
        $this->getJson($url,$this->h($b))->assertOk()->assertJsonPath('peer_muted',false);
        $this->postJson($url,['action'=>'signal','generation'=>$gen,'kind'=>'offer',
            'payload'=>['sdp'=>"v=0\r\nm=video 9 UDP/TLS/RTP/SAVPF 96\r\n"]],$this->h($a))->assertStatus(422);
        $this->postJson($url,['action'=>'signal','generation'=>$gen,'kind'=>'offer',
            'payload'=>['sdp'=>"v=0\r\nm=audio 9 UDP/TLS/RTP/SAVPF 111\r\n"]],$this->h($a))->assertOk();
        $this->getJson($url,$this->h($b))->assertOk()->assertJsonPath('signals.0.kind','offer');
        $this->postJson($url,['action'=>'leave'],$this->h($a))->assertOk();
        $this->getJson($url,$this->h($b))->assertOk()->assertJsonPath('peer_joined',false)
            ->assertJsonCount(0,'signals');
        $this->assertDatabaseCount('friend_challenge_voice_signals',0);
    }

    public function test_unverified_start_abort_is_neutral_inside_bounded_window(): void {
        [$a,$b,$id]=$this->livePair();
        foreach([$a,$b] as $p)$this->postJson("/api/v1/social/challenges/$id/start",[],$this->h($p))->assertOk();
        $this->postJson("/api/v1/social/challenges/$id/ready",[],$this->h($a))->assertOk();
        $epoch=$this->postJson("/api/v1/social/challenges/$id/ready",[],$this->h($b))->assertOk()->json('start_at_ms');
        foreach([$a,$b] as $p)$this->postJson("/api/v1/social/challenges/$id/ready",['ack_start_at_ms'=>$epoch],$this->h($p))->assertOk();
        $this->travelTo(\Carbon\CarbonImmutable::createFromTimestampMs($epoch,'UTC')->addSecond());
        $this->postJson("/api/v1/social/challenges/$id/forfeit",['setup_abort'=>true],$this->h($a))
            ->assertOk()->assertJsonPath('state','cancelled')->assertJsonPath('finish_reason','start_unverified')->assertJsonPath('winner_id',null);
        $this->assertDatabaseCount('ledger',2);
    }
}
