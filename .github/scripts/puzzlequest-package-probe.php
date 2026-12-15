<?php
// CI-only probe of an isolated installed package. No credentials or private output.
if(getenv('GITHUB_ACTIONS')!=='true')throw new RuntimeException('CI only');
[$script,$base,$action]=array_slice($argv,0,3);
if(!str_contains($base,'pq-package-ci-')||basename($base)!=='puzzlequest_app')throw new RuntimeException('Unsafe test location');
// Sequential restore checks share only this explicitly disposable CI database.
if($action==='reset_ci_recovery'){
    $pdo=new PDO('mysql:host=127.0.0.1;port=3306;dbname=pq_recovery;charset=utf8mb4','pq_ci','pq_ci_test_only',[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
    if($pdo->query('SELECT DATABASE()')->fetchColumn()!=='pq_recovery')throw new RuntimeException('Unexpected recovery database');
    $names=$pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
    $pdo->exec('SET FOREIGN_KEY_CHECKS=0');
    try{foreach($names as$name){
        if(!preg_match('/^[A-Za-z0-9_]+$/D',$name))throw new RuntimeException('Invalid disposable recovery table');
        $pdo->exec('DROP TABLE '.chr(96).$name.chr(96));
    }}finally{$pdo->exec('SET FOREIGN_KEY_CHECKS=1');}
    echo json_encode(['reset'=>true]);exit;
}
// Recovery deliberately bypasses Laravel while the recovered DB is empty.
if($action==='restore_db'){
    $zip=new ZipArchive();
    if($zip->open($argv[3],ZipArchive::CHECKCONS)!==true)throw new RuntimeException('Invalid recovery archive');
    $schema=json_decode($zip->getFromName('database/schema.json'),true,512,JSON_THROW_ON_ERROR);
    if(($schema['driver']??null)!=='mysql')throw new RuntimeException('Unexpected recovery driver');
    $pdo=new PDO('mysql:host=127.0.0.1;port=3306;dbname=pq_recovery;charset=utf8mb4','pq_ci','pq_ci_test_only',[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
    if($pdo->query('SHOW TABLES')->fetchColumn()!==false)throw new RuntimeException('Recovery database must be empty');
    $pdo->exec('SET FOREIGN_KEY_CHECKS=0');
    try{
        foreach($schema['tables'] as $name=>$ddl){
            if(!preg_match('/^[A-Za-z0-9_]+$/D',$name)||!is_string($ddl)||!str_starts_with($ddl,'CREATE TABLE '))throw new RuntimeException('Invalid schema entry');
            $pdo->exec($ddl);
        }
        foreach(array_keys($schema['tables']) as $name){
            $stream=$zip->getStream('database/'.$name.'.jsonl');
            if(!$stream)throw new RuntimeException('Missing backup table data');
            try{while(($line=fgets($stream))!==false){
                $row=json_decode($line,true,512,JSON_THROW_ON_ERROR);
                if(!is_array($row)||!$row)throw new RuntimeException('Invalid recovery row');
                foreach(array_keys($row) as $column)if(!preg_match('/^[A-Za-z0-9_]+$/D',$column))throw new RuntimeException('Unsafe recovery column');
                $q=chr(96);
                $fields=implode(',',array_map(fn($x)=>$q.$x.$q,array_keys($row)));
                $params=implode(',',array_fill(0,count($row),'?'));
                $statement=$pdo->prepare('INSERT INTO '.$q.$name.$q.' ('.$fields.') VALUES ('.$params.')');
                $statement->execute(array_values($row));
            }}finally{fclose($stream);}
        }
    }finally{$pdo->exec('SET FOREIGN_KEY_CHECKS=1');$zip->close();}
    echo json_encode(['restored'=>true]);exit;
}
require $base.'/vendor/autoload.php';
$app=require $base.'/bootstrap/app.php';
$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
function ensure(bool $condition,string $message): void {if(!$condition)throw new RuntimeException($message);}
function snapshot(?int $id=null): array {
    $out=['owner'=>DB::table('admins')->where('role','owner')->count(),
        'worlds'=>DB::table('worlds')->count(),'levels'=>DB::table('levels')->count()];
    if($id!==null){
        $out['profile']=['player'=>app(\App\Services\Identity::class)->profile($id),
            'progress'=>DB::table('progress')->where('user_id',$id)->orderBy('level_id')->get()->toArray()];
        $out['settings']=app(\App\Services\Settings::class)->get('ci_preservation_marker');
    }
    return $out;
}
if($action==='set_release_key'){
    app(\App\Services\Settings::class)->set('release_public_key',$argv[3]);$out=['set'=>true];
}elseif($action==='inspect')$out=snapshot(isset($argv[3])?(int)$argv[3]:null);
elseif($action==='prepare'){
    $settings=app(\App\Services\Settings::class);
    $settings->set('release_public_key',$argv[3]);
    $settings->set('ci_preservation_marker',['enabled'=>true,'label'=>'test'],true);
    $player=app(\App\Services\Identity::class)->guest(['device_name'=>'CI probe','platform'=>'android','device_id'=>'ci-package-probe']);
    $id=(int)$player['player']['id'];
    $level=DB::table('levels')->where('published',true)->first();
    ensure($level!==null,'Missing seed stage');
    DB::table('progress')->insert(['user_id'=>$id,'level_id'=>$level->id,'best_stars'=>2,'best_elapsed_ms'=>12345,
        'first_completed_at'=>now(),'created_at'=>now(),'updated_at'=>now()]);
    file_put_contents(storage_path('app/private/ci-upload-marker.txt'),'preserve me');
    $out=snapshot($id)+['player_id'=>$id];
}elseif($action==='reject'){
    try{app(\App\Services\Updates::class)->verify($argv[3]);$out=['rejected'=>false];}
    catch(\RuntimeException $e){$out=['rejected'=>true];}
}elseif($action==='queue_test'){
    $updates=app(\App\Services\Updates::class);
    $verified=$updates->verify($argv[3]);
    @unlink(storage_path('framework/pq-scheduler-heartbeat'));
    $refused=false;try{$updates->enqueue($verified['id']);}catch(\RuntimeException $e){$refused=true;}
    ensure($refused,'Unconfirmed cron must not accept a queued update');
    \App\Services\Updates::schedulerHeartbeat();
    ensure($updates->enqueue($verified['id'])['state']==='queued','Queue failed');
    $refused=false;try{$updates->enqueue($verified['id']);}catch(\RuntimeException $e){$refused=true;}
    ensure($refused,'Duplicate queue accepted');
    // Competing scheduler: a failed lock acquisition must not cancel the owner-authorized queue.
    $operation=fopen(storage_path('framework/update-operation.lock'),'c+');
    ensure($operation!==false&&flock($operation,LOCK_EX|LOCK_NB),'Cannot hold competing update lock');
    try{
        ensure($updates->runQueued(),'Queued job not observed');
        ensure(DB::table('system_releases')->where('id',$verified['id'])->value('state')==='queued','Competing worker cancelled a queued job');
    }finally{flock($operation,LOCK_UN);fclose($operation);}
    // Backup contention must not strand the healthy pre-apply site in maintenance.
    $oldVersion=$updates->version();
    $backupLock=fopen(storage_path('framework/backup-operation.lock'),'c+');
    ensure($backupLock!==false&&flock($backupLock,LOCK_EX|LOCK_NB),'Cannot hold competing backup lock');
    try{
        ensure($updates->runQueued(),'Queued backup failure not observed');
        $failed=DB::table('system_releases')->where('id',$verified['id'])->first();
        ensure($failed->state==='failed'&&$failed->backup_path===null,'Pre-apply failure not recorded safely');
        ensure(!app()->isDownForMaintenance()&&$updates->version()===$oldVersion,'Pre-apply failure stranded site or changed version');
        ensure(!is_file(resource_path('ci-scheduler-marker.txt')),'Pre-apply failure changed payload');
    }finally{flock($backupLock,LOCK_UN);fclose($backupLock);}
    // Explicit re-verification required after failure; never retry the failed row automatically.
    $verified=$updates->verify($argv[3]);
    \Illuminate\Support\Facades\Artisan::call('down',['--retry'=>60]);
    try{
        $refused=false;try{$updates->install($verified['id']);}catch(\RuntimeException $e){$refused=true;}
        ensure($refused&&app()->isDownForMaintenance(),'Existing maintenance was bypassed');
        ensure(DB::table('system_releases')->where('id',$verified['id'])->value('state')==='verified','Existing maintenance changed release state');
    }finally{\Illuminate\Support\Facades\Artisan::call('up');}
    // Simulate interruption after maintenance is recorded but before any apply.
    $journalPath=storage_path('framework/pq-update-'.$verified['id'].'.json');
    $row=DB::table('system_releases')->where('id',$verified['id'])->first();
    \Illuminate\Support\Facades\Artisan::call('down',['--retry'=>60]);
    DB::table('system_releases')->where('id',$verified['id'])->update(['state'=>'backing_up']);
    ensure($updates->recoveryOptions()===[],'Legacy interruption falsely classified safe');
    $journal=['from'=>$oldVersion,'target'=>$row->version,'archive_sha256'=>$row->sha256,'phase'=>'pre_apply'];
    $fingerprint=new ReflectionMethod($updates,'maintenanceFingerprint');
    $journal['maintenance']=$fingerprint->invoke($updates);
    ensure(is_string($journal['maintenance']),'File maintenance evidence unavailable');
    $writeCheckpoint=new ReflectionMethod($updates,'checkpoint');
    $journal['phase']='apply';$writeCheckpoint->invoke($updates,$verified['id'],$journal);
    $refused=false;try{$updates->recoverInterrupted($verified['id'],'cancel_pre_apply');}catch(RuntimeException $e){$refused=true;}
    ensure($refused&&app()->isDownForMaintenance(),'Apply interruption was reopened unsafely');
    $journal['phase']='pre_apply';$writeCheckpoint->invoke($updates,$verified['id'],$journal);
    ensure(($updates->recoveryOptions()[$verified['id']]??null)==='cancel_pre_apply','Pre-apply recovery missing');
    $updates->recoverInterrupted($verified['id'],'cancel_pre_apply');
    ensure(!app()->isDownForMaintenance()&&$updates->version()===$oldVersion&&!is_file($journalPath),'Interrupted pre-apply cancellation failed');
    ensure(DB::table('system_releases')->where('id',$verified['id'])->value('state')==='failed','Interrupted release not cancelled');
    $verified=$updates->verify($argv[3]);
    ensure($updates->enqueue($verified['id'])['state']==='queued','Reverified queue failed');
    ensure($updates->runQueued(),'Scheduler did not process update');
    $row=DB::table('system_releases')->where('id',$verified['id'])->first();
    ensure($row->state==='installed'&&$row->backup_path,'Queued update failed');
    $plain=$base.'/storage/framework/ci-new-backup.zip';
    app(\App\Services\Backups::class)->decrypt(Storage::disk('local')->path($row->backup_path),$plain);
    try{
        $zip=new ZipArchive();
        ensure($zip->open($plain,ZipArchive::CHECKCONS)===true,'New backup unreadable');
        ensure($zip->getFromName('private/support/ci-upload.txt')==='private attachment','Private upload missing in new backup');
        ensure($zip->locateName('database/users.jsonl')!==false,'New backup missing database data');
        $zip->close();
    }finally{unlink($plain);}
    ensure(!glob(storage_path('app/private/backups/*.part*')),'Temporary plaintext or partial encrypted backup left behind');
    // Differential snapshots: reuse only equal published bytes, preserve a full
    // DB and durable attachments, never inherit deleted or changed files.
    $backups=app(\App\Services\Backups::class);
    $fixture=public_path('content/ci-backup-fixture');
    if(!is_dir($fixture))mkdir($fixture,0755,true);
    file_put_contents($fixture.'/unchanged.txt','immutable asset');
    file_put_contents($fixture.'/changed.txt','old asset');
    file_put_contents($fixture.'/deleted.txt','old removed asset');
    Storage::disk('local')->put('world-categories/ci-category.png','category image fixture');
    $full=$backups->create();
    file_put_contents($fixture.'/changed.txt','new asset');unlink($fixture.'/deleted.txt');
    file_put_contents($fixture.'/new.txt','new only');
    $delta=$backups->createIncremental(basename($full['path']));
    ensure($delta['kind']==='incremental_content'&&$delta['base']===basename($full['path'])&&$delta['reused_content_count']>0,'Differential did not reuse content');
    $inventory=$backups->retentionInventory();$baseRow=null;$deltaRow=null;
    foreach($inventory['entries'] as $entry){
        if($entry['path']===$full['path'])$baseRow=$entry;
        if($entry['path']===$delta['path'])$deltaRow=$entry;
    }
    ensure($baseRow&&$baseRow['reason']==='release_reference'&&!$baseRow['eligible'],'Differential base not protected');
    ensure($deltaRow&&$deltaRow['base']===basename($full['path']),'Differential dependency missing');
    $deltaPath=Storage::disk('local')->path($delta['path']);
    $raw=storage_path('framework/ci-delta.zip');$materialized=storage_path('framework/ci-materialized.zip');
    $backups->decrypt($deltaPath,$raw);
    try{
        $zip=new ZipArchive();ensure($zip->open($raw,ZipArchive::CHECKCONS)===true,'Differential unreadable');
        ensure($zip->locateName('files/public/content/ci-backup-fixture/unchanged.txt')===false,'Unchanged bytes duplicated');
        ensure($zip->getFromName('files/public/content/ci-backup-fixture/changed.txt')==='new asset','Changed bytes missing');
        $zip->close();
        $backups->materializeBackup($deltaPath,$materialized);
        ensure($zip->open($materialized,ZipArchive::CHECKCONS)===true,'Materialized archive unreadable');
        ensure($zip->getFromName('files/public/content/ci-backup-fixture/unchanged.txt')==='immutable asset','Inherited asset not restored');
        ensure($zip->getFromName('files/public/content/ci-backup-fixture/changed.txt')==='new asset','Changed asset not restored');
        ensure($zip->getFromName('files/public/content/ci-backup-fixture/new.txt')==='new only','New asset not restored');
        ensure($zip->locateName('files/public/content/ci-backup-fixture/deleted.txt')===false,'Deleted content resurrected');
        ensure($zip->locateName('database/users.jsonl')!==false&&$zip->getFromName('private/support/ci-upload.txt')==='private attachment','Differential not independently complete for database/support');
        ensure($zip->getFromName('private/world-categories/ci-category.png')==='category image fixture','Private world category image missing');
        $zip->close();
        if(isset($argv[4])){
            $output=$argv[4];
            ensure(basename($output)==='differential-recovery.zip'&&realpath(dirname($output))===realpath(dirname(dirname($base)))&&!file_exists($output),'Unsafe differential test output');
            ensure(copy($materialized,$output)&&chmod($output,0600),'Cannot preserve isolated materialized fixture');
        }
        $basePath=Storage::disk('local')->path($full['path']);
        rename($basePath,$basePath.'.hidden');
        try{
            $bad=storage_path('framework/ci-missing-base.zip');$refused=false;
            try{$backups->materializeBackup($deltaPath,$bad);}catch(RuntimeException $e){$refused=true;}
            ensure($refused&&!is_file($bad),'Missing base accepted or plaintext left behind');
            ensure($backups->retentionInventory()['dependency_unknown'],'Missing dependency not flagged');
        }finally{rename($basePath.'.hidden',$basePath);}
        $operation=fopen(storage_path('framework/update-operation.lock'),'c+');
        ensure($operation!==false&&flock($operation,LOCK_EX|LOCK_NB),'Cannot hold update lock');
        try{$refused=false;try{$backups->create();}catch(RuntimeException $e){$refused=true;}ensure($refused,'Manual backup collided with update');}
        finally{flock($operation,LOCK_UN);fclose($operation);}
    }finally{@unlink($raw);@unlink($materialized);}
    $out=['installed'=>true,'backup_verified'=>true,'differential_verified'=>true];
}elseif($action==='resume_test'){
    $updates=app(\App\Services\Updates::class);
    $backups=app(\App\Services\Backups::class);
    $verified=$updates->verify($argv[3]);$id=$verified['id'];
    $oldVersion=$updates->version();$row=DB::table('system_releases')->where('id',$id)->first();
    \Illuminate\Support\Facades\Artisan::call('down',['--retry'=>60]);
    $backup=$backups->createForUpdate();
    $fingerprint=new ReflectionMethod($updates,'maintenanceFingerprint');
    $writeCheckpoint=new ReflectionMethod($updates,'checkpoint');
    $journal=['protocol'=>2,'from'=>$oldVersion,'target'=>$row->version,'archive_sha256'=>$row->sha256,'phase'=>'migrating','resume_requested'=>false,'maintenance'=>$fingerprint->invoke($updates),'backup_path'=>$backup['path'],'backup_sha256'=>$backup['sha256']];
    DB::table('system_releases')->where('id',$id)->update(['state'=>'installing','backup_path'=>$backup['path']]);
    $writeCheckpoint->invoke($updates,$id,$journal);
    \App\Services\Updates::schedulerHeartbeat();
    ensure($updates->recoveryOptions()===[],'Uncertain migration advertised as resumable');
    $refused=false;try{$updates->recoverInterrupted($id,'resume');}catch(RuntimeException $e){$refused=true;}
    ensure($refused&&app()->isDownForMaintenance(),'Uncertain migration incorrectly resumed');
    // Simulated interruption at an earlier safe phase: partial file copy belongs
    // to this exact release. The scheduler must resume only after owner approval.
    $journal['phase']='files';$writeCheckpoint->invoke($updates,$id,$journal);
    $partial=resource_path('ci-resume-marker.txt.pq-updating-'.$id);
    file_put_contents($partial,'interrupted partial copy');
    ensure(!$updates->runQueuedRecovery()&&is_file($partial),'Unapproved resume executed');
    ensure(($updates->recoveryOptions()[$id]??null)==='resume','Safe file phase unavailable');
    $request=$updates->recoverInterrupted($id,'resume');
    ensure(($request['queued']??false)&&app()->isDownForMaintenance(),'Owner authorization did not queue resume');
    ensure(\Illuminate\Support\Facades\Artisan::call('pq:tick')===0,'Maintenance scheduler failed');
    $row=DB::table('system_releases')->where('id',$id)->first();
    ensure($row->state==='installed'&&$updates->version()===$row->version&&!app()->isDownForMaintenance(),'Safe resume failed');
    ensure(file_get_contents(resource_path('ci-resume-marker.txt'))==='resume fixture'&&!is_file($partial),'Partial copy was not reconciled');
    // Simulate termination after durable complete checkpoint but before up.
    \Illuminate\Support\Facades\Artisan::call('down',['--retry'=>60]);
    $journal['phase']='complete';$journal['maintenance']=$fingerprint->invoke($updates);$journal['resume_requested']=false;
    DB::table('system_releases')->where('id',$id)->update(['state'=>'installing']);
    $writeCheckpoint->invoke($updates,$id,$journal);
    ensure(($updates->recoveryOptions()[$id]??null)==='finish','Final checkpoint could not be recovered');
    $updates->recoverInterrupted($id,'finish');
    ensure(!app()->isDownForMaintenance()&&DB::table('system_releases')->where('id',$id)->value('state')==='installed','Finish-only recovery failed');
    $out=['resumed'=>true,'version'=>$updates->version()];
}elseif($action==='backup_schema_isolation'){
    // pq_recovery has been populated by restore_differential, using the same
    // MariaDB account. A foreign-only table and duplicate admins are visible.
    ensure(DB::getDatabaseName()==='pq_fresh','Unexpected active schema');
    $other=new PDO('mysql:host=127.0.0.1;port=3306;dbname=pq_recovery;charset=utf8mb4','pq_ci','pq_ci_test_only',[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
    ensure($other->query('SELECT DATABASE()')->fetchColumn()==='pq_recovery','Unexpected secondary schema');
    ensure((int)$other->query('SELECT COUNT(*) FROM admins')->fetchColumn()>0,'Secondary schema must contain overlapping tables');
    $other->exec('CREATE TABLE ci_foreign_schema_only (id INT PRIMARY KEY)');
    $other->exec('INSERT INTO ci_foreign_schema_only VALUES (1)');
    $backup=app(\App\Services\Backups::class)->create();
    $path=Storage::disk('local')->path($backup['path']);
    $plain=storage_path('framework/ci-schema-isolation-'.\Illuminate\Support\Str::uuid().'.zip');
    $zip=new ZipArchive();$opened=false;
    try{
        app(\App\Services\Backups::class)->decrypt($path,$plain);
        ensure($zip->open($plain,ZipArchive::CHECKCONS)===true,'Isolation archive unreadable');$opened=true;
        $schema=json_decode($zip->getFromName('database/schema.json'),true,512,JSON_THROW_ON_ERROR);
        $expected=array_map(fn($row)=>$row->name,DB::select("SELECT TABLE_NAME AS name FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = 'BASE TABLE' ORDER BY TABLE_NAME"));
        $actual=array_keys($schema['tables']);sort($expected);sort($actual);
        ensure($actual===$expected,'Backup schema set differs from active database');
        $dumps=[];for($i=0;$i<$zip->numFiles;$i++){
            $name=$zip->getNameIndex($i);
            if(str_starts_with($name,'database/')&&str_ends_with($name,'.jsonl'))$dumps[]=substr($name,9,-6);
        }
        sort($dumps);ensure($dumps===$expected,'Backup has duplicate, missing or foreign dumps');
        ensure(!in_array('ci_foreign_schema_only',$actual,true),'Foreign schema table leaked');
        ensure(hash_equals($backup['sha256'],hash_file('sha256',$path)),'Backup digest mismatch');
        ensure((int)$other->query('SELECT COUNT(*) FROM ci_foreign_schema_only')->fetchColumn()===1,'Foreign schema changed');
        $out=['isolated'=>true,'tables'=>count($actual),'foreign_schema_unchanged'=>true];
    }finally{if($opened)$zip->close();@unlink($plain);}
}elseif($action==='kill_prepare'){
    $updates=app(\App\Services\Updates::class);
    $out=$updates->verify($argv[3]);
}elseif($action==='kill_at'){
    // CI only: suspend the actual updater after an observed durable checkpoint.
    // Python kills this process with SIGKILL; no updater exception/finally runs.
    $updates=app(\App\Services\Updates::class);$id=$argv[3];$gate=$argv[4];
    ensure(\Illuminate\Support\Str::isUuid($id),'Unsafe release id');
    ensure(in_array($gate,['pre_down','backup_active','backup_complete','complete','migration_ddl','migration_recorded','migrated'],true),'Invalid kill gate');
    $journalPath=storage_path('framework/pq-update-'.$id.'.json');
    $signal=storage_path('framework/ci-kill-'.$id.'-'.$gate);
    ensure(!file_exists($signal),'Stale kill signal');
    DB::listen(static function($event)use($id,$gate,$journalPath,$signal){
        if(!is_file($journalPath))return;
        $j=json_decode(file_get_contents($journalPath),true);
        if(!is_array($j))return;
        $phase=$j['phase']??null;
        $isReleaseWrite=str_contains(strtolower($event->sql),'update')&&str_contains(strtolower($event->sql),'system_releases')&&in_array($id,$event->bindings,true);
        $matched=match($gate){
            'pre_down'=>$phase==='pre_apply'&&empty($j['maintenance'])&&$isReleaseWrite&&in_array('backing_up',$event->bindings,true),
            'backup_active'=>$phase==='pre_apply'&&!empty($j['maintenance'])&&app()->isDownForMaintenance(),
            'backup_complete'=>$phase==='backup_complete'&&$isReleaseWrite&&in_array('installing',$event->bindings,true),
            'complete'=>$phase==='complete'&&$isReleaseWrite&&in_array('installed',$event->bindings,true),
            'migration_ddl'=>$phase==='migrating'&&str_contains(strtolower($event->sql),'create table')&&str_contains(strtolower($event->sql),'ci_migration_interruption'),
            'migration_recorded'=>$phase==='migrating'&&str_contains(strtolower($event->sql),'insert into')&&str_contains(strtolower($event->sql),'migrations')&&in_array('2099_01_01_000002_ci_migration_interruption',$event->bindings,true),
            'migrated'=>$phase==='migrated',
            default=>false
        };
        if(!$matched)return;
        if(file_put_contents($signal,'reached',LOCK_EX)!==7)throw new RuntimeException('Cannot signal kill boundary');
        // A bounded timeout is a failure, not a simulation of process death.
        sleep(120);
        throw new RuntimeException('CI harness did not kill updater');
    });
    if($gate==='complete'){
        @unlink(storage_path('framework/pq-scheduler-heartbeat'));
        $updates->recoverInterrupted($id,'resume_browser');
    }else $updates->install($id);
    throw new RuntimeException('Updater returned without reaching forced-kill gate');
}elseif($action==='kill_recover'){
    $updates=app(\App\Services\Updates::class);$id=$argv[3];$gate=$argv[4];
    $signal=storage_path('framework/ci-kill-'.$id.'-'.$gate);
    ensure(is_file($signal),'Missing forced-kill observation');
    ensure($updates->operationBusy()===false,'Dead process retained update lock');
    $row=DB::table('system_releases')->where('id',$id)->first();
    $journal=storage_path('framework/pq-update-'.$id.'.json');
    ensure(is_file($journal),'Forced kill lost durable checkpoint');
    if($gate==='pre_down'){
        ensure(!app()->isDownForMaintenance()&&$row->state==='backing_up','Pre-down crash changed availability');
        ensure(($updates->recoveryOptions()[$id]??null)==='cancel_unstarted','Unstarted cancellation unavailable');
        $updates->recoverInterrupted($id,'cancel_unstarted');
        ensure(!app()->isDownForMaintenance()&&$updates->version()!=$row->version,'Pre-down cancellation advanced version');
    }elseif($gate==='backup_active'){
        ensure(app()->isDownForMaintenance()&&$row->state==='backing_up','Backup crash lost maintenance');
        ensure(($updates->recoveryOptions()[$id]??null)==='cancel_pre_apply','Pre-apply cancellation unavailable');
        $updates->recoverInterrupted($id,'cancel_pre_apply');
        ensure(!app()->isDownForMaintenance()&&$updates->version()!=$row->version,'Backup crash cancellation advanced version');
    }elseif($gate==='backup_complete'){
        ensure(app()->isDownForMaintenance()&&$row->state==='installing'&&$row->backup_path,'Backup-complete crash lost recovery evidence');
        @unlink(storage_path('framework/pq-scheduler-heartbeat'));
        ensure(($updates->recoveryOptions()[$id]??null)==='resume_browser','Cron-disabled resume not available');
        $out=['recovery_available'=>true,'phase'=>$gate];unlink($signal);echo json_encode($out);exit;
    }elseif($gate==='migrated'){
        ensure(app()->isDownForMaintenance()&&$row->state==='installing','Post-migrate crash lost maintenance');
        ensure(DB::table('migrations')->where('migration','2099_01_01_000001_ci_completed_migration')->count()===1,'Real migration not recorded');
        ensure(DB::table('ci_completed_migration')->where('id',1)->value('marker')==='once','Migration data absent');
        @unlink(storage_path('framework/pq-scheduler-heartbeat'));
        ensure(($updates->recoveryOptions()[$id]??null)==='resume_browser','Post-migration resume unavailable');
        $updates->recoverInterrupted($id,'resume_browser');
        ensure(!app()->isDownForMaintenance()&&$updates->version()===$row->version,'Post-migration finish failed');
        ensure(DB::table('migrations')->where('migration','2099_01_01_000001_ci_completed_migration')->count()===1,'Migration reran');
        ensure(DB::table('ci_completed_migration')->count()===1,'Migration data duplicated');
    }elseif(in_array($gate,['migration_ddl','migration_recorded'],true)){
        ensure(app()->isDownForMaintenance()&&$row->state==='installing'&&$row->backup_path,'Migration crash lost maintenance/backup');
        $j=json_decode(file_get_contents($journal),true,512,JSON_THROW_ON_ERROR);
        ensure($j['phase']==='migrating'&&$updates->version()===$j['from'],'Uncertain migration advanced version');
        ensure(\Illuminate\Support\Facades\Schema::hasTable('ci_migration_interruption'),'Real DDL did not persist');
        $recorded=DB::table('migrations')->where('migration','2099_01_01_000002_ci_migration_interruption')->count();
        ensure($recorded===($gate==='migration_recorded'?1:0),'Migration ledger boundary not observed');
        ensure(DB::table('ci_migration_interruption')->count()===($gate==='migration_recorded'?1:0),'Migration partial-data boundary not observed');
        ensure($updates->recoveryOptions()===[],'Uncertain migration exposed automatic recovery');
        foreach(['cancel_unstarted','cancel_pre_apply','resume','resume_browser','finish']as$action){
            $refused=false;try{$updates->recoverInterrupted($id,$action);}catch(\RuntimeException $e){$refused=true;}
            ensure($refused&&app()->isDownForMaintenance(),'Unsafe recovery accepted: '.$action);
        }
        \App\Services\Updates::schedulerHeartbeat();
        ensure(!$updates->runQueuedRecovery(),'Cron retried uncertain migration');
        $e=$updates->recoveryEvidence($row);
        ensure($e&&$e['isolated_required']&&$e['phase']==='migrating'&&$e['backup'],'Missing recovery guidance');
        $backup=$updates->recoveryBackup($id);
        ensure($backup['path']===$row->backup_path&&$backup['sha256']===$j['backup_sha256'],'Incorrect recovery backup');
        $output=dirname($base).'/migration-recovery.zip';
        app(\App\Services\Backups::class)->decrypt(Storage::disk('local')->path($backup['path']),$output);
        chmod($output,0600);
        unlink($signal);
        echo json_encode(['isolated_required'=>true,'phase'=>$gate,'version'=>$updates->version(),'recorded'=>$recorded,
            'release_id'=>$id,'archive_sha256'=>$row->sha256,'plaintext_sha256'=>hash_file('sha256',$output)]);exit;
    }elseif($gate==='complete'){
        ensure(app()->isDownForMaintenance()&&$row->state==='installed'&&$updates->version()===$row->version,'Complete crash lost installed checkpoint');
        ensure(($updates->recoveryOptions()[$id]??null)==='finish','Finish-only recovery unavailable');
        $updates->recoverInterrupted($id,'finish');
        ensure(!app()->isDownForMaintenance()&&$updates->version()===$row->version,'Finish-only recovery failed');
    }else throw new RuntimeException('Invalid kill recovery gate');
    ensure(!is_file($journal),'Completed recovery retained active journal');
    unlink($signal);$out=['recovered'=>true,'phase'=>$gate,'version'=>$updates->version()];
}elseif($action==='migration_restore_check'){
    ensure(!\Illuminate\Support\Facades\Schema::hasTable('ci_migration_interruption'),'Partial migration table leaked into restored database');
    ensure(!DB::table('migrations')->where('migration','2099_01_01_000002_ci_migration_interruption')->exists(),'Partial migration ledger leaked into restored database');
    ensure(DB::table('ci_completed_migration')->where('id',1)->value('marker')==='once','Prior completed migration lost');
    ensure(!app()->isDownForMaintenance()&&app(\App\Services\Updates::class)->version()==='1.0.42','Restored instance not healthy');
    $out=snapshot((int)$argv[3]);
}elseif($action==='reconcile_restored_preapply'){
    // Only the disposable recovery copy, NEVER the interrupted source.
    // A complete pre-apply DB snapshot preserves the backing_up row as
    // evidence. The fixture must reconcile that row before a second test.
    ensure(DB::getDatabaseName()==='pq_recovery'&&str_starts_with(basename(dirname($base)),'recovered-migration_'),'Not an isolated migration recovery copy');
    [$id,$digest,$fixture]=array_slice($argv,3,3);
    ensure(\Illuminate\Support\Str::isUuid($id)&&preg_match('/^[a-f0-9]{64}$/D',$digest),'Invalid incident identity');
    $updates=app(\App\Services\Updates::class);
    ensure($updates->version()==='1.0.42'&&!app()->isDownForMaintenance()&&$updates->operationBusy()===false,'Recovery copy is not healthy');
    ensure(!\Illuminate\Support\Facades\Schema::hasTable('ci_migration_interruption'),'Partial DDL still present');
    ensure(!DB::table('migrations')->where('migration','2099_01_01_000002_ci_migration_interruption')->exists(),'Partial ledger still present');
    ensure(DB::table('migrations')->where('migration','2099_01_01_000001_ci_completed_migration')->count()===1,'Earlier migration lost');
    ensure(DB::table('ci_completed_migration')->where('id',1)->value('marker')==='once','Earlier data lost');
    ensure(!glob(storage_path('framework/pq-update-*.json')),'Unexpected active recovery journal');
    $pending=DB::table('system_releases')->whereIn('state',['queued','backing_up','installing','recovery_required'])->get();
    ensure($pending->count()===1,'Unexpected number of pending releases');
    $row=$pending->first();
    ensure($row->id===$id&&$row->sha256===$digest&&$row->version==='1.0.43'&&$row->state==='backing_up'&&$row->backup_path===null,'Restored incident row is not the authenticated pre-apply snapshot');
    // Verify the genuine installer refuses a second update with the
    // unreconciled incident. Do not weaken the production guard.
    $candidate=$updates->verify($fixture);
    ensure($candidate['id']!==$id,'Fixture verification reused the interrupted release');
    $blocked=false;
    try{$updates->install($candidate['id']);}
    catch(\RuntimeException $e){$blocked=$e->getPrevious()?->getMessage()==='Another update is pending or requires recovery';}
    ensure($blocked&&!app()->isDownForMaintenance()&&$updates->version()==='1.0.42','Pending incident did not block retry');
    ensure(DB::table('system_releases')->where('id',$id)->value('state')==='backing_up','Incident state changed during blocked retry');
    // Explicit reconciliation by the isolated restore operator, after
    // verification. Preserve history and do not touch migration records.
    ensure(DB::table('system_releases')->where('id',$id)->where('sha256',$digest)->where('state','backing_up')->whereNull('backup_path')->update([
        'state'=>'failed','error'=>'Authenticated pre-apply snapshot restored in isolated recovery; prior incident closed by recovery operator.','updated_at'=>now()
    ])===1,'Incident reconciliation failed');
    ensure(!DB::table('system_releases')->whereIn('state',['queued','backing_up','installing','recovery_required'])->exists(),'Unexpected remaining pending operation');
    $out=['reconciled'=>true,'blocked_before_reconciliation'=>true,'candidate_id'=>$candidate['id']];
}elseif($action==='fail_upgrade'){
    $updates=app(\App\Services\Updates::class);
    $verified=$updates->verify($argv[3]);
    $obstruction=$base.'/resources/views/admin/performance-center.blade.php.pq-updating';
    file_put_contents($obstruction,'test obstruction');
    $failed=false;
    try{$updates->install($verified['id']);}catch(\RuntimeException $e){$failed=true;}
    ensure($failed,'Fault injection failed to stop update');
    $row=DB::table('system_releases')->where('id',$verified['id'])->first();
    ensure($row->state==='recovery_required'&&$row->backup_path,'Missing recovery state/backup');
    ensure(is_file(storage_path('framework/down'))||is_file(storage_path('framework/maintenance.php')),'Maintenance not retained');
    app(\App\Services\Backups::class)->decrypt(Storage::disk('local')->path($row->backup_path),$argv[4]);
    $out=['recovery_required'=>true,'maintenance'=>true];
}elseif($action==='upgrade'){
    $updates=app(\App\Services\Updates::class);
    $verified=$updates->verify($argv[3]);
    $out=$updates->install($verified['id']);
    $backup=Storage::disk('local')->path($out['backup']['path']);
    ensure(hash_equals($out['backup']['sha256'],hash_file('sha256',$backup)),'Backup digest mismatch');
    $plain=$base.'/storage/framework/ci-backup-verification.zip';
    app(\App\Services\Backups::class)->decrypt($backup,$plain);
    try{
        $zip=new ZipArchive();
        ensure($zip->open($plain,ZipArchive::CHECKCONS)===true,'Backup zip unreadable');
        ensure($zip->locateName('database/users.jsonl')!==false,'Users missing from backup');
        ensure($zip->locateName('database/progress.jsonl')!==false,'Progress missing from backup');
        ensure($zip->locateName('database/settings.jsonl')!==false,'Settings missing from backup');
        ensure($zip->locateName('files/app/Services/Game.php')!==false,'Application files missing from backup');
        $zip->close();
        $out['backup_verified']=true;
    }finally{unlink($plain);}
}else throw new RuntimeException('Unknown test action');
echo json_encode($out,JSON_THROW_ON_ERROR);
