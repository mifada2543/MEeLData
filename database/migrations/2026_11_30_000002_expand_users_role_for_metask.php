<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Ganti nilai role `trainee` menjadi `metask` tanpa kehilangan data.
 *
 * ENUM MySQL/MariaDB tidak bisa diubah langsung dari nilai lama ke nilai
 * baru: nilainya harus ikut ada saat ALTER dijalankan. Karena itu enum
 * diperlebar dulu, data di-update, baru dipersempit lagi.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('users', 'role')) {
            return;
        }

        DB::statement(
            "alter table `users` modify column `role` enum('admin', 'metask', 'trainee') not null default 'metask'"
        );

        DB::table('users')->where('role', 'trainee')->update(['role' => 'metask']);

        DB::statement(
            "alter table `users` modify column `role` enum('admin', 'metask') not null default 'metask'"
        );
    }

    public function down(): void
    {
        if (! Schema::hasColumn('users', 'role')) {
            return;
        }

        DB::statement(
            "alter table `users` modify column `role` enum('admin', 'metask', 'trainee') not null default 'trainee'"
        );

        DB::table('users')->where('role', 'metask')->update(['role' => 'trainee']);

        DB::statement(
            "alter table `users` modify column `role` enum('admin', 'trainee') not null default 'trainee'"
        );
    }
};
