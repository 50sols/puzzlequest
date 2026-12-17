<?php
namespace App\Services;
use App\Support\Json;
use Illuminate\Support\Facades\{DB,Storage,Artisan};
use Illuminate\Support\Str;
final class Updates {
    public function __construct(private SafeZip $zip,private Backups $backups){}
    public function verify(string $archive): array {
        $public=app(Settings::class)->get('release_public_key')?:config('puzzlequest.release_public_key');
        $key=base64_decode((string)$public,true);
        if(!is_string($key)||strlen($key)!==SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES)throw new \RuntimeException('Configure a trusted Ed25519 release public key first');
        if(is_link($archive)||!is_file($archive)||filesize($archive)>536870912)throw new \RuntimeException('Invalid release archive');
        $id=(string)Str::uuid();$disk=Storage::disk('local');$stage=$disk->path('updates/'.$id);
        $disk->makeDirectory('release-zips');$stored='release-zips/'.$id.'.zip';$path=$disk->path($stored);$accepted=false;
        try{
            // Copy once to a unique private path. Verification and later installation
            // use these same bytes rather than a mutable HTTP upload temporary file.
            $in=fopen($archive,'rb');if(!$in)throw new \RuntimeException('Cannot read release ZIP');
            $out=fopen($path,'xb');if(!$out){fclose($in);throw new \RuntimeException('Cannot persist verified ZIP');}
            try{chmod($path,0600);$copied=stream_copy_to_stream($in,$out,536870913);if($copied===false||$copied>536870912||!feof($in)||!fflush($out))throw new \RuntimeException('Release ZIP copy failed');if(function_exists('fsync')&&!fsync($out))throw new \RuntimeException('Release ZIP sync failed');}
            finally{fclose($in);fclose($out);}
            $sha=hash_file('sha256',$path);if(!is_string($sha))throw new \RuntimeException('Cannot hash release archive');
            // Verify bounded manifest and signature before expanding any payload.
            $container=new \ZipArchive();if($container->open($path)!==true)throw new \RuntimeException('Invalid ZIP');
            try{
                $manifestStat=$container->statName('release.json');$signatureStat=$container->statName('release.sig');
                if(!$manifestStat||!$signatureStat||$manifestStat['size']>8388608||$signatureStat['size']>1024)throw new \RuntimeException('Signed release manifest missing or too large');
                $bytes=$container->getFromName('release.json');$encoded=$container->getFromName('release.sig');
                $signature=is_string($encoded)?base64_decode(trim($encoded),true):false;
                if(!is_string($bytes)||!is_string($signature)||strlen($signature)!==SODIUM_CRYPTO_SIGN_BYTES||!sodium_crypto_sign_verify_detached($signature,$bytes,$key))throw new \RuntimeException('Release signature rejected');
            }finally{$container->close();}
            $m=Json::read($bytes);
            if(($m['deployment_layout']??null)!=='cpanel_fixed_subdomain_v1')throw new \RuntimeException('Unsupported deployment layout for cPanel subdomain');
            if(!isset($m['version'],$m['from_version'],$m['php_min'],$m['files'])||!is_array($m['files'])||!$m['files']
                ||!is_string($m['version'])||!is_string($m['from_version'])||!is_string($m['php_min'])
                ||!preg_match('/^\d+\.\d+\.\d+$/D',$m['version'])||!preg_match('/^\d+\.\d+\.\d+$/D',$m['from_version']))
                throw new \RuntimeException('Invalid signed release manifest');
            $installed=$this->version();
            if($m['from_version']!==$installed)throw new \RuntimeException('This update requires installed version '.$m['from_version'].'; detected '.$installed.'. Select a compatible signed update ZIP.');
            if(!version_compare($m['version'],$installed,'>'))throw new \RuntimeException('Update target '.$m['version'].' must be newer than installed version '.$installed.'. Downgrades and reinstalls are blocked.');
            if(version_compare(PHP_VERSION,$m['php_min'],'<'))throw new \RuntimeException('This release requires PHP '.$m['php_min'].' or newer; server is running PHP '.PHP_VERSION.'. Switch the domain PHP version in cPanel first.');
            $listed=['release.json'=>true,'release.sig'=>true];
            foreach($m['files']as$file=>$hash){
                if(!is_string($file)||!is_string($hash)||!preg_match('/^[a-f0-9]{64}$/D',$hash))throw new \RuntimeException('Invalid payload checksum');
                $this->allowed($file);$listed['payload/'.$file]=true;
            }
            $names=$this->zip->extract($path,$stage);
            foreach($names as$name)if(!str_ends_with($name,'/')&&!isset($listed[$name]))throw new \RuntimeException('Unlisted payload file');
            if(!hash_equals($bytes,file_get_contents($stage.'/release.json'))||!hash_equals($encoded,file_get_contents($stage.'/release.sig')))throw new \RuntimeException('Extracted manifest changed');
            foreach($m['files']as$file=>$hash){
                $payload=$stage.'/payload/'.$file;
                if(is_link($payload)||!is_file($payload)||!hash_equals($hash,hash_file('sha256',$payload)))throw new \RuntimeException('Release checksum mismatch: '.$file);
                if(str_ends_with($file,'.php'))token_get_all(file_get_contents($payload),TOKEN_PARSE);
            }
            if(!hash_equals($sha,hash_file('sha256',$path)))throw new \RuntimeException('Release archive changed');
            DB::table('system_releases')->insert(['id'=>$id,'version'=>$m['version'],'state'=>'verified','archive_path'=>$stored,'sha256'=>$sha,'created_at'=>now(),'updated_at'=>now()]);
            $accepted=true;return ['id'=>$id,'version'=>$m['version'],'state'=>'verified','file_count'=>count($m['files'])];
        }finally{
            if(!$accepted){
                // Invalid packages must not accumulate on shared hosting.
                try{$disk->deleteDirectory('updates/'.$id);}catch(\Throwable $ignored){}
                try{$disk->delete($stored);}catch(\Throwable $ignored){}
            }
        }
    }
    private function allowed(string $file): void {
        $this->zip->path($file);
        // Exact trusted vendor exceptions: Symfony's namespace is not live application storage.
        $vendorStorage=in_array($file,[
            'vendor/symfony/http-foundation/Session/Storage/Handler/MarshallingSessionHandler.php',
            'vendor/symfony/http-foundation/Session/Storage/Handler/MemcachedSessionHandler.php',
            'vendor/symfony/http-foundation/Session/Storage/Handler/MongoDbSessionHandler.php',
            'vendor/symfony/http-foundation/Session/Storage/Handler/PdoSessionHandler.php',
            'vendor/symfony/http-foundation/Session/Storage/Handler/RedisSessionHandler.php'
        ],true);
        if(!preg_match('~^(app/|bootstrap/(?!cache/)|config/|database/migrations/|resources/|routes/|vendor/|public/(?!install/)|artisan$|composer\.(json|lock)$)~D',$file)
            ||(preg_match('~(^|/)(\.env(?:\..*)?|storage|install\.key)(/|$)~i',$file)&&!$vendorStorage))
            throw new \RuntimeException('Protected update destination: '.$file);
    }
    /** Keep web assets in the cPanel subdomain Document Root, never in the private Laravel public folder. */
    private function destination(string $file): string {
        $this->allowed($file);
        $isPublic = str_starts_with($file, 'public/');
        $root = $isPublic ? public_path() : base_path();
        if (is_link($root) || !is_dir($root) || ($real = realpath($root)) === false)
            throw new \RuntimeException('Invalid release destination root');
        if ($isPublic && basename(base_path()) === 'puzzlequest_app') {
            $expected = realpath(dirname(base_path()).'/public_html/puzzlequest.50sols.com');
            if ($expected === false || $expected !== $real || !is_file($real.'/index.php'))
                throw new \RuntimeException('cPanel public document root not bound correctly');
        }
        $parts = explode('/', $isPublic ? substr($file,7) : $file);
        $name = array_pop($parts);
        $parent = $real;
        foreach ($parts as $part) {
            $parent .= '/'.$part;
            if (is_link($parent) || (file_exists($parent) && !is_dir($parent)))
                throw new \RuntimeException('Unsafe release destination path');
            if (!is_dir($parent) && !mkdir($parent,0755))
                throw new \RuntimeException('Cannot create update directory');
        }
        $target = $parent.'/'.$name;
        if (is_link($target) || is_dir($target))
            throw new \RuntimeException('Unsafe release target');
        return $target;
    }
    public function version(): string {return is_file(base_path('VERSION'))?trim(file_get_contents(base_path('VERSION'))):config('puzzlequest.version');}
    private static function heartbeatPath(): string {return storage_path('framework/pq-scheduler-heartbeat');}
    public static function schedulerHeartbeat(): void {
        @file_put_contents(self::heartbeatPath(),(string)time(),LOCK_EX);
    }
    public static function schedulerReady(): bool {
        $last=(int)@file_get_contents(self::heartbeatPath());return $last>0&&$last<=time()&&time()-$last<=180;
    }
    /** Owner authorization is in the admin action; queue only a verified exact upgrade. */
    public function enqueue(string $id): array {
        if(!self::schedulerReady())throw new \RuntimeException('Scheduler is not confirmed. Enable the existing cPanel Cron Job or explicitly choose browser installation.');
        $lock=fopen(storage_path('framework/update-operation.lock'),'c+');
        if(!$lock||!flock($lock,LOCK_EX|LOCK_NB)){if(is_resource($lock))fclose($lock);throw new \RuntimeException('Another system operation is running');}
        try{
            if(app()->isDownForMaintenance())throw new \RuntimeException('Recovery or maintenance is active');
            if(DB::table('system_releases')->whereIn('state',['queued','backing_up','installing','recovery_required'])->exists())throw new \RuntimeException('Another update is pending or requires recovery');
            $r=DB::table('system_releases')->where('id',$id)->where('state','verified')->first();
            if(!$r)throw new \RuntimeException('Release not verified');
            $stage=Storage::disk('local')->path('updates/'.$id);
            $manifest=Json::read(file_get_contents($stage.'/release.json'));
            if(($manifest['from_version']??null)!==$this->version())throw new \RuntimeException('Installed version changed after verification');
            DB::table('system_releases')->where('id',$id)->where('state','verified')->update(['state'=>'queued','updated_at'=>now()]);
            return ['id'=>$id,'state'=>'queued','version'=>$r->version];
        }finally{flock($lock,LOCK_UN);fclose($lock);}
    }
    /** Called by the existing cPanel cron CLI only. Never auto-retry an interrupted apply. */
    public function runQueued(): bool {
        if(!app()->runningInConsole()||app()->isDownForMaintenance())return false;
        $r=DB::table('system_releases')->where('state','queued')->orderBy('updated_at')->first();
        if(!$r)return false;
        try{$this->install($r->id,true);}catch(\Throwable $e){
            // install records failures under its lock. A competing worker that
            // could not acquire the lock must never mark the active job failed.
        }
        return true;
    }
    private function recordVersion(string $id,string $version): void {
        $target=base_path('VERSION');$temp=$target.'.pq-updating-'.$id;
        if(is_link($target)||is_link($temp)||is_dir($temp)||file_exists($target.'.pq-updating')||is_link($target.'.pq-updating'))throw new \RuntimeException('Unsafe version checkpoint');
        if(is_file($temp)&&!unlink($temp))throw new \RuntimeException('Cannot remove own partial version checkpoint');
        $handle=fopen($temp,'xb');if(!$handle)throw new \RuntimeException('Cannot stage installed version');
        try{
            try{if(fwrite($handle,$version)!==strlen($version)||!fflush($handle))throw new \RuntimeException('Cannot write installed version');if(function_exists('fsync')&&!fsync($handle))throw new \RuntimeException('Cannot sync installed version');}finally{fclose($handle);}
            if(!rename($temp,$target))throw new \RuntimeException('Cannot publish installed version');
            clearstatcache(true,$target);
        }finally{if(is_file($temp)&&!is_link($temp))unlink($temp);}
    }
    private function checkpointPath(string $id): string {
        if(!Str::isUuid($id))throw new \RuntimeException('Invalid update identifier');
        return storage_path('framework/pq-update-'.$id.'.json');
    }
    private function checkpoint(string $id,array $data): void {
        $path=$this->checkpointPath($id);$temp=$path.'.'.Str::uuid().'.part';
        if(is_link($path))throw new \RuntimeException('Unsafe update checkpoint');
        $body=Json::encode($data);$handle=fopen($temp,'xb');
        if(!$handle)throw new \RuntimeException('Cannot create update checkpoint');
        try{
            try{chmod($temp,0600);if(fwrite($handle,$body)!==strlen($body)||!fflush($handle))throw new \RuntimeException('Cannot persist update checkpoint');if(function_exists('fsync')&&!fsync($handle))throw new \RuntimeException('Cannot sync update checkpoint');}finally{fclose($handle);}
            if(!rename($temp,$path))throw new \RuntimeException('Cannot publish update checkpoint');
        }finally{if(is_file($temp))unlink($temp);}
    }
    private function readCheckpoint(string $id): ?array {
        $path=$this->checkpointPath($id);
        if(is_link($path)||!is_file($path)||filesize($path)>4096)return null;
        try{$value=Json::read(file_get_contents($path));return is_array($value)?$value:null;}catch(\Throwable $e){return null;}
    }
    private function maintenanceFingerprint(): ?string {
        if(config('app.maintenance.driver')!=='file')return null;
        $path=storage_path('framework/down');
        if(is_link($path)||!is_file($path))return null;
        clearstatcache(true,$path);$stat=@stat($path);$hash=@hash_file('sha256',$path);
        return $stat&&is_string($hash)?hash('sha256',$stat['ino'].'|'.$stat['mtime'].'|'.$stat['ctime'].'|'.$hash):null;
    }
    private function ownsMaintenance(array $journal): bool {
        $current=$this->maintenanceFingerprint();
        return $current!==null&&is_string($journal['maintenance']??null)&&hash_equals($journal['maintenance'],$current);
    }
    private function resumePhase(object $row,array $j): bool {
        $phase=$j['phase']??null;$version=$this->version();
        return ($j['protocol']??null)===2
            &&in_array($phase,['backup_complete','files','migrated'],true)
            &&in_array($row->state,['backing_up','installing','recovery_required'],true)
            &&is_string($j['backup_path']??null)&&preg_match('~^backups/[0-9]{8}-[0-9]{6}-[a-f0-9-]{36}\.pqb$~D',$j['backup_path'])
            &&is_string($j['backup_sha256']??null)&&preg_match('/^[a-f0-9]{64}$/D',$j['backup_sha256'])
            &&($row->backup_path===null||$row->backup_path===$j['backup_path'])
            &&($version===($j['from']??null)||($phase==='migrated'&&$version===$row->version));
    }
    private function validateStaged(object $row,array $j): array {
        $archive=Storage::disk('local')->path($row->archive_path);$stage=Storage::disk('local')->path('updates/'.$row->id);
        if(!is_file($archive)||is_link($archive)||!hash_equals($row->sha256,hash_file('sha256',$archive)))throw new \RuntimeException('Release archive changed');
        $bytes=file_get_contents($stage.'/release.json');$signature=base64_decode(trim(file_get_contents($stage.'/release.sig')),true);
        $key=base64_decode(app(Settings::class)->get('release_public_key')?:config('puzzlequest.release_public_key')?:'',true);
        if(!is_string($bytes)||!is_string($key)||strlen($key)!==SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES||!is_string($signature)||strlen($signature)!==SODIUM_CRYPTO_SIGN_BYTES||!sodium_crypto_sign_verify_detached($signature,$bytes,$key))throw new \RuntimeException('Recovery signature rejected');
        $manifest=Json::read($bytes);
        if(($manifest['deployment_layout']??null)!=='cpanel_fixed_subdomain_v1'||($manifest['version']??null)!==$row->version||($manifest['from_version']??null)!==($j['from']??null)||version_compare(PHP_VERSION,$manifest['php_min'],'<'))throw new \RuntimeException('Recovery manifest mismatch');
        foreach($manifest['files']as$file=>$hash){$this->allowed($file);$source=$stage.'/payload/'.$file;if(is_link($source)||!is_file($source)||!hash_equals($hash,hash_file('sha256',$source)))throw new \RuntimeException('Staged payload changed');}
        return [$manifest,$stage];
    }
    private function validateRecoveryBackup(array $j): void {
        $backup=Storage::disk('local')->path($j['backup_path']);
        if(is_link($backup)||!is_file($backup)||!hash_equals($j['backup_sha256'],hash_file('sha256',$backup)))throw new \RuntimeException('Recovery backup missing or changed');
    }
    private function applyPayload(string $id,array $manifest,string $stage,bool $resume=false): void {
        foreach($manifest['files']as$file=>$hash){
            $target=$this->destination($file);
            // Unique per-release temporary file lets a confirmed resume safely
            // remove only its own abandoned partial copy.
            $temp=$target.'.pq-updating-'.$id;
            if(is_link($temp)||is_dir($temp))throw new \RuntimeException('Unsafe update temporary path');
            if(is_file($temp)){
                if(!$resume||!unlink($temp))throw new \RuntimeException('Update temporary path already exists');
            }
            // Preserve the previous safety guard against legacy partial writes.
            if(file_exists($target.'.pq-updating')||is_link($target.'.pq-updating'))throw new \RuntimeException('Legacy partial update requires review');
            if(is_file($target)&&hash_equals($hash,hash_file('sha256',$target)))continue;
            $in=fopen($stage.'/payload/'.$file,'rb');if(!$in)throw new \RuntimeException('Cannot read staged payload');
            $out=fopen($temp,'xb');if(!$out){fclose($in);throw new \RuntimeException('Cannot stage update file');}
            try{
                try{if(stream_copy_to_stream($in,$out)===false||!fflush($out))throw new \RuntimeException('Cannot write staged update file');if(function_exists('fsync')&&!fsync($out))throw new \RuntimeException('Cannot sync staged update file');}
                finally{fclose($in);fclose($out);}
                if(!hash_equals($hash,hash_file('sha256',$temp))||!rename($temp,$target))throw new \RuntimeException('Cannot safely replace '.$file);
            }finally{if(is_file($temp)&&!is_link($temp))unlink($temp);}
            if(function_exists('opcache_invalidate'))opcache_invalidate($target,true);
        }
    }
    private function finishInstall(string $id,array $manifest,array &$journal): void {
        foreach($manifest['files']as$file=>$hash){$target=$this->destination($file);if(!is_file($target)||!hash_equals($hash,hash_file('sha256',$target)))throw new \RuntimeException('Installed payload verification failed');}
        if(Artisan::call('optimize:clear')!==0)throw new \RuntimeException('Cache rebuild failed');
        DB::select('SELECT 1');
        if($this->version()!==$manifest['version'])$this->recordVersion($id,$manifest['version']);
        $journal['phase']='complete';$this->checkpoint($id,$journal);
        if(DB::table('system_releases')->where('id',$id)->whereIn('state',['installing','recovery_required'])->update(['state'=>'installed','error'=>null,'updated_at'=>now()])!==1)throw new \RuntimeException('Cannot persist installed state');
        if(Artisan::call('up')!==0||app()->isDownForMaintenance())throw new \RuntimeException('Could not exit maintenance');
        @unlink($this->checkpointPath($id));
    }
    /** Process only an explicit, owner-authorized safe resume. No automatic retry. */
    public function runQueuedRecovery(): bool {
        if(!app()->runningInConsole()||!app()->isDownForMaintenance())return false;
        $lock=fopen(storage_path('framework/update-operation.lock'),'c+');
        if(!$lock||!flock($lock,LOCK_EX|LOCK_NB)){if(is_resource($lock))fclose($lock);return false;}
        $selected=null;
        try{
            $rows=DB::table('system_releases')->whereIn('state',['backing_up','installing','recovery_required'])->orderByDesc('updated_at')->limit(10)->get();
            foreach($rows as$row){$j=$this->readCheckpoint($row->id);if($j&&($j['resume_requested']??false)===true){if($selected!==null)return false;$selected=[$row,$j];}}
            if($selected===null)return false;
            [$row,$j]=$selected;
            if(count($rows)!==1||!$this->ownsMaintenance($j)||($j['archive_sha256']??null)!==$row->sha256||($j['target']??null)!==$row->version||!$this->resumePhase($row,$j))throw new \RuntimeException('Resume evidence no longer valid');
            $this->resumeLocked($row,$j);
            return true;
        }catch(\Throwable $e){
            if($selected!==null){[$row,$j0]=$selected;$j=$this->readCheckpoint($row->id)??$j0;$j['resume_requested']=false;try{$this->checkpoint($row->id,$j);}catch(\Throwable $ignored){}
                DB::table('system_releases')->where('id',$row->id)->update(['state'=>'recovery_required','error'=>'Resume stopped. Review the recorded phase; never repeat an uncertain migration.','updated_at'=>now()]);}
            return $selected!==null;
        }finally{flock($lock,LOCK_UN);fclose($lock);}
    }
    /** Caller owns the update lock; identical safety gates for Cron and web fallback. */
    private function resumeLocked(object $row,array $j): void {
            // Consume authorization before doing any work. After a second crash,
            // the owner must review the newly recorded phase and confirm again.
            $j['resume_requested']=false;$this->checkpoint($row->id,$j);
            [$manifest,$stage]=$this->validateStaged($row,$j);$this->validateRecoveryBackup($j);
            DB::table('system_releases')->where('id',$row->id)->update(['state'=>'installing','backup_path'=>$j['backup_path'],'error'=>null,'updated_at'=>now()]);
            if($j['phase']!=='migrated'){
                $j['phase']='files';$this->checkpoint($row->id,$j);
                $this->applyPayload($row->id,$manifest,$stage,true);
                $j['phase']='migrating';$this->checkpoint($row->id,$j);
                if(Artisan::call('migrate',['--force'=>true])!==0)throw new \RuntimeException('Migration interrupted; isolated recovery required');
                $j['phase']='migrated';$this->checkpoint($row->id,$j);
            }
            $this->finishInstall($row->id,$manifest,$j);
    }
    private function unstarted(object $row,?array $j): bool {
        if($row->state==='queued')return $row->backup_path===null&&$j===null;
        return $row->state==='backing_up'&&$row->backup_path===null&&$j
            &&($j['phase']??null)==='pre_apply'&&($j['archive_sha256']??null)===$row->sha256
            &&($j['target']??null)===$row->version&&($j['from']??null)===$this->version();
    }
    /** Bounded metadata only; status GET never hashes or decrypts large backups. */
    public function recoveryEvidence(object $row): ?array {
        $j=$this->readCheckpoint($row->id);
        if(!$j||!$this->ownsMaintenance($j)||($j['target']??null)!==$row->version||($j['archive_sha256']??null)!==$row->sha256)return null;
        $phase=$j['phase']??null;
        if(!in_array($phase,['pre_apply','backup_complete','files','migrating','migrated','complete'],true))return null;
        $backup=$j['backup_path']??null;$sha=$j['backup_sha256']??null;
        $download=false;
        if(($j['protocol']??null)===2&&is_string($backup)&&preg_match('~^backups/[0-9]{8}-[0-9]{6}-[a-f0-9-]{36}\.pqb$~D',$backup)
            &&is_string($sha)&&preg_match('/^[a-f0-9]{64}$/D',$sha)&&($row->backup_path===null||$row->backup_path===$backup)){
            $path=Storage::disk('local')->path($backup);
            $download=!is_link($path)&&is_file($path);
        }
        return ['phase'=>$phase,'isolated_required'=>$phase==='migrating','backup'=>$download?basename($backup):null,'sha256'=>$download?$sha:null];
    }
    /** Never export an arbitrary file or an unverified backup. */
    public function recoveryBackup(string $id): array {
        $lock=fopen(storage_path('framework/update-operation.lock'),'c+');
        if(!$lock||!flock($lock,LOCK_EX|LOCK_NB)){if(is_resource($lock))fclose($lock);throw new \RuntimeException('Update busy');}
        try{
            if(!app()->isDownForMaintenance())throw new \RuntimeException('Recovery is not active');
            $row=DB::table('system_releases')->where('id',$id)->first();
            $e=$row?$this->recoveryEvidence($row):null;
            if(!$e||!$e['backup'])throw new \RuntimeException('No trusted backup reference');
            $j=$this->readCheckpoint($id);$this->validateRecoveryBackup($j);
            return ['path'=>$j['backup_path'],'sha256'=>$j['backup_sha256']];
        }finally{flock($lock,LOCK_UN);fclose($lock);}
    }
    /** A legacy row without a durable checkpoint is never assumed safe. */
    public function recoveryOptions(): array {
        if($this->operationBusy()!==false)return [];
        $maintenance=app()->isDownForMaintenance();
        $rows=DB::table('system_releases')->whereIn('state',['queued','backing_up','installing','failed','installed','recovery_required'])->orderByDesc('updated_at')->limit(10)->get();
        $result=[];
        foreach($rows as $row){
            $j=$this->readCheckpoint($row->id);
            if(!$maintenance){
                if($this->unstarted($row,$j)&&($row->state!=='queued'||!self::schedulerReady()))$result[$row->id]='cancel_unstarted';
                continue;
            }
            if(!$j||!$this->ownsMaintenance($j)||($j['archive_sha256']??null)!==$row->sha256||($j['target']??null)!==$row->version)continue;
            if(($j['phase']??null)==='pre_apply'&&in_array($row->state,['backing_up','failed','recovery_required'],true)&&$row->backup_path===null&&($j['from']??null)===$this->version())$result[$row->id]='cancel_pre_apply';
            if(($j['phase']??null)==='complete'&&in_array($row->state,['installing','installed','recovery_required'],true)&&$row->backup_path&&$row->version===$this->version())$result[$row->id]='finish';
            if($this->resumePhase($row,$j)){
                if(!self::schedulerReady())$result[$row->id]='resume_browser';
                elseif(!($j['resume_requested']??false))$result[$row->id]='resume';
            }
        }
        // Never guess which operation owns maintenance when checkpoints disagree.
        return count($result)===1?$result:[];
    }
    /** Explicit owner action only. Never re-run a migration or restore a live DB here. */
    public function recoverInterrupted(string $id,string $action): array {
        $locks=[];
        try{
            foreach(['update-operation','backup-operation']as $kind){
                $lock=fopen(storage_path('framework/'.$kind.'.lock'),'c+');
                if(!$lock||!flock($lock,LOCK_EX|LOCK_NB)){if(is_resource($lock))fclose($lock);throw new \RuntimeException('System operation is busy');}
                $locks[]=$lock;
            }
             $row=DB::table('system_releases')->where('id',$id)->first();$j=$this->readCheckpoint($id);
            if($row&&$action==='cancel_unstarted'&&!app()->isDownForMaintenance()&&$this->unstarted($row,$j)){
                if($row->state==='queued'&&self::schedulerReady())throw new \RuntimeException('Scheduler active; queued update protected');
                DB::table('system_releases')->where('id',$id)->update(['state'=>'failed','error'=>'Owner cancelled unstarted update; verify a new package before retrying.','updated_at'=>now()]);
                @unlink($this->checkpointPath($id));
                return ['action'=>$action,'version'=>$this->version()];
            }
            if(!app()->isDownForMaintenance())throw new \RuntimeException('Maintenance is not active');
            if(!$row||!$j||!$this->ownsMaintenance($j)||($j['archive_sha256']??null)!==$row->sha256||($j['target']??null)!==$row->version)throw new \RuntimeException('No trusted update checkpoint; use isolated recovery');
            if(DB::table('system_releases')->where('id','!=',$id)->whereIn('state',['queued','backing_up','installing','recovery_required'])->exists())throw new \RuntimeException('Another release needs review');
            DB::select('SELECT 1');
            if($action==='resume_browser'&&!self::schedulerReady()&&$this->resumePhase($row,$j)){
                try{$this->resumeLocked($row,$j);}
                catch(\Throwable $e){
                    DB::table('system_releases')->where('id',$id)->update(['state'=>'recovery_required','error'=>'Browser resume stopped; inspect the durable phase before further recovery.','updated_at'=>now()]);
                    throw $e;
                }
                return ['action'=>$action,'version'=>$this->version()];
            }
            if($action==='resume'&&self::schedulerReady()&&$this->resumePhase($row,$j)&&!($j['resume_requested']??false)){
                $j['resume_requested']=true;$this->checkpoint($id,$j);
                DB::table('system_releases')->where('id',$id)->update(['state'=>'recovery_required','error'=>'Owner confirmed safe phase resume; waiting for scheduler.','updated_at'=>now()]);
                return ['action'=>'resume','version'=>$this->version(),'queued'=>true];
            }
            if($action==='cancel_pre_apply'&&($j['phase']??null)==='pre_apply'&&in_array($row->state,['backing_up','failed','recovery_required'],true)&&$row->backup_path===null&&($j['from']??null)===$this->version()){
                DB::table('system_releases')->where('id',$id)->update(['state'=>'failed','error'=>'Owner cancelled interrupted update before apply. Verify a new package before retrying.','updated_at'=>now()]);
            }elseif($action==='finish'&&($j['phase']??null)==='complete'&&in_array($row->state,['installing','installed','recovery_required'],true)&&$row->backup_path&&$row->version===$this->version()){
                $archive=Storage::disk('local')->path($row->archive_path);$stage=Storage::disk('local')->path('updates/'.$id);
                $backup=Storage::disk('local')->path($row->backup_path);
                if(($j['protocol']??null)===2)$this->validateRecoveryBackup($j);
                if(!is_file($backup)||is_link($backup)||!is_file($archive)||!hash_equals($row->sha256,hash_file('sha256',$archive)))throw new \RuntimeException('Recovery evidence missing');
                $bytes=file_get_contents($stage.'/release.json');$signature=base64_decode(trim(file_get_contents($stage.'/release.sig')),true);$key=base64_decode(app(Settings::class)->get('release_public_key')?:config('puzzlequest.release_public_key')?:'',true);
                if(!is_string($bytes)||!is_string($key)||strlen($key)!==SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES||!is_string($signature)||strlen($signature)!==SODIUM_CRYPTO_SIGN_BYTES||!sodium_crypto_sign_verify_detached($signature,$bytes,$key))throw new \RuntimeException('Recovery signature rejected');
                $manifest=Json::read($bytes);
                if(($manifest['version']??null)!==$row->version||($manifest['from_version']??null)!==($j['from']??null))throw new \RuntimeException('Recovery manifest mismatch');
                foreach($manifest['files']as$file=>$hash){$target=$this->destination($file);if(!is_file($target)||!hash_equals($hash,hash_file('sha256',$target)))throw new \RuntimeException('Installed payload changed; isolated recovery required');}
                if(Artisan::call('optimize:clear')!==0)throw new \RuntimeException('Cache rebuild failed');
                DB::table('system_releases')->where('id',$id)->update(['state'=>'installed','error'=>null,'updated_at'=>now()]);
            }else throw new \RuntimeException('Unsafe recovery phase; keep maintenance active and use isolated recovery');
            if(Artisan::call('up')!==0||app()->isDownForMaintenance())throw new \RuntimeException('Cannot exit maintenance');
            @unlink($this->checkpointPath($id));
            return ['action'=>$action,'version'=>$this->version()];
        }finally{foreach(array_reverse($locks)as $lock){flock($lock,LOCK_UN);fclose($lock);}}
    }
    public function operationBusy(): ?bool {
        $path=storage_path('framework/update-operation.lock');
        if(!is_file($path))return false;
        $lock=@fopen($path,'r');if(!$lock)return null;
        try{if(!flock($lock,LOCK_EX|LOCK_NB))return true;flock($lock,LOCK_UN);return false;}finally{fclose($lock);}
    }
    public function install(string $id,bool $queued=false): array {
        $lock=fopen(storage_path('framework/update-operation.lock'),'c+');if(!$lock||!flock($lock,LOCK_EX|LOCK_NB)){if(is_resource($lock))fclose($lock);throw new \RuntimeException('Another system operation is running');}$maintenance=false;$backup=null;$applyStarted=false;$claimed=false;
        try{$r=DB::table('system_releases')->where('id',$id)->first();if(!$r||$r->state!==($queued?'queued':'verified'))throw new \RuntimeException('Release not verified');if($queued&&!app()->runningInConsole())throw new \RuntimeException('Queued apply requires scheduler');if(app()->isDownForMaintenance())throw new \RuntimeException('Recovery or maintenance is active');if(DB::table('system_releases')->where('id','!=',$id)->whereIn('state',['queued','backing_up','installing','recovery_required'])->exists())throw new \RuntimeException('Another update is pending or requires recovery');$archive=Storage::disk('local')->path($r->archive_path);if(!hash_equals($r->sha256,hash_file('sha256',$archive)))throw new \RuntimeException('Verified ZIP changed');
            $stage=Storage::disk('local')->path('updates/'.$id);$bytes=file_get_contents($stage.'/release.json');$signature=base64_decode(trim(file_get_contents($stage.'/release.sig')),true);$public=base64_decode(app(Settings::class)->get('release_public_key')?:config('puzzlequest.release_public_key')?:'',true);if(!is_string($bytes)||!is_string($public)||strlen($public)!==SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES||!is_string($signature)||strlen($signature)!==SODIUM_CRYPTO_SIGN_BYTES||!sodium_crypto_sign_verify_detached($signature,$bytes,$public))throw new \RuntimeException('Staged signature rejected');$manifest=Json::read($bytes);if(($manifest['deployment_layout']??null)!=='cpanel_fixed_subdomain_v1')throw new \RuntimeException('Unsupported deployment layout for cPanel subdomain');if($manifest['from_version']!==$this->version())throw new \RuntimeException('Installed version changed after verification');foreach($manifest['files']as$file=>$hash)if(!hash_equals($hash,hash_file('sha256',$stage.'/payload/'.$file)))throw new \RuntimeException('Staged payload changed');
            $journal=['protocol'=>2,'from'=>$manifest['from_version'],'target'=>$manifest['version'],'archive_sha256'=>$r->sha256,'phase'=>'pre_apply','resume_requested'=>false];
            $this->checkpoint($id,$journal);
            DB::table('system_releases')->where('id',$id)->update(['state'=>'backing_up','error'=>null,'updated_at'=>now()]);$claimed=true;
            if(Artisan::call('down',['--retry'=>60])!==0)throw new \RuntimeException('Cannot activate maintenance');
            $maintenance=true;$journal['maintenance']=$this->maintenanceFingerprint();$this->checkpoint($id,$journal);$backup=$this->backups->createForUpdate();
            // Commit the authenticated backup reference before touching files.
            $journal['backup_path']=$backup['path'];$journal['backup_sha256']=$backup['sha256'];$journal['phase']='backup_complete';$this->checkpoint($id,$journal);
            if(DB::table('system_releases')->where('id',$id)->where('state','backing_up')->update(['state'=>'installing','backup_path'=>$backup['path'],'updated_at'=>now()])!==1)throw new \RuntimeException('Cannot persist apply checkpoint');
            $journal['phase']='files';$this->checkpoint($id,$journal);$applyStarted=true;
            $this->applyPayload($id,$manifest,$stage);
            // An uncertain migration is intentionally not restartable.
            $journal['phase']='migrating';$this->checkpoint($id,$journal);
            if(Artisan::call('migrate',['--force'=>true])!==0)throw new \RuntimeException('Migration failed; restore database from the recorded backup, do not guess a down migration');
            $journal['phase']='migrated';$this->checkpoint($id,$journal);
            $this->finishInstall($id,$manifest,$journal);$maintenance=false;
            return ['installed'=>true,'version'=>$manifest['version'],'backup'=>$backup];
        }catch(\Throwable $e){
            // Only the process that entered maintenance may undo its own pre-apply
            // failure. An interrupted process or any attempted apply stays fail-closed.
            if($claimed&&!$applyStarted&&$maintenance){
                try{if($this->ownsMaintenance($journal)&&Artisan::call('up')===0&&!app()->isDownForMaintenance())$maintenance=false;}catch(\Throwable $ignored){}
            }
            if($claimed){
                $recovery=$applyStarted||$maintenance||app()->isDownForMaintenance();
                DB::table('system_releases')->where('id',$id)->update([
                    'state'=>$recovery?'recovery_required':'failed',
                    'error'=>$recovery?'Update stopped. Keep maintenance active and review the recorded backup and recovery procedure.':'Update stopped before applying files or migrations. Verify a new package before retrying.',
                    'backup_path'=>$backup['path']??null,'updated_at'=>now()]);
                if(!$recovery)@unlink($this->checkpointPath($id));
            }elseif($queued){
                DB::table('system_releases')->where('id',$id)->where('state','queued')
                    ->update(['state'=>'failed','error'=>'Queued update could not start; verify a new package or inspect recovery status.','updated_at'=>now()]);
            }
            throw new \RuntimeException('Update failed; inspect system update status before retrying. Recovery backup: '.($backup['path']??'not created'),0,$e);
        }
        finally{flock($lock,LOCK_UN);fclose($lock);}
    }
}
