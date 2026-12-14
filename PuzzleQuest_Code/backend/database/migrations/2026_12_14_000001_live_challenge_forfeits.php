<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void {
        Schema::table('friend_challenge_runs', function(Blueprint $table) {
            $table->timestamp('last_seen_at')->nullable()->index();
        });
        Schema::table('friend_challenges', function(Blueprint $table) {
            $table->string('finish_reason',24)->nullable();
        });
    }
    public function down(): void {
        // Retain player match audit records. Restore a verified backup if needed.
        throw new RuntimeException('Live challenge audit migration is forward-only.');
    }
};
