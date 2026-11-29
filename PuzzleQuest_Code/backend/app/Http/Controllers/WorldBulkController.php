<?php
namespace App\Http\Controllers;

use App\Services\WorldBulkImport;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;

final class WorldBulkController extends Controller {
    private function actor(Request $r): object {
        $a=$r->attributes->get('admin');
        abort_unless($a && in_array($a->role,['owner','content'],true),403);
        return $a;
    }
    public function index(Request $r){
        $this->actor($r);
        return response()->view('admin.world-bulk')->header('Cache-Control','no-store');
    }
    public function template(Request $r){
        $this->actor($r);
        return response()->download(resource_path('product/world-bulk-template.json'),
            'world-bulk-template.json',['Cache-Control'=>'no-store']);
    }
    public function prompt(Request $r){
        $this->actor($r);
        return response()->download(resource_path('product/world-bulk-chatgpt-prompt.md'),
            'PuzzleQuest-ChatGPT-Bulk-Prompt.md',['Cache-Control'=>'no-store']);
    }
    public function upload(Request $r,WorldBulkImport $bulk){
        $actor=$this->actor($r);
        $d=$r->validate(['mode'=>'required|in:preview,import','bundle'=>'required|file|max:524288',
            'expected_sha256'=>'required_if:mode,import|nullable|regex:/^[a-f0-9]{64}$/D',
            'confirm_world_id'=>'required_if:mode,import|nullable|regex:/^[a-z0-9_]{3,70}$/D',
            'draft_only'=>'exclude_unless:mode,import|required|accepted']);
        $path=$r->file('bundle')->getRealPath();
        try{
            if($d['mode']==='preview')
                return response()->json($bulk->preview($path))->header('Cache-Control','no-store');
            $info=$bulk->preview($path);
            if(($d['confirm_world_id']??'')!==$info['world']['id'])
                throw ValidationException::withMessages(['confirm_world_id'=>'اكتب معرف العالم المعروض بالضبط.']);
            $lock=Cache::lock('puzzlequest-bulk-'.$info['world']['id'],900);
            if(!$lock->get())abort(409,'هناك استيراد آخر لنفس العالم.');
            try{return response()->json($bulk->import($path,$d['expected_sha256'],(int)$actor->id),201)
                    ->header('Cache-Control','no-store');}
            finally{$lock->release();}
        }catch(\RuntimeException $e){
            throw ValidationException::withMessages(['bundle'=>$e->getMessage()]);
        }
    }
}
