<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

class InstallFCleaner extends Migration
{
    private const REFERENCES = [
        'conversations' => ['customer_id', 'created_by_customer_id'],
        'threads' => ['customer_id', 'created_by_customer_id'],
    ];

    public function up()
    {
        $foreignKeys = $this->foreignKeys();

        $timeout = (int) DB::selectOne('SELECT @@SESSION.lock_wait_timeout AS wait_seconds')->wait_seconds;
        DB::statement('SET SESSION lock_wait_timeout = 5');
        try {
            $this->installTables();
            $this->installIndexes();
            $this->installReferences($foreignKeys);
        } finally {
            DB::statement('SET SESSION lock_wait_timeout = '.$timeout);
        }
    }

    private function installTables()
    {
        if (!Schema::hasTable('fcleaner_schedules')) {
            Schema::create('fcleaner_schedules', function (Blueprint $table) {
                $table->increments('id');
                $table->string('name', 120);
                $table->string('mode', 12);
                $table->text('options');
                $table->unsignedInteger('record_limit');
                $table->unsignedSmallInteger('interval_value');
                $table->string('interval_unit', 5);
                $table->unsignedBigInteger('next_run_at');
                $table->boolean('enabled');
                $table->unsignedBigInteger('last_run_at')->nullable();
                $table->string('last_status', 12)->nullable();
                $table->text('last_result')->nullable();
                $table->timestamps();
                $table->char('creation_key', 64)->nullable()->unique();
                $table->unsignedBigInteger('revision')->default(1);

                $table->index(['enabled', 'next_run_at']);
            });
        }

        if (!Schema::hasTable('fcleaner_runs')) {
            Schema::create('fcleaner_runs', function (Blueprint $table) {
                $table->increments('id');
                $table->unsignedInteger('schedule_id');
                $table->string('schedule_name', 120);
                $table->string('mode', 12);
                $table->string('source', 12);
                $table->string('status', 12);
                $table->unsignedBigInteger('started_at');
                $table->unsignedBigInteger('finished_at')->nullable();
                $table->char('confirmation_key', 64)->nullable()->unique();
                $table->unsignedInteger('deleted')->default(0);
                $table->unsignedInteger('owners')->default(0);
                $table->unsignedInteger('skipped')->default(0);
                $table->index(['schedule_id', 'id']);
            });
        }

        if (!Schema::hasTable('fcleaner_run_batches')) {
            Schema::create('fcleaner_run_batches', function (Blueprint $table) {
                $table->increments('id');
                $table->unsignedInteger('run_id');
                $table->text('deleted_ids');
                $table->text('owner_ids');
                $table->index(['run_id', 'id']);
            });
        }

        if (!Schema::hasTable('fcleaner_pending_files')) {
            Schema::create('fcleaner_pending_files', function (Blueprint $table) {
                $table->increments('id');
                $table->unsignedInteger('run_id')->nullable()->index();
                $table->char('path_key', 64)->unique();
                $table->string('disk', 100);
                $table->text('path');
                $table->boolean('detached')->default(false);
                $table->unsignedInteger('attempts')->default(0);
                $table->unsignedBigInteger('retry_at')->default(0)->index();
            });
        }
        $hasCreationKey = Schema::hasColumn('fcleaner_schedules', 'creation_key');
        $hasRevision = Schema::hasColumn('fcleaner_schedules', 'revision');
        if (!$hasCreationKey || !$hasRevision) {
            Schema::table('fcleaner_schedules', function (Blueprint $table) use ($hasCreationKey, $hasRevision) {
                if (!$hasCreationKey) {
                    $table->char('creation_key', 64)->nullable();
                }
                if (!$hasRevision) {
                    $table->unsignedBigInteger('revision')->default(1);
                }
            });
        }
    }

    private function installIndexes()
    {
        $indexes = DB::query()->from(DB::raw('information_schema.statistics'))
            ->whereRaw('table_schema = database()')
            ->selectRaw('table_name AS table_name, index_name AS index_name, column_name AS column_name, seq_in_index AS position')
            ->get()->groupBy('table_name');
        $addIndex = function ($table, $name, array $columns, $unique = false) use ($indexes) {
            if (($indexes->get(DB::getTablePrefix().$table) ?? collect())->contains('index_name', $name)) {
                return;
            }
            Schema::table($table, function (Blueprint $schema) use ($name, $columns, $unique) {
                if ($unique) {
                    $schema->unique($columns, $name);
                } else {
                    $schema->index($columns, $name);
                }
            });
        };

        $addIndex('fcleaner_schedules', 'fcleaner_schedules_creation_key_unique', ['creation_key'], true);
        $addIndex('fcleaner_schedules', 'fcleaner_schedules_enabled_next_run_at_index', ['enabled', 'next_run_at']);
        $addIndex('fcleaner_runs', 'fcleaner_runs_confirmation_key_unique', ['confirmation_key'], true);
        $addIndex('fcleaner_runs', 'fcleaner_runs_schedule_id_id_index', ['schedule_id', 'id']);
        $addIndex('fcleaner_run_batches', 'fcleaner_run_batches_run_id_id_index', ['run_id', 'id']);
        $addIndex('fcleaner_pending_files', 'fcleaner_pending_files_path_key_unique', ['path_key'], true);
        $addIndex('fcleaner_pending_files', 'fcleaner_pending_files_run_id_index', ['run_id']);
        $addIndex('fcleaner_pending_files', 'fcleaner_pending_files_retry_at_index', ['retry_at']);
        $addIndex('attachments', 'fcleaner_attachment_path_idx', ['file_dir', 'file_name']);

        foreach (self::REFERENCES as $table => $columns) {
            foreach ($columns as $column) {
                $name = $this->name($table, $column);
                $hasLeadingIndex = ($indexes->get(DB::getTablePrefix().$table) ?? collect())->contains(function ($index) use ($column) {
                    return (int) $index->position === 1 && $index->column_name === $column;
                });
                if (!$hasLeadingIndex) {
                    $addIndex($table, $name.'_idx', [$column]);
                }
            }
        }
    }

