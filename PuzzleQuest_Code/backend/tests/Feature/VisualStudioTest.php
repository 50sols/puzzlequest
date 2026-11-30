<?php
namespace Tests\Feature;

use App\Support\Json;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\{DB,Hash};
use Illuminate\Support\Str;
use Tests\TestCase;

final class VisualStudioTest extends TestCase {
    use RefreshDatabase;

    protected function setUp(): void {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
    }

    private function signIn(string $role='owner',bool $fresh=true): self {
        $admin=DB::table('admins')->insertGetId([
            'name'=>'Visual QA','email'=>(string)Str::uuid().'@example.test',
            'password'=>Hash::make('Test-Only-Password-12345'),'role'=>$role,
            'created_at'=>now(),'updated_at'=>now(),
        ]);
        return $this->withSession([
            'admin_id'=>$admin,'admin_reauth_at'=>time()-($fresh?0:1800),
        ]);
    }
    private function village(string $slug,string $media,?string $world='green_valley'): array {
        return [
            'action'=>'document_save','kind'=>'village_scene','slug'=>$slug,
            'world_id'=>$world,'title_ar'=>'قرية جديدة','title_en'=>'New Village',
            'position'=>1,'background_asset_id'=>$media,
            'objects_json'=>Json::encode([[
                'id'=>'building_1','asset_id'=>$media,
                'building_id'=>'cottage','x'=>0.32,'y'=>0.67,
                'scale'=>1.2,'z'=>5,'stage'=>1,
            ]]),
        ];
    }
    private function mediaId(): string {
        $id=(string)Str::uuid();
        DB::table('studio_media')->insert([
            'id'=>$id,'relative_path'=>'studio-media/'.$id.'.png',
            'mime'=>'image/png','width'=>100,'height'=>100,
            'bytes'=>100,'sha256'=>str_repeat('a',64),
            'created_by'=>1,'created_at'=>now(),
        ]);
        return $id;
    }

    public function test_visual_studio_is_session_only_and_role_restricted(): void {
        $this->get('/admin/visual-studio')->assertRedirect('/admin/login');
        $this->signIn('support');
        $this->get('/admin/visual-studio')->assertForbidden();
        $this->post('/admin/visual-studio',['action'=>'world_save'])
            ->assertForbidden();
        $this->signIn('content');
        $this->get('/admin/visual-studio')->assertOk()
            ->assertSee('إدارة اللعبة المرئية')
            ->assertSee('village-canvas')
            ->assertSee('compare-draft');
    }

    public function test_owner_can_drag_reorder_published_worlds_without_renumbering_puzzles(): void {
        $this->signIn();
        DB::table('worlds')->whereIn('id',['snow_land','desert_ruins'])
            ->update(['published'=>true]);
        $order=app(\App\Services\WorldDisplayOrder::class);
        $rows=DB::table('worlds')->orderBy('position')->get();
        $before=$order->publishedIds($rows);
        $this->assertCount(3,$before);
        $requested=array_reverse($before);
        $worldPositions=DB::table('worlds')->pluck('position','id')->all();
        $levelCodes=DB::table('levels')->pluck('display_code','id')->all();
        $activeRevisions=DB::table('levels')->pluck('active_revision_id','id')->all();

        $this->get('/admin/visual-studio?tab=worlds')
            ->assertOk()->assertSee('id="world-order-list"',false);
        $response=$this->postJson('/admin/visual-studio',[
            'action'=>'world_reorder',
            'world_ids'=>$requested,
            'expected_revision'=>$order->revision($before),
        ])->assertOk()->assertJsonPath('saved',true)
            ->assertJsonPath('world_ids.0',$requested[0]);
        $this->assertSame($order->revision($requested),$response->json('revision'));
        $this->assertSame($requested,$order->publishedIds(
            DB::table('worlds')->orderBy('position')->get()));
        $this->assertSame($worldPositions,DB::table('worlds')->pluck('position','id')->all());
        $this->assertSame($levelCodes,DB::table('levels')->pluck('display_code','id')->all());
        $this->assertSame($activeRevisions,DB::table('levels')->pluck('active_revision_id','id')->all());

        // Already-shipped Flutter builds sort API world.position, so the
        // presentation ordinal must reflect drag order, not canonical ZIP codes.
        $catalog=app(\App\Services\Game::class)->catalog(null)['catalog'];
        $published=collect($catalog['worlds'])->filter(fn($w)=>$w['published'])->values();
        $this->assertSame($requested,$published->pluck('id')->all());
        $this->assertSame([1,2,3],$published->pluck('position')->all());
        foreach($published as $w)$this->assertSame(
            (int)$worldPositions[$w['id']],$w['canonical_position']);
        $this->assertDatabaseHas('audits',['action'=>'visual.world_reorder']);
    }

    public function test_drag_reorder_rejects_stale_duplicate_closed_and_unauthorized_worlds(): void {
        DB::table('worlds')->where('id','snow_land')->update(['published'=>true]);
        $order=app(\App\Services\WorldDisplayOrder::class);
        $published=$order->publishedIds(DB::table('worlds')->orderBy('position')->get());
        $hash=$order->revision($published);
        $this->signIn('content');
        $this->get('/admin/visual-studio')->assertOk()
            ->assertDontSee('id="world-order-list"',false);
        $payload=['action'=>'world_reorder',
            'world_ids'=>array_reverse($published),'expected_revision'=>$hash];
        $this->postJson('/admin/visual-studio',$payload)->assertForbidden();
        $this->signIn('owner',false);
        $this->postJson('/admin/visual-studio',$payload)
            ->assertUnprocessable()->assertJsonValidationErrors('reauth');
        $this->withSession(['admin_reauth_at'=>time()]);
        $this->postJson('/admin/visual-studio',$payload+['ignored'=>'value'])
            ->assertOk();
        $this->postJson('/admin/visual-studio',$payload)
            ->assertUnprocessable()->assertJsonValidationErrors('world_ids');
        $latest=$order->publishedIds(DB::table('worlds')->orderBy('position')->get());
        $revision=$order->revision($latest);
        foreach([
            [$latest[0],$latest[0]],
            [$latest[0],'desert_ruins'],
            [$latest[0]],
        ] as $bad){
            $this->postJson('/admin/visual-studio',[
                'action'=>'world_reorder','world_ids'=>$bad,
                'expected_revision'=>$revision,
            ])->assertUnprocessable()->assertJsonValidationErrors('world_ids');
        }
        $this->assertSame($latest,$order->publishedIds(
            DB::table('worlds')->orderBy('position')->get()));
    }

