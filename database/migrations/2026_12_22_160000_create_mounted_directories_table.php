<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('mounted_directories', function (Blueprint $table) {
            $table->id();
            $table->string('name', 80);
            $table->string('root_path', 500)->unique();
            $table->boolean('is_enabled')->default(true);
            $table->boolean('allow_write')->default(true);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mounted_directories');
    }
};
