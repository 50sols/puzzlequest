<?php
namespace Tests\Feature;

use App\Services\{Identity,Rewards,Wallet,PerformancePolicy};
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

final class ReadPerformanceContractTest extends TestCase {
    use RefreshDatabase;

    protected function setUp(): void {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
    }

    private function player(string $name): int {
        $result=app(Identity::class)->guest([
            'device_name'=>'Read contract test','platform'=>'android','device_id'=>(string)Str::uuid()]);
        $id=(int)$result['player']['id'];
        DB::table('users')->where('id',$id)->update([
            'name'=>$name,'is_guest'=>false,'email_verified_at'=>now(),'status'=>'active','visibility'=>'public']);
        return $id;
    }

    public function test_scheduled_outcome_telemetry_is_bounded_and_does_not_expose_output(): void {
        $old=app()->storagePath();$temp=sys_get_temp_dir().'/pq-scheduler-test-'.Str::uuid();
        app()->useStoragePath($temp);
        try{
            $metrics=\App\Services\PerformanceMetrics::class;
            $this->assertNull($metrics::scheduledReport()['queue_worker']);
            $metrics::scheduledOutcome('queue_worker','started');
            $this->assertSame('started',$metrics::scheduledReport()['queue_worker']['status']);
            $metrics::scheduledOutcome('queue_worker','failure');
            $this->assertSame('failure',$metrics::scheduledReport()['queue_worker']['status']);
            $this->assertArrayHasKey('last_failure_at',$metrics::scheduledReport()['queue_worker']);
            $metrics::scheduledOutcome('queue_worker','started');
            $metrics::scheduledOutcome('queue_worker','success');
            $row=$metrics::scheduledReport()['queue_worker'];
            $this->assertSame('success',$row['status']);
            $this->assertArrayHasKey('last_success_at',$row);
            $this->assertArrayHasKey('last_failure_at',$row);
            $metrics::scheduledOutcome('../unexpected','failure');
            $this->assertCount(3,$metrics::scheduledReport());
            $this->assertCount(1,glob($temp.'/app/private/pq-performance/*.json'));
        }finally{app()->useStoragePath($old);\Illuminate\Support\Facades\File::deleteDirectory($temp);}
    }

    public function test_hosting_provider_parsers_only_accept_scoped_recent_measurements(): void {
        $controller=\App\Http\Controllers\PerformanceCenterController::class;$now=1700000000;
        $row=['from'=>$now-120,'to'=>$now-60,'usage'=>['cpu'=>['lve'=>25.5,'mysql'=>90],'pmem'=>['lve'=>1048576],'ep'=>['lve'=>0],'io'=>['lve'=>2048]],
            'limits'=>['cpu'=>['lve'=>200],'pmem'=>['lve'=>0]],'faults'=>['ep'=>['lve'=>0]]];
        $result=$controller::normalizeLve(['result'=>'success','user'=>[$row]],$now);
        $this->assertEquals(25.5,$result['values']['cpu_used']);
        $this->assertEquals(1,$result['values']['ram_used']);
        $this->assertEquals(2,$result['values']['io_used']);
        $this->assertEquals(0,$result['values']['ep_used']);
        $this->assertSame(0,$result['faults']['ep']);
        $this->assertArrayNotHasKey('ram_limit',$result['values']);
        $this->assertNull($controller::normalizeLve(['result'=>'success','users'=>[$row]],$now));
        $this->assertNull($controller::normalizeLve(['result'=>'success','user'=>[array_replace($row,['to'=>$now+1])]],$now));
        $quota=$controller::normalizeQuota(['result'=>['status'=>1,'data'=>['bytes_used'=>2097152,'byte_limit'=>0]]],$now);
        $this->assertEquals(2,$quota['values']['disk_used']);
        $this->assertArrayNotHasKey('disk_limit',$quota['values']);
        $this->assertNull($controller::normalizeQuota(['result'=>['status'=>0,'data'=>['bytes_used'=>0]]],$now));
    }

