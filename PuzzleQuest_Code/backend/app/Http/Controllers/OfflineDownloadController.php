<?php
namespace App\Http\Controllers;
use App\Services\Identity;
use App\Support\Json;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
final class OfflineDownloadController extends Controller {
 private const REQUIRED=35;
 public function __construct(private Identity $identity){}
 private function uid(Request $r,string $world):int {
  $player=$r->attributes->get('player');
  $this->identity->eligible($player);
  if(!preg_match('/^[A-Za-z0-9_-]{1,128}$/D',$world) ||
    !DB::table('worlds')->where('id',$world)->where('published',true)->exists())
      Json::fail('published_world_not_found',404);
  return (int)$player->id;
 }
 private function lookup(int $uid,string $world):?object {
  return DB::table('offline_download_challenges')->where('user_id',$uid)
   ->where('world_id',$world)->where('state','!=','consumed')
   ->orderByDesc('created_at')
   ->orderByDesc('id')->first();
 }
 private function current(int $uid,string $world):object {
  $row=$this->lookup($uid,$world);if($row)return $row;
  $id=(string)Str::uuid();
  DB::table('offline_download_challenges')->insert([
    'id'=>$id,'user_id'=>$uid,'world_id'=>$world,
    'progress'=>0,'state'=>'collecting','created_at'=>now(),'updated_at'=>now()]);
  return DB::table('offline_download_challenges')->where('id',$id)->first();
 }
 public function status(Request $r,string $world) {
  $uid=$this->uid($r,$world);
  $row=$this->lookup($uid,$world)??DB::transaction(function()use($uid,$world){
   DB::table('users')->where('id',$uid)->lockForUpdate()->first();
   return $this->current($uid,$world);
  },3);
  $data=[
     'challenge_id'=>$row->id,'world_id'=>$world,
     'verified'=>(int)$row->progress,'required'=>self::REQUIRED,
     'ready'=>$row->state==='ready' && (int)$row->progress===self::REQUIRED,
   ];
  return response()->json($data)->header('Cache-Control','private, no-store');
 }
 public function consume(Request $r,string $world){
  $uid=$this->uid($r,$world);
  $data=DB::transaction(function()use($uid,$world){
   DB::table('users')->where('id',$uid)->lockForUpdate()->first();
   $row=$this->current($uid,$world);
   if($row->state!=='ready'||(int)$row->progress!==self::REQUIRED)
     Json::fail('offline_download_not_unlocked',409);
   DB::table('offline_download_challenges')->where('id',$row->id)
     ->update(['state'=>'consumed','updated_at'=>now()]);
   // One unlock, one attempt; a cancelled/failed download requires 35
   // new signed rewarded views. Old late callbacks cannot count again.
   $next=(string)Str::uuid();
   DB::table('offline_download_challenges')->insert([
     'id'=>$next,'user_id'=>$uid,'world_id'=>$world,'progress'=>0,
     'state'=>'collecting','created_at'=>now(),'updated_at'=>now()]);
   return ['accepted'=>true,'next_challenge_id'=>$next];
  },3);
  return response()->json($data)->header('Cache-Control','private, no-store');
 }
}
