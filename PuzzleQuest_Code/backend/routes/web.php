<?php

use Illuminate\Support\Facades\{Route,DB};
use Illuminate\Http\Request;
use App\Http\Controllers\AdminController;
Route::get('/',fn()=>redirect('/admin'));
// Shareable friend invitation. No player identity is disclosed publicly.
Route::get('/f/{code}',function(string $code){
    return response()->view('friend-invite',['code'=>$code],200)
        ->header('Cache-Control','public,max-age=120')
        ->header('X-Content-Type-Options','nosniff')
        ->header('Referrer-Policy','no-referrer');
})->where('code','[0-9]{10}')->middleware('throttle:60,1');
Route::get('/world-categories/{id}/image',
    [\App\Http\Controllers\WorldCategoryController::class,'image'])
    ->where('id','[a-z][a-z0-9_-]*')->middleware('throttle:api');
Route::get('/health',function(){try{DB::select('SELECT 1');$ready=is_file(storage_path('installed.lock'));return response()->json(['application'=>$ready?'ready':'not_installed','database'=>'reachable','version'=>app(\App\Services\Updates::class)->version()],$ready?200:503);}catch(\Throwable $e){return response()->json(['application'=>'unavailable'],503);}});
// Public app-ads.txt must be plain text and accessible without an admin session.
Route::get('/app-ads.txt', function () {
    return response(app(\App\Services\AppAdsTxt::class)->content(), 200, [
        'Content-Type' => 'text/plain; charset=utf-8',
        'Cache-Control' => 'public, max-age=300',
    ]);
});
Route::get('/admin/login',[AdminController::class,'login']);Route::post('/admin/login',[AdminController::class,'authenticate'])->middleware('throttle:admin-login');
Route::middleware('administrator')->group(function(){
    $categories=\App\Http\Controllers\WorldCategoryController::class;
    Route::get('/admin/world-categories',[$categories,'index']);
    Route::get('/admin/performance-center',[\App\Http\Controllers\PerformanceCenterController::class,'index'])->middleware('throttle:30,1');
    Route::post('/admin/performance-center',[\App\Http\Controllers\PerformanceCenterController::class,'save'])->middleware('throttle:admin-login');
    Route::get('/admin/performance-center/capacity',[\App\Http\Controllers\PerformanceCenterController::class,'index'])->middleware('throttle:30,1');
    Route::post('/admin/performance-center/capacity',[\App\Http\Controllers\PerformanceCenterController::class,'saveCapacity'])->middleware('throttle:admin-login');
    Route::get('/admin/system-update-status',[AdminController::class,'updateStatus'])->middleware('throttle:30,1');
    Route::post('/admin/system-update-recovery',[AdminController::class,'recoverUpdate'])->middleware('throttle:admin-login');
    Route::post('/admin/system-update-backup/{id}',[AdminController::class,'downloadRecoveryBackup'])->whereUuid('id')->middleware('throttle:admin-login');
    Route::get('/admin/catalog-visibility',[\App\Http\Controllers\CatalogVisibilityController::class,'index'])->middleware('throttle:30,1');
    Route::post('/admin/world-categories',[$categories,'save']);
    Route::post('/admin/world-categories/assign',[$categories,'assign']);
    Route::post('/admin/world-categories/update-policy',[$categories,'updatePolicy']);
    Route::post('/admin/world-categories/voice-policy',[$categories,'voicePolicy']);
Route::get('/admin',[AdminController::class,'page']);Route::get('/admin/module/{module}',[AdminController::class,'page'])->whereNumber('module');Route::post('/admin/module/{module}',[AdminController::class,'action'])->whereNumber('module');Route::get('/admin/visual-studio',[\App\Http\Controllers\VisualStudioController::class,'index']);
Route::get('/admin/visual-studio/bulk',[\App\Http\Controllers\WorldBulkController::class,'index']);
Route::get('/admin/visual-studio/bulk/template',[\App\Http\Controllers\WorldBulkController::class,'template']);
Route::get('/admin/visual-studio/bulk/prompt',[\App\Http\Controllers\WorldBulkController::class,'prompt']);
Route::post('/admin/visual-studio/bulk',[\App\Http\Controllers\WorldBulkController::class,'upload'])->middleware('throttle:world-bulk');
Route::get('/admin/visual-studio/bulk/jobs/current',[\App\Http\Controllers\WorldBulkController::class,'current']);
Route::post('/admin/visual-studio/bulk/jobs/begin',[\App\Http\Controllers\WorldBulkController::class,'begin'])->middleware('throttle:world-bulk-begin');
Route::post('/admin/visual-studio/bulk/jobs/{id}/advance',[\App\Http\Controllers\WorldBulkController::class,'advance'])->whereUuid('id')->middleware('throttle:world-bulk-step');
Route::post('/admin/visual-studio',[\App\Http\Controllers\VisualStudioController::class,'action']);
Route::get('/admin/visual-studio/media/{id}',[\App\Http\Controllers\VisualStudioController::class,'media'])->whereUuid('id');
Route::get('/admin/visual-studio/bundled',[\App\Http\Controllers\VisualStudioController::class,'bundledPreview']);
Route::get('/admin/visual-studio/master/{id}',[\App\Http\Controllers\VisualStudioController::class,'master'])->whereUuid('id');
Route::get('/admin/visual-studio/revision-assets/{id}',[\App\Http\Controllers\VisualStudioController::class,'revisionAssets'])->whereUuid('id');
Route::get('/admin/visual-studio/piece/{id}/{file}',[\App\Http\Controllers\VisualStudioController::class,'piece'])->whereUuid('id')->where('file','.*');
Route::post('/admin/push-test',[\App\Http\Controllers\AdminPushTestController::class,'send'])->middleware('throttle:admin-push-test');Route::post('/admin/logout',[AdminController::class,'logout']);Route::post('/admin/reauth',[AdminController::class,'reauth'])->middleware('throttle:admin-login');Route::get('/admin/backups/{name}',[AdminController::class,'downloadBackup']);Route::get('/admin/support/{id}/image',[AdminController::class,'supportImage']);});
foreach(['privacy','terms','delete-account','help']as$slug)Route::get('/'.$slug,function(Request $r)use($slug){$locale=$r->query('lang','ar');abort_unless(in_array($locale,['ar','en'],true),404);$doc=DB::table('legal_documents')->where('slug',$slug)->where('locale',$locale)->where('approved',true)->whereNotNull('published_at')->first();return response()->view('legal',['document'=>$doc,'slug'=>$slug,'locale'=>$locale],$doc?200:503);});

// Owner-only desktop pairing. Session CSRF + fresh admin reauthentication required.
Route::middleware('administrator')->group(function(){
    Route::get('/admin/studio',[\App\Http\Controllers\StudioPairingController::class,'index']);
    Route::post('/admin/studio/tokens',[\App\Http\Controllers\StudioPairingController::class,'create'])->middleware('throttle:admin-login');
    Route::post('/admin/studio/tokens/{id}/revoke',[\App\Http\Controllers\StudioPairingController::class,'revoke'])->middleware('throttle:admin-login');
});