    public function test_performance_comparison_distinguishes_unknown_from_zero_and_sample_coverage(): void {
        $controller=\App\Http\Controllers\PerformanceCenterController::class;
        $current=['api/v1/missions'=>['n'=>20,'rpm'=>40,'errors'=>0,'cache_n'=>10,'cache_hits'=>8,'sql_n'=>5,'sql_avg_count'=>3,'sql_avg_ms'=>2,'p95'=>100]];
        $comparison=$controller::compareWindows([],$current);
        $this->assertNull($comparison['before']['rpm']);
        $this->assertNull($comparison['before']['errors_pct']);
        $this->assertEquals(0,$comparison['after']['errors_pct']);
        $this->assertEquals(80,$comparison['after']['cache_hit_pct']);
        $this->assertSame(100,$comparison['routes']['api/v1/missions']['after_p95']);
        $this->assertNull($comparison['routes']['api/v1/missions']['before_p95']);
        $previous=['api/v1/missions'=>['n'=>19,'rpm'=>38,'errors'=>1,'p95'=>250]];
        $this->assertNull($controller::compareWindows($previous,$current)['routes']['api/v1/missions']['before_p95']);
    }

    public function test_queue_backlog_and_worker_lifecycle_are_measured_without_payloads(): void {
        $old=app()->storagePath();$temp=sys_get_temp_dir().'/pq-queue-metrics-'.Str::uuid();
        app()->useStoragePath($temp);
        try{
            $metrics=\App\Services\PerformanceMetrics::class;$now=time();
            config(['queue.default'=>'database','queue.connections.database.retry_after'=>90]);
            foreach([[null,$now-50],[null,$now+60],[$now-5,$now-10],[$now-100,$now-120]] as [$reserved,$available])
                DB::table('jobs')->insert(['queue'=>'default','payload'=>'private-test-payload','attempts'=>0,
                    'reserved_at'=>$reserved,'available_at'=>$available,'created_at'=>$now-200]);
            $backlog=$metrics::queueBacklog($now);
            $this->assertSame(4,$backlog['total']);$this->assertSame(1,$backlog['ready']);
            $this->assertSame(1,$backlog['delayed']);$this->assertSame(2,$backlog['reserved']);
            $this->assertSame(1,$backlog['retry_due']);$this->assertSame(50,$backlog['oldest_ready_seconds']);
            $this->assertNull($metrics::queueReport()['processed']);
            $job=\Mockery::mock(\Illuminate\Contracts\Queue\Job::class);
            // Laravel's own log-context listener hydrates the queue payload.
            $job->shouldReceive('payload')->andReturn([]);
            $job->shouldReceive('hasFailed')->andReturn(false);
            $job->shouldReceive('isReleased')->andReturn(false);
            event(new \Illuminate\Queue\Events\JobProcessing('database',$job));
            event(new \Illuminate\Queue\Events\JobProcessed('database',$job));
            event(new \Illuminate\Queue\Events\JobFailed('database',$job,new \RuntimeException('private-test-exception')));
            event(new \Illuminate\Queue\Events\JobProcessing('sync',$job));
            $report=$metrics::queueReport();
            $this->assertSame(1,$report['started']);$this->assertSame(1,$report['processed']);$this->assertSame(1,$report['failed']);
            $this->assertSame(1,$report['timed']);$this->assertNotNull($report['mean_ms']);
            foreach(glob($temp.'/app/private/pq-performance/*.json') as $file)$this->assertStringNotContainsString('private-test',file_get_contents($file));
        }finally{app()->useStoragePath($old);\Illuminate\Support\Facades\File::deleteDirectory($temp);}
    }

