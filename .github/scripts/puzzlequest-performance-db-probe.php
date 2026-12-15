<?php
// Isolated source-only CI performance contract; no HTTP/load or production access.
if(getenv('GITHUB_ACTIONS')!=='true'||getenv('APP_ENV')!=='testing'||
    getenv('DB_HOST')!=='127.0.0.1'||getenv('DB_DATABASE')!=='pq_perf_contract'||
    getenv('DB_USERNAME')!=='pq_perf_ci'||getenv('DB_URL')!=='')
    throw new RuntimeException('Disposable GitHub Actions database only');
$base=dirname(__DIR__,2).'/PuzzleQuest_Code/backend';
require $base.'/vendor/autoload.php';
$app=require $base.'/bootstrap/app.php';
$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();
 // Laravel's CLI exception renderer may return without a nonzero exit in a
 // standalone script. A failed probe must never be reported as passing CI.
 set_exception_handler(static function(\Throwable $error): void {
     if(PHP_SAPI==='cli-server'){http_response_code(500);echo '{"error":"isolated_fixture_failed"}';return;}
     fwrite(STDERR,'Isolated probe failed: '.get_class($error).' at line '.$error->getLine().PHP_EOL);
     if($error instanceof \RuntimeException&&!$error instanceof \Illuminate\Database\QueryException)
         fwrite(STDERR,substr($error->getMessage(),0,240).PHP_EOL);
     exit(1);
 });

use Illuminate\Support\Facades\{Artisan,DB,Schema};
use Illuminate\Support\Str;
use App\Services\{Identity,Rewards};
use Carbon\CarbonImmutable;

function verify(bool $condition,string $message): void {
    if(!$condition)throw new RuntimeException($message);
}
$db=DB::connection();
verify($db->getDriverName()==='mysql'&&$db->getDatabaseName()==='pq_perf_contract'
    &&$db->getConfig('host')==='127.0.0.1'&&$db->getConfig('username')==='pq_perf_ci','Database guard');
verify(count(DB::select('SHOW TABLES'))===0,'Fixture schema must be empty');
verify(Artisan::call('migrate',['--force'=>true,'--seed'=>true])===0,'Fixture migration/seed failed');
CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-16 12:00:00'));
\Carbon\Carbon::setTestNow(CarbonImmutable::getTestNow());
$types=['successful_attempts','unique_correct_piece_placements','successful_attempt_without_any_used_assistance'];
foreach(['daily','weekly'] as $period)config(['puzzlequest.rules.missions.'.$period=>
    array_map(fn($type)=>['id'=>$period.'-'.$type,'type'=>$type,'target'=>1],$types)]);
$level=DB::table('levels')->whereNotNull('active_revision_id')->first();
verify($level!==null,'Missing test level');
$players=[];
for($i=0;$i<8;$i++){
    $player=app(Identity::class)->guest(['device_name'=>'CI performance fixture','platform'=>'android','device_id'=>(string)Str::uuid()]);
    $players[]=(int)$player['player']['id'];
}
foreach($players as $uid){
    $attempts=[];$events=[];
    for($i=0;$i<80;$i++){
        $id=(string)Str::uuid();
        $at=now()->copy()->subDays($i%4);
        $attempts[]=['id'=>$id,'user_id'=>$uid,'level_id'=>$level->id,'revision_id'=>$level->active_revision_id,
            'state'=>'completed','snapshot'=>'{}','hints_used'=>$i%2,'completed_at'=>$at,'created_at'=>$at,'updated_at'=>$at];
        for($j=0;$j<10;$j++)$events[]=['id'=>(string)Str::uuid(),'user_id'=>$uid,'attempt_id'=>$id,
            'type'=>'piece_placed','piece_id'=>'piece_'.$j,'payload'=>'{}','created_at'=>$at];
    }
    DB::table('attempts')->insert($attempts);
    foreach(array_chunk($events,200) as $chunk)DB::table('game_events')->insert($chunk);
}
$uid=$players[0];
DB::enableQueryLog();DB::flushQueryLog();
$rows=collect(app(Rewards::class)->missions($uid))->keyBy('id');
$queries=DB::getQueryLog();DB::disableQueryLog();DB::flushQueryLog();
verify(count($queries)===3,'Mission read query budget exceeded');
verify($rows['daily-successful_attempts']['progress']===20,'Daily count mismatch');
verify($rows['weekly-successful_attempts']['progress']===60,'Monday-based weekly count mismatch');
verify($rows['daily-unique_correct_piece_placements']['progress']===200,'Daily piece count mismatch');
verify($rows['weekly-unique_correct_piece_placements']['progress']===600,'Weekly piece count mismatch');
verify($rows['weekly-successful_attempt_without_any_used_assistance']['progress']===40,'Assistance count mismatch');
$plans=[];
foreach($queries as $query){
    verify(str_starts_with(strtolower(ltrim($query['query'])),'select'),'Unexpected write in mission projection');
    $explain=DB::select('EXPLAIN '.$query['query'],$query['bindings']);
    $plans[]=array_map(fn($row)=>array_intersect_key((array)$row,array_flip(['table','type','possible_keys','key','rows','Extra'])),$explain);
}
// Examine a mature player's historical data in the disposable schema.
 // The real migration is already applied by migrate; temporarily remove only
 // its exact index for the baseline, then recreate using the real migration.
