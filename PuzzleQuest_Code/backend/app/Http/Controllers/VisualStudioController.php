<?php
namespace App\Http\Controllers;

use App\Services\{Content,Settings,StudioDocuments,BundledArt,WorldDisplayOrder};
use App\Support\Json;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{DB,Cache};
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Session-authenticated, browser-first editor. The pre-existing StudioDocuments
 * service owns draft/publish semantics; this layer never rewrites a live snapshot.
 */
final class VisualStudioController extends Controller {
    public function __construct(
        private StudioDocuments $documents,
        private Settings $settings,
    ) {}

    private function actor(Request $request): object {
        $admin=$request->attributes->get('admin');
        abort_unless($admin && in_array($admin->role,['owner','content'],true),403);
        return $admin;
    }

    public function index(Request $request) {
        $this->actor($request);
        $order=app(WorldDisplayOrder::class);
        $worldRows=$order->sorted(DB::table('worlds')->orderBy('position')->get());
        $worldOrderRevision=$order->revision($order->publishedIds($worldRows));
        $canReorderWorlds=$this->actor($request)->role==='owner';
        $worlds=$worldRows->map(fn($w)=>[
            'id'=>$w->id,'title'=>Json::read($w->title),'position'=>(int)$w->position,
            'published'=>(bool)$w->published,
        ])->all();
        $levels=DB::table('levels')->orderBy('world_id')->orderBy('position')->limit(500)->get()
            ->map(fn($l)=>[
                'id'=>$l->id,'world_id'=>$l->world_id,'display_code'=>$l->display_code,
                'title'=>Json::read($l->title),'position'=>(int)$l->position,
                'previous_level_id'=>$l->previous_level_id,'published'=>(bool)$l->published,
                'active_revision_id'=>$l->active_revision_id,
            ])->all();
        $revisions=DB::table('content_revisions')->orderByDesc('created_at')->limit(150)
            ->get(['id','level_id','revision','state','published_at','payload'])
            ->map(function($rev){
                $payload=Json::read($rev->payload);
                return (object)[
                    'id'=>$rev->id,'level_id'=>$rev->level_id,'revision'=>$rev->revision,
                    'state'=>$rev->state,'published_at'=>$rev->published_at,
                    'piece_count'=>(int)($payload['piece_count']??0),
                ];
            })->all();
        $shopArt=$this->settings->get('shop_offer_art_draft',[]);
        $offers=config('puzzlequest.rules.store.offers',[]);
        $labels=$this->settings->get('visual_media_labels',[]);
        $media=DB::table('studio_media')->orderByDesc('created_at')->limit(500)
            ->get(['id','mime','width','height','sha256','bytes','created_at'])
            ->map(function($m)use($labels){
                $m->label_ar=$labels[$m->id]['ar']??'';
                $m->label_en=$labels[$m->id]['en']??'';
                return $m;
            })->all();
        foreach(app(BundledArt::class)->catalog() as $asset){
            $media[]=(object)[
                'id'=>$asset['id'],'mime'=>$asset['mime'],'width'=>0,'height'=>0,
                'bytes'=>$asset['bytes'],'sha256'=>$asset['sha256'],'available'=>$asset['available'],
                'source'=>'flutter_bundle','group'=>$asset['group'],
                'label_ar'=>$labels[$asset['id']]['ar']??basename($asset['path']),
                'label_en'=>$labels[$asset['id']]['en']??basename($asset['path']),
            ];
        }
        $documents=DB::table('studio_documents')->whereIn('kind',['world_art','level_art','village_scene','village_item'])
            ->orderBy('kind')->orderBy('position')->limit(500)->get()
            ->map(fn($d)=>$this->documents->serialize($d))->all();
        // Escape HTML-significant characters before embedding JSON in a
        // non-executable application/json script node (safe against </script>).
        $studioDataJson=json_encode([
            'worlds'=>$worlds,'levels'=>$levels,'revisions'=>$revisions,
            'media'=>$media,'documents'=>$documents,'shop_art'=>$shopArt,'shop_offers'=>$offers,
            'can_delete_revisions'=>$this->actor($request)->role==='owner',
            'can_reorder_worlds'=>$canReorderWorlds,
            'world_order_revision'=>$worldOrderRevision,
        ],JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT|
          JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
        return response()->view('admin.visual-studio',compact(
            'worlds','levels','revisions','media','documents','studioDataJson','shopArt','offers','canReorderWorlds',
        ))->header('Cache-Control','no-store');
    }

    private function validTitle(Request $r): array {
        return $r->validate([
            'title_ar'=>'required|string|min:2|max:120',
            'title_en'=>'required|string|min:2|max:120',
        ]);
    }

    /**
     * Read only the two small canonical ZIP metadata entries; the authoritative
     * SafeZip extraction and full image/geometry validation still happen on import.
     * This probe never writes a revision and cannot publish any player content.
     */
    private function archiveSummary(string $archive): array {
        $zip=new \ZipArchive();
        if($zip->open($archive)!==true){
            throw ValidationException::withMessages(['archive'=>'ملف ZIP غير صالح.']);
        }
        try{
            $json=[];
            foreach(['level.json','manifest.json'] as $name){
                $stat=$zip->statName($name);
                if(!$stat || $stat['size']<2 || $stat['size']>262144 ||
                    $stat['comp_size']>262144){
                    throw ValidationException::withMessages(['archive'=>'الحزمة تحتاج level.json وmanifest.json صالحين في جذر ZIP.']);
                }
                $raw=$zip->getFromName($name);
                if(!is_string($raw) || strlen($raw)!==$stat['size']){
                    throw ValidationException::withMessages(['archive'=>'تعذر قراءة بيانات الحزمة.']);
                }
                try{$json[$name]=json_decode($raw,true,512,JSON_THROW_ON_ERROR);}
                catch(\JsonException $e){
                    throw ValidationException::withMessages(['archive'=>'بيانات JSON داخل ZIP غير صالحة.']);
                }
            }
        } finally {
            $zip->close();
        }
        $meta=$json['level.json'];$manifest=$json['manifest.json'];
        if(!is_array($meta)||!is_array($manifest)||
            !is_string($meta['level_id']??null)||!is_string($meta['world_id']??null)||
            !is_string($meta['display_code']??null)||
            !in_array($meta['piece_count']??null,[16,36,64,100],true)||
            ($manifest['level_id']??null)!==$meta['level_id']||
            ($manifest['difficulty_piece_count']??null)!==$meta['piece_count']||
            ($manifest['schema_version']??null)!=='1.0.0'){
            throw ValidationException::withMessages(['archive'=>'هوية المرحلة أو عدد القطع غير متطابق داخل الحزمة.']);
        }
        $level=DB::table('levels')->where('id',$meta['level_id'])->first();
        if(!$level || $level->world_id!==$meta['world_id'] ||
            $level->display_code!==$meta['display_code']){
            throw ValidationException::withMessages(['archive'=>'المرحلة والعالم وكود العرض داخل الحزمة لا يطابقون مرحلة موجودة في لوحة الإدارة.']);
        }
        return ['level_id'=>$level->id,'world_id'=>$level->world_id,
            'display_code'=>$level->display_code,'piece_count'=>$meta['piece_count'],
            'title'=>Json::read($level->title)];
    }

    public function action(Request $r) {
        $actor=$this->actor($r);
        $action=$r->input('action');
        $subject=null;
        $redirect='/admin/visual-studio';
        $success='تم حفظ التغييرات بأمان.';
        try {
            switch($action) {
                case 'world_reorder':
                    abort_unless($actor->role==='owner',403);
                    $d=$r->validate([
                        'world_ids'=>'required|array|min:1|max:1000',
                        'world_ids.*'=>'required|string|regex:/^[a-z0-9_]{3,100}$/D|distinct',
                        'expected_revision'=>'required|regex:/^[a-f0-9]{64}$/D',
                    ]);
                    $this->requireReauth($r);
                    $guard=Cache::lock('puzzlequest-published-world-display-order',30);
                    abort_unless($guard->get(),409,'هناك إعادة ترتيب أخرى قيد الحفظ. أعد المحاولة.');
                    try {
                        $newIds=array_values($d['world_ids']);
                        $result=DB::transaction(function()use($newIds,$d,$actor){
                            $order=app(WorldDisplayOrder::class);
                            $rows=DB::table('worlds')->orderBy('position')->lockForUpdate()->get();
                            $current=$order->publishedIds($rows);
                            if(!hash_equals($order->revision($current),$d['expected_revision']))
                                throw ValidationException::withMessages(['world_ids'=>'تغيّر ترتيب العوالم أو النشر في جلسة أخرى. حدّث الصفحة ثم حاول مجددًا.']);
                            $expected=$current;$submitted=$newIds;
                            sort($expected,SORT_STRING);sort($submitted,SORT_STRING);
                            if($expected!==$submitted)
                                throw ValidationException::withMessages(['world_ids'=>'يجب إرسال جميع العوالم المنشورة مرة واحدة دون إضافة عالم مغلق أو حذف أو تكرار.']);
                            // Display-only: never touch worlds.position, levels.display_code,
                            // published revisions, progress, identity or live media assets.
                            $this->settings->set(WorldDisplayOrder::KEY,$newIds);
                            $this->settings->audit((int)$actor->id,'visual.world_reorder',null,
                                ['before'=>$current,'after'=>$newIds]);
                            return ['world_ids'=>$newIds,'revision'=>$order->revision($newIds)];
                        },3);
                    }finally{$guard->release();}
                    return response()->json($result+['saved'=>true])->header('Cache-Control','no-store');
                case 'world_save':
                    $title=$this->validTitle($r);
                    $d=$r->validate([
                        'id'=>'required|regex:/^[a-z0-9_]{3,80}$/D',
                        'position'=>'required|integer|between:1,100000',
                    ]);
                    $current=DB::table('worlds')->where('id',$d['id'])->first();
                    if($current && $current->published && (int)$current->position!==(int)$d['position']){
                        throw ValidationException::withMessages(['position'=>'لا يمكن إعادة ترتيب عالم منشور دون خطة ترحيل.']);
                    }
                    $values=[
                        'title'=>Json::encode(['ar'=>$title['title_ar'],'en'=>$title['title_en']]),
                        'position'=>(int)$d['position'],'updated_at'=>now(),
                    ];
                    if($current)DB::table('worlds')->where('id',$d['id'])->update($values);
                    else DB::table('worlds')->insert(['id'=>$d['id'],'published'=>false,
                        'created_at'=>now()]+$values);
                    $subject=$d['id'];
                    $redirect=$this->worldRedirect($d['id']);
                    break;
                case 'world_launch':
                    // Publish the currently saved artwork draft and open this world
                    // atomically. Metadata-only worlds may be visible in Flutter,
                    // but no puzzle can start without a published ZIP revision.
                    $d=$r->validate([
                        'id'=>'required|exists:worlds,id',
                        'first_level_id'=>'required|regex:/^[a-z0-9_]{3,100}$/D',
                        'art_document_id'=>'required|uuid|exists:studio_documents,id',
                        'art_draft_revision'=>'required|integer|min:1',
                        'content_qa_approved'=>'required|accepted',
                        'metadata_only_ack'=>'required|accepted',
                    ]);
                    $this->requireReauth($r);
                    DB::transaction(function()use($d,$actor){
                        $world=DB::table('worlds')->where('id',$d['id'])->lockForUpdate()->first();
                        abort_unless($world,404);
                        $this->assertWorldHasStarter($d['id'],$d['first_level_id']);
                        $art=DB::table('studio_documents')
                            ->where('id',$d['art_document_id'])->lockForUpdate()->first();
                        if(!$art||$art->kind!=='world_art'||$art->world_id!==$d['id']||
                            $art->state==='retired'||(int)$art->draft_revision!==(int)$d['art_draft_revision']){
                            throw ValidationException::withMessages([
                                'art_document_id'=>'صور العالم المسجلة تغيرت أو لا تخص هذا العالم. أعد اختيارها وحفظ المسودة.',
                            ]);
                        }
                        $draft=Json::read($art->draft_payload);
                        $this->assertWorldArtPair($draft);
                        $live=$art->published_payload?Json::read($art->published_payload):null;
                        if(!$live||$art->state!=='published'||($live['payload']??null)!==$draft
                            ||($live['title']??null)!==Json::read($art->title)
                            ||($live['position']??null)!==(int)$art->position
                            ||($live['world_id']??null)!==$art->world_id){
                            $this->documents->publish($art->id,(int)$actor->id,
                                (int)$d['art_draft_revision']);
                        }
                        DB::table('worlds')->where('id',$d['id'])
                            ->update(['published'=>true,'updated_at'=>now()]);
                    });
                    $subject=$d['id'];
                    $redirect=$this->worldRedirect($d['id']);
                    $success='تم اعتماد صور العالم وفتح العالم في فهرس التطبيق. اللعب يظل مغلقًا حتى تنشر حزمة المرحلة الأولى من تبويب المراحل.';
                    break;
                case 'world_visibility':
                    $d=$r->validate(['id'=>'required|exists:worlds,id',
                        'published'=>'required|boolean','content_qa_approved'=>'required|accepted']);
                    $this->requireReauth($r);
                    if($d['published']){
                        // Legacy endpoint must not bypass the paired-art and
                        // first-stage requirements of the new one-page workflow.
                        $this->assertWorldHasStarter($d['id']);
                        $art=DB::table('studio_documents')->where('kind','world_art')
                            ->where('world_id',$d['id'])->where('state','published')
                            ->whereNotNull('published_payload')->first();
                        if(!$art)throw ValidationException::withMessages([
                            'published'=>'اعتمد صورة العالم والغلاف من قسم نشر العالم في نفس الصفحة أولًا.',
                        ]);
                        $this->assertWorldArtPair(Json::read($art->published_payload)['payload']??[]);
                    }
                    DB::table('worlds')->where('id',$d['id'])
                        ->update(['published'=>(bool)$d['published'],'updated_at'=>now()]);
                    $subject=$d['id'];
                    $redirect=$this->worldRedirect($d['id']);
                    break;
                case 'level_unpublish':
                    $d=$r->validate(['id'=>'required|exists:levels,id',
                        'content_qa_approved'=>'required|accepted']);
                    $this->requireReauth($r);
                    $level=DB::table('levels')->where('id',$d['id'])->first();
                    if(DB::table('worlds')->where('id',$level->world_id)->where('published',true)->exists()
                       && !DB::table('levels')->where('world_id',$level->world_id)
                         ->where('published',true)->where('id','!=',$level->id)->exists()){
                        throw ValidationException::withMessages(['id'=>'أخفِ العالم أولًا أو انشر مرحلة أخرى قبل إخفاء آخر مرحلة.']);
                    }
                    DB::table('levels')->where('id',$d['id'])->update([
                        'published'=>false,'updated_at'=>now()]);
                    $subject=$d['id'];
                    break;
                case 'world_first_level_save':
                case 'level_save':
                    $title=$this->validTitle($r);
                    $d=$r->validate([
                        'id'=>'required|regex:/^[a-z0-9_]{3,100}$/D',
                        'world_id'=>'required|exists:worlds,id',
                        'display_code'=>'required|regex:/^[0-9]+-[0-9]+$/D',
                        'position'=>'required|integer|between:1,100000',
                        'previous_level_id'=>'nullable|exists:levels,id',
                    ]);
                    $previous=$d['previous_level_id']??null;
                    if($action==='world_first_level_save' &&
                        ((int)$d['position']!==1||$previous!==null)){
                        throw ValidationException::withMessages([
                            'position'=>'المرحلة الأولى في العالم يجب أن يكون ترتيبها 1 وبدون مرحلة سابقة.',
                        ]);
                    }
                    if($previous && ($previous===$d['id'] ||
                        DB::table('levels')->where('id',$previous)->value('world_id')!==$d['world_id'])){
                        throw ValidationException::withMessages(['previous_level_id'=>'يجب اختيار مرحلة سابقة من نفس العالم.']);
                    }
                    $existing=DB::table('levels')->where('id',$d['id'])->first();
                    if($existing && ($existing->world_id!==$d['world_id'] ||
                        $existing->display_code!==$d['display_code'])){
                        throw ValidationException::withMessages(['id'=>'هوية المرحلة وكودها ثابتان بعد الإنشاء.']);
                    }
                    if($existing && $existing->published &&
                        ((int)$existing->position!==(int)$d['position'] ||
                         $existing->previous_level_id!==$previous)){
                        throw ValidationException::withMessages(['position'=>'تغيير مسار مرحلة منشورة يتطلب خطة ترحيل.']);
                    }
                    if(DB::table('levels')->where('world_id',$d['world_id'])
                        ->where('position',$d['position'])->where('id','!=',$d['id'])->exists()){
                        throw ValidationException::withMessages(['position'=>'هذا الترتيب مستخدم في العالم.']);
                    }
                    if(DB::table('levels')->where('display_code',$d['display_code'])
                        ->where('id','!=',$d['id'])->exists()){
                        throw ValidationException::withMessages(['display_code'=>'الكود مستخدم لمرحلة أخرى.']);
                    }
                    $values=['title'=>Json::encode(['ar'=>$title['title_ar'],'en'=>$title['title_en']]),
                        'position'=>(int)$d['position'],'previous_level_id'=>$previous,'updated_at'=>now()];
                    if($existing)DB::table('levels')->where('id',$d['id'])->update($values);
                    else DB::table('levels')->insert($values+[
                        'id'=>$d['id'],'world_id'=>$d['world_id'],
                        'display_code'=>$d['display_code'],'published'=>false,
                        'created_at'=>now(),
                    ]);
                    $subject=$d['id'];
                    if($action==='world_first_level_save'){
                        $redirect=$this->worldRedirect($d['world_id']);
                        $success='تم حفظ اسم وكود المرحلة الأولى. أضف صور العالم والغلاف، ثم اعتمد العالم من نفس الصفحة.';
                    }else{
                        $redirect=$this->levelRedirect($d['world_id'],$d['id']);
                    }
                    break;
                case 'level_image_save':
                    $d=$r->validate([
                        'level_id'=>'required|exists:levels,id',
                        'image_asset_id'=>'required|string|max:180',
                        'image_document_id'=>'nullable|uuid',
                        'image_draft_revision'=>'nullable|integer|min:1',
                    ]);
                    $level=DB::table('levels')->where('id',$d['level_id'])->first();
                    $slug='stage_image_'.substr(hash('sha256',$level->id),0,32);
                    $input=[
                        'kind'=>'level_art','slug'=>$slug,'world_id'=>$level->world_id,
                        'position'=>(int)$level->position,
                        'title'=>Json::read($level->title),
                        'payload'=>[
                            'level_id'=>$level->id,'image_asset_id'=>$d['image_asset_id'],
                        ],
                    ];
                    $saved=DB::transaction(function()use($input,$d,$level,$actor){
                        $existing=DB::table('studio_documents')->where('kind','level_art')
                            ->where('slug',$input['slug'])->first();
                        if($existing){
                            if($existing->world_id!==$level->world_id||
                                $existing->state==='retired'||
                                $existing->id!==($d['image_document_id']??null))
                                abort(409,'Stage image identity changed; refresh');
                            return $this->documents->edit($existing->id,$input,
                                (int)($d['image_draft_revision']??0));
                        }
                        if(!empty($d['image_document_id']))abort(409,'Stage image has been removed or replaced');
                        return $this->documents->create($input,(int)$actor->id);
                    });
                    $subject=$saved['id'];
                    $redirect=$this->levelRedirect($level->world_id,$level->id);
                    $success='تم حفظ صورة المرحلة كمسودة. ستنشر مع حزمة البازل عند اعتماد الإصدار من صفحة المراحل.';
                    break;
                case 'media_upload':
                    $r->validate(['image'=>'required|file|max:8192']);
                    $file=$r->file('image');$path=$file->getRealPath();
                    $info=@getimagesize($path);
                    if(!$info||!in_array($info['mime'],['image/png','image/jpeg','image/webp'],true)||
                        $info[0]<16||$info[1]<16||$info[0]*$info[1]>12000000||
                        !function_exists('imagecreatefromstring')){
                        throw ValidationException::withMessages(['image'=>'اختر صورة PNG أو JPEG أو WebP صالحة.']);
                    }
                    $bytes=file_get_contents($path);
                    $bitmap=@imagecreatefromstring($bytes);
                    if(!$bitmap)throw ValidationException::withMessages(['image'=>'ملف الصورة تالف أو غير مدعوم.']);
                    imagedestroy($bitmap);
                    $ext=match($info['mime']){'image/png'=>'png','image/jpeg'=>'jpg','image/webp'=>'webp'};
                    $id=(string)Str::uuid();$folder=public_path('studio-media');
                    if(!is_dir($folder) && !mkdir($folder,0755,true) && !is_dir($folder))abort(503);
                    $filename=$id.'.'.$ext;
                    if(file_put_contents($folder.'/'.$filename,$bytes,LOCK_EX)!==strlen($bytes))abort(503);
                    chmod($folder.'/'.$filename,0644);
                    try {
                        DB::table('studio_media')->insert([
                            'id'=>$id,'relative_path'=>'studio-media/'.$filename,'mime'=>$info['mime'],
                            'width'=>$info[0],'height'=>$info[1],'bytes'=>strlen($bytes),
                            'sha256'=>hash('sha256',$bytes),'created_by'=>$actor->id,'created_at'=>now(),
                        ]);
                    }catch(\Throwable $e){@unlink($folder.'/'.$filename);throw $e;}
                    $subject=$id;
                    if($r->expectsJson()){
                        $this->settings->audit((int)$actor->id,'visual.media_upload',$id);
                        return response()->json([
                            'id'=>$id,'mime'=>$info['mime'],'width'=>(int)$info[0],
                            'height'=>(int)$info[1],'bytes'=>strlen($bytes),
                            'sha256'=>hash('sha256',$bytes),
                            'source'=>'uploaded','group'=>'uploaded',
                            'label_ar'=>$file->getClientOriginalName(),
                            'label_en'=>$file->getClientOriginalName(),
                            'available'=>true,
                        ],201)->header('Cache-Control','no-store');
                    }
                    break;
                case 'shop_art_save':
                    $d=$r->validate([
                        'offer_id'=>'required|string|max:50',
                        'media_id'=>'nullable|uuid',
                    ]);
                    $allowed=collect(config('puzzlequest.rules.store.offers',[]))
                        ->pluck('id')->all();
                    abort_unless(in_array($d['offer_id'],$allowed,true),422);
                    if(!empty($d['media_id']))abort_unless(
                        DB::table('studio_media')->where('id',$d['media_id'])->exists(),422);
                    $art=$this->settings->get('shop_offer_art_draft',[]);
                    if(!is_array($art))$art=[];
                    if(empty($d['media_id']))unset($art[$d['offer_id']]);
                    else $art[$d['offer_id']]=$d['media_id'];
                    $this->settings->set('shop_offer_art_draft',$art);
                    $subject=$d['offer_id'];
                    break;
                case 'shop_art_publish':
                    $this->requireReauth($r);
                    $d=$r->validate(['content_qa_approved'=>'required|accepted']);
                    $art=$this->settings->get('shop_offer_art_draft',[]);
                    if(!is_array($art))$art=[];
                    foreach($art as $offerId=>$assetId){
                        abort_unless(is_string($offerId)&&is_string($assetId)&&
                            DB::table('studio_media')->where('id',$assetId)->exists(),422);
                    }
                    $this->settings->set('shop_offer_art',$art);
                    $subject='shop_art';
                    $success='تم نشر صور المتجر المعتمدة.';
                    break;
                case 'media_label':
                    $d=$r->validate([
                        'id'=>'required|string|max:180',
                        'label_ar'=>'required|string|min:2|max:120',
                        'label_en'=>'required|string|min:2|max:120',
                    ]);
                    if(str_starts_with($d['id'],'bundled/')){
                        $known=collect(app(BundledArt::class)->catalog())->contains(fn($a)=>$a['id']===$d['id']);
                        abort_unless($known,404);
                    }else{
                        abort_unless(Str::isUuid($d['id'])&&DB::table('studio_media')->where('id',$d['id'])->exists(),404);
                    }
                    $labels=$this->settings->get('visual_media_labels',[]);
                    $labels[$d['id']]=['ar'=>$d['label_ar'],'en'=>$d['label_en']];
                    $this->settings->set('visual_media_labels',$labels);
                    $subject=$d['id'];
                    break;
                case 'document_save':
                    $title=$this->validTitle($r);
                    $d=$r->validate([
                        'id'=>'nullable|uuid','kind'=>'required|in:world_art,village_scene,village_item',
                        'slug'=>'required|regex:/^[a-z0-9_-]{3,80}$/D',
                        'world_id'=>'nullable|exists:worlds,id',
                        'position'=>'required|integer|between:1,100000',
                        'draft_revision'=>'nullable|integer|min:1',
                        'background_asset_id'=>'nullable|string|max:180',
                        'cover_asset_id'=>'nullable|string|max:180',
                        'image_asset_id'=>'nullable|string|max:180',
                        'objects_json'=>'nullable|string|max:100000',
                        'scene_mode'=>'nullable|in:legacy,restoration_map',
                        'restoration_json'=>'nullable|string|max:100000',
                    ]);
                    $objects=[];
                    if($d['kind']==='village_scene'){
                        try{$objects=Json::read($d['objects_json']??'[]');}
                        catch(\Throwable $e){throw ValidationException::withMessages(['objects_json'=>'الترتيب غير صالح.']);}
                        if(!is_array($objects)||!array_is_list($objects)){
                            throw ValidationException::withMessages(['objects_json'=>'يجب إرسال قائمة مبانٍ صالحة.']);
                        }
                    }
                    $restoration=[];
                    if($d['kind']==='village_scene'&&($d['scene_mode']??'legacy')==='restoration_map'){
                        try{$restoration=Json::read($d['restoration_json']??'{}');}
                        catch(\Throwable $e){throw ValidationException::withMessages(['restoration_json'=>'بيانات الترميم غير صالحة.']);}
                        if(!is_array($restoration)||($restoration['mode']??null)!=='restoration_map'){
                            throw ValidationException::withMessages(['restoration_json'=>'لا يمكن حفظ ترميم بدون خريطة صحيحة.']);
                        }
                    }
                    $payload=match($d['kind']){
                        'world_art'=>['background_asset_id'=>$d['background_asset_id']??null,
                            'cover_asset_id'=>$d['cover_asset_id']??null],
                        'village_item'=>['image_asset_id'=>$d['image_asset_id']??null],
                        default=>['background_asset_id'=>$d['background_asset_id']??null,
                            'objects'=>$objects]+$restoration,
                    };
                    $input=['kind'=>$d['kind'],'slug'=>$d['slug'],
                        'world_id'=>$d['world_id']??null,
                        'position'=>(int)$d['position'],
                        'title'=>['ar'=>$title['title_ar'],'en'=>$title['title_en']],
                        'payload'=>$payload];
                    $doc=$d['id']??null;
                    if($doc){
                        $existing=DB::table('studio_documents')->where('id',$doc)->first();
                        abort_unless($existing,404);
                        if($existing->kind!==$d['kind']||$existing->slug!==$d['slug'])
                            abort(409,'Document identity is immutable');
                        $saved=$this->documents->edit($doc,$input,(int)($d['draft_revision']??0));
                    }else{
                        if(DB::table('studio_documents')->where('kind',$d['kind'])
                            ->where('slug',$d['slug'])->exists()){
                            throw ValidationException::withMessages(['slug'=>'المعرف مستخدم بالفعل.']);
                        }
                        $saved=$this->documents->create($input,(int)$actor->id);
                    }
                    $subject=$saved['id'];
                    if($d['kind']==='world_art'&&!empty($d['world_id'])){
                        $redirect=$this->worldRedirect($d['world_id']);
                    }elseif($d['kind']==='village_scene'){
                        $redirect='/admin/visual-studio?'.http_build_query([
                            'tab'=>'villages','world'=>$d['world_id']??'',
                            'village'=>$saved['id'],
                        ]).'#villages';
                    }
                    break;
                case 'document_publish':
                    $d=$r->validate([
                        'id'=>'required|uuid|exists:studio_documents,id',
                        'draft_revision'=>'required|integer|min:1',
                        'content_qa_approved'=>'required|accepted',
                    ]);
                    $this->requireReauth($r);
                    $saved=$this->documents->publish($d['id'],(int)$actor->id,(int)$d['draft_revision']);
                    $subject=$saved['id'];
                    if($saved['kind']==='village_scene'){
                        $redirect='/admin/visual-studio?'.http_build_query([
                            'tab'=>'villages','world'=>$saved['world_id']??'',
                            'village'=>$saved['id'],
                        ]).'#villages';
                        $success='تم اعتماد ونشر مسودة القرية بنجاح، وأصبح الإصدار المنشور متاحًا للتطبيق.';
                    }
                    break;
                case 'content_probe':
                case 'content_upload':
                    $d=$r->validate([
                        'archive'=>'required|file|max:131072',
                    ]);
                    $summary=$this->archiveSummary($r->file('archive')->getRealPath());
                    if($action==='content_probe'){
                        return response()->json($summary)->header('Cache-Control','no-store');
                    }
                    $d=$r->validate([
                        'expected_level_id'=>'required|exists:levels,id',
                        'expected_world_id'=>'required|exists:worlds,id',
                        'expected_piece_count'=>'required|in:auto,16,36,64,100',
                    ]);
                    if($d['expected_level_id']!==$summary['level_id'] ||
                        $d['expected_world_id']!==$summary['world_id'] ||
                        ($d['expected_piece_count']!=='auto' &&
                         (int)$d['expected_piece_count']!==$summary['piece_count'])){
                        throw ValidationException::withMessages(['archive'=>
                            'الحزمة لا تطابق المرحلة أو العالم أو عدد القطع المحدد. اختر المرحلة المطابقة وراجع العدد قبل الرفع.']);
                    }
                    try{$saved=app(Content::class)->import($r->file('archive')->getRealPath());}
                    catch(\RuntimeException $e){
                        throw ValidationException::withMessages(['archive'=>'تعذر استيراد الحزمة: '.$e->getMessage()]);
                    }
                    $subject=$saved['id'];
                    $redirect=$this->levelRedirect($summary['world_id'],$summary['level_id'],$saved['id']);
                    $success='تم فحص الحزمة وحفظ إصدار '.$summary['piece_count'].' قطعة كمسودة جاهزة. راجع الصور ثم اضغط اعتماد ونشر.';
                    break;
                case 'content_delete':
                    // Destructive revision cleanup is owner-only and requires
                    // recent password confirmation plus an exact selected ID.
                    abort_unless($actor->role==='owner',403);
                    $d=$r->validate([
                        'id'=>'required|uuid|exists:content_revisions,id',
                        'expected_level_id'=>'required|exists:levels,id',
                        'expected_piece_count'=>'required|in:16,36,64,100',
                        'delete_confirmed'=>'required|accepted',
                    ]);
                    $rev=DB::table('content_revisions')->where('id',$d['id'])->first();
                    abort_unless($rev,404);
                    $payload=Json::read($rev->payload);
                    if($rev->level_id!==$d['expected_level_id'] ||
                        (int)($payload['piece_count']??0)!==(int)$d['expected_piece_count']){
                        throw ValidationException::withMessages([
                            'id'=>'الإصدار المختار لا يطابق المرحلة وعدد القطع؛ أعد فتحه قبل الحذف.',
                        ]);
                    }
                    $this->requireReauth($r);
                    $deleted=app(Content::class)->deleteReadyRevision($d['id']);
                    $subject=$deleted['id'];
                    $worldId=DB::table('levels')->where('id',$deleted['level_id'])->value('world_id');
                    $redirect=$this->levelRedirect($worldId,$deleted['level_id']);
                    $success='تم حذف الإصدار غير المنشور وإزالته من قائمة المرحلة دون المساس بالإصدارات المنشورة.';
                    break;
                case 'content_publish':
                    $d=$r->validate([
                        'id'=>'required|uuid|exists:content_revisions,id',
                        'expected_level_id'=>'required|exists:levels,id',
                        'expected_piece_count'=>'required|in:16,36,64,100',
                        'device_qa'=>'required|accepted',
                        'image_document_id'=>'nullable|uuid',
                        'image_draft_revision'=>'required_with:image_document_id|integer|min:1',
                    ]);
                    $rev=DB::table('content_revisions')->where('id',$d['id'])->first();
                    $payload=Json::read($rev->payload);
                    if($rev->level_id!==$d['expected_level_id'] ||
                        (int)($payload['piece_count']??0)!==(int)$d['expected_piece_count']){
                        throw ValidationException::withMessages(['id'=>'تغيّر الإصدار المختار. أعد معاينة المرحلة والقطع قبل النشر.']);
                    }
                    $this->requireReauth($r);
                    DB::transaction(function()use($d,$rev,$actor){
                        // The puzzle ZIP is authoritative for actual gameplay.
                        // Stage thumbnail art is an independent published snapshot
                        // and must never make an unverified ZIP playable.
                        if(!empty($d['image_document_id'])){
                            $doc=DB::table('studio_documents')
                                ->where('id',$d['image_document_id'])->first();
                            if(!$doc||$doc->kind!=='level_art'||
                                $doc->world_id!==DB::table('levels')
                                    ->where('id',$rev->level_id)->value('world_id')||
                                (Json::read($doc->draft_payload)['level_id']??null)!==$rev->level_id){
                                throw ValidationException::withMessages([
                                    'image_document_id'=>'صورة المرحلة غير مرتبطة بإصدار البازل المختار.',
                                ]);
                            }
                            if((int)$doc->draft_revision!==(int)$d['image_draft_revision']){
                                abort(409,'Stage thumbnail changed; refresh before publishing');
                            }
                        }
                        app(Content::class)->publish($d['id'],true);
                        if(!empty($d['image_document_id']))
                            $this->documents->publish($d['image_document_id'],
                                (int)$actor->id,(int)$d['image_draft_revision']);
                    });
                    $subject=$d['id'];
                    $worldId=DB::table('levels')->where('id',$rev->level_id)->value('world_id');
                    $redirect=$this->levelRedirect($worldId,$rev->level_id,$d['id']);
                    $success='تم اعتماد ونشر الإصدار المحدد للمرحلة بنجاح.';
                    break;
                default:abort(404);
            }
            $this->settings->audit((int)$actor->id,'visual.'.$action,$subject);
            return redirect($redirect)->with('success',$success)->with('visual_selected',$subject);
        }catch(ValidationException $e){
            // Laravel's generic "back()" can land on an authenticated image
            // preview URL when that was the browser's last navigation.
            // Publish errors must return to an editor, never to raw assets.
            if($r->expectsJson())throw $e;
            $tab=match($action){
                'world_save','world_reorder','world_launch','world_visibility'=>'worlds',
                'level_save','level_image_save','level_unpublish',
                'content_probe','content_upload','content_delete','content_publish'=>'levels',
                'document_save'=>in_array($r->input('kind'),['village_scene','village_item'],true)
                    ?'villages':'publish',
                default=>'publish',
            };
            return redirect('/admin/visual-studio?tab='.$tab.'#'.$tab)
                ->withErrors($e->errors())
                ->withInput($r->except(['_token','password','archive','image']));
        }
    }

    /** A launch requires a registered first stage, never a synthetic unlock. */
    private function assertWorldHasStarter(string $worldId,?string $expected=null): void {
        $first=DB::table('levels')->where('world_id',$worldId)
            ->where('position',1)->whereNull('previous_level_id')->first();
        if(!$first || ($expected!==null&&$first->id!==$expected)){
            throw ValidationException::withMessages([
                'first_level_id'=>'سجّل المرحلة الأولى (ترتيب 1، وبدون مرحلة سابقة) واحفظ اسمها وكودها قبل فتح العالم.',
            ]);
        }
    }

    /** World card and level header both need approved, immutable cover + backdrop. */
    private function assertWorldArtPair(array $payload): void {
        if(empty($payload['cover_asset_id'])||empty($payload['background_asset_id'])){
            throw ValidationException::withMessages([
                'art_document_id'=>'اختر صورة غلاف وصورة خلفية للعالم واحفظ مسودتهما أولًا.',
            ]);
        }
        // Validates that both references resolve to authentic media or pinned
        // bundled assets; the publish service rechecks at immutable snapshot.
        $this->documents->validateData('world_art',$payload);
    }

    private function worldRedirect(string $world): string {
        return '/admin/visual-studio?'.http_build_query([
            'tab'=>'worlds','world'=>$world,
        ]).'#worlds';
    }

    private function levelRedirect(string $world,string $level,?string $revision=null): string {
        $query=['tab'=>'levels','world'=>$world,'level'=>$level];
        if($revision!==null)$query['revision']=$revision;
        return '/admin/visual-studio?'.http_build_query($query).'#levels';
    }

    private function requireReauth(Request $r): void {
        if(time()-(int)$r->session()->get('admin_reauth_at',0)>600){
            throw ValidationException::withMessages(['reauth'=>'أعد تأكيد كلمة المرور قبل النشر.']);
        }
    }

    public function media(Request $r,string $id) {
        $this->actor($r);
        $media=DB::table('studio_media')->where('id',$id)->first();
        abort_unless($media,404);
        abort_unless(preg_match('~^studio-media/[a-f0-9-]{36}\.(png|jpg|webp)$~D',$media->relative_path),404);
        $root=realpath(public_path('studio-media'));
        $path=realpath(public_path($media->relative_path));
        abort_unless($root && $path && str_starts_with($path,$root.DIRECTORY_SEPARATOR)
            && is_file($path) && !is_link($path) && hash_equals($media->sha256,hash_file('sha256',$path)),404);
        return response()->file($path,['Content-Type'=>$media->mime,'Cache-Control'=>'private, no-store',
            'X-Content-Type-Options'=>'nosniff','Content-Security-Policy'=>"default-src 'none'; sandbox"]);
    }

    public function bundledPreview(Request $r) {
        $this->actor($r);
        $asset=$r->query('asset');
        abort_unless(is_string($asset)&&strlen($asset)<=180,404);
        // Image URLs are preview resources, never a publish destination.
        // Keep <img> requests intact; redirect accidental top-level visits.
        if($r->header('Sec-Fetch-Dest')==='document'){
            return redirect('/admin/visual-studio?tab=publish#publish')->withErrors([
                'preview'=>'هذه معاينة صورة فقط، وليست نتيجة نشر. راجع رسالة نجاح النشر داخل لوحة الإدارة.',
            ]);
        }
        $path=app(BundledArt::class)->verifiedPath($asset);
        $row=app(BundledArt::class)->record($asset);
        abort_unless($path&&$row,404);
        return response()->file($path,['Content-Type'=>$row['mime'],
            'Cache-Control'=>'private, max-age=3600','X-Content-Type-Options'=>'nosniff']);
    }

    /** Lists only PNG puzzle piece files pinned in the revision's hash manifest. */
    public function revisionAssets(Request $r,string $id) {
        $this->actor($r);
        $rev=DB::table('content_revisions')->where('id',$id)->first();
        abort_unless($rev,404);
        $p=Json::read($rev->payload);
        $files=[];
        foreach(($p['manifest']['pieces']??[]) as $piece){
            $relative=$piece['image_path']??'';
            if(preg_match('~^(16|36|64|100)_pieces/piece_[0-9]{3}\.png$~D',$relative)
                && isset($p['hashes'][$relative])){
                $files[]=['id'=>$piece['id']??basename($relative),'path'=>$relative];
            }
        }
        return response()->json(['level_id'=>$rev->level_id,'state'=>$rev->state,
            'piece_count'=>$p['piece_count']??count($files),'pieces'=>$files])
            ->header('Cache-Control','private, no-store');
    }

    /** Protected draft preview; never serves masks, JSON or arbitrary paths. */
    public function piece(Request $r,string $id,string $file) {
        $this->actor($r);
        abort_unless(preg_match('~^(16|36|64|100)_pieces/piece_[0-9]{3}\.png$~D',$file),404);
        $rev=DB::table('content_revisions')->where('id',$id)->first();
        abort_unless($rev,404);
        $p=Json::read($rev->payload);
        $expected=$p['hashes'][$file]??null;
        abort_unless(is_string($expected)&&preg_match('/^[a-f0-9]{64}$/D',$expected),404);
        $prefix=$p['asset_prefix']??'';
        abort_unless(preg_match('~^content/[a-z0-9_]{3,100}/[a-zA-Z0-9_-]{8,100}$~D',$prefix),404);
        $root=realpath(public_path('content'));
        $revisionRoot=realpath(public_path($prefix));
        $actual=$revisionRoot?realpath($revisionRoot.'/'.$file):false;
        abort_unless($root && $revisionRoot &&
            str_starts_with($revisionRoot,$root.DIRECTORY_SEPARATOR)
            && $actual && str_starts_with($actual,$revisionRoot.DIRECTORY_SEPARATOR)
            && is_file($actual)&&!is_link($actual)
            && hash_equals($expected,hash_file('sha256',$actual)),404);
        return response()->file($actual,['Content-Type'=>'image/png',
            'Cache-Control'=>'private, no-store','X-Content-Type-Options'=>'nosniff']);
    }

    public function master(Request $r,string $id) {
        $this->actor($r);
        $rev=DB::table('content_revisions')->where('id',$id)->first();
        abort_unless($rev,404);
        $payload=Json::read($rev->payload);
        $base=$payload['asset_prefix']??'';
        $master=$payload['manifest']['master_image_path']??'master.png';
        abort_unless(preg_match('~^content/[a-z0-9_]{3,100}/[a-zA-Z0-9_-]{8,100}$~D',$base),404);
        abort_unless($master==='master.png',404);
        $root=realpath(public_path('content'));
        $path=realpath(public_path($base.'/master.png'));
        $hash=$payload['hashes']['master.png']??null;
        abort_unless($root && $path && str_starts_with($path,$root.DIRECTORY_SEPARATOR)
            && is_file($path) && !is_link($path) && is_string($hash)
            && hash_equals($hash,hash_file('sha256',$path)),404);
        return response()->file($path,['Content-Type'=>'image/png',
            'Cache-Control'=>'private, no-store','X-Content-Type-Options'=>'nosniff']);
    }
}