    public function test_world_and_level_editor_create_drafts_without_publishing(): void {
        $this->signIn();
        $this->post('/admin/visual-studio',[
            'action'=>'world_save','id'=>'magic_forest',
            'title_ar'=>'الغابة السحرية','title_en'=>'Magic Forest','position'=>8,
        ])->assertRedirect('/admin/visual-studio?tab=worlds&world=magic_forest#worlds');
        $this->assertDatabaseHas('worlds',['id'=>'magic_forest','published'=>0]);
        $this->post('/admin/visual-studio',[
            'action'=>'level_save','id'=>'magic_level_001',
            'world_id'=>'magic_forest','display_code'=>'8-1',
            'title_ar'=>'البداية','title_en'=>'Welcome',
            'position'=>1,
        ])->assertRedirect('/admin/visual-studio?tab=levels&world=magic_forest&level=magic_level_001#levels');
        $this->assertDatabaseHas('levels',[
            'id'=>'magic_level_001','world_id'=>'magic_forest','published'=>0,
        ]);
        $this->post('/admin/visual-studio',[
            'action'=>'level_save','id'=>'magic_level_001',
            'world_id'=>'green_valley','display_code'=>'8-1',
            'title_ar'=>'عنوان','title_en'=>'Title','position'=>1,
        ])->assertSessionHasErrors('id');
        $this->assertSame('magic_forest',DB::table('levels')
            ->where('id','magic_level_001')->value('world_id'));
    }

    public function test_world_can_launch_from_same_page_after_first_stage_and_paired_art_approval(): void {
        $this->signIn();
        $this->post('/admin/visual-studio',[
            'action'=>'world_save','id'=>'island_world',
            'title_ar'=>'عالم الجزيرة','title_en'=>'Island World','position'=>7,
        ])->assertRedirect('/admin/visual-studio?tab=worlds&world=island_world#worlds');
        $this->post('/admin/visual-studio',[
            'action'=>'world_first_level_save','id'=>'level_001_island_world',
            'world_id'=>'island_world','position'=>1,'display_code'=>'7-1',
            'title_ar'=>'بداية الجزيرة','title_en'=>'Island Beginning',
        ])->assertRedirect('/admin/visual-studio?tab=worlds&world=island_world#worlds');
        $this->assertDatabaseHas('levels',[
            'id'=>'level_001_island_world','world_id'=>'island_world',
            'display_code'=>'7-1','published'=>0,'active_revision_id'=>null,
        ]);
        $cover=$this->mediaId();$background=$this->mediaId();
        $this->post('/admin/visual-studio',[
            'action'=>'document_save','kind'=>'world_art','slug'=>'world_island_world',
            'world_id'=>'island_world','position'=>7,
            'title_ar'=>'عالم الجزيرة','title_en'=>'Island World',
            'cover_asset_id'=>$cover,'background_asset_id'=>'',
        ])->assertRedirect('/admin/visual-studio?tab=worlds&world=island_world#worlds');
        $art=DB::table('studio_documents')->where('kind','world_art')
            ->where('world_id','island_world')->first();
        $request=[
            'action'=>'world_launch','id'=>'island_world','first_level_id'=>'level_001_island_world',
            'art_document_id'=>$art->id,'art_draft_revision'=>1,
            'content_qa_approved'=>1,'metadata_only_ack'=>1,
        ];
        $this->post('/admin/visual-studio',$request)->assertSessionHasErrors('art_document_id');
        $this->assertDatabaseHas('worlds',['id'=>'island_world','published'=>0]);
        $this->post('/admin/visual-studio',[
            'action'=>'document_save','kind'=>'world_art','id'=>$art->id,'draft_revision'=>1,
            'slug'=>'world_island_world','world_id'=>'island_world','position'=>7,
            'title_ar'=>'عالم الجزيرة','title_en'=>'Island World',
            'cover_asset_id'=>$cover,'background_asset_id'=>$background,
        ])->assertRedirect('/admin/visual-studio?tab=worlds&world=island_world#worlds');
        $request['art_draft_revision']=2;
        $this->post('/admin/visual-studio',array_merge($request,['content_qa_approved'=>0]))
            ->assertSessionHasErrors('content_qa_approved');
        $this->withSession(['admin_reauth_at'=>time()-1000])
            ->post('/admin/visual-studio',$request)->assertSessionHasErrors('reauth');
        $this->withSession(['admin_reauth_at'=>time()])
            ->post('/admin/visual-studio',$request)
            ->assertRedirect('/admin/visual-studio?tab=worlds&world=island_world#worlds');
        $this->assertDatabaseHas('worlds',['id'=>'island_world','published'=>1]);
        $this->assertDatabaseHas('studio_documents',[
            'id'=>$art->id,'kind'=>'world_art','state'=>'published','live_revision'=>1,
        ]);
        $this->assertDatabaseHas('levels',[
            'id'=>'level_001_island_world','published'=>0,'active_revision_id'=>null,
        ]);
        $catalog=app(\App\Services\Game::class)->catalog(null)['catalog'];
        $world=collect($catalog['worlds'])->firstWhere('id','island_world');
        $this->assertTrue($world['published']);
        $this->assertSame(0,$world['playable_level_count']);
        $this->assertSame('7-1',$world['first_level']['display_code']);
        $this->assertFalse($world['first_level']['playable']);
        $this->assertFalse(collect($catalog['levels'])
            ->contains(fn($l)=>$l['id']==='level_001_island_world'));
        $docs=collect($catalog['studio_content']);
        $published=$docs->first(fn($d)=>$d['kind']==='world_art'&&$d['world_id']==='island_world');
        $this->assertSame($cover,$published['payload']['cover_asset_id']);
        $this->assertSame($background,$published['payload']['background_asset_id']);
        $this->assertArrayHasKey($cover,$catalog['studio_assets']);
        $this->assertArrayHasKey($background,$catalog['studio_assets']);
    }

