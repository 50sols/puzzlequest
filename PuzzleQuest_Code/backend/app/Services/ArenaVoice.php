<?php
namespace App\Services;

use App\Support\Json;
use Illuminate\Support\Facades\DB;

/** Authorized two-participant WebRTC signaling only; audio is never uploaded
 * to Laravel, recorded or stored by this service. */
final class ArenaVoice {
    public function __construct(private FriendsArena $arena,private Settings $settings){}
    private function room(object $u,string $id,bool $lock=false): object {
        if($u->is_guest||!$u->email_verified_at||$u->status!=='active')Json::fail('friends_requires_verified_account',403);
        $c=$this->arena->challenge((int)$u->id,$id,$lock);
        if($c->mode!=='live'||$c->state!=='accepted')Json::fail('voice_room_closed',409);
        return $c;
    }
    private function ice(int $uid,string $id): array {
        $servers=[['urls'=>['stun:stun.l.google.com:19302']]];
        // Optional coturn-compatible ephemeral credentials. The shared secret
        // is encrypted in Settings and is never returned to the mobile client.
        $turn=$this->settings->get('arena_turn_url','');
        $secret=$this->settings->get('arena_turn_secret','');
        if(is_string($turn)&&preg_match('~^turns?:[a-zA-Z0-9.\-]+(?::[0-9]+)?(?:\?transport=(?:udp|tcp))?$~D',$turn)
            &&is_string($secret)&&strlen($secret)>=16){
            $user=(now()->addHour()->timestamp).':'.$uid.':'.$id;
            $servers[]=['urls'=>[$turn],'username'=>$user,
                'credential'=>base64_encode(hash_hmac('sha1',$user,$secret,true))];
        }
        return $servers;
    }
    public function state(object $u,string $id,int $after=0): array {
        $c=$this->room($u,$id);$uid=(int)$u->id;
        DB::table('friend_challenge_voice_signals')->where('challenge_id',$id)
            ->where('created_at','<',now()->subMinutes(10))->delete();
        $runs=DB::table('friend_challenge_runs')->where('challenge_id',$id)->get();
        $mine=$runs->firstWhere('user_id',$uid);
        $peer=$runs->first(fn($r)=>(int)$r->user_id!==$uid);
        if(!$mine||!$peer)Json::fail('voice_room_closed',409);
        $both=(bool)$mine->voice_joined&&(bool)$peer->voice_joined;
        $signals=$both?DB::table('friend_challenge_voice_signals')->where('challenge_id',$id)
            ->where('generation',$c->voice_generation)->where('sender_id','!=',$uid)
            ->where('id','>',$after)->orderBy('id')->limit(60)->get()->map(fn($r)=>[
                'id'=>(int)$r->id,'kind'=>$r->kind,'payload'=>Json::read($r->payload)])->all():[];
        return ['generation'=>(int)$c->voice_generation,'local_joined'=>(bool)$mine->voice_joined,
            'local_muted'=>(bool)$mine->voice_muted,'peer_joined'=>(bool)$peer->voice_joined,
            'peer_muted'=>(bool)$peer->voice_muted,'initiator'=>(int)$c->creator_id===$uid,
            'signals'=>$signals,'ice_servers'=>$both?$this->ice($uid,$id):[]];
    }
    public function action(object $u,string $id,array $d): array {
        $uid=(int)$u->id;
        DB::transaction(function()use($u,$uid,$id,$d){
            $c=$this->room($u,$id,true);
            $runs=DB::table('friend_challenge_runs')->where('challenge_id',$id)->lockForUpdate()->get();
            $mine=$runs->firstWhere('user_id',$uid);
            if(!$mine)Json::fail('voice_room_closed',409);
            $action=$d['action'];
            if($action==='join'||$action==='leave'){
                $joined=$action==='join';
                if((bool)$mine->voice_joined!==$joined){
                    DB::table('friend_challenge_runs')->where('id',$mine->id)->update([
                        'voice_joined'=>$joined,'voice_muted'=>true,'updated_at'=>now()]);
                    DB::table('friend_challenges')->where('id',$id)->increment('voice_generation');
                    DB::table('friend_challenge_voice_signals')->where('challenge_id',$id)->delete();
                }
                return;
            }
            if(!$mine->voice_joined)Json::fail('voice_consent_required',409);
            if($action==='restart'){
                if((int)($d['generation']??-1)!==(int)$c->voice_generation)return;
                // One generation reset wins concurrent reconnect requests.
                DB::table('friend_challenges')->where('id',$id)->increment('voice_generation');
                DB::table('friend_challenge_voice_signals')->where('challenge_id',$id)->delete();
                return;
            }
            if($action==='mute'){
                DB::table('friend_challenge_runs')->where('id',$mine->id)->update([
                    'voice_muted'=>(bool)($d['muted']??true),'updated_at'=>now()]);
                return;
            }
            if($runs->count()!==2||!$runs->every(fn($r)=>(bool)$r->voice_joined)||
                (int)($d['generation']??-1)!==(int)$c->voice_generation)Json::fail('voice_peer_not_ready',409);
            $kind=$d['kind']??'';$payload=$d['payload']??[];
            if(!in_array($kind,['offer','answer','ice'],true))Json::fail('voice_invalid_signal',422);
            if($kind==='offer'&&(int)$c->creator_id!==$uid)Json::fail('voice_invalid_sender',403);
            if($kind==='answer'&&(int)$c->creator_id===$uid)Json::fail('voice_invalid_sender',403);
            if($kind==='ice'){
                $candidate=$payload['candidate']??null;
                if(!is_string($candidate)||strlen($candidate)>2048||
                    !is_numeric($payload['sdpMLineIndex']??null))Json::fail('voice_invalid_signal',422);
                $payload=['candidate'=>$candidate,'sdpMid'=>substr((string)($payload['sdpMid']??''),0,50),
                    'sdpMLineIndex'=>(int)$payload['sdpMLineIndex']];
            }else{
                $sdp=$payload['sdp']??null;
                if(!is_string($sdp)||strlen($sdp)>24000||!str_starts_with($sdp,'v=0')||
                    preg_match('/^m=video\s/im',$sdp))Json::fail('voice_audio_only',422);
                $payload=['sdp'=>$sdp];
                $prior=DB::table('friend_challenge_voice_signals')->where('challenge_id',$id)
                    ->where('generation',$c->voice_generation)->where('kind',$kind)->first();
                if($prior){
                    if((int)$prior->sender_id===$uid&&Json::read($prior->payload)===$payload)return;
                    Json::fail('voice_signal_already_sent',409);
                }
            }
            if($kind==='ice'&&DB::table('friend_challenge_voice_signals')->where('challenge_id',$id)
                ->where('generation',$c->voice_generation)->where('sender_id',$uid)->where('kind','ice')->get(['payload'])
                ->contains(fn($signal)=>Json::read($signal->payload)===$payload))return;
            if(DB::table('friend_challenge_voice_signals')->where('challenge_id',$id)
                ->where('generation',$c->voice_generation)->count()>=160)
                Json::fail('voice_signal_limit',429);
            DB::table('friend_challenge_voice_signals')->insert([
                'challenge_id'=>$id,'sender_id'=>$uid,'generation'=>$c->voice_generation,
                'kind'=>$kind,'payload'=>Json::encode($payload),'created_at'=>now()]);
        },3);
        return $this->state($u,$id,(int)($d['after']??0));
    }
}
