<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class MinecraftArchiveDownload extends Model
{
    use HasUuids;

    protected $fillable = ['filename', 'title', 'edition', 'version', 'magnet_uri', 'bytes', 'modified', 'inode'];

    protected function casts(): array
    {
        return ['bytes' => 'integer', 'modified' => 'integer', 'inode' => 'integer'];
    }
}
