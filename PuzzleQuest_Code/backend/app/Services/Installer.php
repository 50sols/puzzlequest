<?php
namespace App\Services;
use Illuminate\Support\Facades\{Artisan,DB,Hash};
use Database\Seeders\DatabaseSeeder;
final class Installer {
    public static function preflight(string $base): array {
        $checks=['PHP 8.3+'=>version_compare(PHP_VERSION,'8.3.0','>='),'vendor/autoload.php'=>is_file($base.'/vendor/autoload.php')];
        foreach(['ctype','curl','dom','fileinfo','mbstring','openssl','pdo','pdo_mysql','sodium','zip','gd','xml']as$extension)$checks[$extension]=extension_loaded($extension);
        foreach(['storage','storage/app/private','storage/framework','storage/framework/cache','storage/framework/sessions','storage/framework/views','bootstrap/cache']as$directory){if(!is_dir($base.'/'.$directory))@mkdir($base.'/'.$directory,0750,true);$checks[$directory.' writable']=is_writable($base.'/'.$directory);}$checks['application directory writable']=is_writable($base);return $checks;
    }
    public static function environment(array $values): string {
        $lines=[];foreach($values as$key=>$value){if(!preg_match('/^[A-Z][A-Z0-9_]*$/D',$key)||preg_match('/[\r\n\x00]/',(string)$value))throw new \RuntimeException('Invalid environment value');$lines[]=$key.'="'.str_replace(['\\','"','$'],['\\\\','\\"','\\$'],(string)$value).'"';}return implode("\n",$lines)."\n";
    }
    public function install(string $base,array $d): void {
        if(is_file($base.'/storage/installed.lock'))throw new \RuntimeException('Already installed');foreach(self::preflight($base)as$check=>$ok)if(!$ok)throw new \RuntimeException('Preflight requirement failed: '.$check);
        if(!filter_var($d['url']??'',FILTER_VALIDATE_URL)||parse_url($d['url'],PHP_URL_SCHEME)!=='https'||!empty(parse_url($d['url'],PHP_URL_USER))||!preg_match('/^[A-Za-z0-9_]+$/D',$d['database']??'')||!filter_var($d['admin_email']??'',FILTER_VALIDATE_EMAIL)||strlen($d['admin_password']??'')<12||strlen($d['admin_password'])>128)throw new \RuntimeException('Invalid installation input');
        $lock=fopen($base.'/storage/framework/install-operation.lock','c+');if(!$lock||!flock($lock,LOCK_EX|LOCK_NB))throw new \RuntimeException('Installation already running');
        try{
            // Recheck under the lock: a concurrent installer may have finished
            // while this request was waiting for preflight.
            if(is_file($base.'/storage/installed.lock'))throw new \RuntimeException('Already installed');
            if(!preg_match('/^[A-Za-z0-9_.:-]{1,253}$/D',$d['host']??'')||!preg_match('/^[A-Za-z0-9_]{1,64}$/D',$d['username']??'')||!preg_match('/^[A-Za-z0-9_]{1,64}$/D',$d['database']??'')||(int)($d['port']??0)<1||(int)$d['port']>65535)throw new \RuntimeException('Invalid database connection parameters');
            $fingerprint=hash('sha256',$d['host'].'|'.$d['port'].'|'.$d['database'].'|'.$d['username']);$marker=$base.'/storage/app/private/installing.json';$resume=is_file($marker)?json_decode(file_get_contents($marker),true):null;
            if(is_link($marker)||is_link($base.'/.env')||is_link($base.'/.env.installing')||(is_file($marker)&&!is_array($resume)))throw new \RuntimeException('Unsafe or invalid installation checkpoint');
            if(!$resume&&is_file($base.'/.env'))throw new \RuntimeException('Existing environment requires manual review; never replace its APP_KEY');
            if($resume&&!is_file($base.'/.env'))throw new \RuntimeException('Installation environment missing; preserve the original APP_KEY');
            $pdo=new \PDO('mysql:host='.$d['host'].';port='.(int)$d['port'].';dbname='.$d['database'].';charset=utf8mb4',$d['username'],$d['password'],[\PDO::ATTR_ERRMODE=>\PDO::ERRMODE_EXCEPTION,\PDO::ATTR_TIMEOUT=>8]);
            if($pdo->query('SHOW TABLES')->fetchColumn()!==false&&($resume['fingerprint']??null)!==$fingerprint)throw new \RuntimeException('Use a new empty database; existing applications are never overwritten');if($resume&&($resume['fingerprint']??null)!==$fingerprint)throw new \RuntimeException('A different installation is pending');
            if(!$resume){$key='base64:'.base64_encode(random_bytes(32));$catalog=sodium_crypto_sign_secretkey(sodium_crypto_sign_keypair());$values=['APP_NAME'=>'PuzzleQuest','APP_ENV'=>'production','APP_KEY'=>$key,'APP_DEBUG'=>'false','APP_URL'=>rtrim($d['url'],'/'),'APP_LOCALE'=>'ar','APP_FALLBACK_LOCALE'=>'en','ENFORCE_HTTPS'=>'true','LOG_CHANNEL'=>'single','LOG_LEVEL'=>'warning','DB_CONNECTION'=>'mysql','DB_HOST'=>$d['host'],'DB_PORT'=>(int)$d['port'],'DB_DATABASE'=>$d['database'],'DB_USERNAME'=>$d['username'],'DB_PASSWORD'=>$d['password'],'SESSION_DRIVER'=>'database','SESSION_ENCRYPT'=>'true','SESSION_SECURE_COOKIE'=>'true','SESSION_SAME_SITE'=>'strict','SESSION_LIFETIME'=>'60','CACHE_STORE'=>'database','QUEUE_CONNECTION'=>'database','FILESYSTEM_DISK'=>'local','MAIL_MAILER'=>'smtp','MAIL_HOST'=>'','MAIL_PORT'=>'587','MAIL_FROM_ADDRESS'=>'info@50sols.com','MAIL_FROM_NAME'=>'PuzzleQuest','GOOGLE_CLIENT_ID'=>'669275008728-h75erb2344tipd76enr2fahcd4h5frea.apps.googleusercontent.com','FIREBASE_PROJECT_ID'=>'puzzlequest50sols','ADMOB_REWARDED_UNITS'=>'','CATALOG_SIGNING_KEY'=>base64_encode($catalog),'LEGAL_APPROVED'=>'false','ACCOUNT_DELETION_ENABLED'=>'false'];
                if(file_put_contents($base.'/.env.installing',self::environment($values),LOCK_EX)===false||!rename($base.'/.env.installing',$base.'/.env'))throw new \RuntimeException('Cannot write environment');chmod($base.'/.env',0600);file_put_contents($marker,json_encode(['fingerprint'=>$fingerprint,'started_at'=>gmdate('c')]),LOCK_EX);chmod($marker,0600);
            }
            if(is_file($base.'/bootstrap/cache/config.php'))unlink($base.'/bootstrap/cache/config.php');$app=require $base.'/bootstrap/app.php';$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();
            if(Artisan::call('migrate',['--force'=>true])!==0)throw new \RuntimeException('Migration failed; retry the same database');if(Artisan::call('db:seed',['--class'=>DatabaseSeeder::class,'--force'=>true])!==0)throw new \RuntimeException('Initial data seed failed; retry the same database');
            DB::transaction(function()use($d){if(!DB::table('admins')->where('role','owner')->exists())DB::table('admins')->insert(['name'=>'Owner','email'=>strtolower($d['admin_email']),'password'=>Hash::make($d['admin_password']),'role'=>'owner','created_at'=>now(),'updated_at'=>now()]);});
            DB::select('SELECT 1');
            if(!DB::table('admins')->where('role','owner')->exists()||!DB::table('worlds')->exists()||!DB::table('levels')->exists())throw new \RuntimeException('Initial health check failed');
            if(Artisan::call('view:cache')!==0)throw new \RuntimeException('View cache failed');
            $version=(string)config('puzzlequest.version');if(file_put_contents($base.'/VERSION',$version,LOCK_EX)!==strlen($version))throw new \RuntimeException('Cannot record installed version');
            $lockBody=gmdate('c');$lockPath=$base.'/storage/installed.lock';
            if(file_put_contents($lockPath,$lockBody,LOCK_EX)!==strlen($lockBody))throw new \RuntimeException('Cannot lock installation');
            chmod($lockPath,0600);if(is_file($base.'/storage/app/private/install.key'))unlink($base.'/storage/app/private/install.key');if(is_file($marker))unlink($marker);
        }finally{flock($lock,LOCK_UN);fclose($lock);}
    }
}