    public function test_gameplay_batch_uses_two_event_queries_and_rejects_conflicting_replay_atomically(): void {
        $uid=$this->player('Batch fixture');
        $level=DB::table('levels')->join('worlds','worlds.id','=','levels.world_id')
            ->where('worlds.published',true)->where('levels.published',true)->whereNull('levels.previous_level_id')->first(['levels.*']);
        $game=app(\App\Services\Game::class);
        $attempt=$game->start(DB::table('users')->find($uid),$level->id)['id'];
        $snapshot=\App\Support\Json::read(DB::table('attempts')->where('id',$attempt)->value('snapshot'));
        $pieces=$snapshot['manifest']['pieces'];$this->assertGreaterThanOrEqual(4,count($pieces));
        $events=[];
        foreach(array_slice($pieces,0,3) as $piece)$events[]=['event_id'=>(string)Str::uuid(),'piece_id'=>$piece['id'],'anchor'=>$piece['snap_anchor_px']];
        DB::enableQueryLog();DB::flushQueryLog();
        $result=DB::transaction(fn()=>$game->eventBatch($uid,$attempt,$events));
        $log=DB::getQueryLog();DB::disableQueryLog();DB::flushQueryLog();
        $eventQueries=array_filter($log,fn($row)=>str_contains(strtolower($row['query']),'game_events'));
        $this->assertCount(2,$eventQueries);
        $this->assertCount(3,$result['placed_piece_ids']);
        $this->assertCount(3,DB::transaction(fn()=>$game->eventBatch($uid,$attempt,$events))['placed_piece_ids']);
        $fresh=['event_id'=>(string)Str::uuid(),'piece_id'=>$pieces[3]['id'],'anchor'=>$pieces[3]['snap_anchor_px']];
        $conflict=['event_id'=>$events[0]['event_id'],'piece_id'=>$pieces[3]['id'],'anchor'=>$pieces[3]['snap_anchor_px']];
        try{
            DB::transaction(fn()=>$game->eventBatch($uid,$attempt,[$fresh,$conflict]));
            $this->fail('Conflicting event was accepted');
        }catch(\Illuminate\Http\Exceptions\HttpResponseException $e){$this->assertSame(409,$e->getResponse()->getStatusCode());}
        $this->assertSame(3,DB::table('game_events')->where('attempt_id',$attempt)->count());
        $this->assertDatabaseMissing('game_events',['id'=>$fresh['event_id']]);
    }

    public function test_measured_mission_window_migration_is_present_and_retry_safe(): void {
        $schema=\Illuminate\Support\Facades\Schema::class;
        $this->assertTrue($schema::hasIndex('attempts','pq_attempts_mission_window'));
        $migration=require database_path('migrations/2026_12_15_000002_attempt_mission_window_index.php');
        $migration->up();$migration->up();
        $index=collect($schema::getIndexes('attempts'))->firstWhere('name','pq_attempts_mission_window');
        $this->assertSame(['user_id','state','completed_at'],$index['columns']);
    }

    public function test_progress_upsert_keeps_best_values_and_first_completion_timestamp(): void {
        $uid=$this->player('Progress upsert');
        $game=app(\App\Services\Game::class);
        $write=new \ReflectionMethod($game,'recordProgress');
        $write->invoke($game,$uid,'fixture-level',2,5000);
        $first=DB::table('progress')->where('user_id',$uid)->where('level_id','fixture-level')->first();
        $write->invoke($game,$uid,'fixture-level',1,9000);
        $write->invoke($game,$uid,'fixture-level',3,4000);
        $after=DB::table('progress')->where('user_id',$uid)->where('level_id','fixture-level')->first();
        $this->assertSame(1,DB::table('progress')->where('user_id',$uid)->where('level_id','fixture-level')->count());
        $this->assertSame(3,(int)$after->best_stars);
        $this->assertSame(4000,(int)$after->best_elapsed_ms);
        $this->assertSame($first->first_completed_at,$after->first_completed_at);
    }

    public function test_operation_rolls_back_rendered_error_response_without_idempotency_record(): void {
        $uid=$this->player('Atomic HTTP mutation');
        $request=\Illuminate\Http\Request::create('/api/v1/fixture','POST',[],[],[],['HTTP_IDEMPOTENCY_KEY'=>'fixture-operation-12345']);
        $request->attributes->set('player',DB::table('users')->find($uid));
        try{
            app(\App\Http\Middleware\Idempotent::class)->handle($request,function()use($uid){
                DB::table('claims')->insert(['user_id'=>$uid,'type'=>'achievement','reference'=>'fixture-rollback','created_at'=>now()]);
                return response()->json(['error'=>'fixture_rejected'],409);
            });
            $this->fail('Error response committed an operation');
        }catch(\Illuminate\Http\Exceptions\HttpResponseException $e){
            $this->assertSame(409,$e->getResponse()->getStatusCode());
        }
        $this->assertDatabaseMissing('claims',['user_id'=>$uid,'reference'=>'fixture-rollback']);
        $this->assertDatabaseMissing('operations',['user_id'=>$uid,'operation_key'=>'fixture-operation-12345']);
    }

