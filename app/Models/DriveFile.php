<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DriveFile extends Model
{
    protected $table = 'files';

    protected $fillable = [
        'folder_id',
        'original_name',
        'stored_path',
        'disk',
        'storage_root',
        'mime_type',
        'size',
        'uploaded_by',
    ];

    protected function casts(): array
    {
        return [
            'size' => 'integer',
        ];
    }

    public function folder(): BelongsTo
    {
        return $this->belongsTo(Folder::class, 'folder_id');
    }

    public function uploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }

    public function humanSize(): string
    {
        $bytes = max(0, (int) $this->size);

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

    public function previewKind(): ?string
    {
        $mime = strtolower((string) $this->mime_type);

        // Strictly exclude image/svg+xml and text/html to avoid inline XSS
        if (in_array($mime, ['image/jpeg', 'image/png', 'image/gif', 'image/webp'], true)) {
            return 'image';
        }

        if ($mime === 'application/pdf') {
            return 'pdf';
        }

        if (str_starts_with($mime, 'text/plain')) {
            return 'text';
        }

        if (in_array($mime, ['video/mp4', 'video/webm'], true)) {
            return 'video';
        }

        if (in_array($mime, ['audio/mpeg', 'audio/wav', 'audio/ogg', 'audio/mp4'], true)) {
            return 'audio';
        }

        return null;
    }

    public function safeDownloadName(): string
    {
        $name = str_replace(['/', '\\', '"', "\r", "\n", "\0"], '_', $this->original_name);
        $name = trim($name);

        return $name !== '' ? $name : 'file';
    }
}
