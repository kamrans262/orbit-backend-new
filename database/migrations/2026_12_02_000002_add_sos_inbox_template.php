<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
return new class extends Migration {
    public function up(): void {
        DB::table('notification_templates')->insertOrIgnore([
            'key'=>'sos.received','category'=>'sos','title'=>'SOS alert',
            'body'=>'An emergency alert is available in Orbit.',
            'enabled'=>true,'created_at'=>now(),'updated_at'=>now(),
        ]);
    }
    public function down(): void {
        DB::table('notification_templates')->where('key','sos.received')->delete();
    }
};
