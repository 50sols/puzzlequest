<?php
namespace App\Services;
use App\Support\Json;
use Illuminate\Support\Facades\{DB,Storage,Schema};
use Illuminate\Support\Str;
final class Backups {
    public function create(): array {return $this->createManual(null);}
    public function createIncremental(string $base): array {return $this->createManual($base);}
    /** The updater already owns the update-operation lock for its entire apply. */
    public function createForUpdate(): array {
        if(!app()->isDownForMaintenance())throw new \RuntimeException('Update backup requires maintenance');
        return $this->createWithBase(null);
    }
    private function createManual(?string $base): array {
        $lock=fopen(storage_path('framework/update-operation.lock'),'c+');
        if(!$lock||!flock($lock,LOCK_EX|LOCK_NB)){if(is_resource($lock))fclose($lock);throw new \RuntimeException('System operation is busy');}
        try{
            if(app()->isDownForMaintenance()||DB::table('system_releases')->whereIn('state',['queued','backing_up','installing','recovery_required'])->exists())throw new \RuntimeException('Update or recovery pending');
            return $this->createWithBase($base);
        }finally{flock($lock,LOCK_UN);fclose($lock);}
    }
    private function createWithBase(?string $base): array {
        $lock=fopen(storage_path('framework/backup-operation.lock'),'c+');
        if(!$lock||!flock($lock,LOCK_EX|LOCK_NB)){if(is_resource($lock))fclose($lock);throw new \RuntimeException('Another backup is running');}
        $mask=umask(0077);
        try{return $this->createLocked($base);}finally{umask($mask);flock($lock,LOCK_UN);fclose($lock);}
    }
    private function validName(string $name,bool $fullOnly=false): bool {
        return preg_match($fullOnly?'/^[0-9]{8}-[0-9]{6}-[a-f0-9-]{36}\.pqb$/D':'/^[0-9]{8}-[0-9]{6}-[a-f0-9-]{36}(?:-delta)?\.pqb$/D',$name)===1;
    }
    private function contentEntry(string $name): bool {
        return str_starts_with($name,'files/public/content/')&&strlen($name)<=512
            &&preg_match('~^[A-Za-z0-9_.@/-]+$~D',$name)&&!array_intersect(['','.','..'],explode('/',$name));
    }
    private function dependencyMac(string $child,string $parent): string {
        return hash_hmac('sha256','pq-backup-dependency-v1|'.$child.'|'.$parent,(string)config('app.key'));
    }
    private function dependency(string $child): ?string {
        $file=Storage::disk('local')->path('backups/'.$child.'.dependency');
        if(is_link($file)||!is_file($file)||filesize($file)>1024)return null;
        try{$data=Json::read(file_get_contents($file));}catch(\Throwable $e){return null;}
        $parent=$data['parent']??null;
        if(!is_string($parent)||!$this->validName($parent,true)||!is_string($data['mac']??null)||!hash_equals($this->dependencyMac($child,$parent),$data['mac']))return null;
        $archive=Storage::disk('local')->path('backups/'.$parent);
        return is_file($archive)&&!is_link($archive)?$parent:null;
    }
    private function baseIndex(string $base): array {
        if(!$this->validName($base,true))throw new \RuntimeException('Choose a complete full backup, not a differential backup');
        $archive=Storage::disk('local')->path('backups/'.$base);
        if(is_link($archive)||!is_file($archive))throw new \RuntimeException('Full backup not available');
        $plain=storage_path('framework/pq-backup-index-'.Str::uuid().'.zip.part');$zip=new \ZipArchive();$opened=false;
        try{
            $digest=hash_file('sha256',$archive);$this->decrypt($archive,$plain);
            if(!is_string($digest)||!hash_equals($digest,hash_file('sha256',$archive)))throw new \RuntimeException('Base archive changed');
            if($zip->open($plain,\ZipArchive::CHECKCONS)!==true)throw new \RuntimeException('Full backup unreadable');$opened=true;
            $meta=Json::read($zip->getFromName('backup.json'));
            if(($meta['kind']??'full')!=='full'||$zip->numFiles>150000)throw new \RuntimeException('Unsupported differential base');
            $index=[];
            for($i=0;$i<$zip->numFiles;$i++){
                $name=$zip->getNameIndex($i);
                if(!is_string($name)||!$this->contentEntry($name))continue;
                if(isset($index[$name]))throw new \RuntimeException('Duplicate content in base');
                $stream=$zip->getStream($name);if(!$stream)throw new \RuntimeException('Base content unavailable');
                try{$hash=hash_init('sha256');if(hash_update_stream($hash,$stream)===false)throw new \RuntimeException('Base content hash failed');$index[$name]=hash_final($hash);}finally{fclose($stream);}
            }
            return ['name'=>$base,'sha256'=>$digest,'content'=>$index];
        }finally{if($opened)$zip->close();@unlink($plain);}
    }
    private function partialName(string $name): bool {
        return preg_match('/^[0-9]{8}-[0-9]{6}-[a-f0-9-]{36}(?:\.zip\.part(?:\.[A-Za-z0-9_]+\.jsonl)?|(?:-delta)?\.pqb\.part)$/D',$name)===1;
    }
    /** Only exact backup staging filenames, never published .pqb or arbitrary recovery files. */
    public function prunePartialReviewed(string $name): array {
        if(!$this->partialName($name))throw new \RuntimeException('Invalid backup staging filename');
        $locks=[];
        try{
            foreach(['update-operation','backup-operation']as $kind){
                $lock=fopen(storage_path('framework/'.$kind.'.lock'),'c+');
                if(!$lock||!flock($lock,LOCK_EX|LOCK_NB)){if(is_resource($lock))fclose($lock);throw new \RuntimeException('System operation is busy');}
                $locks[]=$lock;
            }
            if(app()->isDownForMaintenance()||DB::table('system_releases')->whereIn('state',['queued','backing_up','installing','recovery_required'])->exists())throw new \RuntimeException('Update or recovery pending');
            $disk=Storage::disk('local');$relative='backups/'.$name;$path=$disk->path($relative);
            clearstatcache(true,$path);
            if(is_link($path)||!is_file($path)||filemtime($path)>time()-86400)throw new \RuntimeException('Only abandoned staging files older than 24 hours may be reviewed');
            $bytes=filesize($path);
            if(!is_int($bytes)||!$disk->delete($relative))throw new \RuntimeException('Cannot remove abandoned staging file');
            return ['path'=>$relative,'bytes'=>$bytes];
        }finally{foreach(array_reverse($locks)as $lock){flock($lock,LOCK_UN);fclose($lock);}}
    }
    /** Inventory only: never decrypt, hash or read full archives in an admin GET. */
    public function retentionInventory(): array {
        $disk=Storage::disk('local');$entries=[];$partial=0;$partialEntries=[];
        foreach($disk->files('backups') as $path){
            if(!$this->validName(basename($path))){
                if(str_contains($path,'.part'))$partial++;
                if($this->partialName(basename($path))&&count($partialEntries)<100){
                    try{
                        $file=$disk->path($path);
                        if(!is_link($file)&&is_file($file)){
                            $modified=$disk->lastModified($path);
                            $partialEntries[]=['name'=>basename($path),'bytes'=>$disk->size($path),'modified'=>$modified,'eligible'=>$modified<=time()-86400];
                        }
                    }catch(\Throwable $e){}
                }
                continue;
            }
            try{
                $file=$disk->path($path);
                if(is_link($file)||!is_file($file))continue;
                $entries[]=['path'=>$path,'bytes'=>$disk->size($path),'modified'=>$disk->lastModified($path)];
            }catch(\Throwable $e){continue;}
        }
         $references=DB::table('system_releases')->whereNotNull('backup_path')->distinct()->pluck('backup_path')->all();
        $dependencyUnknown=false;
        foreach($entries as &$entry){
            $entry['base']=null;$entry['kind']='full';
            if(str_ends_with($entry['path'],'-delta.pqb')){
                $entry['kind']='incremental_content';$entry['base']=$this->dependency(basename($entry['path']));
                if($entry['base']===null)$dependencyUnknown=true;else $references[]='backups/'.$entry['base'];
            }
        }unset($entry);
        // Missing or corrupt dependency metadata must never permit deleting a possible base.
        if($dependencyUnknown)$references=array_merge($references,array_column($entries,'path'));
        $plan=self::retentionPlan($entries,$references,time());$plan['dependency_unknown']=$dependencyUnknown;
        $plan['partial_count']=$partial;$plan['partial_entries']=$partialEntries;return $plan;
    }
    public static function retentionPlan(array $entries,array $references,int $now): array {
        usort($entries,fn($a,$b)=>($b['modified']<=>$a['modified'])?:strcmp($b['path'],$a['path']));
        $protected=array_fill_keys($references,true);
        $total=0;$eligibleBytes=0;$eligible=0;
        foreach($entries as $index=>&$row){
            $total+=$row['bytes'];
            $row['reason']=isset($protected[$row['path']])?'release_reference':($index<7?'recent_reserve':($row['modified']>$now-90*86400?'retention_period':'eligible_review'));
            $row['eligible']=$row['reason']==='eligible_review';
            if($row['eligible']){$eligible++;$eligibleBytes+=$row['bytes'];}
        }unset($row);
        return ['count'=>count($entries),'bytes'=>$total,'eligible_count'=>$eligible,'eligible_bytes'=>$eligibleBytes,'entries'=>$entries];
    }
    /** Owner must explicitly request one eligible archive; re-evaluate under both operation locks. */
    public function pruneReviewed(string $name): array {
        if(!$this->validName($name))throw new \RuntimeException('Invalid backup name');
        $locks=[];
        try{
            foreach(['update-operation','backup-operation'] as $kind){
                $lock=fopen(storage_path('framework/'.$kind.'.lock'),'c+');
                if(!$lock||!flock($lock,LOCK_EX|LOCK_NB)){if(is_resource($lock))fclose($lock);throw new \RuntimeException('System operation is busy');}
                $locks[]=$lock;
            }
            if(app()->isDownForMaintenance()||DB::table('system_releases')->whereIn('state',['queued','backing_up','installing','recovery_required'])->exists())
                throw new \RuntimeException('Update or recovery pending; backups protected');
            $path='backups/'.$name;
            $plan=$this->retentionInventory();$row=null;
            foreach($plan['entries'] as $entry)if($entry['path']===$path){$row=$entry;break;}
            if(!$row||!$row['eligible'])throw new \RuntimeException('Backup protected by retention policy');
            $disk=Storage::disk('local');$file=$disk->path($path);
            if(is_link($file)||!is_file($file)||$disk->size($path)!==$row['bytes']||$disk->lastModified($path)!==$row['modified'])
                throw new \RuntimeException('Backup changed; refresh inventory');
            if(!$disk->delete($path))throw new \RuntimeException('Backup could not be removed');
            if(str_ends_with($name,'-delta.pqb'))$disk->delete($path.'.dependency');
            return ['path'=>$path,'bytes'=>$row['bytes']];
        }finally{foreach(array_reverse($locks) as $lock){flock($lock,LOCK_UN);fclose($lock);}}
    }
    /** Stream rows without PDO buffering entire MySQL/MariaDB tables in RAM. */
    private function dumpRows(string $name,$output): void {
        $write=static function(array $row)use($output):void{
            $line=Json::encode($row)."\n";
            if(fwrite($output,$line)!==strlen($line))throw new \RuntimeException('Backup dump write failed');
        };
        if(!in_array(DB::getDriverName(),['mysql','mariadb'],true)){
            foreach(DB::table($name)->cursor()as$row)$write((array)$row);
            return;
        }
        $pdo=DB::connection()->getPdo();$attr=\PDO::MYSQL_ATTR_USE_BUFFERED_QUERY;
        $previous=$pdo->getAttribute($attr);$statement=null;
        if(!$pdo->setAttribute($attr,false))throw new \RuntimeException('Cannot enable streaming database dump');
        try{
            $statement=$pdo->query('SELECT * FROM '.chr(96).$name.chr(96));
            if(!$statement)throw new \RuntimeException('Cannot read backup table');
            while(($row=$statement->fetch(\PDO::FETCH_ASSOC))!==false)$write($row);
        }finally{
            try{if($statement)$statement->closeCursor();}finally{$pdo->setAttribute($attr,$previous);}
        }
    }
    private function createLocked(?string $baseName): array {
        Storage::disk('local')->makeDirectory('backups');
        $base=$baseName===null?null:$this->baseIndex($baseName);$inherited=[];
        $id=now()->format('Ymd-His').'-'.Str::uuid();$temporary=Storage::disk('local')->path('backups/'.$id.'.zip.part');
        // Never overwrite an abandoned staging archive from a previous operation.
        if(file_exists($temporary)||is_link($temporary))throw new \RuntimeException('Backup staging path already exists');
        $zip=new \ZipArchive();if($zip->open($temporary,\ZipArchive::CREATE|\ZipArchive::EXCL)!==true)throw new \RuntimeException('Backup storage unavailable');
        $dumpFiles=[];$snapshot=false;
        try{
            // MySQL/MariaDB InnoDB repeatable-read snapshot. Do not change session
            // transaction isolation or start a nested transaction inside a caller.
            if(DB::transactionLevel()!==0)throw new \RuntimeException('Backup requires its own database snapshot');
            $mysql=in_array(DB::getDriverName(),['mysql','mariadb'],true);
            if($mysql)DB::statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
            DB::beginTransaction();$snapshot=true;
            // Laravel's unqualified getTables() may enumerate other visible
            // schemas on shared hosting. Enumerate ONLY the active connection's
            // database, including an explicit SQL-level schema filter.
            $tables=$mysql?DB::select("SELECT TABLE_NAME AS name FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = 'BASE TABLE' ORDER BY TABLE_NAME")
                :array_map(fn($table)=>(object)$table,Schema::getTables());
            $schema=[];
            foreach($tables as $table){
                $name=$table->name;
                if(!preg_match('/^[A-Za-z0-9_]+$/D',$name)||array_key_exists($name,$schema))
                    throw new \RuntimeException('Unsafe or duplicate database identifier');
                if($mysql)$schema[$name]=((array)DB::selectOne('SHOW CREATE TABLE '.chr(96).$name.chr(96)))['Create Table'];
                else $schema[$name]=DB::table('sqlite_master')->where('type','table')->where('name',$name)->value('sql');
                if(!is_string($schema[$name])||$schema[$name]==='')throw new \RuntimeException('Backup schema unavailable');
                $dump=$temporary.'.'.$name.'.jsonl';
                if(file_exists($dump)||is_link($dump))throw new \RuntimeException('Backup dump path already exists');
                $rows=fopen($dump,'xb');if(!$rows)throw new \RuntimeException('Backup dump unavailable');
                // Record ownership only AFTER exclusive creation succeeds.
                $dumpFiles[]=$dump;
                chmod($dump,0600);try{$this->dumpRows($name,$rows);}finally{fclose($rows);}
                if(!$zip->addFile($dump,'database/'.$name.'.jsonl'))throw new \RuntimeException('Cannot archive database dump');
            }
            DB::commit();$snapshot=false;
            if(!$zip->addFromString('database/schema.json',Json::encode(['driver'=>DB::getDriverName(),'tables'=>$schema])))throw new \RuntimeException('Cannot archive database schema');
            // In the fixed cPanel layout the true public files are NOT under base_path('public').
            // Restore tools expect live web-root content in files/public/.
            foreach(['app','bootstrap','config','database','resources','routes','vendor']as$directory)
                foreach(new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(base_path($directory),\FilesystemIterator::SKIP_DOTS))as$file){
                    if(!$file->isFile()||$file->isLink())continue;
                    $relative=str_replace('\\','/',substr($file->getPathname(),strlen(base_path())+1));
                    if(str_starts_with($relative,'bootstrap/cache/'))continue;
                    $this->addFile($zip,$file->getPathname(),'files/'.$relative);
                }
            $roots = [['path'=>public_path(), 'archive'=>'files/public/']];
            // Preserve pre-fix files as a distinct legacy tree until recovery is verified.
            if(realpath(base_path('public')) !== realpath(public_path()))
                $roots[]=['path'=>base_path('public'), 'archive'=>'files/legacy-public/'];
            foreach($roots as $root) {
                if(!is_dir($root['path']) || is_link($root['path']))continue;
                $directory = new \RecursiveDirectoryIterator($root['path'], \FilesystemIterator::SKIP_DOTS);
                foreach(new \RecursiveIteratorIterator($directory) as $file) {
                    if(!$file->isFile()||$file->isLink())continue;
                    $relative=str_replace('\\','/',substr($file->getPathname(),strlen($root['path'])+1));
                    if(str_contains($relative,'../') || str_contains($relative,'\\'))continue;
                     $name=$root['archive'].$relative;
                    if($base&&$this->contentEntry($name)&&isset($base['content'][$name])){
                        $digest=hash_file('sha256',$file->getPathname());
                        if(is_string($digest)&&hash_equals($base['content'][$name],$digest)){$inherited[$name]=$digest;continue;}
                    }
                    $this->addFile($zip,$file->getPathname(),$name);
                }
            }
            // Durable private files referenced by the application database.
            // Exclude secrets, generated exports and transient staging/jobs.
            foreach(['support','world-categories']as$directory){
                $private=Storage::disk('local')->path($directory);
                if(is_link($private))throw new \RuntimeException('Unsafe durable private storage root');
                if(!is_dir($private))continue;
                foreach(new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($private,\FilesystemIterator::SKIP_DOTS))as$file){
                    if($file->isLink())throw new \RuntimeException('Unsafe durable private storage entry');
                    if(!$file->isFile())continue;
                    $relative=substr($file->getPathname(),strlen($private)+1);
                    if(!preg_match('~^[A-Za-z0-9_.@/-]+$~D',$relative)||array_intersect(['','.','..'],explode('/',$relative)))throw new \RuntimeException('Unsafe durable private filename');
                    $this->addFile($zip,$file->getPathname(),'private/'.$directory.'/'.$relative);
                }
            }
            foreach(['artisan','composer.json','composer.lock']as$file)$this->addFile($zip,base_path($file),'files/'.$file); $meta=['version'=>app(Updates::class)->version(),'created_at'=>now()->toIso8601String(),'requires_same_app_key'=>true,'contains_env'=>false,'kind'=>$inherited?'incremental_content':'full'];
            if($inherited){$meta['base']=$base['name'];$meta['base_sha256']=$base['sha256'];$meta['inherited_content']=$inherited;}
            if(!$zip->addFromString('backup.json',Json::encode($meta)))throw new \RuntimeException('Cannot archive backup metadata');
        }catch(\Throwable $e){if($snapshot&&DB::transactionLevel()>0)DB::rollBack();try{$zip->close();}finally{foreach($dumpFiles as $dump)@unlink($dump);@unlink($temporary);}throw $e;}
        try{if(!$zip->close())throw new \RuntimeException('Backup archive close failed');}catch(\Throwable $e){@unlink($temporary);throw $e;}finally{foreach($dumpFiles as $dump)@unlink($dump);}
        $relative='backups/'.$id.($inherited?'-delta':'').'.pqb';$target=Storage::disk('local')->path($relative);$partial=$target.'.part';
        foreach([$target,$partial,$target.'.dependency'] as $path){
            if(file_exists($path)||is_link($path)){@unlink($temporary);throw new \RuntimeException('Backup publication path already exists');}
        }
        try{$size=filesize($temporary);$free=@disk_free_space(dirname($target));
            // Physical filesystem capacity is a lower-bound check, not a cPanel quota guarantee.
            if(!is_int($size)||$size<=0||($free!==false&&$free<$size+max(4194304,ceil($size/1048576)*64)))throw new \RuntimeException('Insufficient space to safely encrypt backup');
            $plainDigest=$this->encrypt($temporary,$partial);chmod($partial,0600);
            // Verify all frames and final tag, collecting both digests on the
            // same streaming pass instead of rereading the complete archive.
            $verified=$this->verifiedDigests($partial);
            if(!hash_equals($plainDigest,$verified['plain_sha256']))throw new \RuntimeException('Backup verification failed');
            $digest=$verified['sha256'];
            if($inherited){
                $child=basename($relative);$parent=$base['name'];$dependency=Json::encode(['parent'=>$parent,'mac'=>$this->dependencyMac($child,$parent)]);
                $sidecar=$target.'.dependency';$handle=fopen($sidecar,'xb');if(!$handle)throw new \RuntimeException('Cannot record backup dependency');
                try{chmod($sidecar,0600);if(fwrite($handle,$dependency)!==strlen($dependency)||!fflush($handle))throw new \RuntimeException('Cannot persist backup dependency');if(function_exists('fsync')&&!fsync($handle))throw new \RuntimeException('Cannot sync backup dependency');}finally{fclose($handle);}
            }
            if(!rename($partial,$target))throw new \RuntimeException('Cannot publish backup');
        }finally{@unlink($temporary);@unlink($partial);if(!is_file($target))@unlink($target.'.dependency');}
        return ['path'=>$relative,'sha256'=>$digest,'created_at'=>now()->toIso8601String(),'kind'=>$inherited?'incremental_content':'full','base'=>$inherited?$base['name']:null,'reused_content_count'=>count($inherited)];
    }
    /** Reconstruct a complete plaintext archive in an isolated private recovery location.
     * Never extract into a live application or execute any database restore here.
     * The original encrypted base must be adjacent to the encrypted differential.
     */
    public function materializeBackup(string $input,string $output): void {
        $this->decrypt($input,$output);
        $zip=new \ZipArchive();$parent=new \ZipArchive();$opened=false;$parentOpened=false;$ok=false;$temps=[];$plain=null;
        try{
            if($zip->open($output,\ZipArchive::CHECKCONS)!==true)throw new \RuntimeException('Invalid backup ZIP');$opened=true;
            $meta=Json::read($zip->getFromName('backup.json'));
            if(($meta['kind']??'full')==='full'){$ok=$zip->close();$opened=false;if(!$ok)throw new \RuntimeException('Cannot close backup');return;}
            $base=$meta['base']??null;$index=$meta['inherited_content']??null;$sha=$meta['base_sha256']??null;
            if(($meta['kind']??null)!=='incremental_content'||!is_string($base)||!$this->validName($base,true)||!is_string($sha)||!preg_match('/^[a-f0-9]{64}$/D',$sha)||!is_array($index)||!$index||count($index)>150000)throw new \RuntimeException('Invalid differential metadata');
            $archive=dirname($input).'/'.$base;
            if(is_link($archive)||!is_file($archive)||!hash_equals($sha,hash_file('sha256',$archive)))throw new \RuntimeException('Required full base missing or changed');
            $plain=$output.'.base-'.Str::uuid().'.part';$this->decrypt($archive,$plain);
            if($parent->open($plain,\ZipArchive::CHECKCONS)!==true)throw new \RuntimeException('Invalid full base ZIP');$parentOpened=true;
            $parentMeta=Json::read($parent->getFromName('backup.json'));
            if(($parentMeta['kind']??'full')!=='full')throw new \RuntimeException('Nested differential base rejected');
            foreach($index as $name=>$expected){
                if(!is_string($name)||!$this->contentEntry($name)||!is_string($expected)||!preg_match('/^[a-f0-9]{64}$/D',$expected)||$zip->locateName($name)!==false)throw new \RuntimeException('Unsafe or duplicate inherited content');
                $stream=$parent->getStream($name);if(!$stream)throw new \RuntimeException('Inherited content missing');
                $temp=$output.'.asset-'.Str::uuid().'.part';$out=fopen($temp,'xb');
                if(!$out){fclose($stream);throw new \RuntimeException('Cannot stage inherited content');}
                $temps[]=$temp;chmod($temp,0600);
                try{if(stream_copy_to_stream($stream,$out)===false)throw new \RuntimeException('Cannot read inherited content');}finally{fclose($stream);fclose($out);}
                if(!hash_equals($expected,hash_file('sha256',$temp)))throw new \RuntimeException('Inherited content hash mismatch');
                $this->addFile($zip,$temp,$name);
            }
            unset($meta['base'],$meta['base_sha256'],$meta['inherited_content']);$meta['kind']='full';
            if(!$zip->addFromString('backup.json',Json::encode($meta)))throw new \RuntimeException('Cannot write materialized metadata');
            $ok=$zip->close();$opened=false;if(!$ok)throw new \RuntimeException('Cannot close materialized backup');
        }finally{
            if($parentOpened)$parent->close();
            if($opened)$zip->close();
            foreach($temps as $temp)@unlink($temp);
            if($plain!==null)@unlink($plain);
            if(!$ok)@unlink($output);
        }
    }
    private function addFile(\ZipArchive $zip,string $source,string $name): void {
        if(!$zip->addFile($source,$name))throw new \RuntimeException('Cannot archive backup file');
        if(preg_match('/\\.(png|jpe?g|webp|zip|gz|mp3|ogg|mp4|pdf|woff2)$/i',$name)){
            if(!$zip->setCompressionName($name,\ZipArchive::CM_STORE))throw new \RuntimeException('Cannot set backup compression');
        }
    }
    public function encrypt(string $input,string $output): string {
        $in=fopen($input,'rb');if(!$in)throw new \RuntimeException('Backup input unavailable');$out=fopen($output,'xb');if(!$out){fclose($in);throw new \RuntimeException('Backup output unavailable');}
        try{$plainHash=hash_init('sha256');[$state,$header]=sodium_crypto_secretstream_xchacha20poly1305_init_push(hash('sha256',config('app.key'),true));$prefix='PQB1'.$header;if(fwrite($out,$prefix)!==strlen($prefix))throw new \RuntimeException('Backup header write failed');while(true){$chunk=fread($in,1048576);if($chunk===false)throw new \RuntimeException('Backup read failed');$last=feof($in);hash_update($plainHash,$chunk);$cipher=sodium_crypto_secretstream_xchacha20poly1305_push($state,$chunk,'',$last?SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL:0);$frame=pack('N',strlen($cipher)).$cipher;if(fwrite($out,$frame)!==strlen($frame))throw new \RuntimeException('Backup frame write failed');if($last)break;}if(!fflush($out))throw new \RuntimeException('Backup flush failed');if(function_exists('fsync')&&!fsync($out))throw new \RuntimeException('Backup sync failed');return hash_final($plainHash);}
        finally{fclose($in);fclose($out);}
    }
    public function authenticatedDigest(string $input): string {return $this->verifiedDigests($input)['plain_sha256'];}
    public function verifiedDigests(string $input): array {
        $plainHash=hash_init('sha256');$cipherHash=hash_init('sha256');
        $this->readAuthenticated($input,static function(string $plain)use($plainHash):void{hash_update($plainHash,$plain);},$cipherHash);
        return ['plain_sha256'=>hash_final($plainHash),'sha256'=>hash_final($cipherHash)];
    }
    public function decrypt(string $input,string $output): void {
        $out=fopen($output,'xb');if(!$out)throw new \RuntimeException('Backup output unavailable');$ok=false;
        try{chmod($output,0600);$this->readAuthenticated($input,static function(string $plain)use($out):void{if(fwrite($out,$plain)!==strlen($plain))throw new \RuntimeException('Backup plaintext write failed');});$ok=true;}
        finally{fclose($out);if(!$ok&&is_file($output))unlink($output);}
    }
    private function readAuthenticated(string $input,callable $consume,?\HashContext $cipherHash=null): void {
        $in=fopen($input,'rb');if(!$in)throw new \RuntimeException('Backup input unavailable');$ok=false;
        try{if(fread($in,4)!=='PQB1')throw new \RuntimeException('Invalid backup format');$header=fread($in,SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_HEADERBYTES);if($cipherHash!==null)hash_update($cipherHash,'PQB1'.$header);$state=sodium_crypto_secretstream_xchacha20poly1305_init_pull($header,hash('sha256',config('app.key'),true));while(!feof($in)){$length=fread($in,4);if(strlen($length)!==4)throw new \RuntimeException('Truncated backup');$n=unpack('N',$length)[1];if($n<17||$n>1048593)throw new \RuntimeException('Invalid backup frame');$cipher='';while(strlen($cipher)<$n){$part=fread($in,$n-strlen($cipher));if($part===''||$part===false)throw new \RuntimeException('Truncated backup');$cipher.=$part;}if($cipherHash!==null){hash_update($cipherHash,$length);hash_update($cipherHash,$cipher);}$result=sodium_crypto_secretstream_xchacha20poly1305_pull($state,$cipher);if($result===false)throw new \RuntimeException('Backup authentication failed');[$plain,$tag]=$result;$consume($plain);if($tag===SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL){if(fread($in,1)!=='')throw new \RuntimeException('Unexpected backup trailer');$ok=true;break;}}if(!$ok)throw new \RuntimeException('Incomplete backup');}
        finally{fclose($in);}
    }
}