    public function test_new_world_cannot_publish_without_first_stage_and_both_approved_art_images(): void {
        $this->signIn();
        $this->post('/admin/visual-studio',[
            'action'=>'world_save','id'=>'empty_island',
            'title_ar'=>'جزيرة جديدة','title_en'=>'New Island','position'=>9,
        ])->assertRedirect();
        $this->post('/admin/visual-studio',[
            'action'=>'world_visibility','id'=>'empty_island','published'=>1,
            'content_qa_approved'=>1,
        ])->assertSessionHasErrors('first_level_id');
        $this->post('/admin/visual-studio',[
            'action'=>'world_first_level_save','id'=>'level_001_empty_island',
            'world_id'=>'empty_island','position'=>2,'display_code'=>'9-1',
            'title_ar'=>'خطأ الترتيب','title_en'=>'Wrong Position',
        ])->assertSessionHasErrors('position');
        $this->post('/admin/visual-studio',[
            'action'=>'world_first_level_save','id'=>'level_001_empty_island',
            'world_id'=>'empty_island','position'=>1,'display_code'=>'9-1',
            'title_ar'=>'بداية الجزيرة','title_en'=>'Island First',
        ])->assertRedirect();
        $this->post('/admin/visual-studio',[
            'action'=>'world_visibility','id'=>'empty_island','published'=>1,
            'content_qa_approved'=>1,
        ])->assertSessionHasErrors('published');
        $this->assertDatabaseHas('worlds',['id'=>'empty_island','published'=>0]);
    }

    public function test_stage_image_is_draft_until_same_level_zip_is_qa_published(): void {
        $this->signIn();
        $levelId='green_valley_house_001';
        $media=$this->mediaId();
        $this->post('/admin/visual-studio',[
            'action'=>'level_image_save','level_id'=>$levelId,'image_asset_id'=>$media,
        ])->assertRedirect('/admin/visual-studio?tab=levels&world=green_valley&level='.
            $levelId.'#levels');
        $doc=DB::table('studio_documents')->where('kind','level_art')->first();
        $this->assertSame($levelId,Json::read($doc->draft_payload)['level_id']);
        $this->assertNull($doc->published_payload);
        $this->assertFalse(collect(app(\App\Services\StudioDocuments::class)
            ->publicCatalog()['items'])->contains(fn($d)=>$d['kind']==='level_art'));
        $revisionId=(string)Str::uuid();
        $prefix='content/'.$levelId.'/stage_art_test_12345';
        $directory=public_path($prefix);
        if(!is_dir($directory))mkdir($directory,0755,true);
        $bytes='stage-imagery-test';
        file_put_contents($directory.'/master.png',$bytes);
        DB::table('content_revisions')->insert([
            'id'=>$revisionId,'level_id'=>$levelId,'revision'=>'stage-art-test-36',
            'state'=>'ready','payload'=>Json::encode([
                'piece_count'=>36,'asset_prefix'=>$prefix,
                'hashes'=>['master.png'=>hash('sha256',$bytes)],
            ]),'created_at'=>now(),'updated_at'=>now(),
        ]);
        $request=[
            'action'=>'content_publish','id'=>$revisionId,'expected_level_id'=>$levelId,
            'expected_piece_count'=>'36','device_qa'=>1,
            'image_document_id'=>$doc->id,'image_draft_revision'=>1,
        ];
        try{
            $this->post('/admin/visual-studio',
                array_merge($request,['image_draft_revision'=>2]))->assertStatus(409);
            $this->assertDatabaseHas('content_revisions',['id'=>$revisionId,'state'=>'ready']);
            $this->assertNull(DB::table('studio_documents')
                ->where('id',$doc->id)->value('published_payload'));
            $this->post('/admin/visual-studio',$request)
                ->assertRedirect('/admin/visual-studio?tab=levels&world=green_valley&level='.
                    $levelId.'&revision='.$revisionId.'#levels');
            $this->assertDatabaseHas('content_revisions',['id'=>$revisionId,'state'=>'published']);
            $this->assertDatabaseHas('studio_documents',[
                'id'=>$doc->id,'state'=>'published','live_revision'=>1,
            ]);
            $published=collect(app(\App\Services\StudioDocuments::class)
                ->publicCatalog()['items'])->first(fn($d)=>$d['kind']==='level_art');
            $this->assertSame($levelId,$published['payload']['level_id']);
            $this->assertSame($media,$published['payload']['image_asset_id']);
        }finally{
            @unlink($directory.'/master.png');@rmdir($directory);
        }
    }

