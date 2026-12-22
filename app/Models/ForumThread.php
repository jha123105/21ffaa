<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ForumThread extends Model
{
    protected $fillable = [
        'category_id',
        'user_id',
        'title',
        'body',
        'is_pinned',
        'is_locked',
        'edited_at',
        'last_activity_at',
    ];

    protected function casts(): array
    {
        return [
            'is_pinned' => 'boolean',
            'is_locked' => 'boolean',
            'edited_at' => 'datetime',
            'last_activity_at' => 'datetime',
        ];
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(ForumCategory::class, 'category_id');
    }

    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function posts(): HasMany
    {
        return $this->hasMany(ForumPost::class, 'thread_id');
    }

    public function attachments(): HasMany
    {
        return $this->hasMany(ForumAttachment::class, 'thread_id')->whereNull('post_id');
    }

    public function allAttachments(): HasMany
    {
        return $this->hasMany(ForumAttachment::class, 'thread_id');
    }
}
