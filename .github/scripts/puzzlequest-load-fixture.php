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
    $uids[]=$uid;$fixtures[]=['token'=>$player['access_token'],'world'=>$level->world_id,'attempt'=>$attempt,'ad'=>$ad];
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