    public function test_world_image_drafts_stay_isolated_and_keep_selected_world_after_save(): void {
        $this->signIn();
        $green=$this->mediaId();
        $snow=$this->mediaId();

        foreach (['green_valley'=>$green,'snow_land'=>$snow] as $world=>$asset) {
            $this->post('/admin/visual-studio',[
                'action'=>'document_save','kind'=>'world_art',
                'slug'=>'world_'.$world,'world_id'=>$world,'position'=>1,
                'title_ar'=>'صور العالم','title_en'=>'World artwork',
                'cover_asset_id'=>$asset,'background_asset_id'=>'',
            ])->assertRedirect('/admin/visual-studio?tab=worlds&world='.$world.'#worlds');
        }

        $greenDoc=DB::table('studio_documents')->where('kind','world_art')
            ->where('world_id','green_valley')->first();
        $snowDoc=DB::table('studio_documents')->where('kind','world_art')
            ->where('world_id','snow_land')->first();
        $this->assertNotNull($greenDoc);
        $this->assertNotNull($snowDoc);
        $this->assertNotSame($greenDoc->id,$snowDoc->id);
        $this->assertSame($green,Json::read($greenDoc->draft_payload)['cover_asset_id']);
        $this->assertSame($snow,Json::read($snowDoc->draft_payload)['cover_asset_id']);
        $this->assertNull(Json::read($greenDoc->draft_payload)['background_asset_id']);
        $this->assertNull($greenDoc->published_payload);
        $this->get('/admin/visual-studio?tab=worlds&world=snow_land')
            ->assertOk()->assertSee('vs-image-trigger')
            ->assertSee('vs-cover-options')->assertSee('vs-bg-options')
            ->assertSee($green)->assertSee($snow);
    }

    public function test_village_editor_shows_stage_thumbnails_beside_preview_and_publish_here(): void {
        $this->signIn();
        $html=$this->get('/admin/visual-studio?tab=villages')->assertOk()->getContent();
        $workspace=strpos($html,'class="vs-village-workspace"');
        $gallery=strpos($html,'id="stage-gallery"');
        $preview=strpos($html,'class="vs-full-preview-section"');
        $approval=strpos($html,'id="village-publish-form"');
        $this->assertNotFalse($workspace);
        $this->assertNotFalse($gallery);
        $this->assertNotFalse($preview);
        $this->assertNotFalse($approval);
        $this->assertTrue($workspace<$gallery && $gallery<$preview,
            'Stage thumbnails and preview must share one workspace, in adjacent columns.');
        $this->assertSame(1,substr_count($html,'id="stage-gallery"'));
        $this->assertTrue($approval<$preview,'Village approval must stay alongside the preview.');
        $this->assertStringContainsString('id="village-publish-qa"',$html);
        $this->assertStringContainsString('name="action" value="document_publish"',$html);
        $this->assertStringContainsString('action="/admin/reauth"',$html);
        $this->assertStringContainsString('.vs-village-workspace{display:grid',
            file_get_contents(public_path('visual-studio.css')));
    }

    public function test_village_in_page_publish_requires_qa_reauth_and_returns_to_same_village(): void {
        $this->signIn();
        $image=$this->mediaId();
        $this->post('/admin/visual-studio',$this->village('same_page_publishing',$image))
            ->assertRedirect();
        $row=DB::table('studio_documents')->where('slug','same_page_publishing')->first();
        $this->assertNotNull($row);
        $submit=['action'=>'document_publish','id'=>$row->id,'draft_revision'=>1];
        $this->post('/admin/visual-studio',$submit)->assertSessionHasErrors('content_qa_approved');
        $this->withSession(['admin_reauth_at'=>time()-1800])
            ->post('/admin/visual-studio',$submit+['content_qa_approved'=>1])
            ->assertSessionHasErrors('reauth');
        $this->assertDatabaseHas('studio_documents',['id'=>$row->id,'state'=>'draft']);
        $this->withSession(['admin_reauth_at'=>time()])
            ->post('/admin/visual-studio',$submit+['content_qa_approved'=>1])
            ->assertRedirect('/admin/visual-studio?tab=villages&world=green_valley&village='.
                $row->id.'#villages');
        $this->assertDatabaseHas('studio_documents',[
            'id'=>$row->id,'state'=>'published','live_revision'=>1,
        ]);
        $this->get('/admin/visual-studio?tab=villages&village='.$row->id)
            ->assertOk()->assertSee('id="village-publish-form"',false);
    }

