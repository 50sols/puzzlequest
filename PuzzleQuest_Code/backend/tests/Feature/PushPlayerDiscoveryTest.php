<?php
namespace Tests\Feature;

use App\Services\{Fcm,Identity,Settings};
use App\Support\Json;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{Crypt,DB,Hash,Http};
use Illuminate\Support\Str;
use Tests\TestCase;

final class PushPlayerDiscoveryTest extends TestCase {
    use RefreshDatabase;

    protected function setUp(): void {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
    }

    private function owner(): int {
        return DB::table('admins')->insertGetId([
            'name'=>'Owner','email'=>'owner-test@example.com',
            'password'=>Hash::make('Not-A-Production-Password-123'),
            'role'=>'owner','active'=>true,'created_at'=>now(),'updated_at'=>now(),
        ]);
    }

    public function test_player_search_includes_guests_and_explains_missing_permission(): void {
        $guest=app(Identity::class)->guest([
            'device_name'=>'Test phone','platform'=>'android',
            'device_id'=>(string)Str::uuid(),
        ]);
        $id=$guest['player']['id'];
        $this->withSession(['admin_id'=>$this->owner(),'admin_reauth_at'=>time()]);
        $this->get('/admin/module/12?user_q='.$id)
            ->assertOk()
            ->assertSee('ضيف / Guest')
            ->assertSee('لا يوجد جهاز Push مسجل')
            ->assertDontSee('@guest.invalid');
        $this->get('/admin/module/12?user_q=never-existing-player')
            ->assertOk()
            ->assertSee('نتائج البحث: 0');
    }

    public function test_guest_can_opt_in_and_register_a_device_through_real_api(): void {
        $guest=app(Identity::class)->guest([
            'device_name'=>'Test phone','platform'=>'android',
            'device_id'=>(string)Str::uuid(),
        ]);
        $uid=$guest['player']['id'];
        $headers=['Authorization'=>'Bearer '.$guest['access_token'],
            'Idempotency-Key'=>(string)Str::uuid()];
        $this->postJson('/api/v1/account/consent',[
            'document_version'=>'v1',
            'choices'=>['notifications'=>true,'personalized_ads'=>false],
        ],$headers)->assertOk()->assertJsonPath('saved',true);
        $token='realistic-fcm-registration-test-token-67890';
        $headers['Idempotency-Key']=(string)Str::uuid();
        $this->postJson('/api/v1/push/devices',[
            'token'=>$token,'platform'=>'android','permission'=>true,
        ],$headers)->assertOk()->assertJsonPath('effective_permission',true)
            ->assertDontSee($token);
        $this->assertSame(1,DB::table('push_devices')->where('user_id',$uid)
            ->where('active',true)->where('permission',true)->count());
        $this->assertSame(true,Json::read(DB::table('users')
            ->where('id',$uid)->value('preferences'))['push']);
    }

    public function test_fcm_sends_urgent_test_notification_on_explicit_android_channel(): void {
        $key=openssl_pkey_new([
            'private_key_type'=>OPENSSL_KEYTYPE_RSA,'private_key_bits'=>2048,
        ]);
        $this->assertNotFalse($key);
        openssl_pkey_export($key,$pem);
        app(Settings::class)->set('firebase_credentials',[
            'project_id'=>'puzzlequest50sols',
            'client_email'=>'test@puzzlequest50sols.iam.gserviceaccount.com',
            'private_key'=>$pem,
        ],true);
        Http::fake([
            'https://oauth2.googleapis.com/token'=>Http::response(['access_token'=>'fake-access'],200),
            'https://fcm.googleapis.com/v1/projects/puzzlequest50sols/messages:send'=>
                Http::response(['name'=>'projects/puzzlequest50sols/messages/1234567'],200),
        ]);
        $result=app(Fcm::class)->send('not-a-real-fcm-token',
            ['title'=>'Test','body'=>'Push'],
            ['test'=>'1','screen'=>'inbox']);
        $this->assertTrue($result['accepted']);
        $this->assertSame(200,$result['status']);
        Http::assertSent(function($request){
            if(!str_contains($request->url(),'fcm.googleapis.com'))return false;
            $message=$request['message'];
            return ($message['android']['priority']??null)==='high'
                &&($message['android']['ttl']??null)==='120s'
                &&($message['android']['notification']['channel_id']??null)==='puzzlequest_adventure_v2'
                &&($message['apns']['headers']['apns-priority']??null)==='10'
                &&($message['data']['test']??null)==='1'
                &&($message['android']['notification']['sound']??null)==='puzzlequest_chime'
                &&($message['apns']['payload']['aps']['sound']??null)==='puzzlequest_chime.wav';
        });
    }

