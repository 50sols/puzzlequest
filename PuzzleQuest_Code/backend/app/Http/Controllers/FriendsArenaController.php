<?php
namespace App\Http\Controllers;
use App\Services\FriendsArena;
use Illuminate\Http\Request;

final class FriendsArenaController extends Controller {
    public function __construct(private FriendsArena $arena) {}
    private function u(Request $request): object {return $request->attributes->get('player');}
    private function noStore(array $payload) {
        return response()->json($payload)->header('Cache-Control','private, no-store');
    }
    public function me(Request $r) {return $this->noStore($this->arena->me($this->u($r)));}
    public function friends(Request $r) {return $this->noStore($this->arena->friends($this->u($r)));}
    public function request(Request $r) {
        $d=$r->validate(['friend_id'=>'required|regex:/^[0-9]{10}$/D']);
        return $this->noStore($this->arena->send($this->u($r),$d['friend_id']));
    }
    public function accept(Request $r,string $id) {return $this->noStore($this->arena->requestDecision($this->u($r),$id,true));}
    public function decline(Request $r,string $id) {return $this->noStore($this->arena->requestDecision($this->u($r),$id,false));}
    public function remove(Request $r,int $id) {return $this->noStore($this->arena->remove($this->u($r),$id));}
    public function block(Request $r,int $id) {return $this->noStore($this->arena->block($this->u($r),$id));}
    public function unblock(Request $r,int $id) {return $this->noStore($this->arena->unblock($this->u($r),$id));}
    public function heartbeat(Request $r) {
        $d=$r->validate(['invisible'=>'sometimes|boolean']);
        return $this->noStore($this->arena->heartbeat($this->u($r),$d['invisible']??null));
    }
    public function voiceState(Request $r,string $id) {
        $d=$r->validate(['after'=>'sometimes|integer|min:0']);
        return $this->noStore(app(\App\Services\ArenaVoice::class)->state($this->u($r),$id,(int)($d['after']??0)));
    }
    public function voiceAction(Request $r,string $id) {
        $d=$r->validate(['action'=>'required|in:join,leave,mute,signal,restart',
            'muted'=>'sometimes|boolean','generation'=>'sometimes|integer|min:0',
            'kind'=>'sometimes|in:offer,answer,ice','payload'=>'sometimes|array','after'=>'sometimes|integer|min:0']);
        return $this->noStore(app(\App\Services\ArenaVoice::class)->action($this->u($r),$id,$d));
    }
    public function liveFeed(Request $r) {return $this->noStore($this->arena->liveFeed($this->u($r)));}
    public function ready(Request $r,string $id) {
        $d=$r->validate(['ack_start_at_ms'=>'nullable|integer|min:1']);
        return $this->noStore($this->arena->ready($this->u($r),$id,isset($d['ack_start_at_ms'])?(int)$d['ack_start_at_ms']:null));
    }
    public function challenges(Request $r) {return $this->noStore($this->arena->challenges($this->u($r)));}
    public function detail(Request $r,string $id) {return $this->noStore($this->arena->detail($this->u($r),$id));}
    public function create(Request $r) {
        $d=$r->validate([
            'friend_user_id'=>'required|integer|min:1',
            'level_id'=>'required_unless:mode,general|nullable|string|max:100',
            'mode'=>'required|in:live,async,general'
        ]);
        return $this->noStore($this->arena->createChallenge($this->u($r),$d['friend_user_id'],$d['level_id']??null,$d['mode']));
    }
    public function challengeAccept(Request $r,string $id) {return $this->noStore($this->arena->decision($this->u($r),$id,'accept'));}
    public function challengeDecline(Request $r,string $id) {return $this->noStore($this->arena->decision($this->u($r),$id,'decline'));}
    public function challengeCancel(Request $r,string $id) {return $this->noStore($this->arena->decision($this->u($r),$id,'cancel'));}
    public function start(Request $r,string $id) {return $this->noStore($this->arena->start($this->u($r),$id));}
    public function liveHeartbeat(Request $r,string $id) {
        return $this->noStore($this->arena->liveHeartbeat($this->u($r),$id));
    }
    public function forfeit(Request $r,string $id) {
        $d=$r->validate(['setup_abort'=>'sometimes|boolean']);
        return $this->noStore($this->arena->forfeit($this->u($r),$id,(bool)($d['setup_abort']??false)));
    }
}
