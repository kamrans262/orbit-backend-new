<?php
namespace App\Modules\Messaging\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Messaging\Services\MessagingAccessPolicy;
use App\Modules\Messaging\Services\MessagingConversationService;
use App\Modules\Messaging\Services\MessagingReleaseGate;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/** Explicit same-account transfer. Only opaque, separately sealed text history;
 * no ratchets, media keys, receipts, or changes to the native message protocol. */
final class MessagingHistoryTransferController extends Controller
{
    private const TABLE='messaging_history_transfers';

    public function __construct(private readonly MessagingAccessPolicy $access,
        private readonly MessagingConversationService $conversations) {}

    private function session(Request $r): object
    {
        $this->conversations->assertReady();
        abort_unless(config('orbit_messaging.history_transfer_enabled')===true
            && Schema::hasTable(self::TABLE),503,'Chat history transfer is unavailable.');
        $s=$r->attributes->get('orbit_session');
        abort_unless($s,401);
        abort_unless(MessagingReleaseGate::inScope((string)$s->user_id),403);
        $this->device((string)$s->user_id,(string)$s->device_id);
        return $s;
    }
    private function device(string $user,string $device): object
    {
        $this->access->assertSession($user,$device);
        $d=DB::table('devices')->where('id',$device)->where('user_id',$user)
            ->whereNotNull('approved_at')->first();
        $raw=$d?base64_decode((string)$d->public_key,true):false;
        abort_unless($raw!==false && strlen($raw)===32,403,'Approved device key required.');
        return $d;
    }
    private function reply(array $data): JsonResponse
    {
        return response()->json(['data'=>$data])->header('Cache-Control','private, no-store');
    }
    private function bytes(string $v,int $min,int $max): void
    {
        $raw=base64_decode($v,true);
        abort_unless($raw!==false&&base64_encode($raw)===$v&&strlen($raw)>=$min&&strlen($raw)<=$max,422,'Invalid encrypted history.');
    }

    /** The source really possessed this message, the target has no normal
     * mailbox envelope, and both users still have the required permissions.
     * Expired/redacted rows are never restored from stale local history. */
    private function eligible(object $m,string $owner,string $source,string $target): bool
    {
        if($m->redacted_at||now()->gte($m->expires_at)||$m->kind!=='text')return false;
        $thread=DB::table('messaging_conversations')->where('id',$m->conversation_id)->first();
        if(!$thread)return false;
        try{$this->access->assertConversation($thread,$owner);}
        catch(HttpExceptionInterface $e){if($e->getStatusCode()===404)return false;throw $e;}
        if($thread->kind==='circle'&&$m->sender_id!==$owner
            && !$this->access->canCirclePair((string)$thread->circle_id,(string)$m->sender_id,$owner))return false;
        if($m->sender_id!==$owner && $thread->kind==='direct'
            && !$this->access->canDirect($owner,(string)$m->sender_id))return false;
        if(DB::table('messaging_envelopes')->where('message_id',$m->id)
            ->where('recipient_device_id',$target)->exists())return false;
        return ($m->sender_id===$owner && $m->sender_device_id===$source)
            || DB::table('messaging_envelopes')->where('message_id',$m->id)
                ->where('recipient_device_id',$source)->exists();
    }

    public function status(Request $r): JsonResponse
    {
        $s=$this->session($r);
        return $this->reply(['available'=>true,'device_id'=>$s->device_id,
            'pending'=>DB::table(self::TABLE)->where('target_device_id',$s->device_id)
                ->where('user_id',$s->user_id)->whereNull('acknowledged_at')
                ->whereNotNull('ciphertext_b64')->where('expires_at','>',now())->count()]);
    }

