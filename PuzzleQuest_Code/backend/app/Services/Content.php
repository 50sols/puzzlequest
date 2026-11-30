<?php
namespace App\Services;
use App\Support\Json;
use Illuminate\Support\Facades\{DB,Storage};
use Illuminate\Support\Str;
final class Content {
    public function __construct(private SafeZip $zip){}
    public function import(string $archive): array {
        $id=(string)Str::uuid();$staging=Storage::disk('local')->path('content-staging/'.$id);$names=$this->zip->extract($archive,$staging,1500,134217728);
        foreach($names as$name)if(!str_ends_with($name,'/')&&!preg_match('/\.(json|png|jpe?g|webp|svg)$/iD',$name))throw new \RuntimeException('Unexpected content file type');
        if(!is_file($staging.'/level.json')||!is_file($staging.'/manifest.json'))throw new \RuntimeException('level.json and manifest.json required');
        $meta=Json::read(file_get_contents($staging.'/level.json'));$manifest=Json::read(file_get_contents($staging.'/manifest.json'));$this->validate($staging,$meta,$manifest);
        return DB::transaction(function()use($meta,$manifest,$staging,$id,$names){$levelId=$meta['level_id'];$existing=DB::table('levels')->where('id',$levelId)->lockForUpdate()->first();if($existing&&($existing->world_id!==$meta['world_id']||$existing->display_code!==$meta['display_code']))throw new \RuntimeException('Published level identity is immutable');
            if(!$existing)DB::table('levels')->insert(['id'=>$levelId,'world_id'=>$meta['world_id'],'display_code'=>$meta['display_code'],'position'=>$meta['position'],'title'=>Json::encode($meta['title']),'previous_level_id'=>$meta['previous_level_id']??null,'created_at'=>now(),'updated_at'=>now()]);
            $revision=hash_file('sha256',$staging.'/manifest.json').'-'.substr(hash_file('sha256',$staging.'/level.json'),0,12);if(DB::table('content_revisions')->where('level_id',$levelId)->where('revision',$revision)->exists())throw new \RuntimeException('Revision already imported');
            $prefix='content/'.$levelId.'/'.$revision;$dest=public_path($prefix);if(is_dir($dest))throw new \RuntimeException('Immutable asset directory already exists');if(!is_dir(dirname($dest)))mkdir(dirname($dest),0755,true);
            $hashes=[];foreach($names as$name)if(!str_ends_with($name,'/')&&$name!=='level.json')$hashes[$name]=hash_file('sha256',$staging.'/'.$name);
            if(!rename($staging,$dest))throw new \RuntimeException('Cannot publish staged assets');
            $payload=['schema_version'=>1,'level_id'=>$levelId,'piece_count'=>$meta['piece_count'],'level_time_limit_seconds'=>$meta['level_time_limit_seconds'],'three_star_seconds'=>$meta['three_star_seconds'],'two_star_seconds'=>$meta['two_star_seconds'],'manifest'=>$manifest,'asset_prefix'=>$prefix,'hashes'=>$hashes,'device_qa_approved'=>false];
            DB::table('content_revisions')->insert(['id'=>$id,'level_id'=>$levelId,'revision'=>$revision,'state'=>'ready','payload'=>Json::encode($payload),'validation'=>Json::encode(['geometry'=>true,'pixel_coverage'=>true,'asset_checksums'=>true,'device_qa'=>false]),'created_at'=>now(),'updated_at'=>now()]);return ['id'=>$id,'level_id'=>$levelId,'revision'=>$revision,'state'=>'ready','device_qa_required'=>true];
        });
    }
    public function validate(string $directory,array $m,array $v): void {
        foreach(['level_id','world_id','display_code','position','title','piece_count','level_time_limit_seconds','three_star_seconds','two_star_seconds']as$key)if(!isset($m[$key]))throw new \RuntimeException('Missing metadata '.$key);
        if(!preg_match('/^[a-z0-9_]{3,100}$/D',$m['level_id'])||!preg_match('/^[0-9]+-[0-9]+$/D',$m['display_code'])||!is_int($m['position'])||$m['position']<1||!DB::table('worlds')->where('id',$m['world_id'])->exists()||empty($m['title']['ar'])||empty($m['title']['en']))throw new \RuntimeException('Invalid level identity or localized title');
        if(!in_array($m['piece_count'],[16,36,64,100],true)||!is_int($m['level_time_limit_seconds'])||!is_int($m['three_star_seconds'])||!is_int($m['two_star_seconds'])||!($m['three_star_seconds']>0&&$m['three_star_seconds']<=$m['two_star_seconds']&&$m['two_star_seconds']<=$m['level_time_limit_seconds']&&$m['level_time_limit_seconds']<=7200))throw new \RuntimeException('Unsupported geometry or invalid time thresholds');
        if(($v['schema_version']??'')!=='1.0.0'||($v['board_size_px']??[])!==[960,960]||($v['difficulty_piece_count']??0)!==$m['piece_count']||count($v['pieces']??[])!==$m['piece_count'])throw new \RuntimeException('Unsupported manifest schema or piece count');
        if(($v['level_id']??null)!==$m['level_id'])throw new \RuntimeException('Manifest level ID mismatch');$grid=(int)sqrt($m['piece_count']);$cell=960/$grid;$padding=$v['padding_px']??-1;if(!is_int($padding)||$padding<0||$padding>$cell||($v['grid']['rows']??0)!==$grid||($v['grid']['columns']??0)!==$grid||!is_numeric($v['snap_threshold_board_px']??null)||$v['snap_threshold_board_px']<=0||$v['snap_threshold_board_px']>$cell/2)throw new \RuntimeException('Invalid board geometry');
        $this->zip->path($v['master_image_path']);$masterPath=$directory.'/'.$v['master_image_path'];if(!is_file($masterPath)||getimagesize($masterPath)[0]!==960||getimagesize($masterPath)[1]!==960)throw new \RuntimeException('Master must be960x960');
        if(!extension_loaded('gd'))throw new \RuntimeException('GD required for content pixel validation');$master=imagecreatefrompng($masterPath);if(!$master)throw new \RuntimeException('Invalid master PNG');$coverage=str_repeat("\0",960*960);$ids=[];$positions=[];$hashes=[];$coreMismatch=0;
        foreach($v['pieces']as$a){if(isset($ids[$a['id']])||isset($positions[$a['row'].':'.$a['column']]))throw new \RuntimeException('Duplicate piece identity or grid coordinate');$ids[$a['id']]=true;$positions[$a['row'].':'.$a['column']]=$a;if($a['row']<0||$a['column']<0||$a['row']>=$grid||$a['column']>=$grid||$a['snap_anchor_px']!==[$a['column']*(int)$cell,$a['row']*(int)$cell]||$a['target_rect_px']!==[$a['column']*(int)$cell-$padding,$a['row']*(int)$cell-$padding,(int)$cell+2*$padding,(int)$cell+2*$padding])throw new \RuntimeException('Piece anchor/rectangle mismatch');
            foreach(['image_path','mask_path']as$key){$this->zip->path($a[$key]);if(!is_file($directory.'/'.$a[$key]))throw new \RuntimeException('Missing asset '.$a[$key]);}
            if(!str_ends_with($a['image_path'],'.png')||!str_ends_with($a['mask_path'],'.svg'))throw new \RuntimeException('Piece PNG and SVG mask required');$hash=hash_file('sha256',$directory.'/'.$a['image_path']);if(isset($hashes[$hash]))throw new \RuntimeException('Visually duplicated piece texture requires art review');$hashes[$hash]=true;
            $svg=file_get_contents($directory.'/'.$a['mask_path']);if(preg_match('/<!DOCTYPE|<!ENTITY|<script|foreignObject|\son\w+\s*=|(?:href|xlink:href)\s*=/i',$svg))throw new \RuntimeException('Unsafe SVG mask');$doc=new \DOMDocument();if(!@$doc->loadXML($svg,LIBXML_NONET)||$doc->documentElement->localName!=='svg')throw new \RuntimeException('Invalid SVG mask');foreach($doc->getElementsByTagName('*')as$node)if(!in_array($node->localName,['svg','path'],true))throw new \RuntimeException('Unsupported SVG mask element');
            $im=imagecreatefrompng($directory.'/'.$a['image_path']);if(!$im||imagesx($im)!==$a['target_rect_px'][2]||imagesy($im)!==$a['target_rect_px'][3])throw new \RuntimeException('Piece dimensions mismatch');
            for($y=0;$y<imagesy($im);$y++)for($x=0;$x<imagesx($im);$x++){$color=imagecolorat($im,$x,$y);$alpha=($color>>24)&127;if($alpha===127)continue;$gx=$x+$a['target_rect_px'][0];$gy=$y+$a['target_rect_px'][1];if($gx<0||$gy<0||$gx>=960||$gy>=960)continue;$coverage[$gy*960+$gx]="\1";if($alpha!==0||$x<8||$y<8||$x>=imagesx($im)-8||$y>=imagesy($im)-8)continue;$core=true;foreach([[-8,-8],[-8,0],[-8,8],[0,-8],[0,8],[8,-8],[8,0],[8,8]]as[$dx,$dy])if(((imagecolorat($im,$x+$dx,$y+$dy)>>24)&127)!==0){$core=false;break;}if($core){$source=imagecolorat($master,$gx,$gy);if(max(abs((($color>>16)&255)-(($source>>16)&255)),abs((($color>>8)&255)-(($source>>8)&255)),abs(($color&255)-($source&255)))>3)$coreMismatch++;}}
            imagedestroy($im);
        }
        imagedestroy($master);if(str_contains($coverage,"\0")||$coreMismatch)throw new \RuntimeException('Master coverage/content mismatch');
        foreach($positions as$a){$r=$a['row'];$c=$a['column'];foreach(['top','right','bottom','left']as$edge)if(!in_array($a['edges'][$edge]??null,[-1,0,1],true))throw new \RuntimeException('Invalid piece edge');if(($r===0&&$a['edges']['top']!==0)||($c===0&&$a['edges']['left']!==0)||($r===$grid-1&&$a['edges']['bottom']!==0)||($c===$grid-1&&$a['edges']['right']!==0))throw new \RuntimeException('Outer edge mismatch');if($c+1<$grid&&$a['edges']['right']!==-$positions[$r.':'.($c+1)]['edges']['left'])throw new \RuntimeException('Reciprocal edge mismatch');if($r+1<$grid&&$a['edges']['bottom']!==-$positions[($r+1).':'.$c]['edges']['top'])throw new \RuntimeException('Reciprocal edge mismatch');}
    }
    /**
     * Delete an unused, never-published imported revision. Move its isolated
     * directory outside the web root while holding the revision row lock, so
     * a concurrent publish cannot activate files being deleted.
     */
    public function deleteReadyRevision(string $id): array {
        $original=null;
        $quarantine=null;
        try {
            $result=DB::transaction(function()use($id,&$original,&$quarantine){
                $r=DB::table('content_revisions')->where('id',$id)->lockForUpdate()->first();
                abort_unless($r,404);
                if($r->state!=='ready'||$r->published_at!==null)
                    throw \Illuminate\Validation\ValidationException::withMessages([
                        'id'=>'لا يمكن حذف إصدار منشور أو إصدار لم يعد جاهزًا.',
                    ]);
                if(DB::table('levels')->where('active_revision_id',$id)->exists()
                    ||DB::table('attempts')->where('revision_id',$id)->exists())
                    throw \Illuminate\Validation\ValidationException::withMessages([
                        'id'=>'الإصدار مرتبط بمرحلة نشطة أو محاولة لعب؛ تم منع حذفه.',
                    ]);
                $v=Json::read($r->payload);
                $expected='content/'.$r->level_id.'/'.$r->revision;
                if(!preg_match('/^[a-z0-9_]{3,100}$/D',$r->level_id)
                    ||!preg_match('/^[a-zA-Z0-9_-]{10,128}$/D',$r->revision)
                    ||($v['asset_prefix']??null)!==$expected)
                    throw \Illuminate\Validation\ValidationException::withMessages([
                        'id'=>'مسار ملفات الإصدار غير موثوق؛ لم يتم الحذف.',
                    ]);
                $root=public_path('content');
                $levelDir=public_path('content/'.$r->level_id);
                $source=public_path($expected);
                if(is_link($root)||is_link($levelDir)||is_link($source)
                    ||(file_exists($source)&&!is_dir($source)))
                    abort(409,'Unsafe revision asset directory');
                if(is_dir($source)){
                    $parent=realpath($levelDir);
                    $real=realpath($source);
                    if(!$parent||!$real||$real!==$parent.DIRECTORY_SEPARATOR.$r->revision)
                        abort(409,'Revision assets are outside their expected directory');
                    $iterator=new \RecursiveIteratorIterator(
                        new \RecursiveDirectoryIterator($source,\FilesystemIterator::SKIP_DOTS),
                        \RecursiveIteratorIterator::SELF_FIRST
                    );
                    foreach($iterator as $entry){
                        if($entry->isLink())abort(409,'Symlinks in revision assets are not deletable');
                    }
                    $private=storage_path('app/content-delete-quarantine');
                    if(is_link($private))abort(409,'Unsafe private quarantine');
                    if(!is_dir($private)&&!@mkdir($private,0700,true)&&!is_dir($private))
                        abort(503,'Cannot create private quarantine');
                    $target=$private.'/'.Str::uuid();
                    if(file_exists($target)||is_link($target)||!@rename($source,$target))
                        abort(503,'Cannot safely quarantine revision assets');
                    $original=$source;
                    $quarantine=$target;
                }
                DB::table('content_revisions')->where('id',$id)->delete();
                return ['id'=>$id,'level_id'=>$r->level_id];
            });
        }catch(\Throwable $e){
            // If the database transaction rolled back, restore the public
            // revision files rather than leaving a valid record without files.
            if($quarantine!==null&&is_dir($quarantine)&&$original!==null
                &&!file_exists($original)&&!@rename($quarantine,$original)){
                throw new \RuntimeException('Revision database rollback succeeded but file restore failed',0,$e);
            }
            throw $e;
        }
        // Failure to purge private quarantine does not re-expose assets or
        // invalidate the committed database deletion; log for maintenance.
        if($quarantine!==null&&is_dir($quarantine)){
            try{
                if(!\Illuminate\Support\Facades\File::deleteDirectory($quarantine))
                    \Illuminate\Support\Facades\Log::warning('Revision quarantine needs cleanup',['id'=>$id]);
            }catch(\Throwable $e){
                \Illuminate\Support\Facades\Log::warning('Revision quarantine cleanup failed',[
                    'id'=>$id,'error'=>$e->getMessage(),
                ]);
            }
        }
        return $result;
    }

    public function publish(string $revision,bool $deviceQa): void {
        if(!$deviceQa)throw new \RuntimeException('Explicit device/content QA approval required');$r=DB::table('content_revisions')->where('id',$revision)->lockForUpdate()->first();if(!$r||$r->state!=='ready')throw new \RuntimeException('Revision not ready');$payload=Json::read($r->payload);foreach($payload['hashes']as$file=>$hash)if(!hash_equals($hash,hash_file('sha256',public_path($payload['asset_prefix'].'/'.$file))))throw new \RuntimeException('Immutable content checksum changed');
        DB::table('content_revisions')->where('id',$revision)->update(['state'=>'published','published_at'=>now(),'updated_at'=>now()]);DB::table('levels')->where('id',$r->level_id)->update(['active_revision_id'=>$revision,'published'=>true,'updated_at'=>now()]);
    }
}
