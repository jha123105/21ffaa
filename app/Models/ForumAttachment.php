<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ForumAttachment extends Model
{
    protected $fillable = [
        'thread_id',
        'post_id',
        'user_id',
        'original_name',
        'stored_path',
        'storage_root',
        'disk',
        'mime_type',
        'size',
    ];

    protected function casts(): array
    {
        return [
            'size' => 'integer',
        ];
    }

    public function thread(): BelongsTo
    {
        return $this->belongsTo(ForumThread::class, 'thread_id');
    }

    public function post(): BelongsTo
    {
        return $this->belongsTo(ForumPost::class, 'post_id');
    }

    public function uploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function extension(): string
    {
        return strtolower((string) pathinfo($this->original_name, PATHINFO_EXTENSION));
    }

    public function previewKind(): ?string
    {
        $ext = $this->extension();

        if (in_array($ext, ['jpg', 'jpeg', 'png', 'gif', 'webp', 'bmp', 'avif'], true)) {
            return 'image';
        }
        if (in_array($ext, ['mp4', 'm4v', 'webm', 'mov', 'ogv'], true)) {
            return 'video';
        }
        if (in_array($ext, ['mp3', 'm4a', 'wav', 'ogg', 'oga', 'flac', 'opus', 'aac'], true)) {
            return 'audio';
        }
        if ($ext === 'pdf') {
            return 'pdf';
        }
        if (in_array($ext, ['txt', 'md', 'log', 'csv', 'json'], true)) {
            return 'text';
        }

        return null;
    }

    public function humanSize(): string
    {
        $bytes = (int) $this->size;
        if ($bytes < 1024) {
            return "{$bytes} B";
        }
        $units = ['KB', 'MB', 'GB', 'TB'];
        $value = $bytes / 1024;
        foreach ($units as $unit) {
            if ($value < 1024 || $unit === 'TB') {
                return number_format($value, $value >= 100 ? 0 : 1)." {$unit}";
            }
            $value /= 1024;
        }

        return "{$bytes} B";
    }
}