    public function test_activity_candidate_is_revalidated_for_privacy_and_name_changes(): void {
        $id=$this->player('Public player');
        app(Wallet::class)->change($id,'daily:read-contract',['coins'=>1]);
        $this->getJson('/api/v1/activity/recent')->assertOk()
            ->assertJsonPath('event.player_name','Public player');
        DB::table('users')->where('id',$id)->update(['name'=>'Renamed player']);
        $this->getJson('/api/v1/activity/recent')->assertOk()
            ->assertJsonPath('event.player_name','Renamed player');
        DB::table('users')->where('id',$id)->update(['visibility'=>'private']);
        $this->getJson('/api/v1/activity/recent')->assertOk()->assertJsonPath('event',null);
    }

    public function test_mission_claim_lookup_is_scoped_to_player_and_current_cycle(): void {
        $one=$this->player('First');
        $two=$this->player('Second');
        $rewards=app(Rewards::class);
        $rows=$rewards->missions($one);
        $this->assertNotEmpty($rows);
        foreach($rows as $row) {
            $this->assertSame(0,$row['progress']);
            $this->assertFalse($row['claimed']);
        }
        $first=$rows[0];
        DB::table('claims')->insert([
            'user_id'=>$one,'type'=>'mission',
            'reference'=>$first['id'].':'.$first['cycle'],'created_at'=>now(),
        ]);
        $this->assertTrue($rewards->missions($one)[0]['claimed']);
        $this->assertFalse($rewards->missions($two)[0]['claimed']);
    }

    public function test_mission_aggregation_preserves_cycle_boundaries_assistance_and_player_scope(): void {
        $this->travelTo(\Carbon\CarbonImmutable::parse('2026-12-16 12:00:00'));
        $one=$this->player('Mission cycle one');$two=$this->player('Mission cycle two');
        $types=['successful_attempts','unique_correct_piece_placements','successful_attempt_without_any_used_assistance'];
        foreach(['daily','weekly'] as $period)config(['puzzlequest.rules.missions.'.$period=>
            array_map(fn($type)=>['id'=>$period.'-'.$type,'type'=>$type,'target'=>1],$types)]);
        $level=DB::table('levels')->first();
        $revision=$level->active_revision_id??(string)Str::uuid();
        foreach([[$one,now()->copy()->startOfDay(),0],[$one,now()->copy()->subDay(),1],
            [$one,now()->copy()->subWeek(),0],[$two,now(),0]] as [$uid,$at,$hints]){
            $attempt=(string)Str::uuid();
            DB::table('attempts')->insert(['id'=>$attempt,'user_id'=>$uid,'level_id'=>$level->id,'revision_id'=>$revision,
                'state'=>'completed','snapshot'=>'{}','hints_used'=>$hints,'completed_at'=>$at,'created_at'=>$at,'updated_at'=>$at]);
            DB::table('game_events')->insert(['id'=>(string)Str::uuid(),'user_id'=>$uid,'attempt_id'=>$attempt,
                'type'=>'piece_placed','piece_id'=>'piece_001','payload'=>'{}','created_at'=>$at]);
        }
        $rows=collect(app(Rewards::class)->missions($one))->keyBy('id');
        foreach($types as $type)$this->assertSame(1,$rows['daily-'.$type]['progress']);
        $this->assertSame(2,$rows['weekly-successful_attempts']['progress']);
        $this->assertSame(2,$rows['weekly-unique_correct_piece_placements']['progress']);
        $this->assertSame(1,$rows['weekly-successful_attempt_without_any_used_assistance']['progress']);
    }

    public function test_mission_projection_uses_at_most_three_queries_for_both_cycles(): void {
        $id=$this->player('Mission query budget');
        DB::flushQueryLog();DB::enableQueryLog();
        try{
            $rows=app(Rewards::class)->missions($id);
            $queries=DB::getQueryLog();
        }finally{DB::disableQueryLog();DB::flushQueryLog();}
        $this->assertNotEmpty($rows);
        $this->assertLessThanOrEqual(3,count($queries));
        foreach($rows as $row)$this->assertSame(0,$row['progress']);
    }

