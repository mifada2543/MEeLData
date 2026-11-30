<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Rebrand modul: `trainee_tasks` -> `metasks`, `trainee_id` -> `metask_id`.
 *
 * Nama index dan foreign key lama ikut diganti supaya tidak ada identifier
 * lama yang tertinggal di schema. Foreign key dilepas sementara karena index
 * yang melindunginya tidak bisa dihapus selama constraint masih ada.
 * Seluruh baris task dan relasi ke `users` tetap utuh (tanpa delete/insert).
 */
return new class extends Migration
{
    /**
     * Pasangan index lama/baru. Kolom yang dipakai index selalu mengikuti
     * hasil rename kolom, jadi `to.columns` dipakai saat nama index dibuat.
     *
     * @var list<array{old: array{name: string, columns: list<string>}, new: array{name: string, columns: list<string>}}>
     */
    private array $indexMap = [
        [
            'old' => ['name' => 'trainee_tasks_trainee_id_index', 'columns' => ['trainee_id']],
            'new' => ['name' => 'metasks_metask_id_index', 'columns' => ['metask_id']],
        ],
        [
            'old' => ['name' => 'trainee_tasks_trainee_id_status_deadline_index', 'columns' => ['trainee_id', 'status', 'deadline']],
            'new' => ['name' => 'metasks_metask_id_status_deadline_index', 'columns' => ['metask_id', 'status', 'deadline']],
        ],
        [
            'old' => ['name' => 'trainee_tasks_status_index', 'columns' => ['status']],
            'new' => ['name' => 'metasks_status_index', 'columns' => ['status']],
        ],
        [
            'old' => ['name' => 'trainee_tasks_deadline_index', 'columns' => ['deadline']],
            'new' => ['name' => 'metasks_deadline_index', 'columns' => ['deadline']],
        ],
        [
            'old' => ['name' => 'trainee_tasks_deleted_by_foreign', 'columns' => ['deleted_by']],
            'new' => ['name' => 'metasks_deleted_by_foreign', 'columns' => ['deleted_by']],
        ],
    ];

    /**
     * @var list<array{old: array{name: string, column: string, on_delete: string}, new: array{name: string, column: string, on_delete: string}}>
     */
    private array $foreignKeyMap = [
        [
            'old' => ['name' => 'trainee_tasks_trainee_id_foreign', 'column' => 'trainee_id', 'on_delete' => 'cascade'],
            'new' => ['name' => 'metasks_metask_id_foreign', 'column' => 'metask_id', 'on_delete' => 'cascade'],
        ],
        [
            'old' => ['name' => 'trainee_tasks_deleted_by_foreign', 'column' => 'deleted_by', 'on_delete' => 'null'],
            'new' => ['name' => 'metasks_deleted_by_foreign', 'column' => 'deleted_by', 'on_delete' => 'null'],
        ],
    ];

    public function up(): void
    {
        if (! Schema::hasTable('trainee_tasks') && ! Schema::hasTable('metasks')) {
            return;
        }

        if (Schema::hasTable('trainee_tasks') && ! Schema::hasTable('metasks')) {
            $this->dropForeignKeys('trainee_tasks', 'old');
            Schema::rename('trainee_tasks', 'metasks');
        }

        if (! Schema::hasTable('metasks')) {
            return;
        }

        if (Schema::hasColumn('metasks', 'trainee_id') && ! Schema::hasColumn('metasks', 'metask_id')) {
            Schema::table('metasks', function (Blueprint $table) {
                $table->renameColumn('trainee_id', 'metask_id');
            });
        }

        if (! Schema::hasColumn('metasks', 'metask_id')) {
            return;
        }

        $this->renameIndexes('metasks', 'new');
        $this->addForeignKeys('metasks', 'new');
    }

    public function down(): void
    {
        if (! Schema::hasTable('metasks')) {
            return;
        }

        $this->dropForeignKeys('metasks', 'new');

        if (Schema::hasColumn('metasks', 'metask_id') && ! Schema::hasColumn('metasks', 'trainee_id')) {
            Schema::table('metasks', function (Blueprint $table) {
                $table->renameColumn('metask_id', 'trainee_id');
            });
        }

        $this->renameIndexes('metasks', 'old');

        if (! Schema::hasTable('trainee_tasks')) {
            Schema::rename('metasks', 'trainee_tasks');
        }

        $this->addForeignKeys('trainee_tasks', 'old');
    }

    /**
     * @param  'old'|'new'  $side
     */
    private function renameIndexes(string $table, string $side): void
    {
        foreach ($this->indexMap as $map) {
            $from = $map[$side === 'new' ? 'old' : 'new'];
            $to = $map[$side];

            if (! $this->indexExists($table, $from['name']) || $this->indexExists($table, $to['name'])) {
                continue;
            }

            $columns = implode(', ', array_map(
                fn (string $column) => "`{$column}`",
                $to['columns']
            ));

            DB::statement("alter table `{$table}` drop index `{$from['name']}`, add index `{$to['name']}` ({$columns})");
        }
    }

    /**
     * @param  'old'|'new'  $side
     */
    private function dropForeignKeys(string $table, string $side): void
    {
        foreach ($this->foreignKeyMap as $map) {
            $name = $map[$side]['name'];

            if (! $this->foreignKeyExists($table, $name)) {
                continue;
            }

            Schema::table($table, function (Blueprint $blueprint) use ($name) {
                $blueprint->dropForeign($name);
            });
        }
    }

    /**
     * @param  'old'|'new'  $side
     */
    private function addForeignKeys(string $table, string $side): void
    {
        foreach ($this->foreignKeyMap as $map) {
            $spec = $map[$side];

            if ($this->foreignKeyExists($table, $spec['name']) || ! Schema::hasColumn($table, $spec['column'])) {
                continue;
            }

            Schema::table($table, function (Blueprint $blueprint) use ($spec) {
                $foreign = $blueprint->foreign($spec['column'], $spec['name'])
                    ->references('id')
                    ->on('users');

                if ($spec['on_delete'] === 'cascade') {
                    $foreign->cascadeOnDelete();
                } else {
                    $foreign->nullOnDelete();
                }
            });
        }
    }

    private function indexExists(string $table, string $name): bool
    {
        return DB::select("show index from `{$table}` where Key_name = ?", [$name]) !== [];
    }

    private function foreignKeyExists(string $table, string $name): bool
    {
        return DB::select(
            'select CONSTRAINT_NAME from information_schema.TABLE_CONSTRAINTS
             where TABLE_SCHEMA = database() and TABLE_NAME = ? and CONSTRAINT_NAME = ? and CONSTRAINT_TYPE = ?',
            [$table, $name, 'FOREIGN KEY']
        ) !== [];
    }
};
