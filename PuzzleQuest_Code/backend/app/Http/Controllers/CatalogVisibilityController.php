<?php
namespace App\Http\Controllers;

use App\Services\{Game,Settings,Updates};
use App\Support\Json;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Pagination\LengthAwarePaginator;

/** Read-only comparison with the actual mobile catalog projection. */
final class CatalogVisibilityController extends Controller {
    public function index(Request $r) {
        $admin=$r->attributes->get('admin');
        abort_unless(in_array($admin->role,['owner','content'],true),403);
        $d=$r->validate([
            'player'=>'nullable|integer|exists:users,id',
            'world'=>'nullable|string|max:100',
            'category'=>'nullable|string|max:36',
            'status'=>'nullable|in:included,hidden,missing_from_catalog,missing_revision,invalid_revision,revision_mismatch,unknown,locked',
            'q'=>'nullable|string|max:100',
            'issues'=>'nullable|boolean',
            'verify'=>'nullable|string|max:100',
            'lang'=>'nullable|in:ar,en',
            'page'=>'nullable|integer|min:1',
        ]);
        $uid=isset($d['player'])?(int)$d['player']:null;
        abort_unless($uid===null||$admin->role==='owner',403);
        $deep=$d['verify']??null;
        if($uid!==null||$deep!==null)app(Settings::class)->audit(
            $admin->id,'catalog.visibility.check',$deep,
            ['player_id'=>$uid,'deep'=>$deep!==null]);
        $worlds=DB::table('worlds')->orderBy('position')->get();
        $levels=DB::table('levels')->orderBy('world_id')->orderBy('position')->get();
        $revisions=DB::table('content_revisions')->whereIn('id',
            $levels->pluck('active_revision_id')->filter()->unique()->values()->all())
            ->get()->keyBy('id');
        $catalog=null;$hash=null;$stableHash=null;$error=false;
        try{
            $envelope=app(Game::class)->catalog($uid);
            $catalog=$envelope['catalog'];
            $hash=$envelope['sha256'];
            $stable=$catalog;unset($stable['generated_at']);
            $stableHash=hash('sha256',Json::encode($stable));
        }catch(\Throwable $e){
            // An inaccessible catalog is unknown, not a proof of unpublication.
            $error=true;
        }
        $apiWorlds=collect($catalog['worlds']??[])->keyBy('id');
        $apiLevels=collect($catalog['levels']??[])->keyBy('id');
        $worldById=$worlds->keyBy('id');
        $rows=[];
        foreach($levels as $level){
            $world=$worldById->get($level->world_id);
            $rev=$revisions->get($level->active_revision_id);
            $sent=$apiLevels->get($level->id);
            $expected=(bool)$world?->published&&(bool)$level->published;
            $reason=match(true){
                !$world=>'world_missing',
                !$expected=>'hidden',
                !$rev=>'missing_revision',
                $rev->level_id!==$level->id||$rev->state!=='published'=>'invalid_revision',
                $error=>'unknown',
                !$sent=>'missing_from_catalog',
                ($sent['revision_id']??null)!==$rev->id=>'revision_mismatch',
                default=>'included',
            };
            $assets='not_checked';
            if($deep===$level->id&&$rev&&$rev->level_id===$level->id&&$rev->state==='published'){
                $assets=$this->verify($rev);
                if($assets!=='verified'&&$expected)$reason='asset_'.$assets;
            }
            $title=Json::read($level->title);
            $rows[]=[
                'id'=>$level->id,'world'=>$level->world_id,'category'=>$world?->category_id,'title'=>$title,
                'position'=>$level->position,'code'=>$level->display_code,
                'published'=>(bool)$level->published,'expected'=>$expected,
                'returned'=>$error?null:(bool)$sent,
                'unlocked'=>$uid===null||!$sent?null:(bool)($sent['unlocked']??false),
                'revision'=>$rev?->revision,'revision_id'=>$rev?->id,
                'published_at'=>$rev?->published_at,'reason'=>$reason,'assets'=>$assets,
            ];
        }
        $summary=[];
        foreach($worlds as $world){
            $all=collect($rows)->where('world',$world->id);
            $summary[]=[
                'id'=>$world->id,'title'=>Json::read($world->title),'category'=>$world->category_id,
                'first_level'=>$apiWorlds->get($world->id)['first_level']['display_code']??null,
                'published'=>(bool)$world->published,
                'expected'=>$all->where('expected',true)->count(),
                'returned'=>$error?null:$all->where('returned',true)->count(),
                'visible'=>$error?null:(bool)($apiWorlds->get($world->id)['published']??false),
                'issues'=>$all->filter(fn($row)=>!in_array($row['reason'],['included','hidden'],true))->count(),
            ];
        }
        $all=collect($rows);
        $stats=[
            'worlds'=>$worlds->where('published',true)->count(),
            'published'=>$all->where('published',true)->count(),
            'expected'=>$all->where('expected',true)->count(),
            'returned'=>$error?null:$apiLevels->count(),
            'missing'=>$error?null:$all->where('expected',true)->where('returned',false)->count(),
            'issues'=>$all->filter(fn($row)=>!in_array($row['reason'],['included','hidden'],true))->count(),
            'locked'=>$uid===null||$error?null:$all->where('returned',true)->where('unlocked',false)->count(),
        ];
        $filtered=$all->filter(function($row)use($d){
            if(!empty($d['world'])&&$row['world']!==$d['world'])return false;
            if(!empty($d['category'])&&$row['category']!==$d['category'])return false;
            if(!empty($d['status'])&&($d['status']==='locked'?$row['unlocked']!==false:$row['reason']!==$d['status']))return false;
            if(!empty($d['issues'])&&in_array($row['reason'],['included','hidden'],true))return false;
            if(!empty($d['q'])&&!str_contains(mb_strtolower($row['id'].' '.$row['code'].' '.json_encode($row['title'],JSON_UNESCAPED_UNICODE)),mb_strtolower($d['q'])))return false;
            return true;
        })->values();
        $page=LengthAwarePaginator::resolveCurrentPage();
        $items=new LengthAwarePaginator($filtered->forPage($page,50)->values(),$filtered->count(),50,$page,[
            'path'=>$r->url(),'query'=>$r->except('page','verify'),
        ]);
        return response()->view('admin.catalog-visibility',[
            'stats'=>$stats,'summary'=>$summary,'items'=>$items,'admin'=>$admin,
            'filters'=>$d,'error'=>$error,'hash'=>$hash,'stableHash'=>$stableHash,'checkedAt'=>now(),
            'categories'=>DB::table('world_categories')->orderBy('position')->get(),
            'schema'=>$catalog['schema_version']??null,'version'=>app(Updates::class)->version(),
            'ar'=>($d['lang']??'ar')==='ar',
        ])->header('Cache-Control','private, no-store');
    }

