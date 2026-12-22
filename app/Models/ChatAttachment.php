<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ChatAttachment extends Model
{
    private const DANGEROUS_EXTS = ['svg', 'svgz', 'html', 'htm', 'xhtml', 'xml'];

    private const OFFICE_EXTS = ['doc', 'docx', 'odt', 'rtf', 'xls', 'xlsx', 'ods', 'ppt', 'pptx', 'odp'];

    private const OFFICE_MIMES = [
        'application/msword',
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'application/vnd.oasis.opendocument.text',
        'application/rtf',
        'text/rtf',
        'application/vnd.ms-excel',
        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        'application/vnd.oasis.opendocument.spreadsheet',
        'application/vnd.ms-powerpoint',
        'application/vnd.openxmlformats-officedocument.presentationml.presentation',
        'application/vnd.oasis.opendocument.presentation',
    ];

    private const TEXT_EXTS = [
        'txt', 'log', 'md', 'markdown', 'csv', 'tsv', 'json', 'yaml', 'yml', 'toml', 'ini', 'conf',
        'dart', 'js', 'mjs', 'cjs', 'ts', 'tsx', 'jsx', 'vue', 'css', 'scss', 'php', 'py', 'rb',
        'java', 'kt', 'swift', 'go', 'rs', 'c', 'h', 'cpp', 'hpp', 'cs', 'sql', 'sh', 'bash', 'env',
    ];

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

    public function lowercaseExtension(): string
    {
        return strtolower(pathinfo($this->original_name, PATHINFO_EXTENSION));
    }

    public function normalizedMime(): string
    {
        return strtolower(trim(explode(';', $this->mime_type)[0] ?? ''));
    }

    public function isPdf(): bool
    {
        $mime = $this->normalizedMime();
        $ext = $this->lowercaseExtension();

        return $mime === 'application/pdf' || $ext === 'pdf';
    }

    public function isOfficeDocument(): bool
    {
        $mime = $this->normalizedMime();
        $ext = $this->lowercaseExtension();

        if (in_array($ext, self::DANGEROUS_EXTS, true)) {
            return false;
        }

        return in_array($ext, self::OFFICE_EXTS, true) || in_array($mime, self::OFFICE_MIMES, true);
    }

    public function isTextLike(): bool
    {
        $mime = $this->normalizedMime();
        $ext = $this->lowercaseExtension();

        if (in_array($ext, self::DANGEROUS_EXTS, true)) {
            return false;
        }

        return in_array($mime, ['text/plain', 'text/csv', 'text/markdown', 'application/json'], true)
            || in_array($ext, self::TEXT_EXTS, true);
    }

    public function supportsThumbnail(): bool
    {
        return in_array($this->previewKind(), ['image', 'video', 'pdf', 'office', 'text'], true);
    }

    public function previewKind(): ?string
    {
        $mime = $this->normalizedMime();
        $ext = $this->lowercaseExtension();

        // Never inline-preview SVG, HTML, or XML to prevent script execution
        if (in_array($ext, self::DANGEROUS_EXTS, true)) {
            return null;
        }

        if (in_array($mime, ['image/jpeg', 'image/png', 'image/gif', 'image/webp', 'image/avif', 'image/bmp'], true)) {
            return 'image';
        }

        if ($this->isPdf()) {
            return 'pdf';
        }

        if ($this->isOfficeDocument()) {
            return 'office';
        }

        if (in_array($mime, ['video/mp4', 'video/webm', 'video/ogg', 'video/quicktime', 'video/x-matroska'], true)
            || in_array($ext, ['mp4', 'webm', 'mov', 'm4v', 'mkv'], true)) {
            return 'video';
        }

        if (in_array($mime, ['audio/mpeg', 'audio/mp4', 'audio/ogg', 'audio/wav', 'audio/webm', 'audio/x-m4a', 'audio/flac'], true)
            || in_array($ext, ['mp3', 'm4a', 'wav', 'ogg', 'flac'], true)) {
            return 'audio';
        }

        if ($this->isTextLike()) {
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
