<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
 public function up():void {
  Schema::create('offline_download_challenges',function(Blueprint $t){
   $t->uuid('id')->primary();
   $t->foreignId('user_id')->constrained()->cascadeOnDelete();
   $t->string('world_id',128);
   $t->unsignedTinyInteger('progress')->default(0);
   $t->string('state',24)->default('collecting');
   $t->timestamps();
   $t->index(['user_id','world_id','created_at'],'offline_user_world_index');
  });
 }
 public function down():void {Schema::dropIfExists('offline_download_challenges');}
};
