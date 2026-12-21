<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ChatAttachment extends Model
{
    protected $fillable = [
        'chat_message_id',
        'uploaded_by',
        'original_name',
        'stored_path',
        'disk',
        'storage_root',
        'mime_type',
        'size',
    ];

    protected function casts(): array
    {
        return [
            'chat_message_id' => 'integer',
            'uploaded_by' => 'integer',
            'size' => 'integer',
        ];
    }

    public function message(): BelongsTo
    {
        return $this->belongsTo(ChatMessage::class, 'chat_message_id');
    }

    public function uploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }

    public function extension(): string
    {
        return strtoupper(pathinfo($this->original_name, PATHINFO_EXTENSION) ?: 'FILE');
    }

    public function previewKind(): ?string
    {
        $mime = strtolower(trim(explode(';', $this->mime_type)[0] ?? ''));
        $ext = strtolower(pathinfo($this->original_name, PATHINFO_EXTENSION));

        // Never inline-preview SVG, HTML, or XML to prevent script execution
        if (in_array($mime, ['image/jpeg', 'image/png', 'image/gif', 'image/webp', 'image/avif', 'image/bmp'], true)
            && ! in_array($ext, ['svg', 'svgz', 'html', 'htm', 'xml'], true)) {
            return 'image';
        }

        if ($mime === 'application/pdf') {
            return 'pdf';
        }

        if (in_array($mime, ['video/mp4', 'video/webm', 'video/ogg', 'video/quicktime'], true)) {
            return 'video';
        }

        if (in_array($mime, ['audio/mpeg', 'audio/mp4', 'audio/ogg', 'audio/wav', 'audio/webm', 'audio/x-m4a'], true)) {
            return 'audio';
        }

        if ($mime === 'text/plain') {
            return 'text';
        }

        return null;
    }

    public function humanSize(): string
    {
        $bytes = max(0, (int) $this->size);
        if ($bytes < 1024) {
            return "{$bytes} B";
        }
        $kb = $bytes / 1024;
        if ($kb < 1024) {
            return number_format($kb, 1).' KB';
        }
        $mb = $kb / 1024;
        if ($mb < 1024) {
            return number_format($mb, 1).' MB';
        }

        return number_format($mb / 1024, 1).' GB';
    }

    public function safeDownloadName(): string
    {
        $clean = str_replace(['"', "\r", "\n", '/', '\\'], '_', basename($this->original_name));
        $clean = trim($clean);

        return $clean !== '' ? $clean : 'attachment';
    }
}