    /** Deep-check one selected revision; never download or mutate content. */
    private function verify(object $rev): string {
        if(!preg_match('/^[a-z0-9_]{3,100}$/D',$rev->level_id)
            ||!preg_match('/^[a-f0-9-]{20,128}$/D',$rev->revision))return 'invalid_identity';
        $p=Json::read($rev->payload);
        $prefix="content/{$rev->level_id}/{$rev->revision}";
        if(($p['asset_prefix']??null)!==$prefix||!is_array($p['hashes']??null)||!$p['hashes'])return 'invalid_manifest';
        $manifest=$p['manifest']??[];
        $required=[$manifest['master_image_path']??'master.png','manifest.json'];
        foreach($manifest['pieces']??[] as $piece){
            $required[]=$piece['image_path']??'';
            $required[]=$piece['mask_path']??'';
        }
        if(count($manifest['pieces']??[])!==(int)($p['piece_count']??0))return 'invalid_manifest';
        foreach($required as $file)if(!is_string($file)||!isset($p['hashes'][$file]))return 'missing_manifest_entry';
        $root=realpath(public_path('content'));
        $dir=realpath(public_path($prefix));
        if(!$root||!$dir||!str_starts_with($dir,$root.DIRECTORY_SEPARATOR))return 'missing_directory';
        foreach($p['hashes'] as $file=>$digest){
            if(!is_string($file)||!preg_match('/^[A-Za-z0-9_.\/-]+$/D',$file)
                ||array_intersect(explode('/',$file),['','.','..'])
                ||!is_string($digest)||!preg_match('/^[a-f0-9]{64}$/D',$digest))return 'invalid_manifest';
            $path=$dir.DIRECTORY_SEPARATOR.$file;
            $actual=realpath($path);
            if(!$actual||!str_starts_with($actual,$dir.DIRECTORY_SEPARATOR)||!is_file($actual)||is_link($path))return 'missing_file';
            $hash=hash_file('sha256',$actual);
            if(!is_string($hash)||!hash_equals($digest,$hash))return 'checksum_mismatch';
        }
        return 'verified';
    }
}
