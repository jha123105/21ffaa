<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('forum_attachments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('thread_id')->constrained('forum_threads')->cascadeOnDelete();
            $table->foreignId('post_id')->nullable()->constrained('forum_posts')->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('original_name', 255);
            $table->string('stored_path', 255);
            $table->string('storage_root', 500)->nullable();
            $table->string('disk', 40)->default('local');
            $table->string('mime_type', 160)->default('application/octet-stream');
            $table->unsignedBigInteger('size')->default(0);
            $table->timestamps();

            $table->index(['thread_id', 'post_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('forum_attachments');
    }
};
