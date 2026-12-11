<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void {
        Schema::create('friend_codes', function (Blueprint $t) {
            $t->foreignId('user_id')->primary()->constrained()->cascadeOnDelete();
            $t->string('code',10)->unique();
            $t->timestamps();
        });
        Schema::create('friend_requests', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignId('user_low')->constrained('users')->cascadeOnDelete();
            $t->foreignId('user_high')->constrained('users')->cascadeOnDelete();
            $t->foreignId('sender_id')->constrained('users')->cascadeOnDelete();
            $t->foreignId('recipient_id')->constrained('users')->cascadeOnDelete();
            $t->string('state',20)->default('pending');
            $t->timestamps();
            $t->unique(['user_low','user_high']);
            $t->index(['recipient_id','state']);
        });
        Schema::create('friendships', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_low')->constrained('users')->cascadeOnDelete();
            $t->foreignId('user_high')->constrained('users')->cascadeOnDelete();
            $t->timestamps();
            $t->unique(['user_low','user_high']);
        });
        Schema::create('friend_blocks', function (Blueprint $t) {
            $t->id();
            $t->foreignId('blocker_id')->constrained('users')->cascadeOnDelete();
            $t->foreignId('blocked_id')->constrained('users')->cascadeOnDelete();
            $t->timestamp('created_at');
            $t->unique(['blocker_id','blocked_id']);
        });
        Schema::create('player_presence', function (Blueprint $t) {
            $t->foreignId('user_id')->primary()->constrained()->cascadeOnDelete();
            $t->boolean('invisible')->default(false);
            $t->timestamp('last_seen_at')->nullable()->index();
            $t->timestamps();
        });
        Schema::create('friend_challenges', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignId('creator_id')->constrained('users')->cascadeOnDelete();
            $t->foreignId('opponent_id')->constrained('users')->cascadeOnDelete();
            $t->string('level_id');
            $t->uuid('revision_id');
            $t->string('mode',8);
            $t->string('state',24)->default('pending');
            $t->foreignId('winner_id')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('accepted_at')->nullable();
            $t->timestamp('expires_at')->index();
            $t->timestamp('finished_at')->nullable();
            $t->timestamps();
            $t->index(['creator_id','state']);
            $t->index(['opponent_id','state']);
            $t->foreign('level_id')->references('id')->on('levels');
            $t->foreign('revision_id')->references('id')->on('content_revisions');
        });
        Schema::create('friend_challenge_runs', function (Blueprint $t) {
            $t->id();
            $t->uuid('challenge_id');
            $t->foreign('challenge_id')->references('id')->on('friend_challenges')->cascadeOnDelete();
            $t->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $t->uuid('attempt_id')->nullable()->unique();
            $t->string('state',24)->default('waiting');
            $t->unsignedInteger('score')->nullable();
            $t->unsignedBigInteger('elapsed_ms')->nullable();
            $t->unsignedTinyInteger('rating')->nullable();
            $t->timestamp('finished_at')->nullable();
            $t->timestamps();
            $t->unique(['challenge_id','user_id']);
        });
    }

    // Forward-only; user social data is never destroyed by automatic rollback.
    public function down(): void {
        throw new RuntimeException('Friends Arena migration is forward-only; restore verified backup if needed.');
    }
};
