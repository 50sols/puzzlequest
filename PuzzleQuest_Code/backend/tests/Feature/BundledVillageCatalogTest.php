<?php
namespace Tests\Feature;

use App\Services\{BundledArt,StudioDocuments};
use App\Support\Json;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class BundledVillageCatalogTest extends TestCase {
    use RefreshDatabase;

    private string $manifestFile;
    private ?string $priorManifest=null;
    private string $imagePath;
    private string $id='bundled/design/art/backgrounds/village_clean.png';

    protected function setUp(): void {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        $this->manifestFile=resource_path('product/bundled_art_manifest.json');
        $this->priorManifest=is_file($this->manifestFile)?file_get_contents($this->manifestFile):null;
        $this->imagePath=public_path('bundled-art/design/art/backgrounds/village_clean.png');
        if(!is_dir(dirname($this->imagePath)))mkdir(dirname($this->imagePath),0755,true);
        $bytes=base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVQIHWP4z8DwHwAFgAI/ScLttAAAAABJRU5ErkJggg==');
        file_put_contents($this->imagePath,$bytes);
        file_put_contents($this->manifestFile,Json::encode([
            'schema_version'=>1,'items'=>[$this->id=>[
                'path'=>'design/art/backgrounds/village_clean.png',
                'sha256'=>hash('sha256',$bytes),
                'mime'=>'image/png','bytes'=>strlen($bytes),
                'group'=>'design/art',
            ]],
        ]));
    }

    protected function tearDown(): void {
        if($this->priorManifest!==null)file_put_contents($this->manifestFile,$this->priorManifest);
        else @unlink($this->manifestFile);
        @unlink($this->imagePath);
        parent::tearDown();
    }

    public function test_original_flutter_inventory_is_complete_and_bundled_images_are_checksum_pinned(): void {
        $rows=app(BundledArt::class)->catalog();
        $this->assertCount(349,$rows);
        $this->assertCount(349,array_unique(array_column($rows,'id')));
        $this->assertNotNull(app(BundledArt::class)->verifiedPath($this->id));
        $this->assertStringContainsString('/bundled-art/design/art/backgrounds/village_clean.png',
            app(BundledArt::class)->asset($this->id)['url']);
        $this->assertNull(app(BundledArt::class)->record('bundled/../../.env'));
        file_put_contents($this->imagePath,'tampered');
        $this->assertNull(app(BundledArt::class)->verifiedPath($this->id));
        $this->assertNull(app(BundledArt::class)->asset($this->id));
    }

    public function test_published_multi_village_snapshots_and_asset_map_reach_the_game_catalog(): void {
        $service=app(StudioDocuments::class);
        foreach(['east_village','west_village'] as $i=>$slug){
            $created=$service->create([
                'kind'=>'village_scene','slug'=>$slug,'world_id'=>'green_valley',
                'title'=>['ar'=>'قرية '.($i+1),'en'=>'Village '.($i+1)],
                'position'=>$i+1,
                'payload'=>['background_asset_id'=>$this->id,'objects'=>[
                    ['id'=>'tree_1','asset_id'=>$this->id,
                        'x'=>$i?0.8:0.2,'y'=>0.5,'scale'=>1,'z'=>1],
                ]],
            ],1);
            $service->publish($created['id'],1,1);
        }
        $catalog=$this->getJson('/api/v1/studio-content')->assertOk()->json();
        $this->assertCount(2,$catalog['items']);
        $this->assertSame($this->id,$catalog['items'][0]['payload']['background_asset_id']);
        $this->assertArrayHasKey($this->id,$catalog['assets']);
        $game=app(\App\Services\Game::class)->catalog(null)['catalog'];
        $this->assertCount(2,$game['studio_content']);
        $this->assertSame($catalog['assets'][$this->id]['sha256'],
            $game['studio_assets'][$this->id]['sha256']);
        // The original imagery stays immutable when a second village is added.
        $this->assertSame(1,DB::table('studio_documents')->where('slug','east_village')->value('live_revision'));
    }

    public function test_invalid_or_missing_manifest_identity_cannot_be_published(): void {
        $service=app(StudioDocuments::class);
        @unlink($this->imagePath);
        $this->expectException(\Illuminate\Validation\ValidationException::class);
        $service->create([
            'kind'=>'village_scene','slug'=>'broken_village','world_id'=>'green_valley',
            'title'=>['ar'=>'غير صالح','en'=>'Broken'],'position'=>1,
            'payload'=>['background_asset_id'=>$this->id,'objects'=>[]],
        ],1);
    }
}
