<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            if (! Schema::hasColumn('users', 'username')) {
                $table->string('username', 60)->nullable()->unique()->after('name');
            }

            $table->string('email')->nullable()->change();
        });

        // Backfill any existing accounts before making username required
        foreach (DB::table('users')->whereNull('username')->get(['id', 'email']) as $row) {
            $base = $row->email ? Str::slug(Str::before($row->email, '@'), '_') : 'user_'.$row->id;
            $base = Str::limit($base !== '' ? $base : 'user_'.$row->id, 50, '');
            $candidate = strtolower($base);
            $suffix = 1;

            while (
                DB::table('users')
                    ->where('username', $candidate)
                    ->where('id', '!=', $row->id)
                    ->exists()
            ) {
                $candidate = strtolower($base).'_'.$suffix++;
            }

            DB::table('users')
                ->where('id', $row->id)
                ->update(['username' => $candidate]);
        }

        Schema::table('users', function (Blueprint $table) {
            $table->string('username', 60)->nullable(false)->change();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            if (Schema::hasColumn('users', 'username')) {
                $table->dropUnique(['username']);
                $table->dropColumn('username');
            }
        });
    }
};
