<?php
namespace Tests\Feature;

use App\Services\{AppAdsTxt,Settings};
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{DB,Hash};
use Illuminate\Support\Str;
use Tests\TestCase;

final class AppAdsTxtTest extends TestCase {
    use RefreshDatabase;

    protected function setUp(): void {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
    }

    private function admin(string $role): int {
        return DB::table('admins')->insertGetId([
            'name'=>'Ad file test',
            'email'=>Str::uuid().'@example.test',
            'password'=>Hash::make('Valid-test-password-54321'),
            'role'=>$role,
            'active'=>true,
            'created_at'=>now(),
            'updated_at'=>now(),
        ]);
    }

    public function test_public_app_ads_txt_is_served_without_login_with_real_publisher(): void {
        $this->get('/app-ads.txt')->assertOk()
            ->assertHeader('Content-Type','text/plain; charset=utf-8')
            ->assertSeeText('google.com, pub-3218037275900725, DIRECT, f08c47fec0942fa0');
    }

    public function test_owner_can_manage_multiple_valid_sellers_without_changing_application_configuration(): void {
        $owner=$this->admin('owner');
        $body="google.com, pub-3218037275900725, DIRECT, f08c47fec0942fa0\nexample.com, partner_123, RESELLER\n";
        $this->withSession(['admin_id'=>$owner,'admin_reauth_at'=>time()])
            ->post('/admin/module/9',['action'=>'app_ads_txt','app_ads_txt'=>$body])
            ->assertSessionHasNoErrors();
        $this->assertSame($body,app(Settings::class)->get('app_ads_txt'));
        $this->get('/app-ads.txt')->assertOk()->assertSeeText('example.com, partner_123, RESELLER');
    }

    public function test_invalid_declarations_are_rejected_and_analysts_cannot_write(): void {
        $analyst=$this->admin('analyst');
        $this->withSession(['admin_id'=>$analyst,'admin_reauth_at'=>time()])
            ->post('/admin/module/9',['action'=>'app_ads_txt','app_ads_txt'=>AppAdsTxt::defaultContent()])
            ->assertForbidden();
        $owner=$this->admin('owner');
        $this->withSession(['admin_id'=>$owner,'admin_reauth_at'=>time()])
            ->post('/admin/module/9',['action'=>'app_ads_txt','app_ads_txt'=>'google.com, pub-123, DIRECT, fake'])
            ->assertSessionHasErrors('operation');
        $this->assertNull(app(Settings::class)->get('app_ads_txt'));
    }

    public function test_backoffice_styles_do_not_depend_on_forbidden_root_admin_css(): void {
        $this->get('/admin/login')->assertOk()
            ->assertSee('background:#131030',false)
            ->assertDontSee('href="/admin.css"',false);
        $owner=$this->admin('owner');
        $this->withSession(['admin_id'=>$owner,'admin_reauth_at'=>time()])
            ->get('/admin/module/2')->assertOk()->assertSee('background:#131030',false);
    }
}