    /**
     * Foreign keys are an optional extra guard. Stock FreeScout declares the reference columns as signed INT
     * while customers.id is INT UNSIGNED, and MySQL/MariaDB reject such keys. The core schema is left untouched:
     * a key is added only when the types match and no reference points to a missing customer.
     */
    private function installReferences(array $foreignKeys)
    {
        $customerType = $this->columnType('customers', 'id');
        foreach (self::REFERENCES as $table => $columns) {
            foreach ($columns as $column) {
                $name = $this->name($table, $column);
                if (in_array($name.'_fk', $foreignKeys, true)) {
                    continue;
                }
                if ($customerType === null || $this->columnType($table, $column) !== $customerType) {
                    Log::info("FCleaner skipped the foreign key {$table}.{$column}: its type differs from customers.id.");
                    continue;
                }
                if ($this->hasMissingCustomers($table, $column)) {
                    Log::warning("FCleaner skipped the foreign key {$table}.{$column}: some rows reference missing customers.");
                    continue;
                }
                // References were just verified. Without checks MySQL/MariaDB add the key in place
                // instead of copying the whole table while blocking writes.
                $checks = (int) DB::selectOne('SELECT @@SESSION.foreign_key_checks AS enabled')->enabled;
                DB::statement('SET SESSION foreign_key_checks = 0');
                try {
                    Schema::table($table, function (Blueprint $schema) use ($column, $name) {
                        $schema->foreign($column, $name.'_fk')->references('id')->on('customers')->onDelete('set null');
                    });
                } finally {
                    DB::statement('SET SESSION foreign_key_checks = '.$checks);
                }
            }
        }
    }

    private function foreignKeys()
    {
        return DB::query()->from(DB::raw('information_schema.referential_constraints'))
            ->whereRaw('constraint_schema = database()')
            ->selectRaw('constraint_name AS constraint_name')->get()->pluck('constraint_name')->all();
    }

    private function columnType($table, $column)
    {
        $row = DB::query()->from(DB::raw('information_schema.columns'))
            ->whereRaw('table_schema = database()')
            ->where('table_name', DB::getTablePrefix().$table)->where('column_name', $column)
            ->selectRaw('column_type AS column_type')->first();
        $type = $row ? $row->column_type : null;

        // Display widths such as int(10) and int(11) do not matter for key compatibility, the sign does.
        return $type === null ? null : trim(preg_replace('/\s+/', ' ', preg_replace('/\\(\\d+\\)|\\bzerofill\\b/i', '', strtolower($type))));
    }

    public function down()
    {
        $foreignKeys = $this->foreignKeys();
        foreach (self::REFERENCES as $table => $columns) {
            foreach ($columns as $column) {
                $name = $this->name($table, $column);
                if (in_array($name.'_fk', $foreignKeys, true)) {
                    Schema::table($table, function (Blueprint $schema) use ($name) {
                        $schema->dropForeign($name.'_fk');
                    });
                }
                if (DB::query()->from(DB::raw('information_schema.statistics'))->whereRaw('table_schema = database()')
                    ->where('table_name', DB::getTablePrefix().$table)->where('index_name', $name.'_idx')->exists()) {
                    Schema::table($table, function (Blueprint $schema) use ($name) {
                        $schema->dropIndex($name.'_idx');
                    });
                }
            }
        }

        Schema::table('attachments', function (Blueprint $table) {
            $table->dropIndex('fcleaner_attachment_path_idx');
        });

        Schema::dropIfExists('fcleaner_pending_files');
        Schema::dropIfExists('fcleaner_run_batches');
        Schema::dropIfExists('fcleaner_runs');
        Schema::dropIfExists('fcleaner_schedules');
        DB::table(config('database.migrations'))->whereIn('migration', [
            '2026_12_01_000000_create_fcleaner_schedules_table',
            '2026_12_01_000001_add_fcleaner_schedule_creation_key',
            '2026_12_01_000002_create_fcleaner_run_history',
            '2026_12_02_000003_add_fcleaner_safety_state',
            '2026_12_02_000004_protect_fcleaner_customer_references',
        ])->delete();
    }

    private function hasMissingCustomers($table, $column)
    {
        return DB::table($table)->whereNotNull($column)->whereNotExists(function ($query) use ($table, $column) {
            $query->selectRaw('1')->from('customers')->whereColumn('customers.id', $table.'.'.$column);
        })->exists();
    }

    private function name($table, $column)
    {
        return 'fcleaner_'.$table.'_'.$column;
    }
}