$old=[];
for($i=0;$i<4000;$i++){
    $at=now()->copy()->subDays(30+($i%365));
    $old[]=['id'=>(string)Str::uuid(),'user_id'=>$uid,'level_id'=>$level->id,'revision_id'=>$level->active_revision_id,
        'state'=>'completed','snapshot'=>'{}','hints_used'=>$i%2,'completed_at'=>$at,'created_at'=>$at,'updated_at'=>$at];
}
foreach(array_chunk($old,200) as $chunk)DB::table('attempts')->insert($chunk);
DB::statement('ANALYZE TABLE attempts');
$missionQuery=$queries[0];
$runPlan=static function()use($missionQuery): array {
    $explain=DB::select('EXPLAIN '.$missionQuery['query'],$missionQuery['bindings']);
    $analysis=(array)DB::selectOne('ANALYZE FORMAT=JSON '.$missionQuery['query'],$missionQuery['bindings']);
    $tree=json_decode(array_values($analysis)[0],true,32,JSON_THROW_ON_ERROR);
    // MariaDB reports actual rows read as r_rows; preserve only numeric
    // counters and selected index, not SQL text or query bindings.
    $nodes=[];
    $walk=static function(array $node)use(&$walk,&$nodes){
        if(($node['table_name']??null)==='attempts'){
            $nodes[] = array_intersect_key($node,array_flip(['access_type','key','rows','r_rows','r_loops','r_total_time_ms','r_table_time_ms']));
        }
        foreach($node as $value)if(is_array($value))$walk($value);
    };
    $walk($tree);
    return ['explain'=>array_map(fn($row)=>array_intersect_key((array)$row,array_flip(['table','type','key','rows','Extra'])),$explain),
        'actual_nodes'=>$nodes];
};
$index='pq_attempts_mission_window';
verify(Schema::hasIndex('attempts',$index),'Fresh installation did not apply measured index');
DB::statement('DROP INDEX '.$index.' ON attempts');
DB::statement('ANALYZE TABLE attempts');
$before=$runPlan();
$migration=require $base.'/database/migrations/2026_12_15_000002_attempt_mission_window_index.php';
$migration->up();$migration->up(); // safe retry after completed DDL
verify(Schema::hasIndex('attempts',$index),'Index retry did not preserve index');
DB::statement('ANALYZE TABLE attempts');
$after=$runPlan();
verify(app(Rewards::class)->missions($uid)===$rows->values()->all(),'Measured index changed mission results');
verify(($after['actual_nodes'][0]['key']??null)===$index,'Measured query did not choose mission index');
verify(($after['actual_nodes'][0]['r_rows']??PHP_INT_MAX)<=120,'Mission range scan exceeded fixture row budget');
echo json_encode(['candidate_index_experiment'=>['historical_attempts'=>4000,'before'=>$before,'after'=>$after,
    'index'=>'(user_id,state,completed_at)','scope'=>'measured source migration on disposable MariaDB; no production DDL or hosting certification']],JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR).PHP_EOL;
