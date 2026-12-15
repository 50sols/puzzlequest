<?php

namespace App\Providers;

use Illuminate\Support\ServiceProvider;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Support\Facades\{RateLimiter,DB,Schema};

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function boot(): void
    {
        // A single listener per application boot. No SQL text/bindings are
        // copied or retained; only sampled API requests accumulate counters.
        try{DB::listen(static function(\Illuminate\Database\Events\QueryExecuted $event){
            if(!app()->bound('request'))return;
            $request=app('request');$sample=$request->attributes->get('pq_sql_sample');
            if(!is_array($sample))return;
            $sample['count']++;$sample['ms']+=(float)$event->time;
            if($event->time>=100)$sample['slow']++;
            $request->attributes->set('pq_sql_sample',$sample);
        });}catch(\Throwable $e){/* Installer and health checks must still work. */}
        // Observe real database queue attempts in the worker process. No job ID,
        // class, payload, exception text or per-job history is persisted.
        try{
            $started=null;$jobId=null;
            $database=static fn($event)=>config('queue.connections.'.$event->connectionName.'.driver')==='database';
            \Illuminate\Support\Facades\Event::listen(\Illuminate\Queue\Events\JobProcessing::class,
                static function($event)use(&$started,&$jobId,$database){
                    if(!$database($event))return;
                    $started=hrtime(true);$jobId=spl_object_id($event->job);
                    \App\Services\PerformanceMetrics::queueEvent('started');
                });
            \Illuminate\Support\Facades\Event::listen(\Illuminate\Queue\Events\JobProcessed::class,
                static function($event)use(&$started,&$jobId,$database){
                    if(!$database($event))return;
                    $ms=$started!==null&&$jobId===spl_object_id($event->job)?(hrtime(true)-$started)/1e6:null;
                    if(!$event->job->hasFailed())\App\Services\PerformanceMetrics::queueEvent($event->job->isReleased()?'released':'processed',$ms);
                    $started=null;$jobId=null;
                });
            \Illuminate\Support\Facades\Event::listen(\Illuminate\Queue\Events\JobExceptionOccurred::class,
                static function($event)use(&$started,&$jobId,$database){
                    if(!$database($event))return;
                    $ms=$started!==null&&$jobId===spl_object_id($event->job)?(hrtime(true)-$started)/1e6:null;
                    \App\Services\PerformanceMetrics::queueEvent('exception',$ms);
                    $started=null;$jobId=null;
                });
            \Illuminate\Support\Facades\Event::listen(\Illuminate\Queue\Events\JobFailed::class,
                static function($event)use($database){
                    if($database($event))\App\Services\PerformanceMetrics::queueEvent('failed');
                });
        }catch(\Throwable $e){/* Monitoring registration must not block boot. */}
        RateLimiter::for('api',fn($r)=>Limit::perMinute(180)->by(hash('sha256',$r->bearerToken()?:$r->ip())));
        RateLimiter::for('identity',fn($r)=>Limit::perMinute(12)->by($r->ip()));
        RateLimiter::for('ssv',fn($r)=>Limit::perMinute(600)->by($r->ip()));
        RateLimiter::for('admin-login',fn($r)=>Limit::perMinute(5)->by($r->ip()));
        RateLimiter::for('admin-push-test',function($r){
            // Route throttle may run before the administrator middleware,
            // so use the authenticated session ID rather than shared office IP.
            $id=$r->session()->get('admin_id') ?? $r->ip();
            return [Limit::perMinute(2)->by('test-push-minute:'.$id),
                Limit::perDay(5)->by('test-push-day:'.$id)];
        });
        // Bulk ZIP scans can be repeated during editing. Separate the cheap
        // preview and the destructive import budgets, and scope both to an
        // authenticated administrator rather than a shared cPanel office IP.
        RateLimiter::for('world-bulk-begin',fn($r)=>Limit::perMinute(5)
            ->by('pq:bulk-begin:'.($r->session()->get('admin_id')??$r->ip())));
        RateLimiter::for('world-bulk-step',fn($r)=>Limit::perMinute(40)
            ->by('pq:bulk-step:'.($r->session()->get('admin_id')??$r->ip())));
        RateLimiter::for('world-bulk',function($r){
            $actor=$r->attributes->get('admin');
            $identity=$actor ? 'admin:'.$actor->id : 'ip:'.$r->ip();
            $import=$r->input('mode')==='import';
            return Limit::perMinute($import?3:12)
                ->by('puzzlequest:world-bulk:'.($import?'import:':'preview:').$identity);
        });
        if(is_file(storage_path('installed.lock'))){
            try{if(is_file(storage_path('installed.lock'))){
                $settings=app(\App\Services\Settings::class)->many(['legal_approved','delete_enabled','google_client_id','release_public_key','ad_units','offer_prices','daily_rewards','building_prices','smtp','performance_policy','performance_auto_state']);
                config(['puzzlequest.performance'=>\App\Services\PerformancePolicy::normalize($settings['performance_policy']??[]),
                    'puzzlequest.performance_auto'=>$settings['performance_auto_state']??[]]);
                foreach(['legal_approved','delete_enabled']as$key){$value=($settings[$key]??null);if($value!==null)config(['puzzlequest.'.$key=>$value]);}
                foreach(['google_client_id','release_public_key','ad_units']as$key){$value=($settings[$key]??null);if($value!==null)config(['puzzlequest.'.$key=>$value]);}
                $prices=($settings['offer_prices']??[]);$offers=config('puzzlequest.rules.store.offers');foreach($offers as&$offer)if(isset($prices[$offer['id']]))$offer['price_coins']=(int)$prices[$offer['id']];unset($offer);config(['puzzlequest.rules.store.offers'=>$offers]);
                if($daily=($settings['daily_rewards']??null))config(['puzzlequest.rules.daily_reward.days'=>$daily]);
                $buildingPrices=($settings['building_prices']??[]);$buildings=config('puzzlequest.rules.village.buildings');foreach($buildings as$id=>&$building)foreach($building['transitions']as&$transition)if(isset($buildingPrices[$id.':'.$transition['to_stage']]))$transition['price_coins']=(int)$buildingPrices[$id.':'.$transition['to_stage']];unset($building,$transition);config(['puzzlequest.rules.village.buildings'=>$buildings]);
                if($smtp=($settings['smtp']??null))config(['mail.default'=>'smtp','mail.mailers.smtp.host'=>$smtp['host'],'mail.mailers.smtp.port'=>$smtp['port'],'mail.mailers.smtp.username'=>$smtp['username'],'mail.mailers.smtp.password'=>$smtp['password'],'mail.mailers.smtp.scheme'=>$smtp['scheme']??'smtp','mail.from.address'=>$smtp['from'],'mail.from.name'=>'PuzzleQuest']);
            }}catch(\Throwable $e){/* Health/installer expose availability without leaking database credentials. */}
        }
    }

    /**
     * Bootstrap any application services.
     */
    public function register(): void
    {
        //
    }
}
