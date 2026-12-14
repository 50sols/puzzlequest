<?php
namespace App\Http\Controllers;

use App\Services\Settings;
use App\Support\Json;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

final class WorldCategoryController extends Controller {
    private function authorizeEditor(Request $request): void {
        abort_unless(in_array($request->attributes->get('admin')->role,['owner','content'],true),403);
    }
    public function index(Request $request){
        $this->authorizeEditor($request);
        return view('admin.world-categories',[
            'admin'=>$request->attributes->get('admin'),
            'categories'=>DB::table('world_categories')->orderBy('position')->get(),
            'worlds'=>DB::table('worlds')->orderBy('position')->get(),
            'minAndroid'=>(int)app(Settings::class)->get('android_min_version_code',0),
            'arenaTurnUrl'=>app(Settings::class)->get('arena_turn_url',''),
            'arenaTurnConfigured'=>app(Settings::class)->get('arena_turn_secret')!==null,
            'androidUrl'=>app(Settings::class)->get('android_store_url',
                'https://play.google.com/store/apps/details?id=com.puzzlequest50sols.com'),
        ]);
    }
    public function save(Request $request){
        $this->authorizeEditor($request);
        $data=$request->validate([
            'id'=>['required','string','max:36','regex:/^[a-z][a-z0-9_-]*$/D'],
            'title_ar'=>'required|string|min:2|max:80',
            'title_en'=>'required|string|min:2|max:80',
            'position'=>'required|integer|min:1|max:1000',
            'published'=>'required|boolean',
            'image'=>'nullable|file|mimes:jpg,jpeg,png,webp|max:2048',
        ]);
        $existing=DB::table('world_categories')->where('id',$data['id'])->first();
        $path=$existing?->image_path;
        if($request->hasFile('image'))$path=$request->file('image')->store('world-categories','local');
        DB::table('world_categories')->updateOrInsert(['id'=>$data['id']],[
            'title'=>Json::encode(['ar'=>$data['title_ar'],'en'=>$data['title_en']]),
            'position'=>$data['position'],'published'=>$data['published'],
            'image_path'=>$path,'updated_at'=>now(),'created_at'=>$existing?->created_at??now()
        ]);
        app(Settings::class)->audit($request->attributes->get('admin')->id,
            'category.save',$data['id']);
        return back()->with('success','تم حفظ التصنيف.');
    }
    public function assign(Request $request){
        $this->authorizeEditor($request);
        $data=$request->validate([
            'world_id'=>'required|exists:worlds,id',
            'category_id'=>'required|exists:world_categories,id',
        ]);
        DB::table('worlds')->where('id',$data['world_id'])
            ->update(['category_id'=>$data['category_id'],'updated_at'=>now()]);
        app(Settings::class)->audit($request->attributes->get('admin')->id,
            'category.assign',$data['world_id'],['category'=>$data['category_id']]);
        return back()->with('success','تم نقل العالم إلى التصنيف.');
    }
    public function updatePolicy(Request $request){
        abort_unless($request->attributes->get('admin')->role==='owner',403);
        $data=$request->validate([
            'min_version_code'=>'required|integer|min:0|max:10000000',
            'store_url'=>['required','url','max:500','regex:/^https:\/\//i'],
        ]);
        $settings=app(Settings::class);
        $settings->set('android_min_version_code',$data['min_version_code']);
        $settings->set('android_store_url',$data['store_url']);
        $settings->set('android_version_configured_at',now()->toIso8601String());
        $settings->audit($request->attributes->get('admin')->id,'system.android_update_policy');
        return back()->with('success','تم تحديث سياسة إصدار Android. لا ترفع الحد الأدنى قبل نشر الإصدار بالمتجر.');
    }
    public function voicePolicy(Request $request){
        abort_unless($request->attributes->get('admin')->role==='owner',403);
        $data=$request->validate([
            'turn_url'=>['nullable','string','max:200','regex:/^turns?:[a-zA-Z0-9.\\-]+(?::[0-9]+)?(?:\\?transport=(?:udp|tcp))?$/D'],
            'turn_secret'=>'nullable|string|min:16|max:250','clear_turn'=>'sometimes|boolean',
        ]);
        $settings=app(Settings::class);
        if($data['clear_turn']??false){
            $settings->set('arena_turn_url','');$settings->set('arena_turn_secret',null,true);
        }else{
            $settings->set('arena_turn_url',$data['turn_url']??'');
            if(!empty($data['turn_secret']))$settings->set('arena_turn_secret',$data['turn_secret'],true);
        }
        $settings->audit($request->attributes->get('admin')->id,'system.arena_voice_policy');
        return back()->with('success','تم حفظ إعداد الاتصال الصوتي.');
    }
    public function image(string $id){
        $category=DB::table('world_categories')->where('id',$id)->where('published',true)->first();
        abort_unless($category&&$category->image_path&&
            Storage::disk('local')->exists($category->image_path),404);
        return response()->file(Storage::disk('local')->path($category->image_path),[
            'Content-Type'=>Storage::disk('local')->mimeType($category->image_path),
            'Cache-Control'=>'public, max-age=600',
            'X-Content-Type-Options'=>'nosniff',
        ]);
    }
}
