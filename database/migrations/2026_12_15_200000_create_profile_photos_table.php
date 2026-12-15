<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void {
        Schema::create('profile_photos', function (Blueprint $table) {
            $table->uuid('user_id')->primary();
            $table->foreign('user_id')->references('id')->on('orbit_users')->cascadeOnDelete();
            $table->uuid('id')->unique();
            $table->mediumText('image_base64');
            $table->timestamps();
        });
    }
    public function down(): void { Schema::dropIfExists('profile_photos'); }
};
