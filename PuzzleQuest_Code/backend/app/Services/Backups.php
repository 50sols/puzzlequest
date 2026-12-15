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
    private function createLocked(): array {
        Storage::disk('local')->makeDirectory('backups');$id=now()->format('Ymd-His').'-'.Str::uuid();$temporary=Storage::disk('local')->path('backups/'.$id.'.zip.part');$zip=new \ZipArchive();if($zip->open($temporary,\ZipArchive::CREATE|\ZipArchive::OVERWRITE)!==true)throw new \RuntimeException('Backup storage unavailable');
        $dumpFiles=[];
        try{$schema=[];foreach(Schema::getTables()as$table){$name=$table['name'];if(!preg_match('/^[A-Za-z0-9_]+$/D',$name))throw new \RuntimeException('Unsafe database identifier');
                if(DB::getDriverName()==='mysql')$schema[$name]=((array)DB::selectOne('SHOW CREATE TABLE `'.$name.'`'))['Create Table'];else $schema[$name]=DB::table('sqlite_master')->where('type','table')->where('name',$name)->value('sql');
                $dump=$temporary.'.'.$name.'.jsonl';$dumpFiles[]=$dump;$rows=fopen($dump,'xb');if(!$rows)throw new \RuntimeException('Backup dump unavailable');chmod($dump,0600);try{foreach(DB::table($name)->cursor()as$row){$line=Json::encode((array)$row)."\n";if(fwrite($rows,$line)!==strlen($line))throw new \RuntimeException('Backup dump write failed');}}finally{fclose($rows);}if(!$zip->addFile($dump,'database/'.$name.'.jsonl'))throw new \RuntimeException('Cannot archive database dump');
            }$zip->addFromString('database/schema.json',Json::encode(['driver'=>DB::getDriverName(),'tables'=>$schema]));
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
            foreach(['artisan','composer.json','composer.lock']as$file)$this->addFile($zip,base_path($file),'files/'.$file);$zip->addFromString('backup.json',Json::encode(['version'=>config('puzzlequest.version'),'created_at'=>now()->toIso8601String(),'requires_same_app_key'=>true,'contains_env'=>false]));
        }catch(\Throwable $e){try{$zip->close();}finally{foreach($dumpFiles as $dump)@unlink($dump);@unlink($temporary);}throw $e;}
        try{if(!$zip->close())throw new \RuntimeException('Backup archive close failed');}catch(\Throwable $e){@unlink($temporary);throw $e;}finally{foreach($dumpFiles as $dump)@unlink($dump);}
        $relative='backups/'.$id.'.pqb';$target=Storage::disk('local')->path($relative);$partial=$target.'.part';try{$this->encrypt($temporary,$partial);chmod($partial,0600);$digest=hash_file('sha256',$partial);if(!is_string($digest)||!rename($partial,$target))throw new \RuntimeException('Cannot publish backup');}finally{@unlink($temporary);@unlink($partial);}return ['path'=>$relative,'sha256'=>$digest,'created_at'=>now()->toIso8601String()];
    }
    private function addFile(\ZipArchive $zip,string $source,string $name): void {
        if(!$zip->addFile($source,$name))throw new \RuntimeException('Cannot archive backup file');
        if(preg_match('/\\.(png|jpe?g|webp|zip|gz|mp3|ogg|mp4|pdf|woff2)$/i',$name)){
            if(!$zip->setCompressionName($name,\ZipArchive::CM_STORE))throw new \RuntimeException('Cannot set backup compression');
        }
    }
    public function encrypt(string $input,string $output): void {
        $in=fopen($input,'rb');$out=fopen($output,'xb');if(!$in||!$out)throw new \RuntimeException('Backup stream unavailable');
        try{[$state,$header]=sodium_crypto_secretstream_xchacha20poly1305_init_push(hash('sha256',config('app.key'),true));$prefix='PQB1'.$header;if(fwrite($out,$prefix)!==strlen($prefix))throw new \RuntimeException('Backup header write failed');while(true){$chunk=fread($in,1048576);if($chunk===false)throw new \RuntimeException('Backup read failed');$last=feof($in);$cipher=sodium_crypto_secretstream_xchacha20poly1305_push($state,$chunk,'',$last?SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL:0);$frame=pack('N',strlen($cipher)).$cipher;if(fwrite($out,$frame)!==strlen($frame))throw new \RuntimeException('Backup frame write failed');if($last)break;}}
        finally{fclose($in);fclose($out);}
    }
    public function decrypt(string $input,string $output): void {
        $in=fopen($input,'rb');$out=fopen($output,'xb');if(!$in||!$out)throw new \RuntimeException('Backup stream unavailable');$ok=false;
        try{if(fread($in,4)!=='PQB1')throw new \RuntimeException('Invalid backup format');$header=fread($in,SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_HEADERBYTES);$state=sodium_crypto_secretstream_xchacha20poly1305_init_pull($header,hash('sha256',config('app.key'),true));while(!feof($in)){$length=fread($in,4);if(strlen($length)!==4)throw new \RuntimeException('Truncated backup');$n=unpack('N',$length)[1];if($n<17||$n>1048593)throw new \RuntimeException('Invalid backup frame');$cipher='';while(strlen($cipher)<$n){$part=fread($in,$n-strlen($cipher));if($part===''||$part===false)throw new \RuntimeException('Truncated backup');$cipher.=$part;}$result=sodium_crypto_secretstream_xchacha20poly1305_pull($state,$cipher);if($result===false)throw new \RuntimeException('Backup authentication failed');[$plain,$tag]=$result;fwrite($out,$plain);if($tag===SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL){if(fread($in,1)!=='')throw new \RuntimeException('Unexpected backup trailer');$ok=true;break;}}if(!$ok)throw new \RuntimeException('Incomplete backup');}
        finally{fclose($in);fclose($out);if(!$ok&&is_file($output))unlink($output);}
    }
}
