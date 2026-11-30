<?php
namespace App\Services;

use App\Support\Json;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Only published world cover images may appear in public FCM media.
 * Never accepts freeform remote URLs (prevents malicious or private image URLs).
 */
final class WorldNotificationImage {
    public function available(): array {
        return DB::table('worlds')->where('published',true)->orderBy('position')
            ->get(['id','title'])->map(function($world){
                $image=$this->resolve($world->id,false);
                return $image ? ['id'=>$world->id,'title'=>Json::read($world->title),
                    'image_url'=>$image] : null;
            })->filter()->values()->all();
    }
    public function resolve(string $worldId,bool $strict=true): ?string {
        $world=DB::table('worlds')->where('id',$worldId)
            ->where('published',true)->first();
        $document=$world ? DB::table('studio_documents')
            ->where('world_id',$worldId)->where('kind','world_art')
            ->where('state','published')->whereNotNull('published_payload')
            ->orderByDesc('published_at')->first() : null;
        $snapshot=$document?Json::read($document->published_payload):[];
        $assetId=$snapshot['payload']['cover_asset_id']??null;
        if(is_string($assetId) && str_starts_with($assetId,'bundled/')){
            $bundled=app(BundledArt::class)->asset($assetId);
            if($bundled && str_starts_with($bundled['url'],secure_url('bundled-art/')))
                return $bundled['url'];
        }
        $asset=$assetId ? DB::table('studio_media')->where('id',$assetId)->first() : null;
        if($asset && in_array($asset->mime,['image/png','image/jpeg','image/webp'],true)
            && preg_match('~^studio-media/[a-f0-9-]{36}\\.(?:png|jpg|webp)$~D',$asset->relative_path)
            && is_file(public_path($asset->relative_path)))
            return secure_url($asset->relative_path);
        if($strict)throw ValidationException::withMessages([
            'world_id'=>'العالم غير منشور أو لا توجد له صورة غلاف منشورة وصالحة للإرسال.'
        ]);
        return null;
    }
}
