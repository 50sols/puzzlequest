<?php
namespace App\Services;

use App\Support\Json;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * A completed puzzle makes a landmark eligible; an explicit, authenticated
 * restoration confirms it. No client flag or generic upgrade creates this claim.
 * Existing claims (type,reference) provide an idempotent unique key, no migration.
 */
final class VillageRestoration
{
    private function scenes(): array
    {
        $published=DB::table('studio_documents')->where('kind','village_scene')
            ->where('state','published')->whereNotNull('published_payload')->get();
        $worlds=DB::table('worlds')->where('published',true)->pluck('id')->all();
        $scenes=[];
        foreach($published as $row){
            $scene=Json::read($row->published_payload);
            if(!in_array($scene['world_id']??null,$worlds,true))continue;
            $payload=$scene['payload']??[];
            if(($payload['mode']??null)==='restoration_map')
                $scenes[$row->id]=$scene;
        }
        return $scenes;
    }
    private function reference(string $sceneId,string $zoneId,string $levelId): string
    {
        return hash('sha256',$sceneId."\\0".$zoneId."\\0".$levelId);
    }
    /** @return array<string,array<string,string>> Scene UUID -> zone ID -> state */
    public function state(int $uid): array
    {
        $scenes=$this->scenes();
        $progress=DB::table('progress')->where('user_id',$uid)->pluck('best_stars','level_id');
        $claims=DB::table('claims')->where('user_id',$uid)
            ->where('type','village_restoration')->pluck('reference')->flip();
        $out=[];
        foreach($scenes as $sceneId=>$scene){
            $out[$sceneId]=[];
            foreach($scene['payload']['zones']??[] as $zone){
                $key=$this->reference($sceneId,$zone['id'],$zone['level_id']);
                $stars=(int)($progress[$zone['level_id']]??0);
                $out[$sceneId][$zone['id']]=$claims->has($key)?'restored':
                    ($stars>=(int)($zone['min_stars']??1)?'ready':'locked');
            }
        }
        return $out;
    }

    public function restore(int $uid,string $sceneId,string $zoneId): array
    {
        return DB::transaction(function()use($uid,$sceneId,$zoneId){
            $scene=$this->scenes()[$sceneId]??null;
            if(!$scene)throw ValidationException::withMessages([
                'scene'=>'القرية غير منشورة أو لا تدعم الترميم.',
            ]);
            $zone=null;
            foreach($scene['payload']['zones']??[] as $item){
                if(($item['id']??'')===$zoneId){$zone=$item;break;}
            }
            if(!$zone)throw ValidationException::withMessages([
                'zone'=>'المنطقة غير متاحة في النسخة المنشورة.',
            ]);
            $level=DB::table('levels')->where('id',$zone['level_id'])
                ->where('world_id',$scene['world_id'])->where('published',true)->first();
            if(!$level)throw ValidationException::withMessages([
                'zone'=>'مرحلة هذا المبنى غير منشورة حاليًا.',
            ]);
            $ref=$this->reference($sceneId,$zoneId,$zone['level_id']);
            if(DB::table('claims')->where('user_id',$uid)->where('type','village_restoration')
                ->where('reference',$ref)->exists())
                return ['scene_id'=>$sceneId,'zone_id'=>$zoneId,'state'=>'restored','already_restored'=>true];
            $stars=(int)(DB::table('progress')->where('user_id',$uid)
                ->where('level_id',$level->id)->value('best_stars')??0);
            if($stars<(int)($zone['min_stars']??1))
                throw ValidationException::withMessages([
                    'zone'=>'أكمل مرحلة البازل أولًا لتحصل على إمكانية ترميم المبنى.',
                ]);
            DB::table('claims')->insertOrIgnore([
                'user_id'=>$uid,'type'=>'village_restoration','reference'=>$ref,
                'payload'=>Json::encode([
                    'scene_id'=>$sceneId,'zone_id'=>$zoneId,'level_id'=>$level->id,
                    'source'=>'player_confirmed_restoration',
                ]),'created_at'=>now(),
            ]);
            return ['scene_id'=>$sceneId,'zone_id'=>$zoneId,'state'=>'restored','already_restored'=>false];
        },3);
    }
}