    public function test_optional_limits_are_scoped_and_never_block_coordinated_foreground_or_legacy_in_opt_in(): void {
        config(['puzzlequest.performance'=>['mode'=>'critical','enforcement'=>'opt_in']]);
        $one=app(Identity::class)->guest(['device_name'=>'One','platform'=>'android','device_id'=>(string)Str::uuid()]);
        $two=app(Identity::class)->guest(['device_name'=>'Two','platform'=>'android','device_id'=>(string)Str::uuid()]);
        $h=['Authorization'=>'Bearer '.$one['access_token'],'X-PQ-Read-Coordinator'=>'1','X-PQ-Background-Read'=>'1'];
        for($i=0;$i<6;$i++)$this->getJson('/api/v1/missions',$h)->assertOk();
        $this->getJson('/api/v1/missions',$h)->assertStatus(429)->assertHeader('Retry-After');
        $this->getJson('/api/v1/missions',['Authorization'=>$h['Authorization'],'X-PQ-Read-Coordinator'=>'1'])->assertOk();
        $this->getJson('/api/v1/missions',['Authorization'=>$h['Authorization']])->assertOk();
        $this->getJson('/api/v1/me',$h)->assertOk();
        $h['Authorization']='Bearer '.$two['access_token'];
        $this->getJson('/api/v1/missions',$h)->assertOk();
        $this->getJson('/api/v1/status')->assertOk()->assertJsonPath('performance.visible_seconds',300);
        $this->assertSame(['mode'=>'normal','enforcement'=>'observe'],PerformancePolicy::normalize(['mode'=>'bad','enforcement'=>'bad']));
    }

    public function test_auto_policy_hysteresis_stale_fallback_and_manual_override(): void {
        $high=['api/v1/missions'=>['n'=>35,'rpm'=>350,'p95'=>500]];
        $critical=['api/v1/missions'=>['n'=>65,'rpm'=>650,'p95'=>1000]];
        $quiet=['api/v1/missions'=>['n'=>20,'rpm'=>200,'p95'=>250]];
        $state=[];
        foreach([10,11] as $m)$state=PerformancePolicy::nextAuto($state,$high,$m);
        $this->assertSame('normal',$state['mode']);
        $state=PerformancePolicy::nextAuto($state,$high,12);
        $this->assertSame('high',$state['mode']);
        $state=PerformancePolicy::nextAuto($state,$critical,13);
        $this->assertSame('high',$state['mode']);
        $state=PerformancePolicy::nextAuto($state,$critical,14);
        $this->assertSame('critical',$state['mode']);
        foreach([15,16,17,18] as $m)$state=PerformancePolicy::nextAuto($state,$quiet,$m);
        $this->assertSame('critical',$state['mode']);
        $state=PerformancePolicy::nextAuto($state,$quiet,19);
        $this->assertSame('normal',$state['mode']);
        config(['puzzlequest.performance'=>['mode'=>'auto','enforcement'=>'observe'],
            'puzzlequest.performance_auto'=>['mode'=>'critical','observed'=>20]]);
        $this->assertSame('critical',PerformancePolicy::effective(23));
        $this->assertSame('normal',PerformancePolicy::effective(26));
        config(['puzzlequest.performance'=>['mode'=>'high','enforcement'=>'observe']]);
        $this->assertSame('high',PerformancePolicy::effective(26));
    }

