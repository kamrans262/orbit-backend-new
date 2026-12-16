<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up():void {
        Schema::create('orbit_backup_challenges',function(Blueprint $t){
            $t->uuid('id')->primary();
            $t->uuid('user_id')->index();
            $t->uuid('session_id');
            $t->uuid('device_id');
            $t->uuid('source_device_id');
            $t->uuid('backup_id');
            $t->char('code_hash',64);
            $t->char('ticket_hash',64)->nullable();
            $t->unsignedTinyInteger('attempts')->default(0);
            $t->timestamp('expires_at')->index();
            $t->timestamp('verified_at')->nullable();
            $t->timestamp('restore_expires_at')->nullable();
            $t->timestamps();
            $t->foreign('user_id')->references('id')->on('orbit_users')->cascadeOnDelete();
        });
        Schema::create('orbit_backup_restored_messages',function(Blueprint $t){
            $t->uuid('message_id');
            $t->uuid('recipient_device_id');
            $t->timestamp('created_at');
            $t->primary(['message_id','recipient_device_id'],'orbit_backup_restored_pk');
            $t->foreign('message_id')->references('id')->on('messaging_messages')->cascadeOnDelete();
            $t->foreign('recipient_device_id')->references('id')->on('devices')->cascadeOnDelete();
        });
    }
    public function down():void {
        Schema::dropIfExists('orbit_backup_restored_messages');
        Schema::dropIfExists('orbit_backup_challenges');
    }
};
