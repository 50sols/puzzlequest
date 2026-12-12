<?php
namespace App\Http\Controllers;

use App\Services\TesterProgram;
use Illuminate\Http\Request;

final class TesterController extends Controller {
    public function __construct(private TesterProgram $testing){}
    private function uid(Request $r): int {
        return (int)$r->attributes->get('player')->id;
    }
    public function status(Request $r){
        return response()->json($this->testing->status($this->uid($r)))
            ->header('Cache-Control','private, no-store');
    }
    public function heartbeat(Request $r){
        return response()->json($this->testing->heartbeat($this->uid($r)))
            ->header('Cache-Control','no-store');
    }
    public function feedback(Request $r){
        $d=$r->validate(['feedback'=>'required|string|min:20|max:2000']);
        return response()->json($this->testing->feedback($this->uid($r),$d['feedback']));
    }
    public function claim(Request $r){
        return response()->json(['chest'=>$this->testing->claim($this->uid($r))])
            ->header('Cache-Control','no-store');
    }
}