    public function test_catalog_validator_is_stable_player_bound_and_invalidated_by_publication(): void {
        $one=app(Identity::class)->guest(['device_name'=>'Catalog one','platform'=>'android','device_id'=>(string)Str::uuid()]);
        $two=app(Identity::class)->guest(['device_name'=>'Catalog two','platform'=>'android','device_id'=>(string)Str::uuid()]);
        $h=['Authorization'=>'Bearer '.$one['access_token']];
        $full=$this->getJson('/api/v1/catalog',$h)->assertOk()->assertJsonPath('catalog_sync',1)->json();
        $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/D',$full['catalog_revision']);
        $revision=$full['catalog_revision'];
        $this->travel(2)->seconds();
        $this->getJson('/api/v1/catalog?known_revision='.$revision,$h)->assertOk()
            ->assertExactJson(['catalog_sync'=>1,'unchanged'=>true,'catalog_revision'=>$revision]);
        $this->getJson('/api/v1/catalog?known_revision='.$revision,['Authorization'=>'Bearer '.$two['access_token']])
            ->assertOk()->assertJsonStructure(['catalog','canonical_base64','sha256','catalog_revision']);
        $world=DB::table('worlds')->where('published',true)->first();
        $this->assertNotNull($world);
        DB::table('worlds')->where('id',$world->id)->update(['published'=>false]);
        $changed=$this->getJson('/api/v1/catalog?known_revision='.$revision,$h)->assertOk()->json();
        $this->assertNotSame($revision,$changed['catalog_revision']);
        $this->assertArrayHasKey('catalog',$changed);
        $this->getJson('/api/v1/catalog?known_revision=invalid',$h)->assertOk()->assertJsonStructure(['catalog']);
    }

    public function test_opt_in_catalog_delta_has_tombstones_and_is_not_shared_between_players(): void {
        $one=app(Identity::class)->guest(['device_name'=>'Delta one','platform'=>'android','device_id'=>(string)Str::uuid()]);
        $two=app(Identity::class)->guest(['device_name'=>'Delta two','platform'=>'android','device_id'=>(string)Str::uuid()]);
        $h=['Authorization'=>'Bearer '.$one['access_token']];
        $full=$this->getJson('/api/v1/catalog?sync=2',$h)->assertOk()->json();
        $this->assertNotEmpty($full['catalog']['levels']);
        $revision=$full['catalog_revision'];
        $level=$full['catalog']['levels'][0]['id'];
        DB::table('levels')->where('id',$level)->update(['published'=>false]);
        $changed=$this->getJson('/api/v1/catalog?sync=2&known_revision='.$revision,$h)->assertOk()->json();
        $this->assertNotSame($revision,$changed['catalog_revision']);
        $this->assertSame(2,$changed['catalog_sync']);
        $this->assertContains($level,$changed['delta']['level_removed']);
        $this->assertNotContains($level,$changed['delta']['level_order']);
        $this->assertSame($revision,$changed['delta']['base_revision']);
        $this->assertSame($changed['sha256'],hash('sha256',base64_decode($changed['canonical_base64'])));
        $this->getJson('/api/v1/catalog?sync=2&known_revision='.$revision,['Authorization'=>'Bearer '.$two['access_token']])
            ->assertOk()->assertJsonStructure(['catalog','canonical_base64']);
        $this->getJson('/api/v1/catalog?known_revision='.$revision,$h)->assertOk()->assertJsonStructure(['catalog']);
    }

    public function test_sampled_sql_metrics_aggregate_without_sql_text(): void {
        $metrics=app(\App\Services\PerformanceMetrics::class);
        $old=app()->storagePath();
        $tmp=sys_get_temp_dir().'/pq-metrics-test-'.Str::uuid();
        app()->useStoragePath($tmp);
        try{
            $metrics->record('api/v1/missions',200,50,['count'=>4,'ms'=>12.5,'slow'=>0],true);
            $metrics->record('api/v1/missions',429,100,['count'=>2,'ms'=>105,'slow'=>1],true,false,null,false);
            $metrics->record('api/v1/missions',503,500,null,true,false,null,true);
            $minute=intdiv(time(),60);
            $dir=$tmp.'/app/private/pq-performance';
            $file=$dir.'/'.($minute%60).'.json';
            // Reclassify the test sample as a completed minute.
            $data=json_decode(file_get_contents($file),true);
            $data['minute']=$minute-1;
            file_put_contents($dir.'/'.(($minute-1)%60).'.json',json_encode($data));
            $row=$metrics->report(1)['api/v1/missions'];
            $this->assertEquals(3,$row['sql_avg_count']);
            $this->assertEquals(58.8,$row['sql_avg_ms']);
            $this->assertSame(1,$row['sql_slow_samples']);
            $this->assertSame(2,$row['sql_n']);
            $this->assertSame(1,$row['unavailable']);
            $this->assertSame(3,$row['status_n']);
            $this->assertSame(1,$row['cache_misses']);
            $history=$metrics->history(2);
            $this->assertNull($history[0]['rpm']);
            $this->assertSame(30,$history[1]['rpm']);
            $this->assertSame(1,$history[1]['unavailable']);
        }finally{
            app()->useStoragePath($old);
            \Illuminate\Support\Facades\File::deleteDirectory($tmp);
        }
    }

