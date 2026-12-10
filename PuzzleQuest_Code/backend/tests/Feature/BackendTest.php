<?php
namespace Tests\Feature;
use App\Services\{Wallet,Identity,LocalSchedule,Notifications};
use App\Support\Json;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{DB,Hash,Http,Cache,Event};
use Illuminate\Support\Str;
use Tests\TestCase;

final class BackendTest extends TestCase {
    use RefreshDatabase;
    protected function setUp(): void {parent::setUp();$this->seed(DatabaseSeeder::class);Http::preventStrayRequests();Http::fake(['api.pwnedpasswords.com/*'=>Http::response(str_repeat('0',35).':0',200)]);}
    private function guest(): array {return $this->postJson('/api/v1/auth/guest',['device_name'=>'Test Android','device_id'=>(string)Str::uuid(),'platform'=>'android'])->assertCreated()->json();}
    private function headers(array $user,?string $key=null): array {return ['Authorization'=>'Bearer '.$user['access_token'],'Idempotency-Key'=>$key??(string)Str::uuid()];}
    private function start(array $u,string $level='green_valley_house_001',bool $offline=false): array {return $this->postJson('/api/v1/attempts',['level_id'=>$level,'offline'=>$offline],$this->headers($u))->assertCreated()->json();}
    private function events(string $attempt): array {$a=DB::table('attempts')->where('id',$attempt)->first();return array_map(fn($p)=>['event_id'=>(string)Str::uuid(),'piece_id'=>$p['id'],'anchor'=>$p['snap_anchor_px']],Json::read($a->snapshot)['manifest']['pieces']);}
    private function complete(array $u,string $id): array {return $this->postJson('/api/v1/attempts/'.$id.'/events',['events'=>$this->events($id)],$this->headers($u))->assertOk()->json();}
    public function test_world_catalog_is_not_cached_across_dashboard_publishes(): void {
        $u=$this->guest();
        $response=$this->getJson('/api/v1/catalog',$this->headers($u))->assertOk();
        $this->assertStringContainsString('no-store',
            $response->headers->get('Cache-Control',''));
    }
    public function test_launch_catalog_uses_only_approved_content(): void {$u=$this->guest();$data=$this->getJson('/api/v1/catalog',$this->headers($u))->assertOk()->json('catalog');$this->assertCount(5,$data['levels']);$this->assertSame([16,16,36,64,100],array_column($data['levels'],'piece_count'));$this->assertSame([120,120,240,240,240],array_column($data['levels'],'level_time_limit_seconds'));$this->assertFalse($data['worlds'][1]['published']);$this->assertFalse($data['levels'][1]['unlocked']);}
    public function test_each_published_world_is_playable_without_progress_in_earlier_worlds(): void {
        $u=$this->guest();$uid=$u['player']['id'];
        // Reuse a *published* test fixture snapshot without changing its files
        // or creating any new content access rule. Each new stage gets its own
        // immutable revision row and the world is explicitly published.
        $source=DB::table('content_revisions')
            ->where('level_id','green_valley_house_001')->first();
        $this->assertNotNull($source);
        $stage=function(string $id,string $world,int $pos,?string $previous)
            use($source): void {
            $revision=(string)Str::uuid();
            DB::table('levels')->insert([
                'id'=>$id,'world_id'=>$world,
                'display_code'=>($world==='snow_land'?'2-':'3-').$pos,
                'position'=>$pos,'title'=>Json::encode(['ar'=>'مرحلة جديدة','en'=>'New Stage']),
                'previous_level_id'=>$previous,'active_revision_id'=>$revision,
                'published'=>true,'created_at'=>now(),'updated_at'=>now(),
            ]);
            DB::table('content_revisions')->insert([
                'id'=>$revision,'level_id'=>$id,'revision'=>'test-'.Str::uuid(),
                'state'=>'published','payload'=>$source->payload,
                'validation'=>Json::encode(['test_fixture'=>true]),
                'published_at'=>now(),'created_at'=>now(),'updated_at'=>now(),
            ]);
        };
        // First stages of Snow and Desert are accessible independently of
        // Green Valley, including an old cross-world pointer on Snow's stage 1.
        $stage('snow_freedom_1','snow_land',1,'green_valley_house_001');
        $stage('snow_freedom_2','snow_land',2,'snow_freedom_1');
        $stage('desert_freedom_1','desert_ruins',1,null);
        DB::table('worlds')->where('id','snow_land')->update(['published'=>true]);
        DB::table('worlds')->where('id','desert_ruins')->update(['published'=>true]);
        DB::table('worlds')->where('id','green_valley')->update(['published'=>false]);
        $catalog=$this->getJson('/api/v1/catalog',$this->headers($u))
            ->assertOk()->json('catalog');
        $byId=collect($catalog['levels'])->keyBy('id');
        $this->assertTrue($byId['snow_freedom_1']['unlocked']);
        $this->assertTrue($byId['desert_freedom_1']['unlocked']);
        $this->assertFalse($byId['snow_freedom_2']['unlocked']);
        $snow=collect($catalog['worlds'])->firstWhere('id','snow_land');
        $this->assertSame('snow_freedom_1',$snow['first_level']['id']);
        $this->postJson('/api/v1/attempts',['level_id'=>'green_valley_house_001'],
            $this->headers($u))->assertForbidden();
        $this->start($u,'snow_freedom_1');
        $this->start($u,'desert_freedom_1');
        $this->postJson('/api/v1/attempts',['level_id'=>'snow_freedom_2'],
            $this->headers($u))->assertForbidden();
        DB::table('progress')->insert([
            'user_id'=>$uid,'level_id'=>'snow_freedom_1','best_stars'=>1,
            'best_elapsed_ms'=>32000,'first_completed_at'=>now(),
            'created_at'=>now(),'updated_at'=>now(),
        ]);
        $this->start($u,'snow_freedom_2');
        // Unpublishing a world still closes its own content, regardless of
        // cached stage readiness or achievements in other worlds.
        DB::table('worlds')->where('id','snow_land')->update(['published'=>false]);
        $this->postJson('/api/v1/attempts',['level_id'=>'snow_freedom_1'],
            $this->headers($u))->assertForbidden();
    }

