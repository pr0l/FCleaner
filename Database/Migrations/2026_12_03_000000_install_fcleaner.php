<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class InstallFCleaner extends Migration
{
    private const REFERENCES = [
        'conversations' => ['customer_id', 'created_by_customer_id'],
        'threads' => ['customer_id', 'created_by_customer_id'],
    ];

    public function up()
    {
        foreach (['fcleaner_schedules', 'fcleaner_runs', 'fcleaner_run_batches', 'fcleaner_pending_files'] as $table) {
            if (Schema::hasTable($table)) {
                throw new RuntimeException('The FCleaner installation migration requires a database without FCleaner tables.');
            }
        }
        $this->checkCustomerReferences();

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

        Schema::create('fcleaner_run_batches', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('run_id');
            $table->text('deleted_ids');
            $table->text('owner_ids');
            $table->index(['run_id', 'id']);
        });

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
        Schema::table('attachments', function (Blueprint $table) {
            $table->index(['file_dir', 'file_name'], 'fcleaner_attachment_path_idx');
        });

        foreach (self::REFERENCES as $table => $columns) {
            Schema::table($table, function (Blueprint $schema) use ($table, $columns) {
                foreach ($columns as $column) {
                    $name = $this->name($table, $column);
                    if ($table !== 'conversations' || $column !== 'customer_id') {
                        $schema->index($column, $name.'_idx');
                    }
                    $schema->foreign($column, $name.'_fk')->references('id')->on('customers')->onDelete('set null');
                }
            });
        }
    }

    public function down()
    {
        foreach (self::REFERENCES as $table => $columns) {
            Schema::table($table, function (Blueprint $schema) use ($table, $columns) {
                foreach ($columns as $column) {
                    $name = $this->name($table, $column);
                    $schema->dropForeign($name.'_fk');
                    if ($table !== 'conversations' || $column !== 'customer_id') {
                        $schema->dropIndex($name.'_idx');
                    }
                }
            });
        }

        Schema::table('attachments', function (Blueprint $table) {
            $table->dropIndex('fcleaner_attachment_path_idx');
        });

        Schema::dropIfExists('fcleaner_pending_files');
        Schema::dropIfExists('fcleaner_run_batches');
        Schema::dropIfExists('fcleaner_runs');
        Schema::dropIfExists('fcleaner_schedules');
    }

    private function checkCustomerReferences()
    {
        foreach (self::REFERENCES as $table => $columns) {
            foreach ($columns as $column) {
                if (DB::table($table)->whereNotNull($column)->whereNotExists(function ($query) use ($table, $column) {
                    $query->selectRaw('1')->from('customers')->whereColumn('customers.id', $table.'.'.$column);
                })->exists()) {
                    throw new RuntimeException("Cannot add a customer foreign key: {$table}.{$column} has missing customers.");
                }
            }
        }
    }

    private function name($table, $column)
    {
        return 'fcleaner_'.$table.'_'.$column;
    }
}
