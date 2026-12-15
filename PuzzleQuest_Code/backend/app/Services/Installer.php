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
    private function writePrivate(string $path,string $body): void {
        $handle=fopen($path,'xb');
        if(!$handle)throw new \RuntimeException('Cannot create installation checkpoint');
        $ok=false;
        try{
            if(!chmod($path,0600)||fwrite($handle,$body)!==strlen($body)||!fflush($handle))throw new \RuntimeException('Cannot persist installation checkpoint');
            if(function_exists('fsync')&&!fsync($handle))throw new \RuntimeException('Cannot sync installation checkpoint');
            $ok=true;
        }finally{fclose($handle);if(!$ok&&!is_link($path))@unlink($path);}
    }
    private function publishPrivate(string $path,string $body): void {
        $temp=$path.'.'.bin2hex(random_bytes(12)).'.part';
        $this->writePrivate($temp,$body);
        try{if(is_link($path)||file_exists($path)||!rename($temp,$path))throw new \RuntimeException('Cannot publish installation checkpoint');}
        finally{if(is_file($temp)&&!is_link($temp))@unlink($temp);}
    }
    private function validateEnvironment(string $path,array $input,?string $digest): void {
        if(is_link($path)||!is_file($path)||filesize($path)>65536)throw new \RuntimeException('Invalid pending environment');
        $bytes=file_get_contents($path);
        if(!is_string($bytes)||($digest!==null&&!hash_equals($digest,hash('sha256',$bytes))))throw new \RuntimeException('Installation environment changed; preserve original APP_KEY');
        $env=\Dotenv\Dotenv::parse($bytes);
        $checks=['DB_HOST'=>$input['host'],'DB_PORT'=>(string)(int)$input['port'],'DB_DATABASE'=>$input['database'],'DB_USERNAME'=>$input['username'],'DB_PASSWORD'=>$input['password'],'APP_URL'=>rtrim($input['url'],'/')];
        foreach($checks as$key=>$value)if(!isset($env[$key])||!hash_equals((string)$env[$key],(string)$value))throw new \RuntimeException('Retry using the original installation parameters');
        $key=$env['APP_KEY']??'';
        if(!is_string($key)||!str_starts_with($key,'base64:')||strlen(base64_decode(substr($key,7),true)?:'')!==32)throw new \RuntimeException('Invalid original APP_KEY');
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
            if($resume&&isset($resume['environment_sha256'])&&(!is_string($resume['environment_sha256'])||!preg_match('/^[a-f0-9]{64}$/D',$resume['environment_sha256'])))throw new \RuntimeException('Invalid environment checkpoint');
            $pdo=new \PDO('mysql:host='.$d['host'].';port='.(int)$d['port'].';dbname='.$d['database'].';charset=utf8mb4',$d['username'],$d['password'],[\PDO::ATTR_ERRMODE=>\PDO::ERRMODE_EXCEPTION,\PDO::ATTR_TIMEOUT=>8]);
            $hasTables=$pdo->query('SHOW TABLES')->fetchColumn()!==false;
            if($hasTables&&($resume['fingerprint']??null)!==$fingerprint)throw new \RuntimeException('Use a new empty database; existing applications are never overwritten');
            if($resume&&($resume['fingerprint']??null)!==$fingerprint)throw new \RuntimeException('A different installation is pending');
            // A crash between journal publication and environment rename is
            // resumable with exactly the same key. Never overwrite a live .env.
            if($resume&&!is_file($base.'/.env')){
                $digest=$resume['environment_sha256']??null;
                if(!$digest||$hasTables)throw new \RuntimeException('Original installation environment missing; manual review required');
                $this->validateEnvironment($base.'/.env.installing',$d,$digest);
                if(!rename($base.'/.env.installing',$base.'/.env'))throw new \RuntimeException('Cannot publish pending environment');
            }
            if($resume)$this->validateEnvironment($base.'/.env',$d,$resume['environment_sha256']??null);
            if(!$resume){$key='base64:'.base64_encode(random_bytes(32));$catalog=sodium_crypto_sign_secretkey(sodium_crypto_sign_keypair());$values=['APP_NAME'=>'PuzzleQuest','APP_ENV'=>'production','APP_KEY'=>$key,'APP_DEBUG'=>'false','APP_URL'=>rtrim($d['url'],'/'),'APP_LOCALE'=>'ar','APP_FALLBACK_LOCALE'=>'en','ENFORCE_HTTPS'=>'true','LOG_CHANNEL'=>'single','LOG_LEVEL'=>'warning','DB_CONNECTION'=>'mysql','DB_HOST'=>$d['host'],'DB_PORT'=>(int)$d['port'],'DB_DATABASE'=>$d['database'],'DB_USERNAME'=>$d['username'],'DB_PASSWORD'=>$d['password'],'SESSION_DRIVER'=>'database','SESSION_ENCRYPT'=>'true','SESSION_SECURE_COOKIE'=>'true','SESSION_SAME_SITE'=>'strict','SESSION_LIFETIME'=>'60','CACHE_STORE'=>'database','QUEUE_CONNECTION'=>'database','FILESYSTEM_DISK'=>'local','MAIL_MAILER'=>'smtp','MAIL_HOST'=>'','MAIL_PORT'=>'587','MAIL_FROM_ADDRESS'=>'info@50sols.com','MAIL_FROM_NAME'=>'PuzzleQuest','GOOGLE_CLIENT_ID'=>'669275008728-h75erb2344tipd76enr2fahcd4h5frea.apps.googleusercontent.com','FIREBASE_PROJECT_ID'=>'puzzlequest50sols','ADMOB_REWARDED_UNITS'=>'','CATALOG_SIGNING_KEY'=>base64_encode($catalog),'LEGAL_APPROVED'=>'false','ACCOUNT_DELETION_ENABLED'=>'false'];
                $body=self::environment($values);
                // Without a published marker, database tables or .env, an old
                // staging file cannot have been used to bootstrap the application.
                if(file_exists($base.'/.env.installing')){
                    if($hasTables||is_dir($base.'/.env.installing')||!unlink($base.'/.env.installing'))throw new \RuntimeException('Pending environment requires review');
                }
                $this->writePrivate($base.'/.env.installing',$body);
                $this->publishPrivate($marker,json_encode(['fingerprint'=>$fingerprint,'environment_sha256'=>hash('sha256',$body),'started_at'=>gmdate('c')],JSON_THROW_ON_ERROR));
                if(!rename($base.'/.env.installing',$base.'/.env'))throw new \RuntimeException('Cannot publish installation environment');
            }
            if(is_file($base.'/bootstrap/cache/config.php'))unlink($base.'/bootstrap/cache/config.php');$app=require $base.'/bootstrap/app.php';$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();
            if(Artisan::call('migrate',['--force'=>true])!==0)throw new \RuntimeException('Migration failed; retry the same database');if(Artisan::call('db:seed',['--class'=>DatabaseSeeder::class,'--force'=>true])!==0)throw new \RuntimeException('Initial data seed failed; retry the same database');
            DB::transaction(function()use($d){if(!DB::table('admins')->where('role','owner')->exists())DB::table('admins')->insert(['name'=>'Owner','email'=>strtolower($d['admin_email']),'password'=>Hash::make($d['admin_password']),'role'=>'owner','created_at'=>now(),'updated_at'=>now()]);});
            DB::select('SELECT 1');
            if(!DB::table('admins')->where('role','owner')->exists()||!DB::table('worlds')->exists()||!DB::table('levels')->exists())throw new \RuntimeException('Initial health check failed');
            if(Artisan::call('view:cache')!==0)throw new \RuntimeException('View cache failed');
            $version=(string)config('puzzlequest.version');if(file_put_contents($base.'/VERSION',$version,LOCK_EX)!==strlen($version))throw new \RuntimeException('Cannot record installed version');
            $lockBody=gmdate('c');$lockPath=$base.'/storage/installed.lock';
            $this->publishPrivate($lockPath,$lockBody);
            if(is_file($base.'/storage/app/private/install.key'))unlink($base.'/storage/app/private/install.key');if(is_file($marker))unlink($marker);
        }finally{flock($lock,LOCK_UN);fclose($lock);}
    }
}