    public function test_promotion_requires_independent_opt_in_even_when_push_permission_is_granted(): void {
        $guest=app(Identity::class)->guest([
            'device_name'=>'Opt-in test device','platform'=>'android','device_id'=>(string)Str::uuid()
        ]);
        $uid=$guest['player']['id'];
        $headers=['Authorization'=>'Bearer '.$guest['access_token'],
            'Idempotency-Key'=>(string)Str::uuid()];
        $this->postJson('/api/v1/account/consent',[
            'document_version'=>'v1',
            'choices'=>['notifications'=>true,'personalized_ads'=>false]
        ],$headers)->assertOk();
        $this->assertFalse((Json::read(DB::table('users')->where('id',$uid)->value('preferences'))['promotional_push']??false));
        $headers['Idempotency-Key']=(string)Str::uuid();
        $this->postJson('/api/v1/account/consent',[
            'document_version'=>'v1',
            'choices'=>['notifications'=>true,'personalized_ads'=>false,'promotional_push'=>true]
        ],$headers)->assertOk();
        $this->assertTrue((Json::read(DB::table('users')->where('id',$uid)->value('preferences'))['promotional_push']??false));
        $headers['Idempotency-Key']=(string)Str::uuid();
        $this->postJson('/api/v1/account/consent',[
            'document_version'=>'v1',
            'choices'=>['notifications'=>false,'personalized_ads'=>false,'promotional_push'=>true]
        ],$headers)->assertOk();
        $this->assertFalse(Json::read(DB::table('users')->where('id',$uid)->value('preferences'))['promotional_push']);
    }

    public function test_opted_in_guest_is_selectable_without_leaking_fcm_token(): void {
        $guest=app(Identity::class)->guest([
            'device_name'=>'Test phone','platform'=>'android',
            'device_id'=>(string)Str::uuid(),
        ]);
        $id=$guest['player']['id'];
        DB::table('users')->where('id',$id)->update([
            'preferences'=>Json::encode(['push'=>true]),
        ]);
        $token='example-private-fcm-test-token-for-guest-123456';
        DB::table('push_devices')->insert([
            'id'=>(string)Str::uuid(),'user_id'=>$id,
            'api_token_id'=>DB::table('api_tokens')->where('user_id',$id)->value('id'),
            'token'=>Crypt::encryptString($token),
            'token_hash'=>hash('sha256',$token),
            'platform'=>'android','permission'=>true,'active'=>true,
            'created_at'=>now(),'updated_at'=>now(),
        ]);
        $this->withSession(['admin_id'=>$this->owner(),'admin_reauth_at'=>time()]);
        $this->get('/admin/module/12?user_q='.$id)
            ->assertOk()->assertSee('جاهز للإرسال')
            ->assertSee('الجاهزون: 1')
            ->assertDontSee($token);
        // A guest with explicit consent and a permitted device is valid:
        // without production credentials the failure is Firebase, not guest status.
        $this->post('/admin/push-test',[
            'user_id'=>$id,'title'=>'Test push',
            'body'=>'Test body','confirmed'=>'1',
        ])->assertRedirect('/admin/module/12')->assertSessionHasErrors([
            'push'=>'إعداد Firebase FCM غير مكتمل؛ لم يتم الإرسال.',
        ]);
    }
}