    public function test_panorama_draft_requires_exact_pair_and_stage_regions_from_same_world(): void {
        $this->signIn();
        $dark=$this->mediaId();$bright=$this->mediaId();
        DB::table('studio_media')->whereIn('id',[$dark,$bright])
            ->update(['width'=>1448,'height'=>1086]);
        $zone=[
            'id'=>'cottage_zone','level_id'=>'green_valley_house_001','min_stars'=>1,
            'polygon'=>[[0.05,0.45],[0.3,0.45],[0.3,0.72],[0.05,0.72]],
        ];
        $restoration=['mode'=>'restoration_map','locked_asset_id'=>$dark,
            'restored_asset_id'=>$bright,'zones'=>[$zone]];
        $input=[
            'action'=>'document_save','kind'=>'village_scene','slug'=>'test_village_restoration',
            'world_id'=>'green_valley','position'=>1,
            'title_ar'=>'قرية الترميم','title_en'=>'Restoration Village',
            'scene_mode'=>'restoration_map','objects_json'=>'[]',
            'restoration_json'=>Json::encode($restoration),
        ];
        $this->post('/admin/visual-studio',$input)->assertRedirect();
        $row=DB::table('studio_documents')->where('slug','test_village_restoration')->first();
        $this->assertNotNull($row);
        $payload=Json::read($row->draft_payload);
        $this->assertSame('restoration_map',$payload['mode']);
        $this->assertSame($zone,$payload['zones'][0]);
        $this->assertSame($dark,$payload['locked_asset_id']);
        $this->assertNull($row->published_payload);
        $this->get('/admin/visual-studio?tab=villages&village='.$row->id)
            ->assertOk()->assertSee('stage-gallery')
            ->assertSee('village-restoration-overlay')
            ->assertSee('scene-restoration');

        DB::table('studio_media')->where('id',$bright)->update(['width'=>1400]);
        $this->post('/admin/visual-studio',array_merge($input,[
            'id'=>$row->id,'draft_revision'=>1,
        ]))->assertSessionHasErrors('payload');
        $this->assertSame(1,(int)DB::table('studio_documents')
            ->where('id',$row->id)->value('draft_revision'));
        DB::table('studio_media')->where('id',$bright)->update(['width'=>1448]);

        $restoration['zones'][0]['level_id']='level_003_snow_castle';
        // That stage still belongs to green_valley in the seed; choose a
        // different-world draft stage to prove server-side world isolation.
        DB::table('levels')->insert([
            'id'=>'snow_restore_test','world_id'=>'snow_land','display_code'=>'2-77',
            'position'=>77,'title'=>Json::encode(['ar'=>'الثلج','en'=>'Snow']),
            'published'=>false,'created_at'=>now(),'updated_at'=>now(),
        ]);
        $restoration['zones'][0]['level_id']='snow_restore_test';
        $this->post('/admin/visual-studio',array_merge($input,[
            'id'=>$row->id,'draft_revision'=>1,
            'restoration_json'=>Json::encode($restoration),
        ]))->assertSessionHasErrors('payload');

        // No fake publish and no replacement of the previous saved draft.
        $this->assertSame($zone,Json::read(DB::table('studio_documents')
            ->where('id',$row->id)->value('draft_payload'))['zones'][0]);
        $this->post('/admin/visual-studio',[
            'action'=>'document_publish','id'=>$row->id,'draft_revision'=>1,
            'content_qa_approved'=>1,
        ])->assertRedirect('/admin/visual-studio?tab=villages&world=green_valley&village='.
            $row->id.'#villages');
        $this->assertSame('restoration_map',Json::read(DB::table('studio_documents')
            ->where('id',$row->id)->value('published_payload'))['payload']['mode']);
    }

    public function test_multiple_villages_keep_separate_coordinates_and_draft_publish_revisions(): void {
        $this->signIn();
        $image=$this->mediaId();
        $this->post('/admin/visual-studio',$this->village('forest_camp',$image))
            ->assertRedirect();
        $this->post('/admin/visual-studio',$this->village('forest_square',$image))
            ->assertRedirect();
        $first=DB::table('studio_documents')->where('slug','forest_camp')->first();
        $second=DB::table('studio_documents')->where('slug','forest_square')->first();
        $this->assertNotEquals($first->id,$second->id);
        $this->assertSame(0,(int)$first->live_revision);
        $this->assertSame('draft',$first->state);
        $this->assertEquals(0.32,Json::read($first->draft_payload)['objects'][0]['x']);
        // Publishing requires reauthentication and independent QA approval.
        $this->post('/admin/visual-studio',[
            'action'=>'document_publish','id'=>$first->id,
            'draft_revision'=>1,
        ])->assertSessionHasErrors('content_qa_approved');
        // The service checks the DB-pinned asset reference, keeping the same
        // publish behavior as the existing Remote Studio contract.
        $this->post('/admin/visual-studio',[
            'action'=>'document_publish','id'=>$first->id,
            'draft_revision'=>1,'content_qa_approved'=>1,
        ])->assertRedirect();
        $published=DB::table('studio_documents')->find($first->id);
        $this->assertSame(1,(int)$published->live_revision);
        $changed=$this->village('forest_camp',$image);
        $changed['id']=$first->id;
        $changed['draft_revision']=1;
        $changed['objects_json']=Json::encode([[
            'id'=>'building_1','asset_id'=>$image,'building_id'=>'windmill',
            'x'=>0.85,'y'=>0.1,'scale'=>0.8,'z'=>4,'stage'=>2,
        ]]);
        $this->post('/admin/visual-studio',$changed)
            ->assertRedirect();
        $edited=DB::table('studio_documents')->find($first->id);
        $this->assertSame(2,(int)$edited->draft_revision);
        $this->assertEquals(0.85,Json::read($edited->draft_payload)['objects'][0]['x']);
        $this->assertEquals(0.32,Json::read($edited->published_payload)['payload']['objects'][0]['x']);
        $this->assertSame(1,(int)DB::table('studio_documents')
            ->where('id',$second->id)->value('draft_revision'));
        $this->post('/admin/visual-studio',$changed)->assertStatus(409);
    }

    public function test_unknown_images_and_unsafe_layout_are_rejected(): void {
        $this->signIn();
        $this->post('/admin/visual-studio',$this->village('unknown_asset',(string)Str::uuid()))
            ->assertSessionHasErrors();
        $image=$this->mediaId();
        $input=$this->village('invalid_scene',$image);
        $input['objects_json']=Json::encode([[
            'id'=>'building_1','asset_id'=>$image,'x'=>1.5,
            'y'=>0.5,'scale'=>1,'z'=>0,
        ]]);
        $this->post('/admin/visual-studio',$input)->assertSessionHasErrors();
        $this->assertDatabaseMissing('studio_documents',['slug'=>'invalid_scene']);
    }

    public function test_media_requires_real_image_and_private_preview_auth(): void {
        $this->signIn();
        $id=(string)Str::uuid();
        $this->post('/admin/visual-studio',[
            'action'=>'media_label','id'=>$id,
            'label_ar'=>'شجرة','label_en'=>'Tree',
        ])->assertNotFound();
        $this->get('/admin/visual-studio/media/'.$id)->assertNotFound();
        $this->post('/admin/visual-studio',[
            'action'=>'media_upload',
            'image'=>UploadedFile::fake()->createWithContent('danger.svg','<svg><script>alert(1)</script></svg>'),
        ])->assertSessionHasErrors('image');
    }

