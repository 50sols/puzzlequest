<?php
// CI-only fixture provisioning and HTTP router, deliberately outside production paths.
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
use Illuminate\Support\Facades\{DB,Http,Cache};
use Illuminate\Support\Str;
use App\Services\{Identity,Game};
$db=DB::connection();
if($db->getDriverName()!=='mysql'||$db->getDatabaseName()!=='pq_perf_contract'||
    $db->getConfig('host')!=='127.0.0.1'||$db->getConfig('username')!=='pq_perf_ci')
    throw new RuntimeException('Database guard');
Http::preventStrayRequests();
if(PHP_SAPI==='cli-server'){
    // The production entrypoint's installation lock is not changed.
    $app->handleRequest(\Illuminate\Http\Request::capture());
    return;
}
if(PHP_SAPI==='cli'&&count($argv)===3&&$argv[1]==='verify-writes'){
    $dir=realpath(getenv('RUNNER_TEMP')?:'/nonexistent');$path=$argv[2];
    if(!$dir||dirname($path)!==$dir||basename($path)!=='pq-write-results.json'||!is_file($path)||filesize($path)>1000000)
        throw new RuntimeException('Invalid verification input');
    $results=json_decode(file_get_contents($path),true,16,JSON_THROW_ON_ERROR);
    if(!is_array($results)||count($results)!==20)throw new RuntimeException('Missing write fixture results');
    $users=[];$events=0;
    foreach($results as $row){
        $uid=$row['uid'];$attempt=$row['attempt'];$level=$row['level'];
        if(isset($users[$uid]))throw new RuntimeException('Repeated fixture account');
        $users[$uid]=true;
        $a=DB::table('attempts')->where('id',$attempt)->where('user_id',$uid)->first();
        if(!$a||$a->state!=='completed'||!$a->rank_verified||$a->level_id!==$level)
            throw new RuntimeException('Authoritative completion mismatch');
        $actual=DB::table('game_events')->where('attempt_id',$attempt)->where('user_id',$uid)->pluck('id')->all();
        $expected=$row['event_ids'];sort($actual);sort($expected);
        if($actual!==$expected||count(\App\Support\Json::read($a->placed))!==count($expected))
            throw new RuntimeException('Duplicated or missing game events');
        $events+=count($actual);
        $reward=DB::table('ledger')->where('user_id',$uid)->where('reference','first:'.$level)->get();
        if($reward->count()!==1||(\App\Support\Json::read($reward[0]->delta)['coins']??null)!==500||
            (\App\Support\Json::read($reward[0]->metadata)['attempt_id']??null)!==$attempt)
            throw new RuntimeException('First reward not awarded exactly once');
        if(DB::table('progress')->where('user_id',$uid)->where('level_id',$level)->count()!==1)
            throw new RuntimeException('Progress duplication');
        if(DB::table('reward_requests')->where('attempt_id',$attempt)->where('state','granted')->exists())
            throw new RuntimeException('Unexpected ad grant');
        if(DB::table('game_events')->where('id',$row['rejected_event'])->exists())
            throw new RuntimeException('Rejected event leaked into database');
    }
    echo json_encode(['verified_players'=>count($users),'unique_placed_events'=>$events,
        'first_rewards_exactly_once'=>true,'rejected_events_absent'=>true,'progress_unique'=>true],JSON_THROW_ON_ERROR).PHP_EOL;
    exit;
}
if(PHP_SAPI!=='cli'||count($argv)!==2)throw new RuntimeException('Invalid fixture invocation');
$dir=realpath(getenv('RUNNER_TEMP')?:'/nonexistent');
$target=$argv[1];
if(!$dir||dirname($target)!==$dir||basename($target)!=='pq-load-fixtures.json'||file_exists($target))
    throw new RuntimeException('Fixture must be new private runner-temp file');
$level=DB::table('levels')->join('worlds','worlds.id','=','levels.world_id')->where('levels.published',true)->where('worlds.published',true)->whereNull('levels.previous_level_id')->whereNotNull('levels.active_revision_id')->orderBy('levels.position')->orderBy('levels.id')->first(['levels.*']);
if(!$level)throw new RuntimeException('Missing seeded level');
$fixtures=[];$uids=[];
for($i=0;$i<20;$i++){
    $player=app(Identity::class)->guest(['device_name'=>'Isolated load fixture','platform'=>'android','device_id'=>(string)Str::uuid()]);
    $uid=(int)$player['player']['id'];
    DB::table('users')->where('id',$uid)->update(['name'=>'CI load player '.$i,'is_guest'=>false,'email_verified_at'=>now(),'status'=>'active']);
    $user=DB::table('users')->find($uid);
    $attempt=app(Game::class)->start($user,$level->id)['id'];
    $ad=(string)Str::uuid();
    DB::table('reward_requests')->insert(['id'=>$ad,'user_id'=>$uid,'attempt_id'=>$attempt,'type'=>'hint','state'=>'pending',
        'ad_unit'=>'ci-fixture-not-provider','expires_at'=>now()->addHour(),'created_at'=>now(),'updated_at'=>now()]);
    $snapshot=\App\Support\Json::read(DB::table('attempts')->where('id',$attempt)->value('snapshot'));
    $pieces=array_map(fn($piece)=>['id'=>$piece['id'],'anchor'=>$piece['snap_anchor_px']],$snapshot['manifest']['pieces']);
    if(count($pieces)<3||count($pieces)>100)throw new RuntimeException('Expected 3..100 fixture pieces');
    $uids[]=$uid;$fixtures[]=['token'=>$player['access_token'],'world'=>$level->world_id,'attempt'=>$attempt,'ad'=>$ad,
        'uid'=>$uid,'level'=>$level->id,'pieces'=>$pieces];
}
for($i=0;$i<count($uids);$i+=2){
    $id=(string)Str::uuid();$one=$uids[$i];$two=$uids[$i+1];
    DB::table('friendships')->insert(['user_low'=>min($one,$two),'user_high'=>max($one,$two),'created_at'=>now(),'updated_at'=>now()]);
    DB::table('friend_challenges')->insert(['id'=>$id,'creator_id'=>$one,'opponent_id'=>$two,'level_id'=>$level->id,
        'revision_id'=>$level->active_revision_id,'mode'=>'async','state'=>'pending','expires_at'=>now()->addHour(),'created_at'=>now(),'updated_at'=>now()]);
    foreach([$one,$two] as $uid)DB::table('friend_challenge_runs')->insert(['challenge_id'=>$id,'user_id'=>$uid,'created_at'=>now(),'updated_at'=>now()]);
    $fixtures[$i]['challenge']=$id;$fixtures[$i+1]['challenge']=$id;
}
// Fixed CI-only disposable file cache; no production application touched.
Cache::store('file')->flush();
umask(0077);
$fp=fopen($target,'x');
if(!$fp)throw new RuntimeException('Fixture file creation failed');
try{if(fwrite($fp,json_encode($fixtures,JSON_THROW_ON_ERROR))===false)throw new RuntimeException('Fixture write failed');}
finally{fclose($fp);}
echo "Provisioned 20 disposable players, no bearer values printed.\n";
