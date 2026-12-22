<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MountedDirectoryPermission extends Model
{
    protected $fillable = [
        'mounted_directory_id',
        'user_id',
        'can_write',
        'granted_by',
    ];

    protected $casts = [
        'can_write' => 'boolean',
    ];

    public function mountedDirectory(): BelongsTo
    {
        return $this->belongsTo(MountedDirectory::class, 'mounted_directory_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function granter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'granted_by');
    }
}
