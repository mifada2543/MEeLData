<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Selaraskan data dummy lama dengan domain baru `@medata.test`.
 *
 * Hanya email admin, 4 email demo, dan department demo yang diubah.
 * Tabel task tidak disentuh sama sekali. Password admin sengaja tidak
 * diubah di sini: direset terpisah lewat seeder dengan env ADMIN_PASSWORD.
 */
return new class extends Migration
{
    /**
     * @var list<array{old: string, new: string, department: string}>
     */
    private array $demoUsers = [
        ['old' => 'andi@example.com', 'new' => 'andi@medata.test', 'department' => 'IT'],
        ['old' => 'budi@example.com', 'new' => 'budi@medata.test', 'department' => 'HR'],
        ['old' => 'siti@example.com', 'new' => 'siti@medata.test', 'department' => 'Operasional'],
        ['old' => 'daffa@example.com', 'new' => 'daffa@medata.test', 'department' => 'IT'],
    ];

    public function up(): void
    {
        if (! Schema::hasTable('users')) {
            return;
        }

        DB::table('users')
            ->where('email', 'admin@meel.test')
            ->update(['email' => 'admin@medata.test']);

        $hasDepartment = Schema::hasColumn('users', 'department');

        foreach ($this->demoUsers as $user) {
            DB::table('users')
                ->where('email', $user['old'])
                ->update($hasDepartment
                    ? ['email' => $user['new'], 'department' => $user['department']]
                    : ['email' => $user['new']]);

            if ($hasDepartment) {
                // Idempotent: kalau email sudah baru tapi department belum diisi.
                DB::table('users')
                    ->where('email', $user['new'])
                    ->whereNull('department')
                    ->update(['department' => $user['department']]);
            }
        }
    }

    public function down(): void
    {
        if (! Schema::hasTable('users')) {
            return;
        }

        DB::table('users')
            ->where('email', 'admin@medata.test')
            ->update(['email' => 'admin@meel.test']);

        if (! Schema::hasColumn('users', 'department')) {
            return;
        }

        foreach ($this->demoUsers as $user) {
            DB::table('users')
                ->where('email', $user['new'])
                ->update([
                    'email' => $user['old'],
                    'department' => null,
                ]);

            DB::table('users')
                ->where('email', $user['old'])
                ->update(['department' => null]);
        }
    }
};
