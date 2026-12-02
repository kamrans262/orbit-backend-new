<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
    public function up():void {
        Schema::create('public_moment_keys',function(Blueprint $table){
            $table->uuid('moment_id');
            $table->string('variant',24);
            $table->text('material');
            $table->primary(['moment_id','variant']);
            $table->foreign('moment_id')->references('id')->on('moments')->cascadeOnDelete();
        });
    }
    public function down():void {Schema::dropIfExists('public_moment_keys');}
};