    public function test_capacity_planning_never_invents_an_untested_limit(): void {
        $policy=['mode'=>'normal','enforcement'=>'observe'];
        $now=1700000000;
        $rows=['api/v1/missions'=>['rpm'=>120,'n'=>60,'errors'=>0,'throttled'=>0,'p95'=>250]];
        $estimate=\App\Http\Controllers\PerformanceCenterController::capacity([], $rows,12,'1.0.37',$policy,'normal',$now);
        $this->assertSame('unmeasured',$estimate['status']);
        $this->assertNull($estimate['safe_players']);
        $baseline=['version'=>'1.0.37','mode'=>'normal','effective'=>'normal','enforcement'=>'observe',
            'recorded_at'=>$now,'minutes'=>20,'players'=>100,'rpm'=>600,'p95_ms'=>250,'errors_pct'=>0.1,
            'cpu_pct'=>65,'memory_pct'=>60,'entry_pct'=>50,'faults'=>0];
        $good=\App\Http\Controllers\PerformanceCenterController::capacity($baseline,$rows,12,'1.0.37',$policy,'normal',$now);
        $this->assertSame(75,$good['safe_players']);
        $this->assertSame(450,$good['safe_rpm']);
        $this->assertSame('within_tested_envelope',$good['status']);
        $bad=$baseline;$bad['faults']=1;
        $this->assertNull(\App\Http\Controllers\PerformanceCenterController::capacity($bad,$rows,12,'1.0.37',$policy,'normal',$now)['safe_players']);
        $this->assertSame('stale',\App\Http\Controllers\PerformanceCenterController::capacity($baseline,$rows,12,'1.0.38',$policy,'normal',$now)['status']);
    }

    public function test_mission_projection_is_read_only_and_invalidates_after_mutation(): void {
        $one=$this->player('Cache one');$two=$this->player('Cache two');
        $rewards=app(\App\Services\Rewards::class);
        $rows=$rewards->missionProjection($one);
        $this->assertNotEmpty($rows);
        $first=$rows[0];
        DB::table('claims')->insert(['user_id'=>$one,'type'=>'mission','reference'=>$first['id'].':'.$first['cycle'],'created_at'=>now()]);
        \App\Services\Rewards::invalidateMissionProjection($one);
        $this->assertTrue($rewards->missionProjection($one)[0]['claimed']);
        $this->assertFalse($rewards->missionProjection($two)[0]['claimed']);
        $this->assertTrue($rewards->missions($one)[0]['claimed']);
    }

    public function test_retention_keeps_release_references_and_recent_reserve(): void {
        $now=1700000000;$entries=[];
        for($i=0;$i<12;$i++)$entries[]=['path'=>'backups/'.$i.'.pqb','modified'=>$now-(100+$i)*86400,'bytes'=>100];
        $plan=\App\Services\Backups::retentionPlan($entries,['backups/8.pqb'],$now);
        $this->assertSame(12,$plan['count']);
        $this->assertSame(4,$plan['eligible_count']);
        $this->assertSame(400,$plan['eligible_bytes']);
        $this->assertSame('recent_reserve',$plan['entries'][0]['reason']);
        $this->assertSame('release_reference',$plan['entries'][8]['reason']);
        $this->assertFalse($plan['entries'][8]['eligible']);
        $entries[11]['modified']=$now-3600;
        $plan=\App\Services\Backups::retentionPlan($entries,['backups/8.pqb'],$now);
        $this->assertSame('recent_reserve',$plan['entries'][0]['reason']);
    }
}
