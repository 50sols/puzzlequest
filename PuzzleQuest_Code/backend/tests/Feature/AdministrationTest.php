<?php
namespace Tests\Feature;
use Tests\TestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{DB,Hash,Storage,Crypt,Http,Event,Cache};
use Illuminate\Support\Str;
use App\Services\{Settings,Wallet,Identity,SafeZip,Updates,Backups,Notifications};
use App\Support\Json;
use Database\Seeders\DatabaseSeeder;
final class AdministrationTest extends TestCase {
    use RefreshDatabase;
    protected function setUp(): void {parent::setUp();$this->seed(DatabaseSeeder::class);Http::preventStrayRequests();Storage::fake('local');}
    private function admin(string $role='owner'): int {return DB::table('admins')->insertGetId(['name'=>'Test admin','email'=>Str::uuid().'@example.com','password'=>Hash::make('Strong-owner-password-9182'),'role'=>$role,'created_at'=>now(),'updated_at'=>now()]);}
    private function player(): array {return app(Identity::class)->guest(['device_name'=>'Test','platform'=>'android','device_id'=>(string)Str::uuid()]);}
    private function auth(array $p): array {return ['Authorization'=>'Bearer '.$p['access_token'],'Idempotency-Key'=>(string)Str::uuid()];}
    private function zip(array $files): string {$path=Storage::disk('local')->path(Str::uuid().'.zip');$zip=new \ZipArchive();$zip->open($path,\ZipArchive::CREATE);foreach($files as$name=>$body)$zip->addFromString($name,$body);$zip->close();return $path;}
    public function test_targeted_push_is_owner_only_and_requires_consent_and_provider_acceptance(): void {
        $user=$this->player();$uid=$user['player']['id'];
        $payload=['user_id'=>$uid,'title'=>'إشعار تجريبي','body'=>'تجربة الرسالة','confirmed'=>1];
        $this->withSession(['admin_id'=>$this->admin('content'),'admin_reauth_at'=>time()])
            ->post('/admin/push-test',$payload)->assertForbidden();
        $this->withSession(['admin_id'=>$this->admin('owner'),'admin_reauth_at'=>time()])
            ->post('/admin/push-test',$payload)->assertRedirect('/admin/module/12')->assertSessionHasErrors('push');
        DB::table('users')->where('id',$uid)->update([
            'is_guest'=>false,'status'=>'active','email_verified_at'=>now(),
            'preferences'=>Json::encode(['push'=>true]),
        ]);
        DB::table('push_devices')->insert([
            'id'=>(string)Str::uuid(),'user_id'=>$uid,
            'api_token_id'=>DB::table('api_tokens')->where('user_id',$uid)->value('id'),
            'token'=>Crypt::encryptString('encrypted-test-token'),'token_hash'=>hash('sha256',Str::uuid()),
            'platform'=>'android','permission'=>true,'active'=>true,
            'created_at'=>now(),'updated_at'=>now(),
        ]);
        // Fcm is final. Test the real service against mocked HTTP endpoints,
        // with a temporary RSA test key generated during the test only.
        $rsa=openssl_pkey_new(['private_key_bits'=>2048,'private_key_type'=>OPENSSL_KEYTYPE_RSA]);
        $this->assertNotFalse($rsa);
        openssl_pkey_export($rsa,$privateKey);
        app(Settings::class)->set('firebase_credentials',[
            'project_id'=>config('puzzlequest.firebase_project'),
            'client_email'=>'test-fixture@example.test',
            'private_key'=>$privateKey,
        ],true);
        Http::fake([
            'https://oauth2.googleapis.com/token'=>Http::response(['access_token'=>'test-oauth-token'],200),
            'https://fcm.googleapis.com/v1/projects/*/messages:send'=>
                Http::response(['name'=>'projects/test/messages/1'],200),
        ]);
        $this->post('/admin/push-test',$payload)->assertRedirect('/admin/module/12')->assertSessionHas('success');
        Http::assertSentCount(2);
        Http::assertSent(fn($request)=>str_contains($request->url(),'/messages:send')
            &&($request['message']['token']??'')==='encrypted-test-token'
            &&($request['message']['data']['test']??'')==='1');
        $this->assertSame(1,DB::table('inbox')->where('user_id',$uid)->where('category','system')
            ->where('logical_id','like','admin-push-test:%')->count());
        $this->get('/admin/module/11')->assertOk()->assertSee('release-history');
    }

