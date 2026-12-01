<?php
namespace App\Modules\Social\Http\Controllers;
use App\Http\Controllers\Controller;
use App\Models\OrbitUser;
use App\Modules\Circle\Services\CircleAccessPolicy;
use App\Modules\Social\Services\SocialGraphService;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

final class SocialFavoritesController extends Controller
{
    private function owner(Request $r): string {
        $s=$r->attributes->get('orbit_session');
        abort_unless($s,401);
        app(\App\Modules\Messaging\Services\MessagingAccessPolicy::class)->assertSession((string)$s->user_id,(string)$s->device_id);
        return (string)$s->user_id;
    }
    private function allowed(string $owner,string $kind,string $target): bool {
        $graph=app(SocialGraphService::class);
        $circle=app(CircleAccessPolicy::class);
        if(in_array($kind,['circle','group'],true)){
            return $circle->isMember($target,$owner);
        }
        if($kind!=='person'||$owner===$target||$graph->isBlockedEitherWay($owner,$target)
            ||!OrbitUser::query()->whereKey($target)->where('status','active')->whereNull('deletion_requested_at')->exists())return false;
        if($graph->isFriend($owner,$target))return true;
        $shared=DB::table('circle_members as a')->join('circle_members as b','a.circle_id','=','b.circle_id')
            ->where('a.user_id',$owner)->where('b.user_id',$target)
            ->whereNull('a.removed_at')->whereNull('b.removed_at')->limit(100)->pluck('a.circle_id');
        foreach($shared as $id)if($circle->isMember((string)$id,$owner)&&$circle->isMember((string)$id,$target))return true;
        return false;
    }
    private function result(array $data): JsonResponse {
        return response()->json(['data'=>$data])->header('Cache-Control','private, no-store');
    }
    public function index(Request $r): JsonResponse {
        $owner=$this->owner($r);
        $rows=DB::table('orbit_social_favorites')->where('user_id',$owner)->limit(500)->get();
        $items=[];
        foreach($rows as $row){
            if($this->allowed($owner,$row->kind,$row->target_id))$items[]=['kind'=>$row->kind,'target_id'=>$row->target_id];
        }
        return $this->result(['items'=>$items]);
    }
    public function update(Request $r,string $kind,string $target): JsonResponse {
        abort_unless(in_array($kind,['person','circle','group'],true),404);
        $owner=$this->owner($r);
        $data=$r->validate(['favorite'=>['required','boolean']]);
        $favorite=(bool)$data['favorite'];
        DB::transaction(function()use($owner,$kind,$target,$favorite){
            DB::table('orbit_users')->where('id',$owner)->lockForUpdate()->first();
            $key=['user_id'=>$owner,'kind'=>$kind,'target_id'=>$target];
            if($favorite){
                abort_unless($this->allowed($owner,$kind,$target),404,'Favorite unavailable.');
                if(!DB::table('orbit_social_favorites')->where($key)->exists()){
                    abort_if(DB::table('orbit_social_favorites')->where('user_id',$owner)->count()>=500,422,'Favorite limit reached.');
                    DB::table('orbit_social_favorites')->insert([...$key,'created_at'=>now(),'updated_at'=>now()]);
                }
            }else DB::table('orbit_social_favorites')->where($key)->delete();
        },3);
        return $this->result(['kind'=>$kind,'target_id'=>$target,'favorite'=>$favorite]);
    }
}
