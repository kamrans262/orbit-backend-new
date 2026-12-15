<?php
namespace App\Modules\Profile\Services;

use App\Models\OrbitUser;
use App\Modules\Social\Services\SocialGraphService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

final class ProfilePhotoService
{
    public function available(): bool { return Schema::hasTable('profile_photos'); }

    public function ownReference(string $owner): ?string {
        return $this->available() ? DB::table('profile_photos')->where('user_id',$owner)->value('id') : null;
    }

    public function canRead(string $owner,string $viewer): bool {
        if (!OrbitUser::query()->whereKey($owner)->where('status','active')->whereNull('deletion_requested_at')->exists()
            || !OrbitUser::query()->whereKey($viewer)->where('status','active')->whereNull('deletion_requested_at')->exists()) return false;
        if ($owner===$viewer) return true;
        $social=app(SocialGraphService::class);
        return !$social->isBlockedEitherWay($owner,$viewer) && $social->isFriend($owner,$viewer);
    }

    public function reference(string $owner,string $viewer): ?string {
        $id=$this->ownReference($owner);
        return $id && $this->canRead($owner,$viewer) ? $id : null;
    }

    public function read(string $id,string $viewer): string {
        abort_unless($this->available(),404,'Profile photo unavailable.');
        $row=DB::table('profile_photos')->where('id',$id)->first();
        abort_unless($row && $this->canRead($row->user_id,$viewer),404,'Profile photo unavailable.');
        return $row->image_base64;
    }

    // Bound decoded size and pixel count before decoding. Re-encode server side
    // to discard EXIF/GPS and any appended data. No arbitrary file paths.
    public function normalize(string $encoded): string {
        abort_unless(strlen($encoded)<=350000,422,'Profile photo is too large.');
        $bytes=base64_decode($encoded,true);
        abort_unless($bytes!==false && strlen($bytes)<=262144,422,'Invalid profile photo.');
        $info=@getimagesizefromstring($bytes);
        abort_unless($info && $info[2]===IMAGETYPE_JPEG && $info[0]>0 && $info[1]>0
            && $info[0]<=640 && $info[1]<=640,422,'Invalid profile photo dimensions.');
        abort_unless(function_exists('imagecreatefromstring') && function_exists('imagejpeg'),503,'Profile photo processing unavailable.');
        $image=@imagecreatefromstring($bytes);
        abort_unless($image!==false,422,'Invalid profile photo.');
        ob_start();
        try { $ok=imagejpeg($image,null,85); $clean=ob_get_contents(); }
        finally { ob_end_clean(); imagedestroy($image); }
        abort_unless($ok && is_string($clean) && strlen($clean)<=262144,422,'Invalid profile photo.');
        return base64_encode($clean);
    }

    // Caller locks the owner row in the profile update transaction.
    public function replace(string $owner,string $encoded): string {
        abort_unless($this->available(),503,'Profile photo storage unavailable.');
        $id=(string)Str::uuid();
        DB::table('profile_photos')->updateOrInsert(['user_id'=>$owner],[
            'id'=>$id,'image_base64'=>$encoded,'created_at'=>now(),'updated_at'=>now(),
        ]);
        return $id;
    }

    public function remove(string $owner): void {
        if($this->available())DB::table('profile_photos')->where('user_id',$owner)->delete();
    }
}
