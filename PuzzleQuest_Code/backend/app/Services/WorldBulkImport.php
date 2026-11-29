<?php
namespace App\Services;

use App\Support\Json;
use Illuminate\Support\Facades\{DB,File,Storage};
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** Import only a new world and its unpublished, checksum-pinned drafts. */
final class WorldBulkImport {
    public function __construct(private SafeZip $zip,private Content $content,
        private StudioDocuments $docs,private Settings $settings) {}

    private function invalid(string $reason): never {
        throw ValidationException::withMessages(['bundle'=>$reason]);
    }
    private function id(mixed $value,int $max=100): string {
        if(!is_string($value)||strlen($value)>$max||!preg_match('/^[a-z0-9_]{3,100}$/D',$value))
            $this->invalid('معرّف العالم أو المرحلة غير صالح.');
        return $value;
    }
    private function title(mixed $value): array {
        if(!is_array($value))$this->invalid('كل اسم يحتاج ar و en.');
        foreach(['ar','en'] as $lang)
            if(!is_string($value[$lang]??null)||mb_strlen(trim($value[$lang]))<2||
                mb_strlen($value[$lang])>120)$this->invalid('أدخل اسمًا عربيًا وإنجليزيًا صالحًا.');
        return ['ar'=>trim($value['ar']),'en'=>trim($value['en'])];
    }
    private function asset(string $root,mixed $ref,string $folder): array {
        if(!is_array($ref)||!is_string($ref['path']??null))$this->invalid('مرجع صورة/حزمة مفقود.');
        $path=$ref['path'];$this->zip->path($path);
        $regex=$folder==='images'
            ? '~^images/[a-zA-Z0-9_/-]+\.(png|jpg|jpeg|webp)$~D'
            : '~^puzzles/[a-zA-Z0-9_/-]+\.zip$~D';
        if(!preg_match($regex,$path))$this->invalid('اسم ملف غير آمن: '.$path);
        $full=$root.'/'.$path;$bytes=is_file($full)&&!is_link($full)?filesize($full):0;
        if(!$bytes||$bytes>($folder==='images'?8388608:134217728))
            $this->invalid('ملف مفقود أو حجمه كبير: '.$path);
        $sha=hash_file('sha256',$full);$pin=$ref['sha256']??null;
        if($pin!==null&&(!is_string($pin)||!preg_match('/^[a-f0-9]{64}$/D',$pin)||
            !hash_equals($pin,$sha)))$this->invalid('SHA-256 مختلف: '.$path);
        if($folder==='images'){
            $info=@getimagesize($full);
            if(!$info||!in_array($info['mime'],['image/png','image/jpeg','image/webp'],true)||
                $info[0]<16||$info[1]<16||$info[0]*$info[1]>12000000||
                !function_exists('imagecreatefromstring'))$this->invalid('صورة غير صالحة: '.$path);
            $bitmap=@imagecreatefromstring(file_get_contents($full));
            if(!$bitmap)$this->invalid('تعذر فك الصورة: '.$path);
            imagedestroy($bitmap);
        }
        return ['path'=>$path,'full'=>$full,'sha256'=>$sha,'bytes'=>$bytes];
    }
    private function read(string $root,array $entries): array {
        $raw=@file_get_contents($root.'/world.json');
        if(!is_string($raw)||strlen($raw)<10||strlen($raw)>262144)
            $this->invalid('ملف world.json مطلوب وبحد أقصى 256KB.');
        try{$data=json_decode($raw,true,512,JSON_THROW_ON_ERROR);}
        catch(\JsonException $e){$this->invalid('JSON غير صالح.');}
        if(!is_array($data)||($data['schema_version']??null)!=='puzzlequest.world_bulk.v1'||
            !is_array($data['world']??null)||!is_array($data['levels']??null)||
            !array_is_list($data['levels'])||count($data['levels'])<1||count($data['levels'])>40)
            $this->invalid('نسخة القالب أو عدد المراحل غير مدعوم (1–40).');
        $w=$data['world'];$w['id']=$this->id($w['id']??null,70);$w['title']=$this->title($w['title']??null);
        if(!is_int($w['position']??null)||$w['position']<1||$w['position']>10000)
            $this->invalid('ترتيب العالم يجب أن يكون عددًا صحيحًا.');
        $images=[];$allowed=['world.json'=>true];$puzzles=[];$levels=[];$ids=[];$last=null;
        $register=function(mixed $value)use($root,&$images,&$allowed): string {
            $a=$this->asset($root,$value,'images');
            $allowed[$a['path']]=true;$images[$a['path']]=$a;return $a['path'];
        };
        $w['cover_path']=$register($w['cover']??null);
        $w['background_path']=$register($w['background']??null);
        if($w['cover_path']===$w['background_path'])$this->invalid('الغلاف والخلفية صورتان مختلفتان.');
        $index=0;
        foreach($data['levels'] as $n=>$l){
            if(!is_array($l))$this->invalid('مرحلة غير صالحة.');
            $id=$this->id($l['id']??null);$position=$n+1;
            if(isset($ids[$id]))$this->invalid('معرف مرحلة مكرر: '.$id);
            $ids[$id]=true;
            $code=(string)$w['position'].'-'.$position;
            if(($l['position']??null)!==$position||($l['display_code']??null)!==$code)
                $this->invalid('المراحل يجب أن تكون 1..N وكودها world-position.');
            $title=$this->title($l['title']??null);$image=$register($l['image']??null);
            if(!is_array($l['puzzles']??null)||!array_is_list($l['puzzles'])||
                count($l['puzzles'])<1||count($l['puzzles'])>4)
                $this->invalid('كل مرحلة تحتاج 1–4 حزم بازل صحيحة.');
            $counts=[];$parts=[];
            foreach($l['puzzles'] as $ref){
                $count=$ref['piece_count']??null;
                if(!in_array($count,[16,36,64,100],true)||isset($counts[$count]))
                    $this->invalid('عدد قطع مكرر أو غير صالح.');
                $counts[$count]=true;$a=$this->asset($root,$ref,'puzzles');
                if(isset($allowed[$a['path']]))$this->invalid('ملف بازل مستخدم مرتين.');
                $allowed[$a['path']]=true;
                $dir=$root.'/_checked/'.str_pad((string)++$index,4,'0',STR_PAD_LEFT);
                $this->zip->extract($a['full'],$dir,1500,134217728);
                if(!is_file($dir.'/level.json')||!is_file($dir.'/manifest.json'))
                    $this->invalid('level.json أو manifest.json مفقود: '.$a['path']);
                try{
                    $meta=Json::read(file_get_contents($dir.'/level.json'));
                    $manifest=Json::read(file_get_contents($dir.'/manifest.json'));
                }catch(\Throwable $e){$this->invalid('ملف بيانات بازل غير صالح.');}
                if(($meta['level_id']??null)!==$id||($meta['world_id']??null)!==$w['id']||
                    ($meta['display_code']??null)!==$code||($meta['position']??null)!==$position||
                    ($meta['title']??null)!==$title||($meta['previous_level_id']??null)!==$last||
                    ($meta['piece_count']??null)!==$count||
                    ($manifest['schema_version']??null)!=='1.0.0'||
                    ($manifest['level_id']??null)!==$id||
                    ($manifest['difficulty_piece_count']??null)!==$count)
                    $this->invalid('هوية البازل لا تطابق المرحلة: '.$a['path']);
                $a['dir']=$dir;$a['meta']=$meta;$a['manifest']=$manifest;$a['piece_count']=$count;
                $parts[]=$a;$puzzles[]=$a;
            }
            $levels[]=['id'=>$id,'position'=>$position,'display_code'=>$code,
                'title'=>$title,'image_path'=>$image,'previous_level_id'=>$last,'puzzles'=>$parts];
            $last=$id;
        }
        foreach($entries as $name)
            if(!str_ends_with($name,'/')&&!isset($allowed[$name]))
                $this->invalid('ملف غير مستخدم/مجهول في ZIP: '.$name);
        return ['world'=>$w,'levels'=>$levels,'images'=>$images,'puzzles'=>$puzzles];
    }
    private function withArchive(string $archive,callable $callback): mixed {
        $stage=Storage::disk('local')->path('world-bulk-staging/'.Str::uuid());
        try{
            $entries=$this->zip->extract($archive,$stage,250,629145600);
            return $callback($this->read($stage,$entries),hash_file('sha256',$archive));
        }finally{if(is_dir($stage))File::deleteDirectory($stage);}
    }
    public function preview(string $archive): array {
        return $this->withArchive($archive,fn(array $p,string $sha)=>[
            'sha256'=>$sha,'world'=>['id'=>$p['world']['id'],
                'title'=>$p['world']['title'],'position'=>$p['world']['position']],
            'levels'=>array_map(fn($l)=>['id'=>$l['id'],'title'=>$l['title'],
                'display_code'=>$l['display_code'],'image'=>$l['image_path'],
                'piece_counts'=>array_column($l['puzzles'],'piece_count')],$p['levels']),
            'images'=>array_map(fn($a)=>['path'=>$a['path'],'sha256'=>$a['sha256'],
                'bytes'=>$a['bytes']],array_values($p['images'])),
            'notice'=>'فحص الحزمة والـSHA والهوية ناجح. فحص هندسة القطع الكامل يتم قبل الاستيراد. لا نشر تلقائي.',
        ]);
    }
    private function saveImage(array $image,int $actor,array &$created): string {
        $bitmap=@imagecreatefromstring(file_get_contents($image['full']));
        if(!$bitmap)$this->invalid('الصورة تالفة.');
        imagealphablending($bitmap,false);imagesavealpha($bitmap,true);
        $width=imagesx($bitmap);$height=imagesy($bitmap);
        ob_start();$ok=imagepng($bitmap,null,6);$bytes=ob_get_clean();imagedestroy($bitmap);
        if(!$ok||!is_string($bytes)||strlen($bytes)>16777216)$this->invalid('تعذر معالجة الصورة.');
        $folder=public_path('studio-media');
        if(!is_dir($folder)&&!mkdir($folder,0755,true)&&!is_dir($folder))
            $this->invalid('مكتبة الصور غير قابلة للكتابة.');
        $id=(string)Str::uuid();$path=$folder.'/'.$id.'.png';
        if(file_put_contents($path,$bytes,LOCK_EX)!==strlen($bytes))$this->invalid('تعذر حفظ صورة.');
        $created[]=['file',$path];chmod($path,0644);
        DB::table('studio_media')->insert(['id'=>$id,'relative_path'=>'studio-media/'.$id.'.png',
            'mime'=>'image/png','width'=>$width,'height'=>$height,'bytes'=>strlen($bytes),
            'sha256'=>hash('sha256',$bytes),'created_by'=>$actor,'created_at'=>now()]);
        return $id;
    }
    public function import(string $archive,string $expectedSha,int $actor,bool $publish=false): array {
        return $this->withArchive($archive,function(array $p,string $actual)use($expectedSha,$actor,$publish){
            if(!hash_equals($expectedSha,$actual))$this->invalid('تغيّر ZIP بعد المعاينة.');
            $w=$p['world'];$created=[];
            try{
                return DB::transaction(function()use($p,$w,$actor,$publish,&$created){
                    if(DB::table('worlds')->where('id',$w['id'])
                        ->orWhere('position',$w['position'])->exists())
                        $this->invalid('هذا العالم أو ترتيبه مستخدم بالفعل. أنشئ عالمًا جديدًا فقط.');
                    foreach($p['levels'] as $l)
                        if(DB::table('levels')->where('id',$l['id'])
                            ->orWhere('display_code',$l['display_code'])->exists())
                            $this->invalid('معرّف/كود مرحلة مستخدم: '.$l['id']);
                    DB::table('worlds')->insert(['id'=>$w['id'],'title'=>Json::encode($w['title']),
                        'position'=>$w['position'],'published'=>false,
                        'created_at'=>now(),'updated_at'=>now()]);
                    foreach($p['levels'] as $l)
                        DB::table('levels')->insert(['id'=>$l['id'],'world_id'=>$w['id'],
                            'display_code'=>$l['display_code'],'position'=>$l['position'],
                            'previous_level_id'=>$l['previous_level_id'],'title'=>Json::encode($l['title']),
                            'published'=>false,'created_at'=>now(),'updated_at'=>now()]);
                    // All geometry and actual pixels validated before any persistent asset write.
                    foreach($p['puzzles'] as $a)
                        $this->content->validate($a['dir'],$a['meta'],$a['manifest']);
                    $media=[];
                    foreach($p['images'] as $a)$media[$a['path']]=$this->saveImage($a,$actor,$created);
                    $worldArt=$this->docs->create(['kind'=>'world_art','slug'=>'world_'.$w['id'],
                        'world_id'=>$w['id'],'title'=>$w['title'],'position'=>$w['position'],
                        'payload'=>['cover_asset_id'=>$media[$w['cover_path']],
                            'background_asset_id'=>$media[$w['background_path']]]],$actor);
                    $revisions=[];$levelArt=[];$active=[];
                    foreach($p['levels'] as $l){
                        $levelArt[]=$this->docs->create(['kind'=>'level_art',
                            'slug'=>'stage_image_'.substr(hash('sha256',$l['id']),0,32),
                            'world_id'=>$w['id'],'title'=>$l['title'],'position'=>$l['position'],
                            'payload'=>['level_id'=>$l['id'],
                                'image_asset_id'=>$media[$l['image_path']]]],$actor);
                        foreach($l['puzzles'] as $a){
                            $rev=hash_file('sha256',$a['dir'].'/manifest.json').'-'.
                                substr(hash_file('sha256',$a['dir'].'/level.json'),0,12);
                            $dest=public_path('content/'.$l['id'].'/'.$rev);
                            if(is_dir($dest))$this->invalid('تعارض مع إصدار محفوظ.');
                            $created[]=['dir',$dest];
                            $result=$this->content->import($a['full']);
                            $revisions[]=['level_id'=>$l['id'],'piece_count'=>$a['piece_count'],
                                'revision_id'=>$result['id'],'state'=>$result['state']];
                            if(!isset($active[$l['id']]))$active[$l['id']]=$result['id'];
                        }
                    }
                    if($publish){
                        // Every nested image, piece, mask and SHA was verified already.
                        // Owner consent + real-device QA attestation + recent reauth
                        // are required by the authenticated controller.
                        // A single DB transaction prevents partially visible worlds.
                        foreach($active as $revId)$this->content->publish($revId,true);
                        foreach($levelArt as $doc)$this->docs->publish($doc['id'],$actor,(int)$doc['draft_revision']);
                        $this->docs->publish($worldArt['id'],$actor,(int)$worldArt['draft_revision']);
                        DB::table('worlds')->where('id',$w['id'])
                            ->update(['published'=>true,'updated_at'=>now()]);
                        foreach($revisions as &$rev)
                            if($active[$rev['level_id']]===$rev['revision_id'])$rev['state']='published';
                        unset($rev);
                    }
                    $this->settings->audit($actor,$publish?'visual.world_bulk_publish':'visual.world_bulk_import',$w['id'],
                        ['levels'=>count($p['levels']),'revisions'=>count($revisions),'published'=>$publish]);
                    return ['world_id'=>$w['id'],'levels'=>count($p['levels']),
                        'revisions'=>$revisions,'published'=>$publish,
                        'url'=>'/admin/visual-studio?tab=worlds&world='.$w['id'].'#worlds'];
                });
            }catch(\Throwable $e){
                // Transaction rolled back. Only remove paths allocated to THIS request.
                foreach(array_reverse($created) as [$type,$path]){
                    if($type==='file'&&is_file($path))@unlink($path);
                    if($type==='dir'&&is_dir($path))File::deleteDirectory($path);
                }
                throw $e;
            }
        });
    }
}
