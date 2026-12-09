<?php

namespace Modules\FCleaner\Services;

use RuntimeException;

class LockUnavailable extends RuntimeException
{
    public static function open($path)
    {
        $file = @fopen($path, 'c');
        if (!$file) {
            throw new self("FCleaner cannot open the lock file {$path}. The web server and the scheduler must be able to write it.");
        }
        // The web server and cron may run as different users. The file only carries flock() state.
        @chmod($path, 0666);

        return $file;
    }

    public function render($request)
    {
        return redirect()->back()->with(
            'fcleaner-error',
            'FCleaner не может открыть файл блокировки. Проверьте права на storage/app для веб-сервера и планировщика.'
        );
    }
}