    public function test_guest_starting_grant_is_recorded_once(): void {$u=$this->guest();$this->assertSame(300,$u['player']['wallet']['coins']);app(Wallet::class)->initial($u['player']['id']);$this->assertSame(300,app(Wallet::class)->balance($u['player']['id'])['coins']);$this->assertDatabaseCount('ledger',1);}
    public function test_purchase_retries_are_idempotent_and_payload_reuse_conflicts(): void {$u=$this->guest();$key=(string)Str::uuid();$headers=$this->headers($u,$key);$this->postJson('/api/v1/shop/purchases',['offer_id'=>'hint_pack'],$headers)->assertOk()->assertJsonPath('wallet.coins',200);$this->postJson('/api/v1/shop/purchases',['offer_id'=>'hint_pack'],$headers)->assertOk()->assertHeader('Idempotency-Replayed','true')->assertJsonPath('wallet.hints',3);$this->postJson('/api/v1/shop/purchases',['offer_id'=>'shuffle_pack'],$headers)->assertConflict();$this->assertSame(200,app(Wallet::class)->balance($u['player']['id'])['coins']);}
    public function test_insufficient_purchase_rolls_back_every_financial_change(): void {$u=$this->guest();$this->postJson('/api/v1/shop/purchases',['offer_id'=>'starter_pack'],$this->headers($u))->assertConflict();$this->assertSame(300,app(Wallet::class)->balance($u['player']['id'])['coins']);$this->assertDatabaseCount('claims',0);$this->assertDatabaseCount('ledger',1);}
    public function test_locked_level_and_cross_player_attempt_are_denied(): void {$u=$this->guest();$other=$this->guest();$this->postJson('/api/v1/attempts',['level_id'=>'level_002_windmill_spring'],$this->headers($u))->assertForbidden();$a=$this->start($u);$this->getJson('/api/v1/attempts/'.$a['id'],$this->headers($other))->assertNotFound();}
    public function test_completion_grants_500_once_and_replay_only_improves_rating(): void {$u=$this->guest();$a=$this->start($u);$result=$this->complete($u,$a['id']);$this->assertSame('completed',$result['state']);$this->assertSame(3,$result['rating']);$this->assertSame(800,$result['wallet']['coins']);$replay=$this->start($u);$this->complete($u,$replay['id']);$this->assertSame(800,app(Wallet::class)->balance($u['player']['id'])['coins']);$this->assertSame(3,(int)DB::table('progress')->where('user_id',$u['player']['id'])->sum('best_stars'));}
    public function test_invalid_snap_does_not_place_or_grant(): void {$u=$this->guest();$a=$this->start($u);$events=$this->events($a['id']);$events[0]['anchor']=[9999,9999];$this->postJson('/api/v1/attempts/'.$a['id'].'/events',['events'=>$events],$this->headers($u))->assertUnprocessable();$this->assertSame([],Json::read(DB::table('attempts')->where('id',$a['id'])->value('placed')));}
    public function test_countdown_expiry_fails_and_pause_does_not_spend_game_time(): void {$u=$this->guest();$a=$this->start($u);$this->travel(10)->seconds();$paused=$this->postJson('/api/v1/attempts/'.$a['id'].'/clock',['action'=>'pause'],$this->headers($u))->assertOk()->json();$this->travel(100)->seconds();$view=$this->getJson('/api/v1/attempts/'.$a['id'],$this->headers($u))->assertOk()->json();$this->assertSame($paused['elapsed_ms'],$view['elapsed_ms']);$this->postJson('/api/v1/attempts/'.$a['id'].'/clock',['action'=>'resume'],$this->headers($u))->assertOk();$this->travel(361)->seconds();$this->postJson('/api/v1/attempts/'.$a['id'].'/events',['events'=>$this->events($a['id'])],$this->headers($u))->assertOk()->assertJsonPath('state','paused')->assertJsonPath('clock_expired',true);$this->assertDatabaseCount('progress',0);}
    public function test_hint_only_counts_when_consumed_and_caps_rating(): void {$u=$this->guest();$a=$this->start($u);$this->postJson('/api/v1/attempts/'.$a['id'].'/assistance',
    ['type'=>'hint','piece_id'=>'piece_000'],$this->headers($u))->assertOk()
    ->assertJsonPath('piece_id','piece_000');$result=$this->complete($u,$a['id']);$this->assertSame(2,$result['rating']);$this->assertSame(1,$result['wallet']['hints']);}
    public function test_hint_requires_selected_unplaced_piece_without_charging_for_invalid_selection(): void {
        $u=$this->guest();$a=$this->start($u);
        $uid=$u['player']['id'];
        $wallet=app(Wallet::class)->balance($uid);
        $endpoint='/api/v1/attempts/'.$a['id'].'/assistance';
        $this->postJson($endpoint,['type'=>'hint'],$this->headers($u))->assertUnprocessable();
        $this->postJson($endpoint,['type'=>'hint','piece_id'=>'foreign_piece'],
            $this->headers($u))->assertUnprocessable();
        $this->assertSame($wallet['hints'],app(Wallet::class)->balance($uid)['hints']);
        $this->assertSame(0,DB::table('attempts')->where('id',$a['id'])->value('hints_used'));
        $piece=Json::read(DB::table('attempts')->where('id',$a['id'])->value('snapshot'))['manifest']['pieces'][5]['id'];
        $this->postJson($endpoint,['type'=>'hint','piece_id'=>$piece],
            $this->headers($u))->assertOk()->assertJsonPath('piece_id',$piece);
        $this->assertSame($wallet['hints']-1,app(Wallet::class)->balance($uid)['hints']);
    }
    public function test_daily_claims_survive_new_sessions_and_cycle_after_seven_days(): void {
        $u=$this->guest();$uid=$u['player']['id'];
        for($day=1;$day<=8;$day++){
            $this->getJson('/api/v1/rewards/daily',$this->headers($u))
                ->assertOk()->assertJsonPath('next_day',$day>7?1:$day)
                ->assertJsonPath('claimed_today',false);
            $r=$this->postJson('/api/v1/rewards/daily/claim',[],
                $this->headers($u))->assertOk();
            $r->assertJsonPath('claimed_day',$day>7?1:$day)
                ->assertJsonPath('total_claims',$day)
                ->assertJsonPath('claimed_today',true);
            $this->getJson('/api/v1/rewards/daily',$this->headers($u))
                ->assertOk()->assertJsonPath('total_claims',$day)
                ->assertJsonPath('claimed_day',$day>7?1:$day)
                ->assertJsonPath('claimed_today',true);
            $this->postJson('/api/v1/rewards/daily/claim',[],
                $this->headers($u))->assertConflict();
            if($day<8)$this->travel(1)->days();
        }
        $this->assertSame(8,DB::table('claims')->where('user_id',$uid)->where('type','daily')->count());
    }
    public function test_shuffle_first_use_is_free_and_requires_paused_attempt(): void {
        $u=$this->guest();
        $a=$this->start($u);
        $endpoint='/api/v1/attempts/'.$a['id'].'/assistance';
        $this->postJson($endpoint,['type'=>'shuffle'], $this->headers($u))->assertConflict();
        $this->postJson('/api/v1/attempts/'.$a['id'].'/clock',
            ['action'=>'pause'],$this->headers($u))->assertOk();
        $this->postJson($endpoint,['type'=>'shuffle','confirm_purchase'=>true],
            $this->headers($u))->assertOk()->assertJsonPath('wallet.coins',300)
              ->assertJsonPath('shuffles_used',1);
        $this->postJson($endpoint,['type'=>'shuffle'],
            $this->headers($u))->assertConflict()->assertJsonPath('error','shuffle_ad_required');
        $this->assertSame(1,DB::table('attempts')->where('id',$a['id'])->value('shuffles_used'));
    }
    public function test_daily_rewards_are_single_claim_utc_and_missing_days_do_not_reset(): void {$u=$this->guest();$this->postJson('/api/v1/rewards/daily/claim',[],$this->headers($u))->assertOk()->assertJsonPath('wallet.coins',350);$this->postJson('/api/v1/rewards/daily/claim',[],$this->headers($u))->assertConflict();$this->travel(3)->days();$this->postJson('/api/v1/rewards/daily/claim',[],$this->headers($u))->assertOk()->assertJsonPath('wallet.coins',425);}
    public function test_village_landmark_requires_puzzle_completion_then_explicit_restoration(): void {
        $dark=(string)Str::uuid();$bright=(string)Str::uuid();
        foreach([$dark,$bright] as $id)DB::table('studio_media')->insert([
            'id'=>$id,'relative_path'=>'studio-media/'.$id.'.png',
            'mime'=>'image/png','width'=>1448,'height'=>1086,'bytes'=>2048,
            'sha256'=>hash('sha256',$id),'created_by'=>1,'created_at'=>now(),
        ]);
        $zone=['id'=>'house_1','level_id'=>'green_valley_house_001','min_stars'=>1,
            'label'=>'البيت','polygon'=>[[.1,.4],[.32,.4],[.32,.7],[.1,.7]]];
        $scene=app(\App\Services\StudioDocuments::class)->create([
            'kind'=>'village_scene','slug'=>'server_restoration_test',
            'world_id'=>'green_valley','position'=>1,
            'title'=>['ar'=>'قرية','en'=>'Village'],
            'payload'=>['mode'=>'restoration_map','background_asset_id'=>null,
                'objects'=>[],'locked_asset_id'=>$dark,'restored_asset_id'=>$bright,
                'zones'=>[$zone]],
        ],1);
        app(\App\Services\StudioDocuments::class)->publish($scene['id'],1,1);
        $u=$this->guest();$other=$this->guest();$uid=$u['player']['id'];
        $url='/api/v1/village/scenes/'.$scene['id'].'/restore';
        $this->getJson('/api/v1/village',$this->headers($u))->assertOk()
            ->assertJsonPath('restoration.'.$scene['id'].'.house_1','locked');
        $this->postJson($url,['zone_id'=>'house_1'],$this->headers($u))
            ->assertUnprocessable();
        $this->postJson($url,['zone_id'=>'missing_zone'],$this->headers($u))
            ->assertUnprocessable();
        $this->assertDatabaseMissing('claims',['user_id'=>$uid,'type'=>'village_restoration']);

        $a=$this->start($u);$this->complete($u,$a['id']);
        $this->getJson('/api/v1/village',$this->headers($u))->assertOk()
            ->assertJsonPath('restoration.'.$scene['id'].'.house_1','ready');
        $before=(int)DB::table('wallets')->where('user_id',$uid)->value('coins');
        $this->postJson($url,['zone_id'=>'house_1'],$this->headers($u))
            ->assertOk()->assertJsonPath('state','restored')
            ->assertJsonPath('already_restored',false);
        $this->postJson($url,['zone_id'=>'house_1'],$this->headers($u))
            ->assertOk()->assertJsonPath('already_restored',true);
        $this->getJson('/api/v1/village',$this->headers($u))->assertOk()
            ->assertJsonPath('restoration.'.$scene['id'].'.house_1','restored');
        $this->getJson('/api/v1/village',$this->headers($other))->assertOk()
            ->assertJsonPath('restoration.'.$scene['id'].'.house_1','locked');
        $this->assertSame($before,(int)DB::table('wallets')
            ->where('user_id',$uid)->value('coins'));
        $this->assertSame(1,DB::table('claims')->where('user_id',$uid)
            ->where('type','village_restoration')->count());
        $this->postJson($url,['zone_id'=>'house_1'])->assertUnauthorized();
    }

