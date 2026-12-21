<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ip_rules', function (Blueprint $table) {
            $table->id();
            $table->string('ip_address', 64)->unique(); // IPv4, IPv6, or CIDR
            $table->string('label', 120);
            $table->string('tailscale_device_id', 120)->nullable()->index();
            $table->string('status', 20)->default('allowed')->index(); // allowed | blocked
            $table->string('reason', 255)->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('ip_access_logs', function (Blueprint $table) {
            $table->id();
            $table->string('ip_address', 64)->index();
            $table->string('action', 30)->index(); // blocked | not_allowlisted
            $table->string('method', 10);
            $table->string('path', 255);
            $table->text('user_agent')->nullable();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('created_at')->useCurrent()->index();
        });

        Schema::create('settings', function (Blueprint $table) {
            $table->id();
            $table->string('key', 100)->unique();
            $table->text('value')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ip_access_logs');
        Schema::dropIfExists('ip_rules');
        Schema::dropIfExists('settings');
    }
};