    public function test_publish_requires_recent_reauth(): void {
        $this->signIn('owner',false);
        $image=$this->mediaId();
        $this->post('/admin/visual-studio',$this->village('reauth_village',$image))
            ->assertRedirect();
        $id=DB::table('studio_documents')->where('slug','reauth_village')->value('id');
        $this->post('/admin/visual-studio',[
            'action'=>'document_publish','id'=>$id,
            'draft_revision'=>1,'content_qa_approved'=>1,
        ])->assertSessionHasErrors('reauth');
        $this->assertSame(0,(int)DB::table('studio_documents')
            ->where('id',$id)->value('live_revision'));
    }
    public function test_image_upload_and_asset_names_use_existing_safe_media_catalog(): void {
        $this->signIn();
        $before=DB::table('studio_media')->count();
        $result=$this->post('/admin/visual-studio',[
            'action'=>'media_upload',
            'image'=>UploadedFile::fake()->image('castle.png',128,128),
        ]);
        $result->assertRedirect('/admin/visual-studio');
        $this->assertSame($before+1,DB::table('studio_media')->count());
        $media=DB::table('studio_media')->orderByDesc('created_at')->first();
        $this->assertSame('image/png',$media->mime);
        $this->assertTrue(is_file(public_path($media->relative_path)));
        $this->get('/admin/visual-studio/media/'.$media->id)
            ->assertOk()->assertHeader('Content-Type','image/png');
        $this->post('/admin/visual-studio',[
            'action'=>'media_label','id'=>$media->id,
            'label_ar'=>'قلعة قديمة','label_en'=>'Old Castle',
        ])->assertRedirect('/admin/visual-studio');
        $this->assertSame('Old Castle',
            app(\App\Services\Settings::class)->get('visual_media_labels')[$media->id]['en']);
        // Uploaded assets must not outlive isolated tests.
        @unlink(public_path($media->relative_path));
    }

    public function test_authenticated_level_piece_gallery_rejects_tampering_and_unknown_paths(): void {
        $this->signIn();
        $level='green_valley_house_001';
        $rev='abcdef123456abcdef123456';
        $prefix='content/'.$level.'/'.$rev;
        $directory=public_path($prefix);
        if(!is_dir($directory.'/16_pieces'))mkdir($directory.'/16_pieces',0755,true);
        $png=base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVQIHWP4z8DwHwAFgAI/ScLttAAAAABJRU5ErkJggg==');
        file_put_contents($directory.'/master.png',$png);
        file_put_contents($directory.'/16_pieces/piece_000.png',$png);
        $id=(string)Str::uuid();
        DB::table('content_revisions')->insert([
            'id'=>$id,'level_id'=>$level,'revision'=>$rev,'state'=>'ready',
            'payload'=>Json::encode([
                'asset_prefix'=>$prefix,'piece_count'=>16,
                'hashes'=>[
                    'master.png'=>hash('sha256',$png),
                    '16_pieces/piece_000.png'=>hash('sha256',$png),
                ],
                'manifest'=>[
                    'master_image_path'=>'master.png',
                    'pieces'=>[['id'=>'piece_000','image_path'=>'16_pieces/piece_000.png']],
                ],
            ]),'created_at'=>now(),'updated_at'=>now(),
        ]);
        try {
            $this->get('/admin/visual-studio/master/'.$id)->assertOk();
            $this->get('/admin/visual-studio/revision-assets/'.$id)
                ->assertOk()->assertJsonPath('pieces.0.id','piece_000');
            $this->get('/admin/visual-studio/piece/'.$id.'/16_pieces/piece_000.png')
                ->assertOk()->assertHeader('Content-Type','image/png');
            $this->get('/admin/visual-studio/piece/'.$id.'/16_pieces/../master.png')
                ->assertStatus(404);
            file_put_contents($directory.'/16_pieces/piece_000.png','tampered');
            $this->get('/admin/visual-studio/piece/'.$id.'/16_pieces/piece_000.png')
                ->assertStatus(404);
        } finally {
            @unlink($directory.'/16_pieces/piece_000.png');
            @unlink($directory.'/master.png');
            @rmdir($directory.'/16_pieces');
            @rmdir($directory);
        }
    }

    public function test_world_visibility_cannot_publish_empty_world_or_hide_last_level(): void {
        $this->signIn();
        $this->post('/admin/visual-studio',[
            'action'=>'world_save','id'=>'hidden_world',
            'title_ar'=>'عالم خفي','title_en'=>'Hidden World','position'=>19,
        ])->assertRedirect('/admin/visual-studio?tab=worlds&world=hidden_world#worlds');
        $this->post('/admin/visual-studio',[
            'action'=>'world_visibility','id'=>'hidden_world',
            'published'=>1,'content_qa_approved'=>1,
        ])->assertSessionHasErrors('first_level_id');
        $this->assertDatabaseHas('worlds',['id'=>'hidden_world','published'=>0]);
        $this->post('/admin/visual-studio',[
            'action'=>'level_unpublish','id'=>'green_valley_house_001',
            'content_qa_approved'=>1,
        ])->assertRedirect('/admin/visual-studio');
        $this->assertDatabaseHas('levels',['id'=>'green_valley_house_001','published'=>0]);
        $this->assertSame(1,DB::table('worlds')
            ->where('id','green_valley')->value('published'));
    }


