<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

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
    }
    public function down(): void {
        throw new RuntimeException('Forward-only challenge migration; use verified backup recovery.');
    }
};
