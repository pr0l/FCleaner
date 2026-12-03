<?php

namespace Modules\FCleaner\Console;

use Illuminate\Console\Command;
use Modules\FCleaner\Services\AttachmentPurge;
use Modules\FCleaner\Services\Cleanup;
use Modules\FCleaner\Services\CleanupLocked;

class PurgeFiles extends Command
{
    protected $signature = 'fcleaner:purge-files';

    protected $description = 'Process pending attachment deletions from committed FCleaner batches';

    public function handle()
    {
        try {
            (new Cleanup())->exclusively(function () {
                (new AttachmentPurge())->process();
            });
        } catch (CleanupLocked $error) {
            return 0;
        }

        return 0;
    }
}
