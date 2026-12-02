<?php
namespace App\Modules\Moments\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

final class AdminMomentController extends Controller
{
    public function index(Request $r):Response
    {
        $installed = \Illuminate\Support\Facades\Schema::hasTable('moments')
            && \Illuminate\Support\Facades\Schema::hasTable('moment_reports')
            && \Illuminate\Support\Facades\Schema::hasTable('moment_lifecycle_jobs')
            && \Illuminate\Support\Facades\Schema::hasTable('moment_events_outbox');
        $enabled = config('orbit_moments.enabled') === true;
        if (!$installed || !$enabled) {
            return response()->view('orbit-admin.moments', compact('installed','enabled'))
                ->header('Cache-Control','private, no-store');
        }
        $d=$r->validate(['moment_id'=>['nullable','uuid'],'report_id'=>['nullable','uuid']]);
        $metrics=[
            'public'=>DB::table('moments')->where('audience_kind','everyone')->where('state','published')->count(),
            'published'=>DB::table('moments')->where('state','published')->count(),
            'expired'=>DB::table('moments')->where('state','expired')->count(),
            'restricted'=>DB::table('moments')->where('state','restricted')->count(),
            'deleted'=>DB::table('moments')->where('state','deleted')->count(),
            'created_24h'=>DB::table('moments')->where('created_at','>=',now()->subDay())->count(),
            'pending_reports'=>DB::table('moment_reports')->where('status','pending')->count(),
            'queued_cleanup'=>DB::table('moment_lifecycle_jobs')->where('state','pending')->where('job_type','purge')->count(),
            'lifecycle_failures'=>DB::table('moment_lifecycle_jobs')->where('attempts','>',0)->where('state','pending')->count(),
            'undelivered_transport_events'=>DB::table('moment_events_outbox')->where('status','pending')->count(),
        ];
        $moment=null;
        if(!empty($d['moment_id']))$moment=DB::table('moments')->where('id',$d['moment_id'])
            ->first(['id','state','audience_kind','published_at','rail_expires_at','view_expires_at','purge_due_at','audience_revision']);
        // No reporter identity, plaintext, encrypted bytes, key, filename, viewer or audience roster.
        $reports=DB::table('moment_reports')
            ->when($d['report_id']??null,fn($q,$id)=>$q->where('id',$id),fn($q)=>$q->where('status','pending'))
            ->orderBy('created_at')->orderBy('id')->paginate(25,['id','reason','status','created_at','evidence_consent',DB::raw('CASE WHEN consent_evidence_ciphertext IS NOT NULL THEN 1 ELSE 0 END AS evidence_available')],'reports_page')->withQueryString();
        // Metadata only: debugging without identities or E2EE ciphertext.
        $failures=DB::table('moment_lifecycle_jobs')
            ->where('state','pending')->where('attempts','>',0)
            ->orderByDesc('attempts')->limit(10)
            ->get(['job_type','attempts','last_error_code','updated_at']);
        return response()->view('orbit-admin.moments',
            compact('metrics','moment','reports','failures','installed','enabled'))
            ->header('Cache-Control','private, no-store');
    }

    /**
     * Only user-volunteered JPEG evidence is accessible, never arbitrary
     * encrypted Moments. Every read requires CSRF, moderation permission,
     * explicit ticket, consent, approved policy and durable audit record.
     */
    public function evidence(Request $r,string $report):\Illuminate\Http\Response
    {
        abort_unless(config('orbit_moments.enabled')===true &&
            config('orbit_moments.moderation_evidence_enabled')===true,404);
        $d=$r->validate(['ticket'=>['required','string','min:10','max:80']]);
        $admin=auth()->guard('admin')->user();abort_unless($admin,403);
        $row=DB::table('moment_reports')->where('id',$report)
            ->where('evidence_consent',true)->whereNotNull('consent_evidence_ciphertext')
            ->where('status','pending')->first();
        abort_unless($row,404);
        try{
            $encoded=Crypt::decryptString((string)$row->consent_evidence_ciphertext);
            $bytes=base64_decode($encoded,true);
        }catch(\Throwable){abort(404,'Volunteered preview unavailable.');}
        abort_unless($bytes!==false && strlen($bytes)>=4 && strlen($bytes)<=40960
            && str_starts_with($bytes,"\xFF\xD8")
            && str_ends_with($bytes,"\xFF\xD9"),404);
        DB::table('moment_evidence_access_logs')->insert([
            'id'=>(string)Str::uuid7(),'report_id'=>$report,
            'operator_id'=>$admin->id,'ticket_digest'=>hash('sha256',$d['ticket']),
            'created_at'=>now(),
        ]);
        return response($bytes,200)
            ->header('Content-Type','image/jpeg')
            ->header('Cache-Control','private, no-store, max-age=0')
            ->header('X-Content-Type-Options','nosniff')
            ->header('Content-Security-Policy',"default-src 'none'")
            ->header('Content-Disposition','inline; filename="volunteered-evidence.jpg"');
    }

