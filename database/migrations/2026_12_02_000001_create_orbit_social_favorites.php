<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
    public function up(): void {
        Schema::create('orbit_social_favorites',function(Blueprint $table){
            $table->uuid('user_id');
            $table->string('kind',16);
            $table->uuid('target_id');
            $table->timestamps();
            $table->primary(['user_id','kind','target_id']);
            $table->foreign('user_id')->references('id')->on('orbit_users')->cascadeOnDelete();
        });
    }
    public function down(): void { Schema::dropIfExists('orbit_social_favorites'); }
};
