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
        return response()->view('admin.world-bulk',['canPublish'=>$this->actor($r)->role==='owner'])->header('Cache-Control','no-store');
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
        // Authorization must precede validation and ZIP parsing to avoid
        // leaking details of the privileged publishing operation.
        if($r->input('mode')==='import_publish')
            abort_unless($actor->role==='owner',403);
        $d=$r->validate(['mode'=>'required|in:preview,import,import_publish','bundle'=>'required|file|max:524288',
            'expected_sha256'=>'required_unless:mode,preview|nullable|regex:/^[a-f0-9]{64}$/D',
            'confirm_world_id'=>'required_unless:mode,preview|nullable|regex:/^[a-z0-9_]{3,70}$/D',
            'draft_only'=>'exclude_unless:mode,import|required_if:mode,import|accepted',
            'publish_qa'=>'exclude_unless:mode,import_publish|required_if:mode,import_publish|accepted',
            'publish_confirm'=>'exclude_unless:mode,import_publish|required_if:mode,import_publish|accepted',
            'update_existing'=>'nullable|boolean']);
        $path=$r->file('bundle')->getRealPath();
        try{
            if($d['mode']==='preview')
                return response()->json($bulk->preview($path))->header('Cache-Control','no-store');
            $publish=$d['mode']==='import_publish';
            if($publish){
                abort_unless($actor->role==='owner',403);
                if(time()-(int)$r->session()->get('admin_reauth_at',0)>600)
                    throw ValidationException::withMessages(['reauth'=>'أكد كلمة مرور المالك مجددًا قبل النشر الكامل.']);
            }
            $info=$bulk->preview($path);
            if(($d['confirm_world_id']??'')!==$info['world']['id'])
                throw ValidationException::withMessages(['confirm_world_id'=>'اكتب معرف العالم المعروض بالضبط.']);
            $updating=(bool)($info['existing_world']??false);
            if($updating){
                abort_unless($actor->role==='owner',403);
                if(!$r->boolean('update_existing'))
                    throw ValidationException::withMessages(['update_existing'=>'وافق على تحديث العالم الموجود أولًا.']);
                if(time()-(int)$r->session()->get('admin_reauth_at',0)>600)
                    throw ValidationException::withMessages(['reauth'=>'أعد تأكيد كلمة مرور المالك قبل تحديث عالم موجود.']);
            }
            $lock=Cache::lock('puzzlequest-bulk-'.$info['world']['id'],900);
            if(!$lock->get())abort(409,'هناك استيراد آخر لنفس العالم.');
            try{return response()->json($bulk->import($path,$d['expected_sha256'],(int)$actor->id,$publish,$updating),$updating?200:201)
                    ->header('Cache-Control','no-store');}
            finally{$lock->release();}
        }catch(\RuntimeException $e){
            throw ValidationException::withMessages(['bundle'=>$e->getMessage()]);
        }
    }
}
