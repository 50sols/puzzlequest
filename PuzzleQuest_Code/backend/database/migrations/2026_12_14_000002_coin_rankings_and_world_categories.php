<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void {
        Schema::table('wallets',function(Blueprint $table) {
            $table->unsignedBigInteger('lifetime_coins')->default(0)->index();
        });
        Schema::table('users',function(Blueprint $table) {
            $table->string('country_code',2)->nullable()->index();
        });
        Schema::create('world_categories',function(Blueprint $table) {
            $table->string('id',36)->primary();
            $table->json('title');
            $table->unsignedInteger('position')->default(0);
            $table->string('image_path')->nullable();
            $table->boolean('published')->default(true);
            $table->timestamps();
        });
        Schema::table('worlds',function(Blueprint $table) {
            $table->string('category_id',36)->default('magic')->index();
        });
        $categories=[
            ['nature','الطبيعة والحدائق','Nature & Gardens'],
            ['winter','الثلوج والشتاء','Snow & Winter'],
            ['deserts','الصحاري والآثار','Deserts & Ancient Wonders'],
            ['magic','الممالك السحرية','Magical Kingdoms'],
            ['oceans','المحيطات والجزر','Oceans & Islands'],
            ['cities','المدن والمغامرات','Cities & Adventures'],
        ];
        foreach($categories as $index=>$category)DB::table('world_categories')->insert([
            'id'=>$category[0],
            'title'=>json_encode(['ar'=>$category[1],'en'=>$category[2]],JSON_UNESCAPED_UNICODE),
            'position'=>$index+1,'published'=>true,'created_at'=>now(),'updated_at'=>now()
        ]);
        foreach(DB::table('worlds')->pluck('id') as $worldId){
            $category=str_contains($worldId,'snow')?'winter':(
                str_contains($worldId,'desert')?'deserts':(
                str_contains($worldId,'green')?'nature':'magic'));
            DB::table('worlds')->where('id',$worldId)->update(['category_id'=>$category]);
        }
        // Backfill lifetime verified POSITIVE earnings (not balance and
        // not the starter gift). Re-running is prevented by migrations ledger.
        DB::table('ledger')->where('reference','!=','initial')
            ->orderBy('id')->chunk(500,function($rows) {
                $sums=[];
                foreach($rows as $row){
                    $delta=json_decode($row->delta,true);
                    $coins=max(0,(int)($delta['coins']??0));
                    if($coins)$sums[$row->user_id]=($sums[$row->user_id]??0)+$coins;
                }
                foreach($sums as $uid=>$coins)
                    DB::table('wallets')->where('user_id',$uid)->increment('lifetime_coins',$coins);
            });
        // Obsolete 10-coin crown must not appear as a 10,000-coin trophy.
        DB::table('claims')->where('type','achievement')
            ->where('reference','crown_10_coins')->delete();
        foreach(DB::table('wallets')->where('lifetime_coins','>=',10000)->pluck('user_id') as $uid)
            DB::table('claims')->insertOrIgnore(['user_id'=>$uid,'type'=>'achievement',
                'reference'=>'crown_10000_coins','created_at'=>now()]);
    }
    public function down(): void {
        throw new RuntimeException('Player wallet and category upgrades are forward-only.');
    }
};
