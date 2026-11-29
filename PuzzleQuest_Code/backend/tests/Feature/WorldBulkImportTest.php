<?php
namespace Tests\Feature;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{DB,Hash};
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use Tests\TestCase;
final class WorldBulkImportTest extends TestCase {
    use RefreshDatabase;
    protected function setUp(): void {parent::setUp();$this->seed(DatabaseSeeder::class);}
    private function login(string $role='owner'): void {
        $id=DB::table('admins')->insertGetId(['name'=>'Test','email'=>Str::uuid().'@example.test',
            'password'=>Hash::make('TestOnly1234'),'role'=>$role,'created_at'=>now(),'updated_at'=>now()]);
        $this->withSession(['admin_id'=>$id]);
    }
    private function makeZip(array $json): string {
        $path=tempnam(sys_get_temp_dir(),'pqbulk-');$zip=new \ZipArchive();
        $this->assertTrue($zip->open($path,\ZipArchive::CREATE|\ZipArchive::OVERWRITE));
        $zip->addFromString('world.json',json_encode($json,JSON_UNESCAPED_UNICODE));$zip->close();
        return $path;
    }
    private function sample(): array {
        return ['schema_version'=>'puzzlequest.world_bulk.v1',
            'world'=>['id'=>'snow_world','position'=>7,'title'=>['ar'=>'عالم الثلج','en'=>'Snow World'],
                'cover'=>['path'=>'images/cover.png'],'background'=>['path'=>'images/background.png']],
            'levels'=>[['id'=>'level_001_snow_world','display_code'=>'7-1','position'=>1,
                'title'=>['ar'=>'مرحلة أولى','en'=>'First Level'],
                'image'=>['path'=>'images/level-001.png'],
                'puzzles'=>[['piece_count'=>16,'path'=>'puzzles/level-001-16.zip']]]]];
    }
    public function test_bulk_is_restricted_to_owner_or_content_and_templates_are_downloadable(): void {
        $this->get('/admin/visual-studio/bulk')->assertRedirect('/admin/login');
        $this->login('support');$this->get('/admin/visual-studio/bulk')->assertForbidden();
        $this->postJson('/admin/visual-studio/bulk',[])->assertForbidden();
        $this->login('content');$this->get('/admin/visual-studio/bulk')
            ->assertOk()->assertSee('إنشاء عالم كامل');
        $this->get('/admin/visual-studio/bulk/template')->assertOk();
        $this->get('/admin/visual-studio/bulk/prompt')->assertOk();
    }
    public function test_invalid_schema_and_missing_assets_never_create_live_or_draft_world(): void {
        $this->login();
        foreach([['schema_version'=>'wrong','world'=>[],'levels'=>[]],$this->sample()] as $json){
            $path=$this->makeZip($json);
            try{$this->postJson('/admin/visual-studio/bulk',['mode'=>'preview',
                'bundle'=>new UploadedFile($path,'world.zip','application/zip',null,true)])
                ->assertUnprocessable()->assertJsonValidationErrors(['bundle']);}
            finally{@unlink($path);}
        }
        $this->assertDatabaseMissing('worlds',['id'=>'snow_world']);
        $this->assertDatabaseMissing('levels',['id'=>'level_001_snow_world']);
    }
    public function test_import_requires_preview_checksum_and_explicit_draft_confirmation(): void {
        $this->login();$path=$this->makeZip($this->sample());
        try{$this->postJson('/admin/visual-studio/bulk',['mode'=>'import',
            'bundle'=>new UploadedFile($path,'world.zip','application/zip',null,true)])
            ->assertUnprocessable()->assertJsonValidationErrors(['expected_sha256','confirm_world_id','draft_only']);}
        finally{@unlink($path);}
        $this->assertDatabaseMissing('worlds',['id'=>'snow_world']);
    }
    public function test_template_contract_is_versioned_and_contains_two_real_stage_descriptors(): void {
        $data=json_decode(file_get_contents(resource_path('product/world-bulk-template.json')),true);
        $this->assertSame('puzzlequest.world_bulk.v1',$data['schema_version']);
        $this->assertCount(2,$data['levels']);
        $this->assertSame([16,36],array_column($data['levels'][0]['puzzles'],'piece_count'));
    }
}
