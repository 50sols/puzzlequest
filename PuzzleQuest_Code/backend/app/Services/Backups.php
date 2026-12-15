<?php
namespace App\Services;
use App\Support\Json;
use Illuminate\Support\Facades\{DB,Storage,Schema};
use Illuminate\Support\Str;
final class Backups {
    public function create(): array {
        $lock=fopen(storage_path('framework/backup-operation.lock'),'c+');
        if(!$lock||!flock($lock,LOCK_EX|LOCK_NB)){if(is_resource($lock))fclose($lock);throw new \RuntimeException('Another backup is running');}
        $mask=umask(0077);
        try{return $this->createLocked();}finally{umask($mask);flock($lock,LOCK_UN);fclose($lock);}
    }
    /** Inventory only: never decrypt, hash or read full archives in an admin GET. */
    public function retentionInventory(): array {
        $disk=Storage::disk('local');$entries=[];$partial=0;
        foreach($disk->files('backups') as $path){
            if(!preg_match('~^backups/[0-9]{8}-[0-9]{6}-[a-f0-9-]{36}\\.pqb$~D',$path)){
                if(str_contains($path,'.part'))$partial++;
                continue;
            }
            try{
                $file=$disk->path($path);
                if(is_link($file)||!is_file($file))continue;
                $entries[]=['path'=>$path,'bytes'=>$disk->size($path),'modified'=>$disk->lastModified($path)];
            }catch(\Throwable $e){continue;}
        }
        $references=DB::table('system_releases')->whereNotNull('backup_path')->distinct()->pluck('backup_path')->all();
        $plan=self::retentionPlan($entries,$references,time());
        $plan['partial_count']=$partial;return $plan;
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
        if(!preg_match('/^[0-9]{8}-[0-9]{6}-[a-f0-9-]{36}\\.pqb$/D',$name))throw new \RuntimeException('Invalid backup name');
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
            return ['path'=>$path,'bytes'=>$row['bytes']];
        }finally{foreach(array_reverse($locks) as $lock){flock($lock,LOCK_UN);fclose($lock);}}
    }
    private function createLocked(): array {
        Storage::disk('local')->makeDirectory('backups');$id=now()->format('Ymd-His').'-'.Str::uuid();$temporary=Storage::disk('local')->path('backups/'.$id.'.zip.part');$zip=new \ZipArchive();if($zip->open($temporary,\ZipArchive::CREATE|\ZipArchive::OVERWRITE)!==true)throw new \RuntimeException('Backup storage unavailable');
        $dumpFiles=[];$snapshot=false;
        try{
            // MySQL/MariaDB InnoDB repeatable-read snapshot. Do not change session
            // transaction isolation or start a nested transaction inside a caller.
            if(DB::transactionLevel()!==0)throw new \RuntimeException('Backup requires its own database snapshot');
            if(DB::getDriverName()==='mysql')DB::statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
            DB::beginTransaction();$snapshot=true;
            $schema=[];foreach(Schema::getTables()as$table){$name=$table['name'];if(!preg_match('/^[A-Za-z0-9_]+$/D',$name))throw new \RuntimeException('Unsafe database identifier');
                if(DB::getDriverName()==='mysql')$schema[$name]=((array)DB::selectOne('SHOW CREATE TABLE `'.$name.'`'))['Create Table'];else $schema[$name]=DB::table('sqlite_master')->where('type','table')->where('name',$name)->value('sql');
                $dump=$temporary.'.'.$name.'.jsonl';$dumpFiles[]=$dump;$rows=fopen($dump,'xb');if(!$rows)throw new \RuntimeException('Backup dump unavailable');chmod($dump,0600);try{foreach(DB::table($name)->cursor()as$row){$line=Json::encode((array)$row)."\n";if(fwrite($rows,$line)!==strlen($line))throw new \RuntimeException('Backup dump write failed');}}finally{fclose($rows);}if(!$zip->addFile($dump,'database/'.$name.'.jsonl'))throw new \RuntimeException('Cannot archive database dump');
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
                    $this->addFile($zip,$file->getPathname(),$root['archive'].$relative);
                }
            }
            // Durable private support attachments; exclude backup archives,
            // generated exports, cache, secrets and transient staging trees.
            $support=Storage::disk('local')->path('support');
            if(is_dir($support)&&!is_link($support)){
                foreach(new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($support,\FilesystemIterator::SKIP_DOTS))as$file){
                    if(!$file->isFile()||$file->isLink())continue;
                    $relative=substr($file->getPathname(),strlen($support)+1);
                    if(preg_match('~^[A-Za-z0-9_.@/-]+$~D',$relative)&&!in_array('..',explode('/',$relative),true))
                        $this->addFile($zip,$file->getPathname(),'private/support/'.$relative);
                }
            }
            foreach(['artisan','composer.json','composer.lock']as$file)$this->addFile($zip,base_path($file),'files/'.$file);$zip->addFromString('backup.json',Json::encode(['version'=>app(Updates::class)->version(),'created_at'=>now()->toIso8601String(),'requires_same_app_key'=>true,'contains_env'=>false]));
        }catch(\Throwable $e){if($snapshot&&DB::transactionLevel()>0)DB::rollBack();try{$zip->close();}finally{foreach($dumpFiles as $dump)@unlink($dump);@unlink($temporary);}throw $e;}
        try{if(!$zip->close())throw new \RuntimeException('Backup archive close failed');}catch(\Throwable $e){@unlink($temporary);throw $e;}finally{foreach($dumpFiles as $dump)@unlink($dump);}
        $relative='backups/'.$id.'.pqb';$target=Storage::disk('local')->path($relative);$partial=$target.'.part';try{$this->encrypt($temporary,$partial);chmod($partial,0600);
            // Verify every encrypted frame and final tag against the original ZIP
            // before publishing a recovery reference; no second plaintext file.
            if(!hash_equals(hash_file('sha256',$temporary),$this->authenticatedDigest($partial)))throw new \RuntimeException('Backup verification failed');
            $digest=hash_file('sha256',$partial);if(!is_string($digest)||!rename($partial,$target))throw new \RuntimeException('Cannot publish backup');}finally{@unlink($temporary);@unlink($partial);}return ['path'=>$relative,'sha256'=>$digest,'created_at'=>now()->toIso8601String()];
    }
    private function addFile(\ZipArchive $zip,string $source,string $name): void {
        if(!$zip->addFile($source,$name))throw new \RuntimeException('Cannot archive backup file');
        if(preg_match('/\\.(png|jpe?g|webp|zip|gz|mp3|ogg|mp4|pdf|woff2)$/i',$name)){
            if(!$zip->setCompressionName($name,\ZipArchive::CM_STORE))throw new \RuntimeException('Cannot set backup compression');
        }
    }
    public function encrypt(string $input,string $output): void {
        $in=fopen($input,'rb');if(!$in)throw new \RuntimeException('Backup input unavailable');$out=fopen($output,'xb');if(!$out){fclose($in);throw new \RuntimeException('Backup output unavailable');}
        try{[$state,$header]=sodium_crypto_secretstream_xchacha20poly1305_init_push(hash('sha256',config('app.key'),true));$prefix='PQB1'.$header;if(fwrite($out,$prefix)!==strlen($prefix))throw new \RuntimeException('Backup header write failed');while(true){$chunk=fread($in,1048576);if($chunk===false)throw new \RuntimeException('Backup read failed');$last=feof($in);$cipher=sodium_crypto_secretstream_xchacha20poly1305_push($state,$chunk,'',$last?SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL:0);$frame=pack('N',strlen($cipher)).$cipher;if(fwrite($out,$frame)!==strlen($frame))throw new \RuntimeException('Backup frame write failed');if($last)break;}}
        finally{fclose($in);fclose($out);}
    }
    public function authenticatedDigest(string $input): string {
        $hash=hash_init('sha256');
        $this->readAuthenticated($input,static function(string $plain)use($hash):void{hash_update($hash,$plain);});
        return hash_final($hash);
    }
    public function decrypt(string $input,string $output): void {
        $out=fopen($output,'xb');if(!$out)throw new \RuntimeException('Backup output unavailable');$ok=false;
        try{chmod($output,0600);$this->readAuthenticated($input,static function(string $plain)use($out):void{if(fwrite($out,$plain)!==strlen($plain))throw new \RuntimeException('Backup plaintext write failed');});$ok=true;}
        finally{fclose($out);if(!$ok&&is_file($output))unlink($output);}
    }
    private function readAuthenticated(string $input,callable $consume): void {
        $in=fopen($input,'rb');if(!$in)throw new \RuntimeException('Backup input unavailable');$ok=false;
        try{if(fread($in,4)!=='PQB1')throw new \RuntimeException('Invalid backup format');$header=fread($in,SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_HEADERBYTES);$state=sodium_crypto_secretstream_xchacha20poly1305_init_pull($header,hash('sha256',config('app.key'),true));while(!feof($in)){$length=fread($in,4);if(strlen($length)!==4)throw new \RuntimeException('Truncated backup');$n=unpack('N',$length)[1];if($n<17||$n>1048593)throw new \RuntimeException('Invalid backup frame');$cipher='';while(strlen($cipher)<$n){$part=fread($in,$n-strlen($cipher));if($part===''||$part===false)throw new \RuntimeException('Truncated backup');$cipher.=$part;}$result=sodium_crypto_secretstream_xchacha20poly1305_pull($state,$cipher);if($result===false)throw new \RuntimeException('Backup authentication failed');[$plain,$tag]=$result;$consume($plain);if($tag===SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL){if(fread($in,1)!=='')throw new \RuntimeException('Unexpected backup trailer');$ok=true;break;}}if(!$ok)throw new \RuntimeException('Incomplete backup');}
        finally{fclose($in);}
    }
}
