<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;

return new class extends Migration {
    public function up(): void {
        // General challenges have no stage or revision. Existing stage-specific
        // live/async records retain both foreign keys and their original values.
        foreach (['level_id','revision_id'] as $column) {
            $definition=collect(Schema::getColumns('friend_challenges'))->firstWhere('name',$column);
            if ($definition && !$definition['nullable']) {
                Schema::table('friend_challenges', function(Blueprint $t) use($column) {
                    if($column==='level_id') $t->string('level_id')->nullable()->change();
                    else $t->uuid('revision_id')->nullable()->change();
                });
            }
        }
        foreach(['general_stages','general_stars'] as $column){
            if(!Schema::hasColumn('friend_challenge_runs',$column)){
                Schema::table('friend_challenge_runs',fn(Blueprint $t)=>$t->unsignedInteger($column)->nullable());
            }
        }
        if(!Schema::hasIndex('friend_challenges','arena_mode_state_deadline')){
            Schema::table('friend_challenges',fn(Blueprint $t)=>$t->index(['mode','state','expires_at'],'arena_mode_state_deadline'));
        }
        if(!Schema::hasIndex('attempts','arena_verified_window')){
            Schema::table('attempts',fn(Blueprint $t)=>$t->index(['user_id','state','rank_verified','completed_at'],'arena_verified_window'));
        }
        // Old unstarted sessions use the previous 10-minute protocol. Close
        // neutrally so clients cannot mix readiness protocols during upgrade.
        DB::table('friend_challenges')->where('mode','live')->whereIn('state',['pending','accepted'])->where('start_confirmed',false)
            ->update(['state'=>'cancelled','finish_reason'=>'protocol_upgrade','winner_id'=>null,'finished_at'=>now(),'updated_at'=>now()]);
    }
    public function down(): void {
        throw new RuntimeException('Forward-only challenge migration; use verified backup recovery.');
    }
};
