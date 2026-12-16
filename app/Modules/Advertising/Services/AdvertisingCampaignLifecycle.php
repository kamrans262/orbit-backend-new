<?php

namespace App\Modules\Advertising\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class AdvertisingCampaignLifecycle
{
    public function __construct(private readonly AdvertisingPolicy $policy) {}

    // Only previously authorized scheduled/active/paused campaigns are reconciled.
    // The delivery policy enforces exact dates even if the scheduler is delayed.
    public function run(int $limit=100): int
    {
        if (!$this->policy->installed()) return 0;
        $at=now('UTC');
        $ids=DB::table('ad_campaigns')
            ->where(function ($q) use ($at) {
                $q->where(fn($due)=>$due->where('status','scheduled')->where('starts_at','<=',$at))
                    ->orWhere(fn($ended)=>$ended->whereIn('status',['scheduled','active','paused'])->where('ends_at','<=',$at));
            })->orderBy('ends_at')->orderBy('id')->limit(max(1,min(500,$limit)))->pluck('id');
        $count=0;
        foreach ($ids as $id) {
            $count+=DB::transaction(function () use ($id,$at): int {
                $row=DB::table('ad_campaigns')->where('id',$id)->lockForUpdate()->first();
                if (!$row || !in_array($row->status,['scheduled','active','paused'],true)) return 0;
                $calendar=AdvertisingPolicy::calendarState($row,$at);
                $next=$calendar==='completed'?'completed':
                    ($row->status==='scheduled' && $calendar==='active'?'active':$row->status);
                if ($next===$row->status) return 0;
                DB::table('ad_campaigns')->where('id',$id)->update([
                    'status'=>$next,'revision'=>$row->revision+1,'updated_at'=>$at,
                ]);
                // The existing audit schema requires an admin ID. This is the
                // authorizing administrator, NOT a new manual action by them.
                DB::table('ad_admin_audits')->insert([
                    'id'=>(string)Str::uuid7(),'admin_id'=>$row->reviewed_by??$row->created_by,
                    'action'=>'campaign.calendar','subject_type'=>'campaign','subject_id'=>$id,
                    'old_state'=>$row->status.':'.$row->revision,
                    'new_state'=>$next.':'.($row->revision+1),
                    'reason'=>$next==='active'?'Automatic scheduled start; delivery gates remain enforced.':
                        'Automatic campaign completion at the configured end time.',
                    'created_at'=>$at,
                ]);
                return 1;
            },3);
        }
        return $count;
    }
}
