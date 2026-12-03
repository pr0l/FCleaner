<?php

namespace Modules\FCleaner\Services;

use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Modules\FCleaner\Models\CleanupRun;
use Modules\FCleaner\Models\CleanupRunBatch;
use Modules\FCleaner\Models\CleanupSchedule;
use Throwable;

class ScheduleRunner
{
    public function scheduled($id)
    {
        return (new Cleanup())->exclusively(function () use ($id) {
            $now = time();
            $schedule = CleanupSchedule::due($now)->find($id);
            if ($schedule) {
                return (new Cleanup($schedule->options))->withCustomerIntake($schedule->mode, function () use ($schedule) {
                    return $this->run($schedule, time());
                }, 15);
            }

            return null;
        });
    }

    public function manual($id, array $preview)
    {
        return (new Cleanup())->exclusively(function () use ($id, $preview) {
            $key = hash('sha256', $preview['token']);
            $previous = CleanupRun::where('confirmation_key', $key)->first();
            if ($previous) {
                return $previous;
            }
            $schedule = CleanupSchedule::findOrFail($id);
            if (!hash_equals($schedule->selectionKey(), $preview['schedule-key'])) {
                throw new InvalidArgumentException('Фильтры или лимит задания изменились. Откройте свежий предварительный просмотр.');
            }

            return (new Cleanup($schedule->options))->withCustomerIntake($schedule->mode, function () use ($schedule, $preview, $key) {
                return $this->run($schedule, time(), $preview['ids'], $key);
            });
        });
    }

    private function run(CleanupSchedule $schedule, int $now, ?array $ids = null, ?string $confirmationKey = null)
    {
        $run = DB::transaction(function () use ($schedule, $now, $ids, $confirmationKey) {
            foreach (CleanupRun::where('status', 'running')->get() as $interrupted) {
                $interrupted->status = 'interrupted';
                $interrupted->finished_at = $now;
                $interrupted->save();
                if ($interrupted->schedule_id != $schedule->id) {
                    $previousSchedule = CleanupSchedule::where('last_status', 'running')
                        ->where('last_run_at', $interrupted->started_at)->find($interrupted->schedule_id);
                    if ($previousSchedule) {
                        $previousSchedule->last_status = 'interrupted';
                        $previousSchedule->last_result = $interrupted->result();
                        $previousSchedule->save();
                    }
                }
            }
            $run = new CleanupRun();
            $run->schedule_id = $schedule->id;
            $run->schedule_name = $schedule->name;
            $run->mode = $schedule->mode;
            $run->source = $ids === null ? 'scheduled' : 'manual';
            $run->status = 'running';
            $run->started_at = $now;
            $run->confirmation_key = $confirmationKey;
            $run->save();

            if ($ids === null) {
                $schedule->next_run_at = $schedule->nextAfter($now);
            }
            $schedule->last_run_at = $now;
            $schedule->last_status = 'running';
            $schedule->last_result = null;
            $schedule->save();

            return $run;
        });

        $record = function (array $deletedIds, array $ownerIds, int $skipped) use ($run) {
            if ($deletedIds || $ownerIds) {
                $batch = new CleanupRunBatch();
                $batch->deleted_ids = $deletedIds;
                $batch->owner_ids = $ownerIds;
                $run->batches()->save($batch);
            }
            $run->deleted += count($deletedIds);
            $run->owners += count($ownerIds);
            $run->skipped += $skipped;
            $run->save();
        };
        $status = 'completed';
        try {
            $cleanup = new Cleanup($schedule->options);
            $query = $cleanup->matching($schedule->mode);
            if ($ids === null) {
                foreach ($cleanup->applyBatches($query, $schedule->mode, $schedule->record_limit, $record, $run->id) as $batch) {
                    // Advancing the generator applies and records each batch.
                }
            } else {
                $cleanup->applyBatch($query, $schedule->mode, $ids, $record, $run->id);
            }
        } catch (Throwable $error) {
            $status = 'failed';
            report($error);
        }

        return DB::transaction(function () use ($run, $schedule, $status) {
            $run = $run->fresh();
            $run->status = $status;
            $run->finished_at = time();
            $run->save();
            $schedule->last_status = $status;
            $schedule->last_result = $run->result();
            $schedule->save();

            return $run;
        });
    }
}
