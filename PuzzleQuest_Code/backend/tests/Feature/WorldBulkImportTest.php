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
        $this->withSession(['admin_id'=>$id,'admin_reauth_at'=>time()]);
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
            ->assertOk()->assertSee('إنشاء أو تحديث عالم كامل');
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
    public function test_preview_and_import_have_independent_admin_rate_limits(): void {
        $this->login();
        // Repeated invalid previews must not exhaust the separate import quota.
        for($n=0;$n<12;$n++){
            $this->postJson('/admin/visual-studio/bulk',['mode'=>'preview'])
                ->assertUnprocessable()->assertJsonValidationErrors(['bundle']);
        }
        $this->postJson('/admin/visual-studio/bulk',['mode'=>'preview'])
            ->assertStatus(429)->assertHeader('Retry-After');
        // Even after preview throttling, a valid administrator can still
        // attempt a guarded import, subject to import-specific validation.
        $this->postJson('/admin/visual-studio/bulk',['mode'=>'import'])
            ->assertUnprocessable()->assertJsonValidationErrors(['bundle']);
    }

    public function test_one_click_publish_is_owner_only_and_requires_qa_and_reauth(): void {
        $this->login('content');$path=$this->makeZip($this->sample());
        try{
            $payload=['mode'=>'import_publish',
                'expected_sha256'=>str_repeat('a',64),'confirm_world_id'=>'snow_world',
                'publish_qa'=>1,'publish_confirm'=>1];
            $this->postJson('/admin/visual-studio/bulk',$payload+[
                'bundle'=>new UploadedFile($path,'world.zip','application/zip',null,true)
            ])->assertForbidden();
            $this->login('owner');
            $this->postJson('/admin/visual-studio/bulk',[
                'mode'=>'import_publish','bundle'=>new UploadedFile($path,'world.zip','application/zip',null,true),
                'expected_sha256'=>str_repeat('a',64),'confirm_world_id'=>'snow_world',
            ])->assertUnprocessable()->assertJsonValidationErrors(['publish_qa','publish_confirm']);
            $this->withSession(['admin_reauth_at'=>time()-700]);
            $this->postJson('/admin/visual-studio/bulk',$payload+[
                'bundle'=>new UploadedFile($path,'world.zip','application/zip',null,true)
            ])->assertUnprocessable()->assertJsonValidationErrors('reauth');
            $this->assertDatabaseMissing('worlds',['id'=>'snow_world']);
        }finally{@unlink($path);}
    }

    public function test_template_contract_is_versioned_and_contains_two_real_stage_descriptors(): void {
        $data=json_decode(file_get_contents(resource_path('product/world-bulk-template.json')),true);
        $this->assertSame('puzzlequest.world_bulk.v1',$data['schema_version']);
        $this->assertCount(2,$data['levels']);
        $this->assertSame([16,36],array_column($data['levels'][0]['puzzles'],'piece_count'));
    }
    public function test_new_world_with_occupied_position_reallocates_safely_for_direct_and_staged_import(): void {
        $this->login();
        $source=base_path('public/content/green_valley_house_001/14b7da7ba829cffc58b2');
        $this->assertFileExists($source.'/master.png');
        $this->assertFileExists($source.'/manifest.json');
        $worldId='bulk_'.strtolower(Str::random(10));
        $levelId='level_001_'.$worldId;
        // A seeded world already owns this position. Its ID and stage codes
        // must survive this new world's preview, import and resumable job.
        $requestedPosition=(int)DB::table('worlds')->orderBy('position')->value('position');
        $originalWorldId=DB::table('worlds')->where('position',$requestedPosition)->value('id');
        $this->assertNotNull($originalWorldId);
        $effectivePosition=$requestedPosition;
        while(DB::table('worlds')->where('position',$effectivePosition)->exists())$effectivePosition++;
        $this->assertLessThanOrEqual(10000,$effectivePosition);
        $puzzle=tempnam(sys_get_temp_dir(),'pq-inner-');
        $outer=tempnam(sys_get_temp_dir(),'pq-outer-');
        $created=[];
        $oldMedia=DB::table('studio_media')->pluck('id')->all();
        try {
            $title=['ar'=>'قلعة الاختبار','en'=>'Test Castle'];
            $meta=['level_id'=>$levelId,'world_id'=>$worldId,'display_code'=>$requestedPosition.'-1',
                'position'=>1,'title'=>$title,'piece_count'=>16,
                'level_time_limit_seconds'=>1200,'three_star_seconds'=>360,
                'two_star_seconds'=>720,'previous_level_id'=>null];
            $manifest=json_decode(file_get_contents($source.'/manifest.json'),true);
            $manifest['level_id']=$levelId;
            $manifest['padding_px']=$manifest['padding_px']??65;
            $zip=new \ZipArchive();
            $this->assertTrue($zip->open($puzzle,\ZipArchive::OVERWRITE|\ZipArchive::CREATE));
            $iterator=new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($source,\FilesystemIterator::SKIP_DOTS));
            foreach($iterator as $item){
                if(!$item->isFile())continue;
                $name=str_replace(DIRECTORY_SEPARATOR,'/',substr($item->getPathname(),strlen($source)+1));
                if($name==='manifest.json')continue;
                $this->assertTrue($zip->addFile($item->getPathname(),$name));
            }
            $zip->addFromString('level.json',json_encode($meta,JSON_UNESCAPED_UNICODE));
            $zip->addFromString('manifest.json',json_encode($manifest,JSON_UNESCAPED_UNICODE));
            $this->assertTrue($zip->close());
            $world=[
                'schema_version'=>'puzzlequest.world_bulk.v1',
                'world'=>['id'=>$worldId,'position'=>$requestedPosition,'title'=>['ar'=>'عالم الاختبار','en'=>'Bulk World'],
                    'cover'=>['path'=>'images/cover.png'],'background'=>['path'=>'images/background.png']],
                'levels'=>[['id'=>$levelId,'position'=>1,'display_code'=>$requestedPosition.'-1','title'=>$title,
                    'image'=>['path'=>'images/level-001.png'],
                    'puzzles'=>[['piece_count'=>16,'path'=>'puzzles/level-001-16.zip']]]],
            ];
            $zip=new \ZipArchive();
            $this->assertTrue($zip->open($outer,\ZipArchive::CREATE|\ZipArchive::OVERWRITE));
            $zip->addFromString('world.json',json_encode($world,JSON_UNESCAPED_UNICODE));
            foreach(['cover','background','level-001'] as $image)
                $this->assertTrue($zip->addFile($source.'/master.png','images/'.$image.'.png'));
            $this->assertTrue($zip->addFile($puzzle,'puzzles/level-001-16.zip'));
            $this->assertTrue($zip->close());
            $preview=$this->postJson('/admin/visual-studio/bulk',[
                'mode'=>'preview',
                'bundle'=>new UploadedFile($outer,'bulk-world.zip','application/zip',null,true),
            ])->assertOk()->assertJsonPath('world.id',$worldId)
                ->assertJsonPath('levels.0.piece_counts.0',16)
                ->assertJsonPath('requested_world_position',$requestedPosition)
                ->assertJsonPath('effective_world_position',$effectivePosition)
                ->assertJsonPath('position_reconciled',true)
                ->assertJsonPath('levels.0.display_code',$effectivePosition.'-1');
            $this->assertDatabaseMissing('worlds',['id'=>$worldId]);
            $this->postJson('/admin/visual-studio/bulk',[
                'mode'=>'import','expected_sha256'=>$preview->json('sha256'),
                'confirm_world_id'=>$worldId,'draft_only'=>'1',
                'bundle'=>new UploadedFile($outer,'bulk-world.zip','application/zip',null,true),
            ])->assertCreated()->assertJsonPath('world_id',$worldId)
                ->assertJsonPath('published',false)->assertJsonCount(1,'revisions');
            $this->assertDatabaseHas('worlds',['id'=>$worldId,'position'=>$effectivePosition,'published'=>0]);
            $this->assertDatabaseHas('worlds',['id'=>$originalWorldId,'position'=>$requestedPosition]);
            $this->assertDatabaseHas('levels',['id'=>$levelId,'display_code'=>$effectivePosition.'-1',
                'published'=>0,'active_revision_id'=>null]);
            $this->assertDatabaseHas('content_revisions',['level_id'=>$levelId,'state'=>'ready']);
            $this->assertSame(2,DB::table('studio_documents')
                ->where('world_id',$worldId)->where('state','draft')->count());

            // The same large ZIP is uploaded once for preview, not again for
            // each stage. A disconnected browser resumes via the session.
            $staged=$this->postJson('/admin/visual-studio/bulk',[
                'mode'=>'preview',
                'bundle'=>new UploadedFile($outer,'bulk-world.zip','application/zip',null,true),
            ])->assertOk()->assertJsonPath('existing_world',true);
            $jobId=$staged->json('job_id');
            $this->assertNotEmpty($jobId);
            $this->get('/admin/visual-studio/bulk/jobs/current')
                ->assertOk()->assertJsonPath('job_id',$jobId)
                ->assertJsonPath('phase','prepared');
            $this->postJson('/admin/visual-studio/bulk/jobs/begin',[
                'mode'=>'import','job_id'=>$jobId,
                'expected_sha256'=>$staged->json('sha256'),
                'confirm_world_id'=>$worldId,'draft_only'=>1,'update_existing'=>1,
            ])->assertOk()->assertJsonPath('phase','working')
                ->assertJsonPath('total_steps',3);
            // Each request handles at most one stage (plus preparation/finalize).
            $progress1=$this->postJson('/admin/visual-studio/bulk/jobs/'.$jobId.'/advance',[])
                ->assertStatus(202)->assertJsonPath('completed_steps',1);
            $this->assertSame(1,$progress1->json('completed_steps'));
            $this->get('/admin/visual-studio/bulk/jobs/current')
                ->assertOk()->assertJsonPath('completed_steps',1);
            $this->postJson('/admin/visual-studio/bulk/jobs/'.$jobId.'/advance',[])
                ->assertStatus(202)->assertJsonPath('completed_steps',2);
            $this->postJson('/admin/visual-studio/bulk/jobs/'.$jobId.'/advance',[])
                ->assertOk()->assertJsonPath('phase','done')
                ->assertJsonPath('progress_percent',100)->assertJsonPath('published',false);
            $this->postJson('/admin/visual-studio/bulk/jobs/'.$jobId.'/advance',[])
                ->assertOk()->assertJsonPath('phase','done');
            $this->assertSame(1,DB::table('worlds')->where('id',$worldId)->count());
            $this->assertSame(1,DB::table('levels')->where('world_id',$worldId)->count());
            $this->assertSame(1,DB::table('content_revisions')->where('level_id',$levelId)->count());
            $created=DB::table('studio_media')
                ->when($oldMedia!==[],fn($q)=>$q->whereNotIn('id',$oldMedia))
                ->pluck('relative_path')->all();
        } finally {
            @unlink($puzzle);@unlink($outer);
            foreach($created as $relative) {
                if(str_starts_with($relative,'studio-media/') &&
                    is_file(public_path($relative)))@unlink(public_path($relative));
            }
            $dest=public_path('content/'.$levelId);
            if(is_dir($dest))\Illuminate\Support\Facades\File::deleteDirectory($dest);
        }
    }

    public function test_owner_bulk_publish_imports_all_stage_assets_and_sets_live_world(): void {
        $this->login();
        $source=base_path('public/content/green_valley_house_001/14b7da7ba829cffc58b2');
        $this->assertFileExists($source.'/master.png');
        $this->assertFileExists($source.'/manifest.json');
        $worldId='bulk_'.strtolower(Str::random(10));
        $levelId='level_001_'.$worldId;
        $puzzle=tempnam(sys_get_temp_dir(),'pq-inner-');
        $outer=tempnam(sys_get_temp_dir(),'pq-outer-');
        $created=[];
        $oldMedia=DB::table('studio_media')->pluck('id')->all();
        try {
            $title=['ar'=>'قلعة الاختبار','en'=>'Test Castle'];
            $meta=['level_id'=>$levelId,'world_id'=>$worldId,'display_code'=>'97-1',
                'position'=>1,'title'=>$title,'piece_count'=>16,
                'level_time_limit_seconds'=>1200,'three_star_seconds'=>360,
                'two_star_seconds'=>720,'previous_level_id'=>null];
            $manifest=json_decode(file_get_contents($source.'/manifest.json'),true);
            $manifest['level_id']=$levelId;
            $manifest['padding_px']=$manifest['padding_px']??65;
            $zip=new \ZipArchive();
            $this->assertTrue($zip->open($puzzle,\ZipArchive::OVERWRITE|\ZipArchive::CREATE));
            $iterator=new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($source,\FilesystemIterator::SKIP_DOTS));
            foreach($iterator as $item){
                if(!$item->isFile())continue;
                $name=str_replace(DIRECTORY_SEPARATOR,'/',substr($item->getPathname(),strlen($source)+1));
                if($name==='manifest.json')continue;
                $this->assertTrue($zip->addFile($item->getPathname(),$name));
            }
            $zip->addFromString('level.json',json_encode($meta,JSON_UNESCAPED_UNICODE));
            $zip->addFromString('manifest.json',json_encode($manifest,JSON_UNESCAPED_UNICODE));
            $this->assertTrue($zip->close());
            $world=[
                'schema_version'=>'puzzlequest.world_bulk.v1',
                'world'=>['id'=>$worldId,'position'=>97,'title'=>['ar'=>'عالم الاختبار','en'=>'Bulk World'],
                    'cover'=>['path'=>'images/cover.png'],'background'=>['path'=>'images/background.png']],
                'levels'=>[['id'=>$levelId,'position'=>1,'display_code'=>'97-1','title'=>$title,
                    'image'=>['path'=>'images/level-001.png'],
                    'puzzles'=>[['piece_count'=>16,'path'=>'puzzles/level-001-16.zip']]]],
            ];
            $zip=new \ZipArchive();
            $this->assertTrue($zip->open($outer,\ZipArchive::CREATE|\ZipArchive::OVERWRITE));
            $zip->addFromString('world.json',json_encode($world,JSON_UNESCAPED_UNICODE));
            foreach(['cover','background','level-001'] as $image)
                $this->assertTrue($zip->addFile($source.'/master.png','images/'.$image.'.png'));
            $this->assertTrue($zip->addFile($puzzle,'puzzles/level-001-16.zip'));
            $this->assertTrue($zip->close());
            $preview=$this->postJson('/admin/visual-studio/bulk',[
                'mode'=>'preview',
                'bundle'=>new UploadedFile($outer,'bulk-world.zip','application/zip',null,true),
            ])->assertOk()->assertJsonPath('world.id',$worldId)
                ->assertJsonPath('levels.0.piece_counts.0',16);
            $this->assertDatabaseMissing('worlds',['id'=>$worldId]);
            $this->postJson('/admin/visual-studio/bulk',[
                'mode'=>'import_publish','expected_sha256'=>$preview->json('sha256'),
                'confirm_world_id'=>$worldId,'publish_qa'=>'1','publish_confirm'=>'1',
                'bundle'=>new UploadedFile($outer,'bulk-world.zip','application/zip',null,true),
            ])->assertCreated()->assertJsonPath('world_id',$worldId)
                ->assertJsonPath('published',true)->assertJsonCount(1,'revisions')->assertJsonPath('revisions.0.state','published');
            $this->assertDatabaseHas('worlds',['id'=>$worldId,'published'=>1]);
            $this->assertDatabaseHas('levels',['id'=>$levelId,'published'=>1]);
            $this->assertDatabaseHas('content_revisions',['level_id'=>$levelId,'state'=>'published']);
            $this->assertSame(2,DB::table('studio_documents')
                ->where('world_id',$worldId)->where('state','published')->count());
            // Re-import the same ZIP into the existing world. All player-facing
            // IDs remain stable, old immutable revision assets are preserved.
            $oldActive=DB::table('levels')->where('id',$levelId)->value('active_revision_id');
            $oldRevision=DB::table('content_revisions')->where('id',$oldActive)->first();
            $oldAsset=public_path('content/'.$levelId.'/'.$oldRevision->revision.'/master.png');
            $this->assertFileExists($oldAsset);
            $this->postJson('/admin/visual-studio/bulk',[
                'mode'=>'import_publish','expected_sha256'=>$preview->json('sha256'),
                'confirm_world_id'=>$worldId,'publish_qa'=>'1','publish_confirm'=>'1',
                'bundle'=>new UploadedFile($outer,'bulk-world.zip','application/zip',null,true),
            ])->assertUnprocessable()->assertJsonValidationErrors('update_existing');

            // Change only the stage time limit to create a new immutable
            // release. Puzzle geometry and master pixels stay identical.
            $meta['level_time_limit_seconds']=1300;
            $innerZip=new \ZipArchive();
            $this->assertTrue($innerZip->open($puzzle));
            $this->assertTrue($innerZip->addFromString('level.json',json_encode($meta,JSON_UNESCAPED_UNICODE)));
            $this->assertTrue($innerZip->close());
            $outerZip=new \ZipArchive();
            $this->assertTrue($outerZip->open($outer));
            $this->assertTrue($outerZip->deleteName('puzzles/level-001-16.zip'));
            $this->assertTrue($outerZip->addFile($puzzle,'puzzles/level-001-16.zip'));
            $this->assertTrue($outerZip->close());
            $upgradePreview=$this->postJson('/admin/visual-studio/bulk',[
                'mode'=>'preview','bundle'=>new UploadedFile($outer,'bulk-world.zip','application/zip',null,true),
            ])->assertOk()->assertJsonPath('existing_world',true)
                ->assertJsonPath('existing_levels',1)->assertJsonPath('new_levels',0);
            $this->postJson('/admin/visual-studio/bulk',[
                'mode'=>'import','expected_sha256'=>$upgradePreview->json('sha256'),
                'confirm_world_id'=>$worldId,'draft_only'=>'1','update_existing'=>'1',
                'bundle'=>new UploadedFile($outer,'bulk-world.zip','application/zip',null,true),
            ])->assertOk()->assertJsonPath('updated_existing',true)->assertJsonPath('published',false);
            $this->assertDatabaseHas('worlds',['id'=>$worldId,'published'=>1]);
            $this->assertSame($oldActive,DB::table('levels')->where('id',$levelId)->value('active_revision_id'));
            $this->assertSame(1,DB::table('content_revisions')->where('level_id',$levelId)
                ->where('state','ready')->count());
            $this->postJson('/admin/visual-studio/bulk',[
                'mode'=>'import_publish','expected_sha256'=>$upgradePreview->json('sha256'),
                'confirm_world_id'=>$worldId,'publish_qa'=>'1','publish_confirm'=>'1','update_existing'=>'1',
                'bundle'=>new UploadedFile($outer,'bulk-world.zip','application/zip',null,true),
            ])->assertOk()->assertJsonPath('updated_existing',true)->assertJsonPath('published',true);
            $newActive=DB::table('levels')->where('id',$levelId)->value('active_revision_id');
            $this->assertNotSame($oldActive,$newActive);
            $this->assertDatabaseHas('content_revisions',['id'=>$oldActive,'state'=>'published']);
            $this->assertDatabaseHas('content_revisions',['id'=>$newActive,'state'=>'published']);
            $this->assertFileExists($oldAsset);
            $this->assertSame(1,DB::table('worlds')->where('id',$worldId)->count());
            $this->assertSame(1,DB::table('levels')->where('world_id',$worldId)->count());
            // Matching reimport after publishing must not produce duplicate revisions.
            $this->postJson('/admin/visual-studio/bulk',[
                'mode'=>'import_publish','expected_sha256'=>$upgradePreview->json('sha256'),
                'confirm_world_id'=>$worldId,'publish_qa'=>'1','publish_confirm'=>'1','update_existing'=>'1',
                'bundle'=>new UploadedFile($outer,'bulk-world.zip','application/zip',null,true),
            ])->assertOk()->assertJsonPath('updated_existing',true);
            $this->assertSame(2,DB::table('content_revisions')->where('level_id',$levelId)->count());

            // Existing world retained its position 97. A content creator can
            // submit a ZIP generated for position 98; its stage code is mapped
            // to the server's 97-1 without mutating the original package.
            $world['world']['position']=98;
            $world['levels'][0]['display_code']='98-1';
            $meta['display_code']='98-1';
            $meta['title']=['ar'=>'قلعة جديدة','en'=>'Updated Castle'];
            $world['levels'][0]['title']=$meta['title'];
            $innerZip=new \ZipArchive();
            $this->assertTrue($innerZip->open($puzzle));
            $this->assertTrue($innerZip->addFromString('level.json',json_encode($meta,JSON_UNESCAPED_UNICODE)));
            $this->assertTrue($innerZip->close());
            $outerZip=new \ZipArchive();
            $this->assertTrue($outerZip->open($outer));
            $this->assertTrue($outerZip->addFromString('world.json',json_encode($world,JSON_UNESCAPED_UNICODE)));
            $this->assertTrue($outerZip->deleteName('puzzles/level-001-16.zip'));
            $this->assertTrue($outerZip->addFile($puzzle,'puzzles/level-001-16.zip'));
            $this->assertTrue($outerZip->close());
            $reconcilePreview=$this->postJson('/admin/visual-studio/bulk',[
                'mode'=>'preview','bundle'=>new UploadedFile($outer,'bulk-world.zip','application/zip',null,true),
            ])->assertOk()->assertJsonPath('existing_world',true)
                ->assertJsonPath('position_reconciled',true)
                ->assertJsonPath('requested_world_position',98)
                ->assertJsonPath('effective_world_position',97)
                ->assertJsonPath('levels.0.display_code','97-1');
            $this->postJson('/admin/visual-studio/bulk',[
                'mode'=>'import','expected_sha256'=>$reconcilePreview->json('sha256'),
                'confirm_world_id'=>$worldId,'draft_only'=>'1','update_existing'=>'1',
                'bundle'=>new UploadedFile($outer,'bulk-world.zip','application/zip',null,true),
            ])->assertOk()->assertJsonPath('position_reconciled',true)->assertJsonPath('published',false);
            $this->assertDatabaseHas('worlds',['id'=>$worldId,'position'=>97]);
            $this->assertDatabaseHas('levels',['id'=>$levelId,'display_code'=>'97-1']);
            $oldStillActive=DB::table('levels')->where('id',$levelId)->value('active_revision_id');
            $reconciledPublish=$this->postJson('/admin/visual-studio/bulk',[
                'mode'=>'import_publish','expected_sha256'=>$reconcilePreview->json('sha256'),
                'confirm_world_id'=>$worldId,'publish_qa'=>'1','publish_confirm'=>'1','update_existing'=>'1',
                'bundle'=>new UploadedFile($outer,'bulk-world.zip','application/zip',null,true),
            ]);
            $this->assertSame(200,$reconciledPublish->status(),$reconciledPublish->getContent());
            $reconciledPublish->assertJsonPath('updated_existing',true);
            $this->assertDatabaseHas('levels',['id'=>$levelId,'display_code'=>'97-1',
                'title'=>json_encode($meta['title'],JSON_UNESCAPED_UNICODE)]);
            $this->assertNotSame($oldStillActive,DB::table('levels')->where('id',$levelId)->value('active_revision_id'));
            $this->assertDatabaseHas('content_revisions',['id'=>$oldStillActive,'state'=>'published']);
            $this->assertFileExists($oldAsset);
            $this->assertSame(3,DB::table('content_revisions')->where('level_id',$levelId)->count());
            $created=DB::table('studio_media')
                ->when($oldMedia!==[],fn($q)=>$q->whereNotIn('id',$oldMedia))
                ->pluck('relative_path')->all();
        } finally {
            @unlink($puzzle);@unlink($outer);
            foreach($created as $relative) {
                if(str_starts_with($relative,'studio-media/') &&
                    is_file(public_path($relative)))@unlink(public_path($relative));
            }
            $dest=public_path('content/'.$levelId);
            if(is_dir($dest))\Illuminate\Support\Facades\File::deleteDirectory($dest);
        }
    }

    public function test_standalone_stage_preview_rejects_missing_predecessor_and_mixed_roots(): void {
        $this->login();
        $worldId='stage_gap_test';
        DB::table('worlds')->insert(['id'=>$worldId,'position'=>1001,
            'title'=>json_encode(['ar'=>'عالم اختبار','en'=>'Gap world']),
            'published'=>false,'created_at'=>now(),'updated_at'=>now()]);
        $path=tempnam(sys_get_temp_dir(),'pq-gap-');
        try{
            $id='level_011_stage_gap_test';
            $zip=new \ZipArchive();
            $this->assertTrue($zip->open($path,\ZipArchive::CREATE|\ZipArchive::OVERWRITE));
            $zip->addFromString('level.json',json_encode([
                'world_id'=>$worldId,'level_id'=>$id,'position'=>11,'display_code'=>'10000-11',
                'title'=>['ar'=>'مرحلة جديدة','en'=>'New stage'],'piece_count'=>16]));
            $zip->addFromString('manifest.json',json_encode([
                'schema_version'=>'1.0.0','level_id'=>$id,'difficulty_piece_count'=>16]));
            $zip->addFromString('master.png','placeholder');
            $this->assertTrue($zip->close());
            $this->postJson('/admin/visual-studio/bulk',['mode'=>'preview',
                'bundle'=>new UploadedFile($path,'gap.zip','application/zip',null,true)])
                ->assertUnprocessable()->assertJsonValidationErrors(['bundle']);
            $this->assertDatabaseMissing('levels',['id'=>$id]);
            $this->assertTrue($zip->open($path));
            $zip->addFromString('world.json','{}');
            $this->assertTrue($zip->close());
            $this->postJson('/admin/visual-studio/bulk',['mode'=>'preview',
                'bundle'=>new UploadedFile($path,'mixed.zip','application/zip',null,true)])
                ->assertUnprocessable()->assertJsonValidationErrors(['bundle']);
            $this->assertDatabaseMissing('levels',['id'=>$id]);
        }finally{@unlink($path);}
    }

    public function test_standalone_stage_zip_is_detected_and_appended_without_world_art_changes(): void {
        $this->login();
        $worldId='stage_import_test';$levelId='level_002_stage_import_test';$prior='custom_prior_stage';
        $title=['ar'=>'مرحلة جديدة','en'=>'New stage'];
        $position=1000;
        DB::table('worlds')->insert(['id'=>$worldId,'position'=>$position,
            'title'=>json_encode(['ar'=>'عالم الاختبار','en'=>'Stage world']),
            'published'=>true,'created_at'=>now(),'updated_at'=>now()]);
        DB::table('levels')->insert(['id'=>$prior,'world_id'=>$worldId,'position'=>1,
            'display_code'=>$position.'-1','title'=>json_encode($title),'published'=>false,
            'created_at'=>now(),'updated_at'=>now()]);
        $before=(array)DB::table('worlds')->where('id',$worldId)->first();
        $source=base_path('public/content/green_valley_house_001/14b7da7ba829cffc58b2');
        $path=tempnam(sys_get_temp_dir(),'pq-stage-');$oldMedia=DB::table('studio_media')->pluck('id')->all();
        try {
            $meta=['level_id'=>$levelId,'world_id'=>$worldId,'display_code'=>'1-2','position'=>2,
                'title'=>$title,'piece_count'=>16,'level_time_limit_seconds'=>360,
                'three_star_seconds'=>150,'two_star_seconds'=>270,'previous_level_id'=>null];
            $manifest=json_decode(file_get_contents($source.'/manifest.json'),true);
            $manifest['level_id']=$levelId;$manifest['padding_px']=$manifest['padding_px']??65;
            $zip=new \ZipArchive();$this->assertTrue($zip->open($path,\ZipArchive::CREATE|\ZipArchive::OVERWRITE));
            $zip->addFile($source.'/master.png','master.png');
            for($i=0;$i<16;$i++){
                $piece='piece_'.str_pad((string)$i,3,'0',STR_PAD_LEFT);
                foreach(['16_pieces/'.$piece.'.png','16_masks_svg/'.$piece.'.svg'] as $file)
                    $this->assertTrue($zip->addFile($source.'/'.$file,$file));
            }
            $zip->addFromString('level.json',json_encode($meta,JSON_UNESCAPED_UNICODE));
            $zip->addFromString('manifest.json',json_encode($manifest,JSON_UNESCAPED_UNICODE));
            $this->assertTrue($zip->close());
            $sha=hash_file('sha256',$path);
            $preview=$this->postJson('/admin/visual-studio/bulk',['mode'=>'preview',
                'bundle'=>new UploadedFile($path,'unrelated-name.zip','application/zip',null,true)])
                ->assertOk()->assertJsonPath('package_type','stage')
                ->assertJsonPath('levels.0.display_code',$position.'-2')
                ->assertJsonPath('world.id',$worldId)->assertJsonPath('sha256',$sha);
            $this->assertDatabaseMissing('levels',['id'=>$levelId]);
            $job=$preview->json('job_id');
            $this->postJson('/admin/visual-studio/bulk/jobs/begin',['mode'=>'import',
                'job_id'=>$job,'expected_sha256'=>$sha,'confirm_world_id'=>$worldId,
                'draft_only'=>1,'update_existing'=>1])->assertOk();
            $this->postJson('/admin/visual-studio/bulk/jobs/'.$job.'/advance',[])->assertStatus(202);
            $this->postJson('/admin/visual-studio/bulk/jobs/'.$job.'/advance',[])->assertStatus(202);
            $this->postJson('/admin/visual-studio/bulk/jobs/'.$job.'/advance',[])
                ->assertOk()->assertJsonPath('phase','done')->assertJsonPath('published',false);
            $this->assertDatabaseHas('levels',['id'=>$levelId,'world_id'=>$worldId,
                'position'=>2,'display_code'=>$position.'-2','previous_level_id'=>$prior,'published'=>0]);
            $this->assertDatabaseHas('content_revisions',['level_id'=>$levelId,'state'=>'ready']);
            $this->assertSame($before,(array)DB::table('worlds')->where('id',$worldId)->first());
            $this->assertDatabaseMissing('studio_documents',['kind'=>'world_art','world_id'=>$worldId]);
            $this->assertSame($sha,hash_file('sha256',$path));
            // Direct import of the identical draft is idempotent.
            app(\App\Services\WorldBulkImport::class)->import($path,$sha,
                (int)DB::table('admins')->where('role','owner')->value('id'),false,true);
            $this->assertSame(1,DB::table('content_revisions')->where('level_id',$levelId)->count());
            DB::table('levels')->where('id',$levelId)->update(['published'=>true]);
            $this->postJson('/admin/visual-studio/bulk',['mode'=>'preview',
                'bundle'=>new UploadedFile($path,'stage.zip','application/zip',null,true)])
                ->assertUnprocessable()->assertJsonValidationErrors(['bundle']);
        } finally {
            @unlink($path);
            foreach(DB::table('studio_media')->whereNotIn('id',$oldMedia)->pluck('relative_path') as $relative)
                if(str_starts_with($relative,'studio-media/'))@unlink(public_path($relative));
            \Illuminate\Support\Facades\File::deleteDirectory(public_path('content/'.$levelId));
        }
    }

}