    public function upload(Request $r): JsonResponse
    {
        $s=$this->session($r);
        $d=$r->validate([
            'target_device_id'=>['required','uuid'],
            'items'=>['required','array','min:1','max:20'],
            'items.*'=>['required','array:message_id,ciphertext_b64,salt_b64,nonce_b64,mac_b64'],
            'items.*.message_id'=>['required','uuid','distinct'],
            'items.*.ciphertext_b64'=>['required','string','max:44000'],
            'items.*.salt_b64'=>['required','string','max:40'],
            'items.*.nonce_b64'=>['required','string','max:24'],
            'items.*.mac_b64'=>['required','string','max:32'],
        ]);
        abort_if(array_diff(array_keys($r->all()),['target_device_id','items']),422);
        $owner=(string)$s->user_id;$source=(string)$s->device_id;$target=$d['target_device_id'];
        abort_if($target===$source,422,'Select another trusted device.');
        $this->device($owner,$target);
        foreach($d['items'] as $item){
            $this->bytes($item['ciphertext_b64'],1,32768);
            $this->bytes($item['salt_b64'],24,24);
            $this->bytes($item['nonce_b64'],12,12);
            $this->bytes($item['mac_b64'],16,16);
        }
        $count=DB::transaction(function()use($d,$owner,$source,$target):int{
            // Lock account for bounded queue allocation; message row for redaction races.
            DB::table('orbit_users')->where('id',$owner)->lockForUpdate()->first();
            $this->device($owner,$source);$this->device($owner,$target);
            $n=0;
            foreach($d['items'] as $item){
                $m=DB::table('messaging_messages')->where('id',$item['message_id'])->lockForUpdate()->first();
                if(!$m||!$this->eligible($m,$owner,$source,$target))continue;
                $where=['source_device_id'=>$source,'target_device_id'=>$target,'message_id'=>$m->id];
                $existing=DB::table(self::TABLE)->where($where)->first();
                if($existing&&$existing->acknowledged_at!==null){$n++;continue;}
                $expiry=now()->addHours(24);
                if($expiry->gt($m->expires_at))$expiry=\Illuminate\Support\Carbon::parse($m->expires_at);
                if(!$existing){
                    abort_if(DB::table(self::TABLE)->where('user_id',$owner)
                        ->whereNull('acknowledged_at')->whereNotNull('ciphertext_b64')
                        ->where('expires_at','>',now())->count()>=5000,429,'Import pending history before transferring more.');
                    DB::table(self::TABLE)->insert($where+['id'=>(string)Str::uuid7(),
                        'user_id'=>$owner,'created_at'=>now(),'updated_at'=>now(),'expires_at'=>$expiry,
                        'ciphertext_b64'=>$item['ciphertext_b64'],'salt_b64'=>$item['salt_b64'],
                        'nonce_b64'=>$item['nonce_b64'],'mac_b64'=>$item['mac_b64']]);
                }else{
                    DB::table(self::TABLE)->where($where)->update(['updated_at'=>now(),'expires_at'=>$expiry,
                        'ciphertext_b64'=>$item['ciphertext_b64'],'salt_b64'=>$item['salt_b64'],
                        'nonce_b64'=>$item['nonce_b64'],'mac_b64'=>$item['mac_b64']]);
                }
                $n++;
            }
            return $n;
        },3);
        return $this->reply(['accepted'=>$count]);
    }

    public function inbox(Request $r): JsonResponse
    {
        $s=$this->session($r);$owner=(string)$s->user_id;$target=(string)$s->device_id;
        $rows=DB::table(self::TABLE)->where('user_id',$owner)->where('target_device_id',$target)
            ->whereNull('acknowledged_at')->whereNotNull('ciphertext_b64')
            ->where('expires_at','>',now())->orderBy('id')->limit(20)->get();
        $items=[];
        foreach($rows as $row){
            try{$source=$this->device($owner,(string)$row->source_device_id);}
            catch(HttpExceptionInterface $e){
                if($e->getStatusCode()!==403)throw $e;
                $this->clearCipher($row->id);continue;
            }
            $m=DB::table('messaging_messages')->where('id',$row->message_id)->first();
            if(!$m||!$this->eligible($m,$owner,$source->id,$target)){
                $this->clearCipher($row->id);continue;
            }
            $items[]=['id'=>$row->id,'message_id'=>$m->id,'conversation_id'=>$m->conversation_id,
                'sender_id'=>$m->sender_id,'created_at'=>\Illuminate\Support\Carbon::parse($m->created_at)->toIso8601String(),
                'source_device_id'=>$source->id,'source_public_key'=>$source->public_key,
                'ciphertext_b64'=>$row->ciphertext_b64,'salt_b64'=>$row->salt_b64,
                'nonce_b64'=>$row->nonce_b64,'mac_b64'=>$row->mac_b64];
        }
        return $this->reply(['items'=>$items,'more'=>$rows->count()===20]);
    }

    private function clearCipher(string $id): void
    {
        DB::table(self::TABLE)->where('id',$id)->update(['ciphertext_b64'=>null,
            'salt_b64'=>null,'nonce_b64'=>null,'mac_b64'=>null,'updated_at'=>now()]);
    }

    public function acknowledge(Request $r,string $transfer): JsonResponse
    {
        $s=$this->session($r);$owner=(string)$s->user_id;$target=(string)$s->device_id;
        $accepted=DB::transaction(function()use($owner,$target,$transfer):bool{
            $row=DB::table(self::TABLE)->where('id',$transfer)->where('user_id',$owner)
                ->where('target_device_id',$target)->first();
            abort_unless($row,404,'History transfer unavailable.');
            $m=DB::table('messaging_messages')->where('id',$row->message_id)->lockForUpdate()->first();
            $this->device($owner,$row->source_device_id);
            if(!$m||!$this->eligible($m,$owner,$row->source_device_id,$target))return false;
            if($row->acknowledged_at!==null)return true;
            if(now()->gte($row->expires_at)||$row->ciphertext_b64===null)return false;
            DB::table(self::TABLE)->where('id',$transfer)->update(['acknowledged_at'=>now()]);
            $this->clearCipher($transfer);
            return true;
        },3);
        return $this->reply(['acknowledged'=>$accepted]);
    }
}
