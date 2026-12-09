<?php

namespace Modules\FCleaner\Services;

use RuntimeException;

class CustomerIntakeLock
{
    private $reader;
    private $writer;

    public function startIntake()
    {
        if ($this->reader === null) {
            try {
                $this->reader = $this->acquire(LOCK_SH);
            } catch (RuntimeException $error) {
                // Mail import must never fail because of FCleaner. Fresh customers stay protected by the minimum age.
                report($error);
            }
        }
    }

    public function finishIntake()
    {
        if ($this->reader !== null) {
            fclose($this->reader);
            $this->reader = null;
        }
    }

    public function forDeletion(callable $run, int $waitSeconds = 0)
    {
        if ($this->writer !== null) {
            return $run();
        }

        $this->writer = $this->acquire(LOCK_EX | LOCK_NB, $waitSeconds);
        try {
            return $run();
        } finally {
            fclose($this->writer);
            $this->writer = null;
        }
    }

    private function acquire(int $operation, int $waitSeconds = 0)
    {
        $file = LockUnavailable::open(storage_path('app/fcleaner-intake.lock'));
        $deadline = microtime(true) + $waitSeconds;
        while (!flock($file, $operation, $busy)) {
            if ($busy && microtime(true) < $deadline) {
                usleep(100000);
                continue;
            }
            fclose($file);
            if ($busy) {
                throw new IntakeBusy('FreeScout is importing mail. Customer cleanup is temporarily unavailable.');
            }
            throw new RuntimeException('Unable to acquire the FCleaner intake lock.');
        }

        return $file;
    }
}
