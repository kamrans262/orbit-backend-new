<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up():void {
        Schema::table('location_shares',function(Blueprint $table){
            $table->longText('chat_snapshot_encrypted')->nullable();
        });
    }
    public function down():void {
        Schema::table('location_shares',fn(Blueprint $table)=>$table->dropColumn('chat_snapshot_encrypted'));
    }
};
