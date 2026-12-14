<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void {
        foreach ([
            'friend_challenges'=>[
                'start_at_ms'=>fn(Blueprint $t)=>$t->unsignedBigInteger('start_at_ms')->nullable(),
                'start_confirmed'=>fn(Blueprint $t)=>$t->boolean('start_confirmed')->default(false),
                'voice_generation'=>fn(Blueprint $t)=>$t->unsignedInteger('voice_generation')->default(0),
            ],
            'friend_challenge_runs'=>[
                'ready_at'=>fn(Blueprint $t)=>$t->timestamp('ready_at')->nullable(),
                'start_ack_ms'=>fn(Blueprint $t)=>$t->unsignedBigInteger('start_ack_ms')->nullable(),
                'voice_joined'=>fn(Blueprint $t)=>$t->boolean('voice_joined')->default(false),
                'voice_muted'=>fn(Blueprint $t)=>$t->boolean('voice_muted')->default(true),
            ],
        ] as $table=>$columns) {
            foreach ($columns as $column=>$definition) {
                if (!Schema::hasColumn($table,$column)) Schema::table($table,$definition);
            }
        }
        if (!Schema::hasTable('friend_challenge_voice_signals')) Schema::create('friend_challenge_voice_signals', function(Blueprint $table) {
            $table->bigIncrements('id');
            $table->uuid('challenge_id');
            $table->unsignedBigInteger('sender_id');
            $table->unsignedInteger('generation');
            $table->string('kind',16);
            $table->json('payload');
            $table->timestamp('created_at');
            $table->index(['challenge_id','generation','id'],'arena_signal_cursor');
        });
        // Never mix the legacy independently-started clocks with the new
        // two-party protocol. Preserve their audit history without a win.
        DB::table('friend_challenges')->where('mode','live')->where('state','accepted')
            ->where('start_confirmed',false)->whereNull('start_at_ms')
            ->update(['state'=>'cancelled','finish_reason'=>'protocol_upgrade',
                'finished_at'=>now(),'updated_at'=>now()]);
    }
    public function down(): void {
        throw new RuntimeException('Live arena synchronization is a forward-only migration; use verified recovery.');
    }
};
