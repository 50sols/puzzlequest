<?php
// CI-only probe of an isolated installed package. No credentials or private output.
if(getenv('GITHUB_ACTIONS')!=='true')throw new RuntimeException('CI only');
[$script,$base,$action]=array_slice($argv,0,3);
if(!str_contains($base,'pq-package-ci-')||basename($base)!=='puzzlequest_app')throw new RuntimeException('Unsafe test location');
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
if($action==='inspect')$out=snapshot(isset($argv[3])?(int)$argv[3]:null);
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
