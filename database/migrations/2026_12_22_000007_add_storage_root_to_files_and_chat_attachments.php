<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('files') && ! Schema::hasColumn('files', 'storage_root')) {
            Schema::table('files', function (Blueprint $table) {
                $table->string('storage_root', 500)->nullable()->after('disk');
            });
        }

        if (Schema::hasTable('chat_attachments') && ! Schema::hasColumn('chat_attachments', 'storage_root')) {
            Schema::table('chat_attachments', function (Blueprint $table) {
                $table->string('storage_root', 500)->nullable()->after('disk');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('files') && Schema::hasColumn('files', 'storage_root')) {
            Schema::table('files', function (Blueprint $table) {
                $table->dropColumn('storage_root');
            });
        }

        if (Schema::hasTable('chat_attachments') && Schema::hasColumn('chat_attachments', 'storage_root')) {
            Schema::table('chat_attachments', function (Blueprint $table) {
                $table->dropColumn('storage_root');
            });
        }
    }
};