// Restore the real clock before queue scheduling (available_at is epoch-based).
\Carbon\Carbon::setTestNow();CarbonImmutable::setTestNow();
// Validate real Laravel queue worker events on the same disposable schema.
// Job is intentionally defined only in this isolated probe, never delivered.
class PerformanceQueueProbeJob implements \Illuminate\Contracts\Queue\ShouldQueue {
    public function __construct(public bool $fail=false){}
    public function handle(): void {if($this->fail)throw new RuntimeException('Intentional isolated queue fixture failure');}
}
$metrics=\App\Services\PerformanceMetrics::class;
$storage=$app->storagePath();
$queueStorage=sys_get_temp_dir().'/pq-ci-queue-'.Str::uuid();
$app->useStoragePath($queueStorage);
try{
    if(!is_dir($queueStorage.'/framework'))mkdir($queueStorage.'/framework',0700,true);
    config(['queue.default'=>'database','queue.failed.database'=>'mysql','queue.failed.driver'=>'database-uuids',
        'queue.connections.database.queue'=>'pq-perf-probe']);
    $queue=\Illuminate\Support\Facades\Queue::connection('database');
    $queue->push(new PerformanceQueueProbeJob(false),'','pq-perf-probe');
    $queue->push(new PerformanceQueueProbeJob(true),'','pq-perf-probe');
    $backlog=$metrics::queueBacklog();verify(is_array($backlog)&&$backlog['ready']===2,'Queue ready count mismatch / unavailable');
    // Running actual queue:work processes each job, including the failing one.
    foreach([1,2] as $iteration)Artisan::call('queue:work',['connection'=>'database','--queue'=>'pq-perf-probe','--once'=>true,'--tries'=>1,'--timeout'=>5,'--sleep'=>0]);
    $report=$metrics::queueReport();
    verify($report['started']===2&&$report['processed']===1&&$report['exception']===1&&$report['failed']===1,
        'Actual queue lifecycle counters mismatch');
    $backlog=$metrics::queueBacklog();verify(is_array($backlog)&&$backlog['total']===0,'Queue did not drain');
    verify(DB::table('failed_jobs')->where('queue','pq-perf-probe')->count()===1,'Failed job persistence mismatch');
    echo json_encode(['actual_queue_worker_probe'=>$report,'queue_drained'=>true,'failed_job_persisted'=>true],JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR).PHP_EOL;
    verify(!DB::table('system_releases')->whereIn('state',['queued','installing','recovery_required'])->exists(),'Unexpected update fixture');
    \Illuminate\Support\Facades\Http::preventStrayRequests();
    verify(Artisan::call('pq:tick')===0,'Actual scheduler command failed');
    $tick=$metrics::scheduledReport()['housekeeping'];
    verify(($tick['status']??null)==='success'&&isset($tick['last_success_at'],$tick['started_at']),'Direct scheduler outcome missing');
    verify(\App\Services\Updates::schedulerReady(),'Scheduler heartbeat missing');
    // No notification transport invoked; remove only the isolated queued dispatch job.
    DB::table('jobs')->where('queue','pq-perf-probe')->delete();
    echo json_encode(['actual_scheduler_tick'=>$tick,'heartbeat_confirmed'=>true],JSON_THROW_ON_ERROR).PHP_EOL;
}finally{$app->useStoragePath($storage);\Illuminate\Support\Facades\File::deleteDirectory($queueStorage);}
// Two independent real MariaDB sessions: demonstrate serialization of a player row.
// This is not an end-to-end gameplay race or production capacity measurement.
config(['database.connections.pq_perf_peer'=>config('database.connections.mysql')]);
$peer=DB::connection('pq_perf_peer');
$peer->statement('SET SESSION innodb_lock_wait_timeout=1');
$blocked=false;
$db->beginTransaction();
try{
    $db->table('users')->where('id',$uid)->lockForUpdate()->first();
    $peer->beginTransaction();
    try{$peer->table('users')->where('id',$uid)->lockForUpdate()->first();}
    catch(\Illuminate\Database\QueryException $e){$blocked=(int)($e->errorInfo[1]??0)===1205;}
    finally{$peer->rollBack();}
    verify($blocked,'Peer failed to observe exclusive player-row lock');
}finally{$db->rollBack();}
$peer->beginTransaction();
try{verify($peer->table('users')->where('id',$uid)->lockForUpdate()->first()!==null,'Lock did not release');}
finally{$peer->rollBack();}
echo json_encode(['fixture_players'=>count($players),'fixture_attempts'=>640,'fixture_events'=>6400,
    'mission_query_count'=>count($queries),'mission_sql_ms'=>round(array_sum(array_column($queries,'time')),2),
    'plans'=>$plans,'independent_session_lock_contention'=>true,
    'performance_contract_passed'=>true,'scope'=>'synthetic MariaDB CI fixture; not production or full endpoint concurrency'],JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR).PHP_EOL;
