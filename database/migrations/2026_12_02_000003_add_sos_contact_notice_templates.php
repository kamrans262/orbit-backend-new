<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
return new class extends Migration {
    public function up(): void {
        foreach([
            ['sos.contact_requested','Trusted contact request','A friend wants to connect as a trusted SOS contact.'],
            ['sos.contact_accepted','Trusted contact accepted','Your trusted SOS contact connection is now mutual.'],
        ] as [$key,$title,$body])DB::table('notification_templates')->insertOrIgnore([
            'key'=>$key,'category'=>'sos','title'=>$title,'body'=>$body,'enabled'=>true,'created_at'=>now(),'updated_at'=>now(),
        ]);
    }
    public function down(): void {
        DB::table('notification_templates')->whereIn('key',['sos.contact_requested','sos.contact_accepted'])->delete();
    }
};