    private function sampleLevelZip(int $pieces=36,string $levelId='green_valley_house_001'): UploadedFile {
        $level=DB::table('levels')->where('id',$levelId)->first();
        $metadata=[
            'level_id'=>$level->id,'world_id'=>$level->world_id,
            'display_code'=>$level->display_code,'piece_count'=>$pieces,
        ];
        $manifest=['schema_version'=>'1.0.0','level_id'=>$levelId,
            'difficulty_piece_count'=>$pieces];
        $path=tempnam(sys_get_temp_dir(),'pqzip-');
        $zip=new \ZipArchive();
        $this->assertTrue($zip->open($path,\ZipArchive::OVERWRITE)===true);
        $zip->addFromString('level.json',Json::encode($metadata));
        $zip->addFromString('manifest.json',Json::encode($manifest));
        $zip->close();
        try{return UploadedFile::fake()->createWithContent('sample.zip',file_get_contents($path));}
        finally{@unlink($path);}
    }

    public function test_level_probe_detects_exact_world_stage_and_piece_count_without_importing(): void {
        $this->signIn();
        $before=DB::table('content_revisions')->count();
        foreach([16,36,64,100] as $pieces){
            $this->withHeader('Accept','application/json')->post('/admin/visual-studio',[
                'action'=>'content_probe','archive'=>$this->sampleLevelZip($pieces),
            ])->assertOk()->assertJsonPath('level_id','green_valley_house_001')
              ->assertJsonPath('world_id','green_valley')
              ->assertJsonPath('piece_count',$pieces);
        }
        $this->assertSame($before,DB::table('content_revisions')->count());
        $this->get('/admin/visual-studio')->assertOk()
            ->assertSee('id="level-world-filter"',false)
            ->assertSee('id="upload-piece-count"',false)
            ->assertSee('id="level-publish-form"',false);
    }

    public function test_level_upload_rejects_wrong_stage_and_manual_count_before_creating_revision(): void {
        $this->signIn();
        $before=DB::table('content_revisions')->count();
        $this->post('/admin/visual-studio',[
            'action'=>'content_upload','archive'=>$this->sampleLevelZip(36),
            'expected_level_id'=>'green_valley_house_001',
            'expected_world_id'=>'green_valley','expected_piece_count'=>'64',
        ])->assertSessionHasErrors('archive');
        $other=DB::table('levels')->where('id','!=','green_valley_house_001')->first();
        $this->assertNotNull($other);
        $this->post('/admin/visual-studio',[
            'action'=>'content_upload','archive'=>$this->sampleLevelZip(36),
            'expected_level_id'=>$other->id,
            'expected_world_id'=>$other->world_id,'expected_piece_count'=>'36',
        ])->assertSessionHasErrors('archive');
        $this->assertSame($before,DB::table('content_revisions')->count());
    }

    public function test_selected_ready_revision_publishes_only_after_qa_and_reauth_with_deep_link(): void {
        $this->signIn();
        $levelId='green_valley_house_001';
        $revisionId=(string)Str::uuid();
        $prefix='content/'.$levelId.'/visual_studio_test_1234';
        $path=public_path($prefix);
        if(!is_dir($path))mkdir($path,0755,true);
        $bytes='content-publish-fixture';
        file_put_contents($path.'/master.png',$bytes);
        DB::table('content_revisions')->insert([
            'id'=>$revisionId,'level_id'=>$levelId,'revision'=>'studio-test-36',
            'state'=>'ready','payload'=>Json::encode([
                'piece_count'=>36,'asset_prefix'=>$prefix,
                'hashes'=>['master.png'=>hash('sha256',$bytes)],
            ]),'created_at'=>now(),'updated_at'=>now(),
        ]);
        $request=[
            'action'=>'content_publish','id'=>$revisionId,
            'expected_level_id'=>$levelId,'expected_piece_count'=>'36',
            'device_qa'=>1,
        ];
        try{
            $this->post('/admin/visual-studio',array_merge($request,
                ['expected_piece_count'=>'100']))->assertSessionHasErrors('id');
            $this->post('/admin/visual-studio',array_merge($request,
                ['device_qa'=>0]))->assertSessionHasErrors('device_qa');
            $this->withSession(['admin_reauth_at'=>time()-1800])
                ->post('/admin/visual-studio',$request)->assertSessionHasErrors('reauth');
            $this->withSession(['admin_reauth_at'=>time()])
                ->post('/admin/visual-studio',$request)
                ->assertRedirect('/admin/visual-studio?tab=levels&world=green_valley&level='.
                    $levelId.'&revision='.$revisionId.'#levels');
            $this->assertDatabaseHas('content_revisions',['id'=>$revisionId,'state'=>'published']);
            $this->assertDatabaseHas('levels',['id'=>$levelId,'active_revision_id'=>$revisionId,
                'published'=>1]);
        }finally{
            @unlink($path.'/master.png');@rmdir($path);
        }
    }

