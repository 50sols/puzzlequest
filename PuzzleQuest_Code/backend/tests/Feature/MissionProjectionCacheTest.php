<?php
namespace Tests\Feature;

use App\Services\{Identity,Rewards};
use Database\Seeders\DatabaseSeeder;
use Illuminate\Support\Facades\{Cache,DB,File};
use Illuminate\Support\Str;
use Tests\TestCase;

/** Exercise the real file store outside RefreshDatabase's enclosing transaction. */
final class MissionProjectionCacheTest extends TestCase {
    private string $cachePath;
    protected function setUp(): void {
        parent::setUp();
        // Never migrate a persistent or externally configured database.
        $this->assertSame('sqlite',DB::connection()->getDriverName());
        $this->assertSame(':memory:',DB::connection()->getDatabaseName());
        $this->artisan('migrate:fresh',['--force'=>true])->assertSuccessful();
        $this->seed(DatabaseSeeder::class);
        $this->cachePath=sys_get_temp_dir().'/pq-mission-cache-'.Str::uuid();
        config(['cache.stores.file.path'=>$this->cachePath.'/data','cache.stores.file.lock_path'=>$this->cachePath.'/locks']);
        app('cache')->forgetDriver('file');
        $this->assertSame(0,DB::transactionLevel());
    }
    protected function tearDown(): void {
        if(isset($this->cachePath))File::deleteDirectory($this->cachePath);
        parent::tearDown();
    }
    private function player(): int {
        return (int)app(Identity::class)->guest(['device_name'=>'Cache test','platform'=>'android','device_id'=>(string)Str::uuid()])['player']['id'];
    }
    public function test_real_cache_hit_collision_and_commit_invalidation(): void {
        $one=$this->player();$two=$this->player();$service=app(Rewards::class);
        $rows=$service->missionProjection($one);
        $this->assertNotEmpty($rows);
        $key='pq:mission-display:v1:'.($one%2048);
        $cache=Cache::store('file');
        $this->assertSame($one,$cache->get($key)['uid']);
        DB::enableQueryLog();DB::flushQueryLog();
        $this->assertSame($rows,$service->missionProjection($one));
        $this->assertCount(0,DB::getQueryLog());DB::disableQueryLog();DB::flushQueryLog();
        $row=$cache->get($key);$row['uid']=$two;$row['missions'][0]['claimed']=true;
        $cache->put($key,$row,90);
        $this->assertFalse($service->missionProjection($one)[0]['claimed']);
        $mission=$rows[0];
        DB::transaction(function()use($one,$mission,$cache,$key){
            DB::table('claims')->insert(['user_id'=>$one,'type'=>'mission','reference'=>$mission['id'].':'.$mission['cycle'],'created_at'=>now()]);
            Rewards::invalidateMissionProjection($one);
            $this->assertNotNull($cache->get($key)); // after-commit, not before
        });
        $this->assertNull($cache->get($key));
        $this->assertTrue($service->missionProjection($one)[0]['claimed']);
        $this->assertFalse($service->missionProjection($two)[0]['claimed']);
    }
    public function test_invalidation_during_projection_prevents_stale_repopulation(): void {
        $uid=$this->player();$service=app(Rewards::class);$cache=Cache::store('file');
        $key='pq:mission-display:v1:'.($uid%2048);
        $invalidated=false;
        DB::listen(function($event)use($uid,&$invalidated){
            if(!$invalidated&&str_contains(strtolower($event->sql),'claims')){
                $invalidated=true;
                Rewards::invalidateMissionProjection($uid);
            }
        });
        $service->missionProjection($uid);
        $this->assertTrue($invalidated);
        $this->assertNull($cache->get($key));
        $this->assertIsString($cache->get($key.':generation'));
        $service->missionProjection($uid);
        $this->assertSame($cache->get($key.':generation'),$cache->get($key)['generation']);
    }
}