    public function test_village_upgrade_uses_confirmed_goal_and_expected_stage(): void {$u=$this->guest();$this->postJson('/api/v1/village/cottage/upgrade',['expected_stage'=>0],$this->headers($u))->assertConflict();$a=$this->start($u);$this->complete($u,$a['id']);$this->postJson('/api/v1/village/cottage/upgrade',['expected_stage'=>0],$this->headers($u))->assertOk()->assertJsonPath('stage',1)->assertJsonPath('wallet.coins',700);$this->postJson('/api/v1/village/cottage/upgrade',['expected_stage'=>0],$this->headers($u))->assertConflict();}
    public function test_paid_preview_does_not_consume_on_open_and_resumes_same_attempt(): void {$u=$this->guest();$a=$this->start($u);$this->postJson('/api/v1/shop/purchases',['offer_id'=>'full_image'],$this->headers($u))->assertOk();$result=$this->postJson('/api/v1/attempts/'.$a['id'].'/preview/activate',[],$this->headers($u))->assertOk()->json();$this->assertSame(30000,$result['remaining_ms']);$this->travel(5)->seconds();$paused=$this->postJson('/api/v1/previews/'.$result['id'].'/lifecycle',['visible_elapsed_ms'=>5000,'action'=>'pause'],$this->headers($u))->assertOk()->json();$this->assertSame(25000,$paused['remaining_ms']);$this->travel(10)->seconds();$this->postJson('/api/v1/attempts/'.$a['id'].'/preview/activate',['entitlement_id'=>$result['id']],$this->headers($u))->assertOk()->assertJsonPath('remaining_ms',25000);$this->assertSame(1,DB::table('attempts')->where('id',$a['id'])->value('full_images_used'));}
    public function test_offline_journal_is_bounded_and_never_enters_weekly_rank(): void {$u=$this->guest();$a=$this->start($u,'green_valley_house_001',true);$this->travel(120)->seconds();$this->postJson('/api/v1/attempts/'.$a['id'].'/offline/sync',['journal'=>$this->events($a['id']),'elapsed_ms'=>100000,'allocations'=>[]],$this->headers($u))->assertOk()->assertJsonPath('rank_verified',false)->assertJsonPath('wallet.coins',800);}
    public function test_unverified_registered_player_has_no_confirmed_rewards(): void {$u=$this->guest();DB::table('users')->where('id',$u['player']['id'])->update(['is_guest'=>false,'email'=>'unverified@example.com']);$this->postJson('/api/v1/rewards/daily/claim',[],$this->headers($u))->assertForbidden();$this->assertSame(300,app(Wallet::class)->balance($u['player']['id'])['coins']);}
    public function test_otp_bad_attempts_persist_and_single_use_success_cannot_replay(): void {$u=$this->guest();$uid=$u['player']['id'];DB::table('users')->where('id',$uid)->update(['is_guest'=>false,'email'=>'test@example.com']);$code=null;Event::listen(\Illuminate\Mail\Events\MessageSending::class,function($event)use(&$code){preg_match('/code: (\d{6})/',$event->message->getTextBody(),$matches);$code=$matches[1]??null;});$challenge=app(Identity::class)->issueOtp('test@example.com','email_verification');$this->assertNotNull($code);$wrong=$code==='111111'?'222222':'111111';for($i=0;$i<4;$i++)$this->postJson('/api/v1/auth/otp/verify',['challenge_id'=>$challenge['challenge_id'],'purpose'=>'email_verification','code'=>$wrong])->assertUnprocessable();$this->assertSame(4,DB::table('otp_challenges')->where('id',$challenge['challenge_id'])->value('attempts'));$this->postJson('/api/v1/auth/otp/verify',['challenge_id'=>$challenge['challenge_id'],'purpose'=>'email_verification','code'=>$code])->assertOk();$this->postJson('/api/v1/auth/otp/verify',['challenge_id'=>$challenge['challenge_id'],'purpose'=>'email_verification','code'=>$code])->assertUnprocessable();}
    public function test_deleted_or_revoked_token_cannot_access_any_player_data(): void {$u=$this->guest();$this->postJson('/api/v1/auth/logout',[],$this->headers($u))->assertOk();$this->getJson('/api/v1/me',$this->headers($u))->assertUnauthorized();}
    public function test_dst_fold_and_gap_have_deterministic_utc_conversion(): void {$this->assertSame('2026-11-01 05:30',LocalSchedule::utc('2026-11-01 01:30','America/New_York')->format('Y-m-d H:i'));$this->assertSame('2026-03-08 07:00',LocalSchedule::utc('2026-03-08 02:30','America/New_York')->format('Y-m-d H:i'));$this->assertSame('2026-11-25 15:00',LocalSchedule::utc('2026-11-25 18:00','Asia/Kuwait')->format('Y-m-d H:i'));}
    private function enableRewardedAdsForTests(): void {
        app(\App\Services\Settings::class)->set('legal_approved',true);
        app(\App\Services\Settings::class)->set('ad_monetization',[
            'production_live'=>false,'banner_enabled'=>false,
            'interstitial_enabled'=>false,'rewarded_enabled'=>true,
            'units'=>['android_rewarded'=>'ca-app-pub-3218037275900725/0123456789'],
        ]);
        app(\App\Services\AdConfiguration::class)->setProductionLive(true);
    }
    public function test_ssv_requires_real_signature_and_duplicate_callback_never_grants_twice(): void {$u=$this->guest();$a=$this->start($u);$this->enableRewardedAdsForTests();$request=$this->postJson('/api/v1/ads/requests',['attempt_id'=>$a['id'],'type'=>'hint'],$this->headers($u))->assertCreated()->json();$key=openssl_pkey_new(['config'=>__DIR__.'/../Fixtures/openssl.cnf','private_key_type'=>OPENSSL_KEYTYPE_EC,'curve_name'=>'prime256v1']);$public=openssl_pkey_get_details($key)['key'];Cache::put('admob:ssv:keys',[['keyId'=>7,'pem'=>$public]],3600);$query=http_build_query(['ad_network'=>'1','ad_unit'=>'ca-app-pub-3218037275900725/0123456789','custom_data'=>$request['reward_request_id'],'reward_amount'=>'1','reward_item'=>'hint','timestamp'=>(string)(now()->timestamp*1000),'transaction_id'=>'transaction-1','user_id'=>(string)$u['player']['id']],'','&',PHP_QUERY_RFC3986);openssl_sign($query,$signature,$key,OPENSSL_ALGO_SHA256);$url='/api/v1/ads/ssv?'.$query.'&signature='.rtrim(strtr(base64_encode($signature),'+/','-_'),'=').'&key_id=7';$this->getJson($url)->assertOk();$this->getJson($url)->assertOk()->assertJsonPath('duplicate',true);$this->assertSame(3,app(Wallet::class)->balance($u['player']['id'])['hints']);$this->getJson(str_replace('reward_amount=1','reward_amount=2',$url))->assertBadRequest();}

