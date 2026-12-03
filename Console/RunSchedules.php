<?php

namespace Modules\FCleaner\Console;

use Illuminate\Console\Command;
use Modules\FCleaner\Models\CleanupSchedule;
use Modules\FCleaner\Services\CleanupLocked;
use Modules\FCleaner\Services\IntakeBusy;
use Modules\FCleaner\Services\ScheduleRunner;

class RunSchedules extends Command
{
    protected $signature = 'fcleaner:run-scheduled';

    protected $description = 'Run due FCleaner schedules';

    public function handle()
    {
        $runner = new ScheduleRunner();
        $due = CleanupSchedule::due(time())->orderBy('next_run_at')->orderBy('id')->pluck('id');
        foreach ($due as $id) {
            try {
                $run = $runner->scheduled($id);
                if ($run) {
                    $this->line("FCleaner schedule #{$id}: {$run->status}");
                }
            } catch (IntakeBusy $error) {
                $this->warn($error->getMessage());
            } catch (CleanupLocked $error) {
                $this->warn($error->getMessage());
                return 0;
            }
        }

        return 0;
    }

}
