<?php
namespace App\Services;

use App\Support\Json;
use Illuminate\Support\Facades\{DB,File,Storage};
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** Strict identity-pinned create-or-update. Never overwrite player data or live puzzle assets. */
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
    /**
     * The ZIP must validate against its own declared position and metadata
     * first. For an already-existing world, its database position is canonical.
     * Rebind STAGED level.json/ZIP metadata only; never mutate uploaded bytes,
     * live revisions, other worlds or existing stage IDs.
     */
    private function normalizeExistingPosition(array $p): array {
        $world=DB::table('worlds')->where('id',$p['world']['id'])->first();
        $requested=$p['world']['position'];
        $effective=$world?(int)$world->position:$requested;
        $p['world']['requested_position']=$requested;
        $p['world']['position']=$effective;
        $p['position_reconciled']=$world!==null && $requested!==$effective;
        if(!$p['position_reconciled'])return $p;

        foreach($p['levels'] as &$level){
            $stored=DB::table('levels')->where('id',$level['id'])->first();
            $code=$stored && $stored->world_id===$p['world']['id']
                ?$stored->display_code:($effective.'-'.$level['position']);
            $level['display_code']=$code;
            foreach($level['puzzles'] as &$part){
                if($part['meta']['display_code']===$code)continue;
                $part['meta']['display_code']=$code;
                $meta=Json::encode($part['meta']);
                // First record original ZIP hash; original extracted inner ZIP is
                // only repacked as a new temporary file under safe staging.
                $normalized=$part['dir'].'.normalized.zip';
                if(!copy($part['full'],$normalized))
                    $this->invalid('تعذر تجهيز الحزمة للترتيب الفعلي للعالم.');
                $zip=new \ZipArchive();
                if($zip->open($normalized)!==true)
                    $this->invalid('تعذر قراءة ZIP المؤقتة لتكييف ترتيب المرحلة.');
                if(!$zip->addFromString('level.json',$meta) || !$zip->close())
                    $this->invalid('تعذر تكييف بيانات المرحلة في ZIP المؤقتة.');
                if(file_put_contents($part['dir'].'/level.json',$meta,LOCK_EX)!==strlen($meta))
                    $this->invalid('تعذر تثبيت بيانات المرحلة المؤقتة.');
                $part['full']=$normalized;
            }
            unset($part);
        }
        unset($level);
        $p['puzzles']=[];
        foreach($p['levels'] as $level)
            foreach($level['puzzles'] as $part)$p['puzzles'][]=$part;
        return $p;
    }
    private function withArchive(string $archive,callable $callback): mixed {
        $stage=Storage::disk('local')->path('world-bulk-staging/'.Str::uuid());
        try{
            $entries=$this->zip->extract($archive,$stage,250,629145600);
            $p=$this->normalizeExistingPosition($this->read($stage,$entries));
            return $callback($p,hash_file('sha256',$archive));
        }finally{if(is_dir($stage))File::deleteDirectory($stage);}
    }
    public function preview(string $archive): array {
        return $this->withArchive($archive,function(array $p,string $sha){
            $world=$this->existingWorld($p['world'],$p['levels']);
            $existing=0;
            foreach($p['levels'] as $l)
                if(DB::table('levels')->where('id',$l['id'])->exists())$existing++;
            return [
                'sha256'=>$sha,'world'=>['id'=>$p['world']['id'],
                    'title'=>$p['world']['title'],'position'=>$p['world']['position']],
                'existing_world'=>$world!==null,'existing_levels'=>$existing,
                'requested_world_position'=>$p['world']['requested_position'],
                'effective_world_position'=>$p['world']['position'],
                'position_reconciled'=>$p['position_reconciled'],
                'new_levels'=>count($p['levels'])-$existing,
                'levels'=>array_map(fn($l)=>['id'=>$l['id'],'title'=>$l['title'],
                    'display_code'=>$l['display_code'],'image'=>$l['image_path'],
                    'piece_counts'=>array_column($l['puzzles'],'piece_count')],$p['levels']),
                'images'=>array_map(fn($a)=>['path'=>$a['path'],'sha256'=>$a['sha256'],
                    'bytes'=>$a['bytes']],array_values($p['images'])),
                'notice'=>$world
                    ?($p['position_reconciled']
                        ?'تم التعرف على العالم باستخدام ID؛ ترتيب السيرفر هو المعتمد. تمت مواءمة أكواد البازل داخليًا مع الترتيب الحالي دون تعديل ZIP الأصلية. سيجري تحديث المراحل والملفات المعتمدة بعد QA.'
                        :'العالم موجود: سيتم تحديث المراحل المطابقة وإضافة الناقصة دون حذف القديمة. النسخ المنشورة تظل محفوظة. فحص هندسة القطع الكامل يتم قبل الاستيراد.')
                    :'عالم جديد: فحص SHA والهوية ناجح. فحص هندسة القطع الكامل يتم قبل الاستيراد.',
            ];
        });
    }

    /**
     * Match solely by canonical world ID; server ordering wins for existing
     * worlds. A collision with a different world/level is never an upsert.
     * Uploaded stages are additive;
     * stages not present in the ZIP are deliberately left unchanged.
     */
    private function existingWorld(array $w,array $levels): ?object {
        $world=DB::table('worlds')->where('id',$w['id'])->first();
        if($world && (int)$world->position !== $w['position'])
            $this->invalid('تعارض داخل العالم: ترتيب المعاينة غير متطابق مع ترتيب السيرفر.');
        if(!$world && DB::table('worlds')->where('position',$w['position'])->where('id','!=',$w['id'])->exists())
            $this->invalid('ترتيب العالم مستخدم من عالم آخر. لا يمكن الكتابة فوقه.');
        foreach($levels as $l){
            $level=DB::table('levels')->where('id',$l['id'])
                ->orWhere('display_code',$l['display_code'])->first();
            if(!$level)continue;
            if(!$world || $level->id!==$l['id'] || $level->world_id!==$w['id'] ||
                $level->display_code!==$l['display_code'] ||
                (int)$level->position!==$l['position'] ||
                $level->previous_level_id!==$l['previous_level_id'])
                $this->invalid('تعارض هوية مرحلة منشورة أو ترتيبها: '.$l['id'].'. يجب الحفاظ على ID والكود وربط المراحل.');
        }
        return $world;
    }
    private function art(array $data,int $actor,bool $replacePendingDraft=false): array {
        $old=DB::table('studio_documents')->where('kind',$data['kind'])
            ->where('slug',$data['slug'])->lockForUpdate()->first();
        if(!$old)return $this->docs->create($data,$actor);
        if($old->world_id!==($data['world_id']??null) || $old->state==='retired')
            $this->invalid('تعذر تعديل صورة مرتبطة بعالم آخر أو مستند متقاعد.');
        // A draft from this exact ZIP can be published on the next request.
        // Do NOT overwrite unrelated drafts edited by another administrator.
        $snapshot=$this->docs->serialize($old);
        if($old->state==='published' && $snapshot['has_pending_changes']){
            // Existing-world owner approved an explicit ZIP update; this may
            // replace only an unpublished draft, never its live snapshot.
            // Draft versions remain traceable via Studio revision counters.
            if($replacePendingDraft)
                return $this->docs->edit($old->id,$data,(int)$old->draft_revision);
            if($snapshot['title']!==$data['title'] || $snapshot['position']!==$data['position'])
                $this->invalid('هناك تعديل غير منشور على الصور. راجعه قبل استيراد ZIP آخر.');
            $draft=$snapshot['draft_payload'];
            foreach($data['payload'] as $key=>$newAssetId){
                $oldId=$draft[$key]??null;
                $oldHash=$oldId?DB::table('studio_media')->where('id',$oldId)->value('sha256'):null;
                $newHash=DB::table('studio_media')->where('id',$newAssetId)->value('sha256');
                if(!$oldHash || !$newHash || !hash_equals($oldHash,$newHash))
                    $this->invalid('هناك صورة مسودة مختلفة في الإدارة. راجعها قبل استيراد ملف جديد.');
            }
            return $snapshot; // Exact same requested art, no conflicting edit.
        }
        return $this->docs->edit($old->id,$data,(int)$old->draft_revision);
    }
    private function existingRevision(array $part,string $levelId,string $revision): ?array {
        $row=DB::table('content_revisions')->where('level_id',$levelId)
            ->where('revision',$revision)->first();
        if(!$row)return null;
        if(!in_array($row->state,['ready','published'],true))
            $this->invalid('الإصدار الموجود ليس جاهزًا للتحديث.');
        $payload=Json::read($row->payload);
        $prefix='content/'.$levelId.'/'.$revision;
        if(($payload['asset_prefix']??null)!==$prefix ||
            ($payload['piece_count']??null)!==$part['piece_count'])
            $this->invalid('تعارض نسخة البازل مع الإصدار المخزن: '.$levelId);
        foreach(($payload['hashes']??[]) as $name=>$hash){
            $source=$part['dir'].'/'.$name;
            $live=public_path($prefix.'/'.$name);
            if(!is_file($source)||!is_file($live) ||
                !hash_equals($hash,hash_file('sha256',$source)) ||
                !hash_equals($hash,hash_file('sha256',$live)))
                $this->invalid('النسخة موجودة بمحتوى مختلف أو متضرر: '.$levelId);
        }
        if(empty($payload['hashes']))$this->invalid('بصمات الإصدار الموجود مفقودة.');
        return ['id'=>$row->id,'level_id'=>$levelId,'state'=>$row->state];
    }
    private function saveImage(array $image,int $actor,array &$created): string {
        $bitmap=@imagecreatefromstring(file_get_contents($image['full']));
        if(!$bitmap)$this->invalid('الصورة تالفة.');
        imagealphablending($bitmap,false);imagesavealpha($bitmap,true);
        $width=imagesx($bitmap);$height=imagesy($bitmap);
        ob_start();$ok=imagepng($bitmap,null,6);$bytes=ob_get_clean();imagedestroy($bitmap);
        if(!$ok||!is_string($bytes)||strlen($bytes)>16777216)$this->invalid('تعذر معالجة الصورة.');
        $digest=hash('sha256',$bytes);
        $match=DB::table('studio_media')->where('sha256',$digest)
            ->where('width',$width)->where('height',$height)->first();
        if($match && preg_match('~^studio-media/[0-9a-f-]{36}\\.png$~D',$match->relative_path)
            &&is_file(public_path($match->relative_path)) &&
            hash_equals($digest,hash_file('sha256',public_path($match->relative_path))))
            return $match->id; // Idempotent asset reuse, never overwrite live media.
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
    public function import(string $archive,string $expectedSha,int $actor,bool $publish=false,bool $allowUpdate=false): array {
        return $this->withArchive($archive,function(array $p,string $actual)use($expectedSha,$actor,$publish,$allowUpdate){
            if(!hash_equals($expectedSha,$actual))$this->invalid('تغيّر ZIP بعد المعاينة.');
            $w=$p['world'];$created=[];
            try{
                return DB::transaction(function()use($p,$w,$actor,$publish,$allowUpdate,&$created){
                    $existing=$this->existingWorld($w,$p['levels']);
                    if($existing && !$allowUpdate)
                        $this->invalid('العالم موجود بالفعل. وافق صراحة على تحديث العالم قبل استيراد المراحل.');
                    if(!$existing)
                        DB::table('worlds')->insert(['id'=>$w['id'],'title'=>Json::encode($w['title']),
                            'position'=>$w['position'],'published'=>false,
                            'created_at'=>now(),'updated_at'=>now()]);
                    foreach($p['levels'] as $l){
                        if(DB::table('levels')->where('id',$l['id'])->exists())continue;
                        DB::table('levels')->insert(['id'=>$l['id'],'world_id'=>$w['id'],
                            'display_code'=>$l['display_code'],'position'=>$l['position'],
                            'previous_level_id'=>$l['previous_level_id'],'title'=>Json::encode($l['title']),
                            'published'=>false,'created_at'=>now(),'updated_at'=>now()]);
                    }
                    // All geometry and actual pixels validated before any persistent asset write.
                    foreach($p['puzzles'] as $a)
                        $this->content->validate($a['dir'],$a['meta'],$a['manifest']);
                    $media=[];
                    foreach($p['images'] as $a)$media[$a['path']]=$this->saveImage($a,$actor,$created);
                    $worldArt=$this->art(['kind'=>'world_art','slug'=>'world_'.$w['id'],
                        'world_id'=>$w['id'],'title'=>$w['title'],'position'=>$w['position'],
                        'payload'=>['cover_asset_id'=>$media[$w['cover_path']],
                            'background_asset_id'=>$media[$w['background_path']]]],$actor,$allowUpdate);
                    $revisions=[];$levelArt=[];$active=[];
                    foreach($p['levels'] as $l){
                        $levelArt[]=$this->art(['kind'=>'level_art',
                            'slug'=>'stage_image_'.substr(hash('sha256',$l['id']),0,32),
                            'world_id'=>$w['id'],'title'=>$l['title'],'position'=>$l['position'],
                            'payload'=>['level_id'=>$l['id'],
                                'image_asset_id'=>$media[$l['image_path']]]],$actor,$allowUpdate);
                        foreach($l['puzzles'] as $a){
                            $rev=hash_file('sha256',$a['dir'].'/manifest.json').'-'.
                                substr(hash_file('sha256',$a['dir'].'/level.json'),0,12);
                            $dest=public_path('content/'.$l['id'].'/'.$rev);
                            $result=$this->existingRevision($a,$l['id'],$rev);
                            if(!$result){
                                if(is_dir($dest))$this->invalid('ملفات إصدار بلا سجل قاعدة بيانات: '.$l['id']);
                                $created[]=['dir',$dest];
                                $result=$this->content->import($a['full']);
                            }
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
                        foreach($active as $revId){
                            $revision=DB::table('content_revisions')->where('id',$revId)->first();
                            if($revision->state==='ready')$this->content->publish($revId,true);
                            elseif($revision->state!=='published' ||
                                DB::table('levels')->where('id',$revision->level_id)
                                    ->value('active_revision_id')!==$revId)
                                $this->invalid('الإصدار المنشور قديم ولا يمكن إعادة تفعيله تلقائيًا.');
                        }
                        foreach($levelArt as $doc)$this->docs->publish($doc['id'],$actor,(int)$doc['draft_revision']);
                        $this->docs->publish($worldArt['id'],$actor,(int)$worldArt['draft_revision']);
                        DB::table('worlds')->where('id',$w['id'])
                            ->update(['title'=>Json::encode($w['title']),'published'=>true,'updated_at'=>now()]);
                        foreach($p['levels'] as $l)
                            DB::table('levels')->where('id',$l['id'])
                                ->update(['title'=>Json::encode($l['title']),'updated_at'=>now()]);
                        foreach($revisions as &$rev)
                            if($active[$rev['level_id']]===$rev['revision_id'])$rev['state']='published';
                        unset($rev);
                    }
                    $this->settings->audit($actor,$existing?($publish?'visual.world_bulk_update_publish':'visual.world_bulk_update_draft'):($publish?'visual.world_bulk_publish':'visual.world_bulk_import'),$w['id'],
                        ['levels'=>count($p['levels']),'revisions'=>count($revisions),'published'=>$publish,'updated_existing'=>$existing!==null]);
                    return ['world_id'=>$w['id'],'levels'=>count($p['levels']),
                        'revisions'=>$revisions,'published'=>$publish,
                        'effective_world_position'=>$w['position'],
                        'position_reconciled'=>$p['position_reconciled'],
                        'updated_existing'=>$existing!==null,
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
