<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('mounted_directory_permissions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('mounted_directory_id')->constrained('mounted_directories')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->boolean('can_write')->default(false);
            $table->foreignId('granted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['mounted_directory_id', 'user_id'], 'mount_user_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mounted_directory_permissions');
    }
};
