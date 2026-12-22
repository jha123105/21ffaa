<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MountedDirectory extends Model
{
    protected $fillable = [
        'name',
        'root_path',
        'is_enabled',
        'allow_write',
        'created_by',
    ];

    protected $casts = [
        'is_enabled' => 'boolean',
        'allow_write' => 'boolean',
    ];

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