    public function test_all_thirteen_admin_modules_and_eight_setting_views_render(): void {$id=$this->admin();$this->withSession(['admin_id'=>$id,'admin_reauth_at'=>time()]);for($module=1;$module<=13;$module++)$this->get('/admin/module/'.$module)->assertOk()->assertSee('PuzzleQuest');foreach(['general','android','ios','push','security','privacy','hosting','google']as$tab)$this->get('/admin/module/13?tab='.$tab)->assertOk();}
    public function test_player_admin_cursor_pagination_preserves_search_and_access(): void {
        for($i=0;$i<=50;$i++){
            $uid=$this->player()['player']['id'];
            DB::table('users')->where('id',$uid)->update(['name'=>sprintf('PageMarker-%03d',$i)]);
        }
        $this->withSession(['admin_id'=>$this->admin(),'admin_reauth_at'=>time()]);
        $page=$this->get('/admin/module/6?q=PageMarker&lang=en')->assertOk()
            ->assertSee('PageMarker-050')->assertDontSee('PageMarker-000')->assertSee('Next');
        $data=$page->viewData('data');
        $this->assertCount(50,$data['records']);
        $next=$data['records']->nextPageUrl();
        $this->assertNotNull($next);
        $this->get($next)->assertOk()->assertSee('PageMarker-000')->assertDontSee('PageMarker-050')->assertSee('Previous');
        $this->withSession(['admin_id'=>$this->admin('content')])->get($next)->assertForbidden();
    }
    public function test_provider_probe_is_owner_only_and_unknown_outside_cpanel_layout(): void {
        $this->assertNotSame('puzzlequest_app',basename(base_path()));
        $url='/admin/performance-center/capacity';$payload=['kind'=>'provider_snapshot','confirm'=>1];
        $this->withSession(['admin_id'=>$this->admin('content'),'admin_reauth_at'=>time()])->post($url,$payload)->assertForbidden();
        $this->withSession(['admin_id'=>$this->admin(),'admin_reauth_at'=>time()-700])->post($url,$payload)->assertSessionHasErrors('reauth');
        $this->assertDatabaseMissing('settings',['key'=>'hosting_provider_snapshot']);
        $this->withSession(['admin_reauth_at'=>time()])->post($url,$payload)->assertSessionHasErrors('resource');
        $snapshot=app(Settings::class)->get('hosting_provider_snapshot');
        $this->assertSame('unavailable',$snapshot['status']);
        $this->assertNull($snapshot['lve']);$this->assertNull($snapshot['quota']);
        $this->assertDatabaseMissing('settings',['key'=>'capacity_test_baseline']);
        $this->get($url.'?lang=en')->assertOk()->assertSee('Unavailable; use manual observation');
    }
    public function test_hosting_resource_snapshot_requires_owner_reauth_and_preserves_unknown_values(): void {
        $url='/admin/performance-center/capacity';
        $payload=['kind'=>'resource_snapshot','source'=>'cpanel','age_minutes'=>5,'cpu_used'=>0,'cpu_limit'=>200,'confirm'=>1];
        $this->withSession(['admin_id'=>$this->admin('content'),'admin_reauth_at'=>time()])->post($url,$payload)->assertForbidden();
        $this->withSession(['admin_id'=>$this->admin(),'admin_reauth_at'=>time()-700])->post($url,$payload)->assertSessionHasErrors('reauth');
        $this->assertDatabaseMissing('settings',['key'=>'hosting_resource_snapshot']);
        $this->withSession(['admin_reauth_at'=>time()])->post($url,$payload)->assertSessionHas('success');
        $snapshot=app(Settings::class)->get('hosting_resource_snapshot');
        $this->assertEquals(0,$snapshot['values']['cpu_used']);
        $this->assertArrayNotHasKey('ram_used',$snapshot['values']);
        $this->assertDatabaseMissing('settings',['key'=>'capacity_test_baseline']);
        $this->get($url.'?lang=en')->assertOk()->assertSee('Recent manual observation');
        $this->get($url.'?lang=ar')->assertOk()->assertSee('قياس يدوي حديث');
    }
    public function test_admin_history_lists_are_bounded_without_hiding_older_records(): void {
        $this->withSession(['admin_id'=>$this->admin(),'admin_reauth_at'=>time()]);
        foreach([3,4,7,8,9,10,12,14] as $module){
            $response=$this->get('/admin/module/'.$module)->assertOk();
            $this->assertInstanceOf(\Illuminate\Pagination\Paginator::class,$response->viewData('data')['records']);
            $this->assertLessThanOrEqual(50,count($response->viewData('data')['records']));
        }
    }
    public function test_admin_login_and_unauthorized_roles_are_enforced(): void {$id=$this->admin('content');$this->get('/admin')->assertRedirect('/admin/login');$this->post('/admin/login',['email'=>DB::table('admins')->where('id',$id)->value('email'),'password'=>'Strong-owner-password-9182'])->assertRedirect('/admin');$this->get('/admin/module/3')->assertOk();$this->get('/admin/module/11')->assertForbidden();$this->post('/admin/module/4',['action'=>'offer_price','id'=>'hint_pack','price'=>1])->assertForbidden();}
    public function test_expired_admin_reauthentication_prevents_sensitive_mutation(): void {$id=$this->admin();$this->withSession(['admin_id'=>$id,'admin_reauth_at'=>time()-700])->post('/admin/module/9',['action'=>'ad_units','units'=>'123'])->assertSessionHasErrors('reauth');$this->assertDatabaseMissing('settings',['key'=>'ad_units']);}
    public function test_secret_settings_are_encrypted_and_never_rendered(): void {$secret='never-render-this-real-looking-test-secret';app(Settings::class)->set('smtp',['host'=>'mail.example.com','password'=>$secret],true);$stored=DB::table('settings')->where('key','smtp')->value('value');$this->assertStringNotContainsString($secret,$stored);$this->assertSame($secret,app(Settings::class)->get('smtp')['password']);$this->withSession(['admin_id'=>$this->admin(),'admin_reauth_at'=>time()])->get('/admin/module/13')->assertOk()->assertDontSee($secret);}
    public function test_legal_pages_stay_unpublished_until_actual_approved_text_exists(): void {$this->get('/privacy')->assertStatus(503);$this->withSession(['admin_id'=>$this->admin(),'admin_reauth_at'=>time()])->post('/admin/module/13',['action'=>'settings','kind'=>'legal_gate','reviewed'=>1])->assertSessionHasErrors();$this->assertDatabaseMissing('settings',['key'=>'legal_approved']);}
    public function test_zip_slip_is_rejected_before_any_file_extraction(): void {$archive=$this->zip(['../escaped.txt'=>'not allowed']);$this->expectException(\RuntimeException::class);app(SafeZip::class)->extract($archive,Storage::disk('local')->path('stage'));}
    public function test_updater_rejects_wrong_upgrade_path_and_reports_required_php(): void {
        $pair=sodium_crypto_sign_keypair();
        $secret=sodium_crypto_sign_secretkey($pair);
        config(['puzzlequest.release_public_key'=>base64_encode(sodium_crypto_sign_publickey($pair))]);
        $installed=app(Updates::class)->version();
        $php="<?php\nreturn true;\n";
        $file='app/UpdateProbe.php';
        $makeArchive=function(array $overrides)use($installed,$php,$file,$secret): string {
            $data=array_merge([
                'deployment_layout'=>'cpanel_fixed_subdomain_v1',
                'version'=>'9.0.0',
                'from_version'=>$installed,
                'php_min'=>'8.3.0',
                'files'=>[$file=>hash('sha256',$php)],
            ],$overrides);
            $manifest=Json::encode($data);
            return $this->zip([
                'release.json'=>$manifest,
                'release.sig'=>base64_encode(sodium_crypto_sign_detached($manifest,$secret)),
                'payload/'.$file=>$php,
            ]);
        };
        try {
            app(Updates::class)->verify($makeArchive(['from_version'=>'0.0.1']));
            $this->fail('Updater accepted a package for a different installed version');
        }catch(\RuntimeException $e){
            $this->assertStringContainsString('requires installed version 0.0.1',$e->getMessage());
        }
        try {
            app(Updates::class)->verify($makeArchive(['version'=>$installed]));
            $this->fail('Updater accepted a same-version reinstall');
        }catch(\RuntimeException $e){
            $this->assertStringContainsString('must be newer',$e->getMessage());
        }
        try {
            app(Updates::class)->verify($makeArchive(['php_min'=>'99.0.0']));
            $this->fail('Updater accepted unsupported PHP runtime');
        }catch(\RuntimeException $e){
            $this->assertStringContainsString('requires PHP 99.0.0',$e->getMessage());
        }
    }

