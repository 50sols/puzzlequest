<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void {
        Schema::create('tester_enrollments',function(Blueprint $t) {
            $t->foreignId('user_id')->primary()->constrained()->cascadeOnDelete();
            $t->string('state',16)->default('active');
            $t->date('start_date');
            $t->timestamps();
        });
        Schema::create('tester_days',function(Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->date('day');
            $t->unsignedInteger('active_seconds')->default(0);
            $t->timestamp('last_seen_at')->nullable();
            $t->timestamps();
            $t->unique(['user_id','day']);
        });
        Schema::create('tester_weeks',function(Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->unsignedTinyInteger('week_number');
            $t->text('feedback')->nullable();
            $t->string('completion_code',16)->nullable()->unique();
            $t->timestamp('completed_at')->nullable();
            $t->timestamps();
            $t->unique(['user_id','week_number']);
        });
    }
    public function down(): void {
        Schema::dropIfExists('tester_weeks');
        Schema::dropIfExists('tester_days');
        Schema::dropIfExists('tester_enrollments');
    }
};
