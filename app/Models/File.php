<?php

namespace app\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class File extends Model
{
    use HasFactory;

    protected $table = "files";

    public function packagePhoto()
    {
        return $this->hasOne(PackagePhoto::class, "photo_id", "id");
    }

    public static function boot ()
    {
        parent::boot();

        self::deleting(function (File $file) {
            //Storage::disk('s3')->delete($file->url);
            // destroy() takes one public id as a string (an array made Cloudinary reject the call).
            // A failed remote cleanup must not block deleting the record, so it is logged instead.
            if ($file->public_id) {
                try {
                    $resourceType = ($file->file_type == 'video') ? 'video' : (($file->file_type == 'image') ? 'image' : 'raw');
                    cloudinary()->uploadApi()->destroy($file->public_id, ['resource_type' => $resourceType]);
                } catch (\Throwable $e) {
                    \app\Utilities::logStuff("Could not delete file " . $file->id . " (" . $file->public_id . ") from Cloudinary: " . $e->getMessage());
                }
            }

            if($file->packagePhoto) $file->packagePhoto->delete();
        });
    }
}