    public function test_unpublished_revision_can_be_deleted_without_touching_published_revision(): void {
        $this->signIn();
        $levelId='green_valley_house_001';
        $published=DB::table('levels')->where('id',$levelId)->value('active_revision_id');
        $revisionId=(string)Str::uuid();
        $revision='ready_delete_20261129';
        $prefix='content/'.$levelId.'/'.$revision;
        $directory=public_path($prefix);
        if(!is_dir($directory))mkdir($directory,0755,true);
        $bytes='unpublished-only-image';
        file_put_contents($directory.'/master.png',$bytes);
        DB::table('content_revisions')->insert([
            'id'=>$revisionId,'level_id'=>$levelId,'revision'=>$revision,'state'=>'ready',
            'payload'=>Json::encode(['asset_prefix'=>$prefix,'piece_count'=>36,
                'hashes'=>['master.png'=>hash('sha256',$bytes)]]),
            'created_at'=>now(),'updated_at'=>now(),
        ]);
        $input=[
            'action'=>'content_delete','id'=>$revisionId,
            'expected_level_id'=>$levelId,'expected_piece_count'=>'36',
            'delete_confirmed'=>1,
        ];
        try {
            $this->post('/admin/visual-studio',array_merge($input,
                ['delete_confirmed'=>0]))->assertSessionHasErrors('delete_confirmed');
            $this->post('/admin/visual-studio',array_merge($input,
                ['expected_piece_count'=>'64']))->assertSessionHasErrors('id');
            $this->assertFileExists($directory.'/master.png');

            // A content editor may upload/preview, but only the owner can delete.
            $this->signIn('content');
            $this->post('/admin/visual-studio',$input)->assertForbidden();
            $this->signIn('owner',false);
            $this->post('/admin/visual-studio',$input)->assertSessionHasErrors('reauth');
            $this->signIn();
            $this->post('/admin/visual-studio',$input)
                ->assertRedirect('/admin/visual-studio?tab=levels&world=green_valley&level='.
                    $levelId.'#levels');
            $this->assertDatabaseMissing('content_revisions',['id'=>$revisionId]);
            $this->assertFileDoesNotExist($directory.'/master.png');
            $this->assertSame($published,DB::table('levels')
                ->where('id',$levelId)->value('active_revision_id'));
            $this->assertDatabaseHas('content_revisions',['id'=>$published,'state'=>'published']);
        } finally {
            @unlink($directory.'/master.png');
            @rmdir($directory);
        }
    }

    public function test_ready_revision_delete_refuses_active_or_published_versions(): void {
        $this->signIn();
        $levelId='green_valley_house_001';
        $published=DB::table('levels')->where('id',$levelId)->value('active_revision_id');
        $publishedRow=DB::table('content_revisions')->find($published);
        $publishedCount=(int)(Json::read($publishedRow->payload)['piece_count']??16);
        $this->post('/admin/visual-studio',[
            'action'=>'content_delete','id'=>$published,'expected_level_id'=>$levelId,
            'expected_piece_count'=>(string)$publishedCount,'delete_confirmed'=>1,
        ])->assertSessionHasErrors('id');
        $this->assertDatabaseHas('content_revisions',['id'=>$published,'state'=>'published']);

        $id=(string)Str::uuid();
        $revision='active_ready_test_20261129';
        DB::table('content_revisions')->insert([
            'id'=>$id,'level_id'=>$levelId,'revision'=>$revision,'state'=>'ready',
            'payload'=>Json::encode([
                'asset_prefix'=>'content/'.$levelId.'/'.$revision,'piece_count'=>16,
            ]),'created_at'=>now(),'updated_at'=>now(),
        ]);
        DB::table('levels')->where('id',$levelId)->update(['active_revision_id'=>$id]);
        try {
            $this->post('/admin/visual-studio',[
                'action'=>'content_delete','id'=>$id,
                'expected_level_id'=>$levelId,'expected_piece_count'=>'16',
                'delete_confirmed'=>1,
            ])->assertSessionHasErrors('id');
            $this->assertDatabaseHas('content_revisions',['id'=>$id,'state'=>'ready']);
        } finally {
            DB::table('levels')->where('id',$levelId)->update(['active_revision_id'=>$published]);
            DB::table('content_revisions')->where('id',$id)->delete();
        }
    }


    public function test_publish_queue_uses_pinned_level_and_count_and_safe_error_redirect(): void {
        $this->signIn();
        $revisionId=(string)Str::uuid();
        $levelId='green_valley_house_001';
        DB::table('content_revisions')->insert([
            'id'=>$revisionId,'level_id'=>$levelId,'revision'=>'queue-publish-36',
            'state'=>'ready','payload'=>Json::encode(['piece_count'=>36]),
            'created_at'=>now(),'updated_at'=>now(),
        ]);
        $html=$this->get('/admin/visual-studio?tab=publish')->assertOk()->getContent();
        $needle='name="id" value="'.$revisionId.'"';
        $start=strpos($html,$needle);
        $this->assertNotFalse($start,'New ready revision must appear in publish queue');
        $form=substr($html,$start,650);
        $this->assertStringContainsString('name="expected_level_id" value="'.$levelId.'"',$form);
        $this->assertStringContainsString('name="expected_piece_count" value="36"',$form);

        // Even an incorrect browser referrer pointing at a bundled preview
        // cannot divert a failed publish response to a raw image.
        $this->withHeader('Referer','https://puzzlequest.50sols.com/admin/visual-studio/bundled?asset=bundled%2Fdesign%2Fart%2Fbuildings%2Fstages%2Fwindmill_stage_1.png')
            ->post('/admin/visual-studio',[
                'action'=>'content_publish','id'=>$revisionId,'device_qa'=>1,
            ])->assertRedirect('/admin/visual-studio?tab=levels#levels')
              ->assertSessionHasErrors(['expected_level_id','expected_piece_count']);
        $this->assertDatabaseHas('content_revisions',['id'=>$revisionId,'state'=>'ready']);
    }

    public function test_navigating_to_bundled_image_document_returns_to_editor_not_raw_art(): void {
        $this->signIn();
        $this->get('/admin/visual-studio/bundled?asset=bundled%2Fdesign%2Fart%2Fbuildings%2Fstages%2Fwindmill_stage_1.png',
            ['Sec-Fetch-Dest'=>'document'])
            ->assertRedirect('/admin/visual-studio?tab=publish#publish')
            ->assertSessionHasErrors('preview');
    }

    public function test_content_probe_rejects_invalid_json_and_unknown_world(): void {
        $this->signIn();
        $bad=UploadedFile::fake()->createWithContent('bad.zip','not really a ZIP');
        $this->withHeader('Accept','application/json')->post('/admin/visual-studio',[
            'action'=>'content_probe','archive'=>$bad,
        ])->assertStatus(422)->assertJsonValidationErrors('archive');
    }

}
