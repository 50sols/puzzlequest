<?php
namespace Tests\Feature;
use App\Services\{AdConfiguration,Settings};
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{DB,Hash};
use Tests\TestCase;

final class BannerPolicyFormTest extends TestCase
{
    use RefreshDatabase;
    protected function setUp(): void { parent::setUp(); $this->seed(DatabaseSeeder::class); }
    private function owner(): int {
        return DB::table('admins')->insertGetId([
            'name'=>'Banner Policy Owner','email'=>'banner-form@example.test',
            'password'=>Hash::make('SecurePassword-2026'),'role'=>'owner',
            'active'=>true,'created_at'=>now(),'updated_at'=>now(),
        ]);
    }
    public function test_arabic_labels_and_safe_defaults_are_rendered(): void {
        $response=$this->withSession(['admin_id'=>$this->owner(),'admin_reauth_at'=>time()])
            ->get('/admin/module/9')->assertOk()
            ->assertSee('سياسة العرض والإيقاف الطارئ')
            ->assertSee('الإيقاف الطارئ للبانر')
            ->assertSee('هل التطبيق موجّه للأطفال')
            ->assertDontSee('Banner ? Policy')
            ->assertDontSee('?????');
        $html=$response->getContent();
        $this->assertMatchesRegularExpression('~<select name="enabled">.*?<option value="0"[^>]*selected~s',$html);
        $this->assertMatchesRegularExpression('~<select name="emergency_stop">.*?<option value="1"[^>]*selected~s',$html);
    }
    public function test_existing_selected_settings_and_legacy_metadata_are_preserved(): void {
        app(Settings::class)->set('banner_ads',[
            'enabled'=>true,'emergency_stop'=>false,'policy_approved'=>true,
            'child_directed'=>false,'android_unit'=>'ca-app-pub-3218037275900725/8246172475',
        ]);
        app(Settings::class)->set('ad_monetization',[
            'production_live'=>false,'banner_enabled'=>true,
            'interstitial_enabled'=>false,'rewarded_enabled'=>false,
            'units'=>['android_banner'=>'ca-app-pub-3218037275900725/8246172475'],
        ]);
        $response=$this->withSession(['admin_id'=>$this->owner(),'admin_reauth_at'=>time()])
            ->get('/admin/module/9')->assertOk();
        $html=$response->getContent();
        foreach (['enabled'=>'1','emergency_stop'=>'0','policy_approved'=>'1','child_directed'=>'0'] as $name=>$value)
            $this->assertMatchesRegularExpression('~<select name="'.$name.'">.*?<option value="'.$value.'"[^>]*selected~s',$html);
        $this->post('/admin/module/9',[
            'action'=>'banner_ads','enabled'=>'1','emergency_stop'=>'1',
            'policy_approved'=>'1','child_directed'=>'0',
        ])->assertSessionHasNoErrors();
        $flags=app(Settings::class)->get('banner_ads');
        $this->assertTrue($flags['emergency_stop']);
        $this->assertSame('ca-app-pub-3218037275900725/8246172475',$flags['android_unit']);
        $this->assertSame('ca-app-pub-3218037275900725/8246172475',app(AdConfiguration::class)->unit('android','banner'));
        $this->assertFalse(app(AdConfiguration::class)->get()['production_live']);
    }
}