    public function action(Request $r,string $report):\Illuminate\Http\RedirectResponse
    {
        abort_unless(config('orbit_moments.enabled')===true,404);
        $data=$r->validate([
            'action'=>['required','in:dismiss,restrict'],
            'ticket'=>['required','string','min:10','max:80'],
            'reason_code'=>['required','in:reviewed_safe,privacy_violation,abusive_content,spam,other'],
            'confirm'=>['required','in:REVIEWED'],
        ]);
        // Restricting E2EE content needs separately approved evidence review;
        // the launch flag is OFF until Trust/Security signs off the process.
        if($data['action']==='restrict') {
            abort_unless(config('orbit_moments.moderation_restrict_enabled')===true,403,
                'Moment restriction requires approved evidence-review policy.');
            abort_unless(config('orbit_moments.moderation_evidence_enabled')===true &&
                DB::table('moment_evidence_access_logs')->where('report_id',$report)->exists(),
                403,'Restriction requires audited, consented evidence review.');
        }
        $admin=auth()->guard('admin')->user();abort_unless($admin,403);
        DB::transaction(function()use($report,$data,$admin):void{
            $record=DB::table('moment_reports')->where('id',$report)->lockForUpdate()->first();
            abort_unless($record,404);
            abort_unless($record->status==='pending',409,'Report already reviewed.');
            $moment=DB::table('moments')->where('id',$record->moment_id)->lockForUpdate()->first();
            abort_unless($moment,404);
            DB::table('moment_reports')->where('id',$report)->update(['status'=>$data['action']==='dismiss'?'dismissed':'actioned','updated_at'=>now()]);
            if($data['action']==='restrict' && $moment->state==='published'){
                app(\App\Modules\Realtime\Services\RealtimeAudience::class)->momentClear($moment);
                DB::table('moments')->where('id',$moment->id)->update([
                    'state'=>'restricted','audience_revision'=>$moment->audience_revision+1,'updated_at'=>now(),
                ]);
                $media=DB::table('moment_media')->where('moment_id',$moment->id)->pluck('media_id');
                DB::table('media_audience_grants')->whereIn('media_id',$media)->whereNull('revoked_at')
                    ->update(['revoked_at'=>now(),'updated_at'=>now()]);
                DB::table('media_device_key_envelopes')->whereIn('media_id',$media)->whereNull('revoked_at')
                    ->update(['revoked_at'=>now(),'updated_at'=>now()]);
                DB::table('moment_recipients')->where('moment_id',$moment->id)->whereNull('revoked_at')
                    ->update(['revoked_at'=>now()]);
                DB::table('moment_events_outbox')->insert([
                    'id'=>(string)Str::uuid7(),'moment_id'=>$moment->id,
                    'event_type'=>'moment.restricted.v1','audience_revision'=>$moment->audience_revision+1,
                    'status'=>'pending','created_at'=>now()]);
            }
            DB::table('moment_moderation_actions')->insert([
                'id'=>(string)Str::uuid7(),'report_id'=>$report,'operator_id'=>$admin->id,
                'action'=>$data['action'],'ticket'=>$data['ticket'],'reason_code'=>$data['reason_code'],
                'created_at'=>now()]);
        },3);
        return redirect()->route('orbit.admin.moments.index')->with('status','Moderation decision recorded.');
    }
}