    public function test_maintenance_recovery_endpoint_refuses_non_owner_and_missing_checkpoint(): void {
        $id=(string)Str::uuid();$owner=$this->admin();$other=$this->admin('support');
        $payload=['id'=>$id,'action'=>'cancel_pre_apply','password'=>'Strong-owner-password-9182','confirm'=>1];
        $this->withSession(['admin_id'=>$other])->post('/admin/system-update-recovery',$payload)->assertForbidden();
        $this->withSession(['admin_id'=>$owner])->post('/admin/system-update-recovery',array_replace($payload,['password'=>'incorrect']))->assertRedirect('/admin/system-update-status')->assertSessionHasErrors('recovery');
        $this->post('/admin/system-update-recovery',$payload)->assertRedirect('/admin/system-update-status')->assertSessionHasErrors('recovery');
    }
    public function test_uncertain_migration_backup_is_owner_only_password_confirmed_and_digest_checked(): void {
        $disk=Storage::disk('local');$id=(string)Str::uuid();$owner=$this->admin();$other=$this->admin('support');
        $name=now()->format('Ymd-His').'-'.Str::uuid().'.pqb';$relative='backups/'.$name;
        $disk->put('ci-plain-backup.txt','private recovery fixture');
        $disk->makeDirectory('backups');
        app(Backups::class)->encrypt($disk->path('ci-plain-backup.txt'),$disk->path($relative));
        $digest=hash_file('sha256',$disk->path($relative));$archiveHash=hash('sha256','signed test archive');
        $updates=app(Updates::class);$version=$updates->version();
        DB::table('system_releases')->insert(['id'=>$id,'version'=>'99.0.0','state'=>'installing','archive_path'=>'release-zips/'.$id.'.zip','sha256'=>$archiveHash,'backup_path'=>$relative,'created_at'=>now(),'updated_at'=>now()]);
        $journal=storage_path('framework/pq-update-'.$id.'.json');
        \Illuminate\Support\Facades\Artisan::call('down',['--retry'=>60]);
        try{
            $fingerprint=(new \ReflectionMethod(Updates::class,'maintenanceFingerprint'))->invoke($updates);
            $this->assertNotNull($fingerprint);
            file_put_contents($journal,Json::encode(['protocol'=>2,'from'=>$version,'target'=>'99.0.0','archive_sha256'=>$archiveHash,'phase'=>'migrating','maintenance'=>$fingerprint,'resume_requested'=>false,'backup_path'=>$relative,'backup_sha256'=>$digest]));
            $payload=['password'=>'Strong-owner-password-9182','confirm'=>1];
            $route='/admin/system-update-backup/'.$id;
            $this->withSession(['admin_id'=>$other])->post($route,$payload)->assertForbidden();
            $this->withSession(['admin_id'=>$owner])->get('/admin/system-update-status')->assertOk()->assertSee('migrating')->assertSee($digest)->assertSee($name);
            $this->post($route,array_replace($payload,['password'=>'incorrect']))->assertRedirect('/admin/system-update-status')->assertSessionHasErrors('recovery');
            $this->post('/admin/system-update-backup/'.Str::uuid(),$payload)->assertRedirect('/admin/system-update-status')->assertSessionHasErrors('recovery');
            // Check the service independently so that a validation failure is
            // not obscured by the controller's safe redirect.
            $this->assertSame(['path'=>$relative,'sha256'=>$digest],$updates->recoveryBackup($id));
            $this->post($route,$payload)->assertOk()->assertDownload($name)->assertHeader('Content-Type','application/octet-stream');
            $this->assertDatabaseHas('audits',['admin_id'=>$owner,'action'=>'update.recovery_backup_download','subject'=>$id]);
            $lock=fopen(storage_path('framework/update-operation.lock'),'c+');
            $this->assertTrue(flock($lock,LOCK_EX|LOCK_NB));
            try{$this->post($route,$payload)->assertRedirect('/admin/system-update-status')->assertSessionHasErrors('recovery');}
            finally{flock($lock,LOCK_UN);fclose($lock);}
            // Preserve the production password throttle: use the next minute
            // for the sixth attempt, rather than disabling it in this test.
            $this->travel(61)->seconds();
            file_put_contents($disk->path($relative),'changed');
            $this->post($route,$payload)->assertRedirect('/admin/system-update-status')->assertSessionHasErrors('recovery');
            $this->assertSame([], $updates->recoveryOptions());
            $this->assertTrue(app()->isDownForMaintenance());
            $this->assertSame($version,$updates->version());
        }finally{
            @unlink($journal);
            \Illuminate\Support\Facades\Artisan::call('up');
        }
    }
    public function test_rejected_release_does_not_leave_private_stage_or_archive(): void {
        $pair=sodium_crypto_sign_keypair();
        config(['puzzlequest.release_public_key'=>base64_encode(sodium_crypto_sign_publickey($pair))]);
        $bytes=Json::encode(['deployment_layout'=>'cpanel_fixed_subdomain_v1','version'=>'99.0.0','from_version'=>app(Updates::class)->version(),'php_min'=>'8.3.0','files'=>['resources/ci.txt'=>hash('sha256','expected')]]);
        $signed=$this->zip(['release.json'=>$bytes,'release.sig'=>base64_encode(sodium_crypto_sign_detached($bytes,sodium_crypto_sign_secretkey($pair))),'payload/resources/ci.txt'=>'tampered']);
        $unsigned=$this->zip(['release.json'=>$bytes,'release.sig'=>'not signed','payload/resources/ci.txt'=>'expected']);
        foreach([$signed,$unsigned]as$archive){
            try{app(Updates::class)->verify($archive);$this->fail('Rejected release accepted');}catch(\RuntimeException $e){}
            $this->assertSame([],Storage::disk('local')->allFiles('updates'));
            $this->assertSame([],Storage::disk('local')->allFiles('release-zips'));
            $this->assertDatabaseMissing('system_releases',['version'=>'99.0.0']);
        }
    }
    public function test_signed_release_is_verified_and_env_payload_is_rejected(): void {$pair=sodium_crypto_sign_keypair();$secret=sodium_crypto_sign_secretkey($pair);config(['puzzlequest.release_public_key'=>base64_encode(sodium_crypto_sign_publickey($pair))]);$php="<?php\nreturn true;\n";$manifest=Json::encode(['deployment_layout'=>'cpanel_fixed_subdomain_v1','version'=>'1.1.1','from_version'=>app(Updates::class)->version(),'php_min'=>'8.3.0','files'=>['app/UpdateProbe.php'=>hash('sha256',$php)]]);$archive=$this->zip(['release.json'=>$manifest,'release.sig'=>base64_encode(sodium_crypto_sign_detached($manifest,$secret)),'payload/app/UpdateProbe.php'=>$php]);$verified=app(Updates::class)->verify($archive);$this->assertSame('verified',$verified['state']);$bad=Json::encode(['version'=>'1.1.1','from_version'=>app(Updates::class)->version(),'php_min'=>'8.3.0','files'=>['.env'=>hash('sha256','not allowed')]]);$badArchive=$this->zip(['release.json'=>$bad,'release.sig'=>base64_encode(sodium_crypto_sign_detached($bad,$secret)),'payload/.env'=>'not allowed']);$this->expectException(\RuntimeException::class);app(Updates::class)->verify($badArchive);}
    public function test_abandoned_backup_cleanup_is_explicit_age_bound_and_never_deletes_published_archives(): void {
        $disk=Storage::disk('local');$prefix='20260101-000000-'.Str::uuid();
        $old=$prefix.'.zip.part.users.jsonl';$recent=$prefix.'.pqb.part';$published=$prefix.'.pqb';
        foreach([$old,$recent,$published]as $name)$disk->put('backups/'.$name,'fixture');
        touch($disk->path('backups/'.$old),time()-90000);
        $backup=app(Backups::class);$plan=$backup->retentionInventory();
        $this->assertSame(2,count($plan['partial_entries']));
        foreach([$recent,$published,'../'.$old]as $name){
            try{$backup->prunePartialReviewed($name);$this->fail('Protected file removed');}catch(\RuntimeException $e){}
        }
        $owner=$this->admin();$support=$this->admin('support');
        $payload=['action'=>'backup_prune_partial','name'=>$old,'confirm'=>1];
        $this->withSession(['admin_id'=>$support,'admin_reauth_at'=>time()])->post('/admin/module/11',$payload)->assertForbidden();
        $disk->assertExists('backups/'.$old);
        $this->withSession(['admin_id'=>$owner,'admin_reauth_at'=>time()])->post('/admin/module/11',$payload)->assertRedirect();
        $disk->assertMissing('backups/'.$old);
        $disk->assertExists('backups/'.$recent);$disk->assertExists('backups/'.$published);
    }
    public function test_encrypted_backup_roundtrip_and_tamper_rejection(): void {$in=Storage::disk('local')->path('plain.txt');$encrypted=Storage::disk('local')->path('backup.pqb');$out=Storage::disk('local')->path('restored.txt');file_put_contents($in,str_repeat('private sample data',80000));$backups=app(Backups::class);$backups->encrypt($in,$encrypted);$backups->decrypt($encrypted,$out);$this->assertSame(hash_file('sha256',$in),hash_file('sha256',$out));$bytes=file_get_contents($encrypted);$bytes[100]=chr(ord($bytes[100])^1);file_put_contents($encrypted,$bytes);$this->expectException(\RuntimeException::class);$backups->decrypt($encrypted,Storage::disk('local')->path('tampered.txt'));}
    public function test_read_all_never_marks_a_message_arriving_after_snapshot_even_same_second(): void {$p=$this->player();$service=app(Notifications::class);$uid=$p['player']['id'];$service->inbox($uid,'old','system',['ar'=>'قديم','en'=>'Old'],['ar'=>'رسالة','en'=>'Message'],['screen'=>'inbox']);$snapshot=$this->getJson('/api/v1/inbox',$this->auth($p))->assertOk()->json('read_all_snapshot_id');$service->inbox($uid,'new','system',['ar'=>'جديد','en'=>'New'],['ar'=>'رسالة','en'=>'Message'],['screen'=>'inbox']);$this->postJson('/api/v1/inbox/read-all',['snapshot_id'=>$snapshot],$this->auth($p))->assertOk()->assertJsonPath('marked_read',1);$this->assertNull(DB::table('inbox')->where('logical_id','new')->value('read_at'));}
    public function test_export_contains_no_passwords_tokens_or_otp(): void {$p=$this->player();DB::table('users')->where('id',$p['player']['id'])->update(['is_guest'=>false,'email'=>'export@example.com','email_verified_at'=>now()]);$id=(string)Str::uuid();DB::table('exports')->insert(['id'=>$id,'user_id'=>$p['player']['id'],'created_at'=>now(),'updated_at'=>now()]);(new \App\Jobs\BuildExport($id))->handle();$e=DB::table('exports')->where('id',$id)->first();$zip=new \ZipArchive();$zip->open(Storage::disk('local')->path($e->path));$json=$zip->getFromName('personal-data.json');$zip->close();$this->assertStringNotContainsString('password',$json);$this->assertStringNotContainsString($p['access_token'],$json);$this->assertStringNotContainsString('token_hash',$json);$other=$this->player();$this->getJson('/api/v1/account/exports/'.$id.'/download',$this->auth($other))->assertNotFound();}
    public function test_guest_merge_does_not_double_start_or_prior_level_grants(): void {$g=$this->player();$target=$this->player();$gid=$g['player']['id'];$uid=$target['player']['id'];DB::table('users')->where('id',$uid)->update(['is_guest'=>false,'email'=>'merge@example.com','email_verified_at'=>now()]);app(Wallet::class)->change($gid,'first:green_valley_house_001',['coins'=>500]);app(Wallet::class)->change($uid,'first:green_valley_house_001',['coins'=>500]);app(Wallet::class)->change($gid,'first:level_002_windmill_spring',['coins'=>500]);$merged=app(Identity::class)->merge($gid,$uid);$this->assertSame(1300,$merged['wallet']['coins']);$this->assertSame(2,$merged['wallet']['hints']);$this->getJson('/api/v1/me',$this->auth($g))->assertUnauthorized();}
    private function pushContext(?string $zone='UTC'): array {$p=$this->player();$uid=$p['player']['id'];DB::table('users')->where('id',$uid)->update(['is_guest'=>false,'email_verified_at'=>now(),'timezone'=>$zone,'preferences'=>Json::encode(['push'=>true])]);DB::table('push_devices')->insert(['id'=>(string)Str::uuid(),'user_id'=>$uid,'api_token_id'=>DB::table('api_tokens')->where('user_id',$uid)->value('id'),'token'=>Crypt::encryptString('fake-device-token'),'token_hash'=>hash('sha256',Str::uuid()),'platform'=>'android','permission'=>true,'active'=>true,'created_at'=>now(),'updated_at'=>now()]);$cid=(string)Str::uuid();DB::table('push_campaigns')->insert(['id'=>$cid,'category'=>'system','title'=>'{"ar":"نظام","en":"System"}','body'=>'{"ar":"رسالة","en":"Message"}','target'=>'{"screen":"inbox"}','audience'=>'{}','state'=>'scheduled','expires_at'=>now()->addDay(),'created_at'=>now(),'updated_at'=>now()]);$did=(string)Str::uuid();DB::table('push_deliveries')->insert(['id'=>$did,'campaign_id'=>$cid,'user_id'=>$uid,'original_due_at'=>now()->subMinutes(10),'due_at'=>now(),'timezone'=>$zone,'created_at'=>now(),'updated_at'=>now()]);return [DB::table('push_deliveries')->where('id',$did)->first(),DB::table('push_campaigns')->where('id',$cid)->first(),DB::table('users')->find($uid)];}
    public function test_quiet_hours_defer_only_inside_six_hour_grace(): void {$this->travelTo(\Carbon\CarbonImmutable::parse('2026-11-25T12:00:00Z'));[$d,$c,$u]=$this->pushContext('America/New_York');[$action,$next]=app(Notifications::class)->decision($d,$c,$u);$this->assertSame('defer',$action);$this->assertSame('13:00',$next->format('H:i'));$this->travelTo(\Carbon\CarbonImmutable::parse('2026-11-26T04:00:00Z'));DB::table('push_campaigns')->where('id',$c->id)->update(['expires_at'=>now()->addDay()]);$d->original_due_at=now()->subMinutes(10);$c->expires_at=now()->addDay();[$action,$reason]=app(Notifications::class)->decision($d,$c,$u);$this->assertSame('suppress',$action);$this->assertSame('quiet_hours_outside_grace',$reason);}
    public function test_unknown_timezone_and_late_push_are_suppressed(): void {$this->travelTo(\Carbon\CarbonImmutable::parse('2026-11-25T12:00:00Z'));[$d,$c,$u]=$this->pushContext(null);$this->assertSame(['suppress','missing_timezone'],app(Notifications::class)->decision($d,$c,$u));$u->timezone='UTC';$d->original_due_at=now()->subHours(7);$this->assertSame(['suppress','late_more_than_six_hours'],app(Notifications::class)->decision($d,$c,$u));}
    public function test_rolling_24_hour_cap_is_not_a_calendar_day_reset(): void {$this->travelTo(\Carbon\CarbonImmutable::parse('2026-11-25T12:00:00Z'));[$d,$c,$u]=$this->pushContext();for($i=0;$i<2;$i++){$prior=(array)$c;$prior['id']=(string)Str::uuid();DB::table('push_campaigns')->insert($prior);DB::table('push_deliveries')->insert(['id'=>(string)Str::uuid(),'campaign_id'=>$prior['id'],'user_id'=>$u->id,'state'=>'sent_to_provider','attempted_at'=>now()->subHours(18+$i),'created_at'=>now(),'updated_at'=>now()]);}$this->assertSame(['suppress','rolling_24h_cap'],app(Notifications::class)->decision($d,$c,$u));}
    public function test_critical_security_exception_is_system_generated_and_still_permission_gated(): void {$this->travelTo(\Carbon\CarbonImmutable::parse('2026-11-25T02:00:00Z'));[$d,$c,$u]=$this->pushContext(null);$c->critical=true;$c->category='account_security';$this->assertSame(['send',null],app(Notifications::class)->decision($d,$c,$u));$u->preferences='{"push":false}';$this->assertSame(['suppress','preference_disabled'],app(Notifications::class)->decision($d,$c,$u));}
}