    public function test_signed_admob_reward_metadata_can_differ_from_internal_reward_type(): void {
        $u=$this->guest();
        $a=$this->start($u);
        $this->enableRewardedAdsForTests();
        $id=$this->postJson('/api/v1/ads/requests',
            ['attempt_id'=>$a['id'],'type'=>'hint'],$this->headers($u))
            ->assertCreated()->json('reward_request_id');
        $key=openssl_pkey_new(['config'=>__DIR__.'/../Fixtures/openssl.cnf',
            'private_key_type'=>OPENSSL_KEYTYPE_EC,'curve_name'=>'prime256v1']);
        $public=openssl_pkey_get_details($key)['key'];
        Cache::put('admob:ssv:keys',[['keyId'=>31,'pem'=>$public]],3600);
        $signedUrl=function(string $amount,string $item,string $tx) use($key,$u,$id): string {
            $query=http_build_query([
                'ad_network'=>'1','ad_unit'=>'ca-app-pub-3218037275900725/0123456789',
                'custom_data'=>$id,'reward_amount'=>$amount,'reward_item'=>$item,
                'timestamp'=>(string)(now()->timestamp*1000),
                'transaction_id'=>$tx,'user_id'=>(string)$u['player']['id'],
            ],'','&',PHP_QUERY_RFC3986);
            openssl_sign($query,$signature,$key,OPENSSL_ALGO_SHA256);
            return '/api/v1/ads/ssv?'.$query.'&signature='.
                rtrim(strtr(base64_encode($signature),'+/','-_'),'=').'&key_id=31';
        };
        // Even an authentically signed callback with bad nonpositive reward
        // metadata must never mint anything.
        $this->getJson($signedUrl('0','Coins','metadata-zero'))->assertBadRequest();
        $this->getJson($signedUrl('5','','metadata-blank'))->assertBadRequest();
        $this->assertSame('pending',DB::table('reward_requests')->where('id',$id)->value('state'));
        // AdMob sets reward_amount and reward_item from its own unit settings:
        // these do not have to match our fixed "1" or internal "hint" names.
        $url=$signedUrl('5','Coins','metadata-valid');
        $this->getJson($url)->assertOk()->assertJsonPath('accepted',true);
        $this->getJson($url)->assertOk()->assertJsonPath('duplicate',true);
        $this->assertSame(3,app(Wallet::class)->balance($u['player']['id'])['hints']);
        $this->assertSame(1,DB::table('reward_requests')->where('id',$id)
            ->where('state','granted')->count());
    }
    public function test_bonus_coins_requires_first_completion_and_signed_ssv_once(): void {
        $u=$this->guest();$uid=$u['player']['id'];$a=$this->start($u);
        $this->enableRewardedAdsForTests();
        $this->postJson('/api/v1/ads/requests',['attempt_id'=>$a['id'],'type'=>'bonus_coins'],$this->headers($u))->assertStatus(409);
        $completed=$this->complete($u,$a['id']);
        $this->assertSame(500,$completed['coins_awarded']);
        $this->assertFalse($completed['bonus_coins_claimed']);
        $request=$this->postJson('/api/v1/ads/requests',['attempt_id'=>$a['id'],'type'=>'bonus_coins'],$this->headers($u))->assertCreated()->json();
        $this->postJson('/api/v1/ads/requests',['attempt_id'=>$a['id'],'type'=>'bonus_coins'],$this->headers($u))->assertCreated()->assertJsonPath('reward_request_id',$request['reward_request_id'])->assertJsonPath('reused',true);
        $key=openssl_pkey_new(['config'=>__DIR__.'/../Fixtures/openssl.cnf','private_key_type'=>OPENSSL_KEYTYPE_EC,'curve_name'=>'prime256v1']);
        $public=openssl_pkey_get_details($key)['key'];
        Cache::put('admob:ssv:keys',[['keyId'=>17,'pem'=>$public]],3600);
        $query=http_build_query(['ad_network'=>'1','ad_unit'=>'ca-app-pub-3218037275900725/0123456789',
            'custom_data'=>$request['reward_request_id'],'reward_amount'=>'1',
            'reward_item'=>'puzzle_reward','timestamp'=>(string)(now()->timestamp*1000),
            'transaction_id'=>'bonus-verified-transaction-1','user_id'=>(string)$uid],
            '','&',PHP_QUERY_RFC3986);
        openssl_sign($query,$signature,$key,OPENSSL_ALGO_SHA256);
        $url='/api/v1/ads/ssv?'.$query.'&signature='.rtrim(strtr(base64_encode($signature),'+/','-_'),'=').'&key_id=17';
        $this->getJson($url)->assertOk();
        $this->getJson($url)->assertOk()->assertJsonPath('duplicate',true);
        $this->assertSame(1300,app(Wallet::class)->balance($uid)['coins']);
        $this->assertSame(1,DB::table('reward_requests')->where('attempt_id',$a['id'])->where('type','bonus_coins')->where('state','granted')->count());
        $this->assertTrue($this->getJson('/api/v1/attempts/'.$a['id'],$this->headers($u))->assertOk()->json('bonus_coins_claimed'));
    }
    public function test_private_profiles_and_guests_are_not_in_weekly_global(): void {$u=$this->guest();$a=$this->start($u);$this->complete($u,$a['id']);$this->getJson('/api/v1/leaderboard/weekly',$this->headers($u))->assertOk()->assertJsonCount(0,'rows');DB::table('users')->where('id',$u['player']['id'])->update(['is_guest'=>false,'email_verified_at'=>now(),'visibility'=>'public']);$this->getJson('/api/v1/leaderboard/weekly',$this->headers($u))->assertOk()->assertJsonCount(1,'rows');$this->getJson('/api/v1/leaderboard/all-time',$this->headers($u))->assertNotFound();}
}
