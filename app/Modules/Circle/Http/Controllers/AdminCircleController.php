<?php

namespace App\Modules\Circle\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/**
 * M5 operational counters only. No Circle name, members, invitations,
 * content, location or administrative membership overrides are revealed.
 * Scoped role circles.read is required at route boundary.
 */
final class AdminCircleController extends Controller
{
    public function index(Request $request): Response
    {
        $installed = \Illuminate\Support\Facades\Schema::hasTable('circles')
            && \Illuminate\Support\Facades\Schema::hasTable('circle_members')
            && \Illuminate\Support\Facades\Schema::hasTable('circle_invites');
        $enabled = config('orbit_circle.enabled') === true;
        if (!$installed || !$enabled) {
            return response()->view('orbit-admin.circles', compact('installed','enabled'))
                ->header('Cache-Control','private, no-store');
        }
        $filters = $request->validate(['circle_id'=>['nullable','uuid']]);
        $id = $filters['circle_id'] ?? null;
        $metrics = [
            'active' => DB::table('circles')->whereNull('archived_at')
                ->where(fn ($q)=>$q->whereNull('expires_at')
                    ->orWhere('expires_at','>',now()))->count(),
            'public' => DB::table('circles')->where('visibility','public')->whereNull('archived_at')->where(fn($q)=>$q->whereNull('expires_at')->orWhere('expires_at','>',now()))->count(),
            'archived' => DB::table('circles')->whereNotNull('archived_at')->count(),
            'memberships' => DB::table('circle_members')->whereNull('removed_at')->count(),
            'pending_invites' => DB::table('circle_invites')->where('status','pending')
                ->where('expires_at','>',now())->count(),
            'created_24h' => DB::table('circles')->where('created_at','>=',now()->subDay())->count(),
        ];
        $summary = null;
        if ($id) {
            $circle = DB::table('circles')->where('id',$id)->first(['id','archived_at','expires_at','created_at','revision','visibility']);
            if ($circle) {
                $summary = [
                    'id'=>$circle->id,'visibility'=>$circle->visibility,
                    'status'=>app(\App\Modules\Circle\Services\CircleTemporaryLifecycle::class)->state($circle),
                    'created_at'=>$circle->created_at,'revision'=>$circle->revision,
                    'members'=>DB::table('circle_members')->where('circle_id',$id)->whereNull('removed_at')->count(),
                    'pending'=>DB::table('circle_invites')->where('circle_id',$id)
                        ->where('status','pending')->where('expires_at','>',now())->count(),
                ];
            }
        }
        return response()->view('orbit-admin.circles',compact('metrics','summary','installed','enabled'))
            ->header('Cache-Control','private, no-store');
    }
}
