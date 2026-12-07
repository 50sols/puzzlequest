<?php
namespace Tests\Feature;

use Tests\TestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{DB,Hash};
use App\Services\{Settings,AdConfiguration};
use Database\Seeders\DatabaseSeeder;

final class BannerConfigTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
    }

    private function approved(): void
    {
        app(Settings::class)->set('legal_approved',true);
        app(Settings::class)->set('banner_ads',[
            'enabled'=>true,'emergency_stop'=>false,'policy_approved'=>true,
            'child_directed'=>false,
            'android_unit'=>'ca-app-pub-3218037275900725/8246172475',
            'ios_unit'=>'',
        ]);
        app(Settings::class)->set('ad_monetization',[
            'banner_enabled'=>true,
            'interstitial_enabled'=>false,
            'rewarded_enabled'=>false,
            'units'=>['android_banner'=>'ca-app-pub-3218037275900725/8246172475'],
            'production_live'=>false,
        ]);
        app(AdConfiguration::class)->setProductionLive(true);
    }

    public function test_disabled_is_explicit_and_never_cached(): void
    {
        $response=$this->getJson('/api/v1/ads/config')->assertOk()
            ->assertJsonPath('enabled',false)
            ->assertJsonPath('reason','disabled_by_admin');
        $this->assertStringContainsString('no-store',$response->headers->get('Cache-Control'));
        $this->approved();
        $this->getJson('/api/v1/ads/config')->assertOk()
            ->assertJsonPath('enabled',true)
            ->assertJsonPath('reason','enabled');
    }

    public function test_paid_banner_remains_stopped_until_explicit_owner_go_live(): void
    {
        $this->approved();
        $ads=app(Settings::class)->get('ad_monetization');
        $ads['production_live']=false;
        app(Settings::class)->set('ad_monetization',$ads);
        $this->getJson('/api/v1/ads/config')->assertOk()
            ->assertJsonPath('production_live',false)
            ->assertJsonPath('enabled',false)
            ->assertJsonPath('reason','production_not_live');
    }

    public function test_child_guard_and_emergency_override_active_configuration(): void
    {
        $this->approved();
        $flags=app(Settings::class)->get('banner_ads');
        $flags['child_directed']=true;
        app(Settings::class)->set('banner_ads',$flags);
        $this->getJson('/api/v1/ads/config')->assertJsonPath('reason','child_policy');
        $flags['child_directed']=false;
        $flags['emergency_stop']=true;
        app(Settings::class)->set('banner_ads',$flags);
        $this->getJson('/api/v1/ads/config')->assertJsonPath('enabled',false)
            ->assertJsonPath('reason','emergency_stop')
            ->assertJsonPath('android_unit','');
    }

    public function test_policy_consent_and_real_units_are_required(): void
    {
        $this->approved();
        app(Settings::class)->set('legal_approved',false);
        $this->getJson('/api/v1/ads/config')->assertJsonPath('reason','policy_not_approved');
        app(Settings::class)->set('legal_approved',true);
        $ads=app(Settings::class)->get('ad_monetization');
        $ads['units']['android_banner']='ca-app-pub-3940256099942544/9214589741';
        app(Settings::class)->set('ad_monetization',$ads);
        $this->getJson('/api/v1/ads/config')->assertJsonPath('reason','units_not_configured');
    }

    public function test_only_owner_with_fresh_reauth_can_change_banner_config(): void
    {
        $id=DB::table('admins')->insertGetId([
            'name'=>'Test Analyst','email'=>'analyst@example.com',
            'password'=>Hash::make('secure-test-password'),'role'=>'analyst',
            'active'=>true,'created_at'=>now(),'updated_at'=>now(),
        ]);
        $payload=['action'=>'banner_ads','enabled'=>'1','emergency_stop'=>'0',
            'policy_approved'=>'1','child_directed'=>'0'];
        $this->withSession(['admin_id'=>$id,'admin_reauth_at'=>time()])
            ->post('/admin/module/9',$payload)->assertForbidden();
        $this->assertDatabaseMissing('settings',['key'=>'banner_ads']);
        $owner=DB::table('admins')->insertGetId([
            'name'=>'Test Owner','email'=>'owner@example.com',
            'password'=>Hash::make('secure-test-password'),'role'=>'owner',
            'active'=>true,'created_at'=>now(),'updated_at'=>now(),
        ]);
        $this->withSession(['admin_id'=>$owner,'admin_reauth_at'=>time()-700])
            ->post('/admin/module/9',$payload)->assertSessionHasErrors('reauth');
        $this->withSession(['admin_id'=>$owner,'admin_reauth_at'=>time()])
            ->post('/admin/module/9',$payload)->assertRedirect();
        $this->getJson('/api/v1/ads/config')->assertJsonPath('enabled',false)
            ->assertJsonPath('reason','policy_not_approved');
    }
}
