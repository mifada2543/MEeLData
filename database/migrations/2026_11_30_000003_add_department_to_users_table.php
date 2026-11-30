<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Tambahkan `department` pada users untuk kebutuhan rebrand MeData.
 * Baris lama yang belum punya departemen diisi 'Umum' agar tidak null.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('users')) {
            return;
        }

        if (! Schema::hasColumn('users', 'department')) {
            Schema::table('users', function (Blueprint $table) {
                $table->string('department')->nullable()->after('role')->index();
            });
        }

        DB::table('users')->whereNull('department')->update(['department' => 'Umum']);
    }

    public function down(): void
    {
        if (! Schema::hasColumn('users', 'department')) {
            return;
        }

        Schema::table('users', function (Blueprint $table) {
            if ($this->indexExists('users', 'users_department_index')) {
                $table->dropIndex('users_department_index');
            }

            $table->dropColumn('department');
        });
    }

    private function indexExists(string $table, string $name): bool
    {
        return DB::select("show index from `{$table}` where Key_name = ?", [$name]) !== [];
    }
};
