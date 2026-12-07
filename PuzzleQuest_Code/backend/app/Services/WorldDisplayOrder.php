<?php
namespace App\Services;

use App\Support\Json;
use Illuminate\Support\Collection;

/**
 * Player-facing published-world order is independent of world.position.
 * The latter is a permanent stage-code namespace for immutable puzzle ZIPs.
 */
final class WorldDisplayOrder {
    public const KEY='published_world_order_v1';

    public function __construct(private Settings $settings) {}

    public function savedIds(): array {
        $value=$this->settings->get(self::KEY,[]);
        if(!is_array($value)||!array_is_list($value))return [];
        return array_values(array_unique(array_filter($value,
            fn($id)=>is_string($id) && preg_match('/^[a-z0-9_]{3,100}$/D',$id))));
    }

    /** @param Collection<int,object> $worlds */
    public function sorted(Collection $worlds): Collection {
        $stored=$this->savedIds();
        $rank=array_flip($stored);
        return $worlds->sort(function($a,$b)use($rank,$stored){
            if($stored!==[] && (bool)$a->published !== (bool)$b->published)
                return $a->published ? -1 : 1;
            if($a->published){
                $aRank=$rank[$a->id]??PHP_INT_MAX;
                $bRank=$rank[$b->id]??PHP_INT_MAX;
                if($aRank!==$bRank)return $aRank<=>$bRank;
            }
            return ((int)$a->position<=>(int)$b->position)?:strcmp($a->id,$b->id);
        })->values();
    }

    /** @param Collection<int,object> $worlds */
    public function publishedIds(Collection $worlds): array {
        return $this->sorted($worlds)->filter(fn($world)=>(bool)$world->published)
            ->pluck('id')->values()->all();
    }

    public function revision(array $ids): string {
        return hash('sha256',Json::encode($ids));
    }
}
