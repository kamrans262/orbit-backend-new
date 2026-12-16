<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('messaging_history_transfers',function(Blueprint $t):void{
            $t->uuid('id')->primary();
            $t->uuid('user_id')->index();
            $t->uuid('source_device_id');
            $t->uuid('target_device_id');
            $t->uuid('message_id')->index();
            $t->text('ciphertext_b64')->nullable();
            $t->string('salt_b64',40)->nullable();
            $t->string('nonce_b64',24)->nullable();
            $t->string('mac_b64',32)->nullable();
            $t->timestamp('expires_at')->index();
            $t->timestamp('acknowledged_at')->nullable();
            $t->timestamps();
            $t->unique(['source_device_id','target_device_id','message_id'],'history_transfer_slot_unique');
            $t->index(['target_device_id','acknowledged_at','expires_at'],'history_transfer_inbox_idx');
            $t->foreign('user_id')->references('id')->on('orbit_users')->cascadeOnDelete();
            $t->foreign('source_device_id')->references('id')->on('devices')->cascadeOnDelete();
            $t->foreign('target_device_id')->references('id')->on('devices')->cascadeOnDelete();
            $t->foreign('message_id')->references('id')->on('messaging_messages')->cascadeOnDelete();
        });
    }
    public function down(): void {Schema::dropIfExists('messaging_history_transfers');}
};
