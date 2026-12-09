<?php

namespace Modules\FCleaner\Services;

use App\Attachment;
use Illuminate\Support\Facades\Storage;
use Modules\FCleaner\Models\PendingFile;
use RuntimeException;
use Throwable;

class AttachmentPurge
{
    /**
     * The purge holds the global cleanup lock, so a slow storage must not keep cleanups waiting for long.
     */
    const TIME_BUDGET_SECONDS = 20;

    public function process()
    {
        $deadline = microtime(true) + self::TIME_BUDGET_SECONDS;
        $files = PendingFile::where('retry_at', '<=', time())->orderBy('id')->limit(250)->get();
        foreach ($files as $file) {
            if (microtime(true) >= $deadline) {
                break;
            }
            try {
                $this->purge($file);
            } catch (Throwable $error) {
                $file->attempts++;
                $file->retry_at = time() + min(3600, 60 * (2 ** min(6, $file->attempts - 1)));
                $file->save();
                if ($file->attempts === 1) {
                    report($error);
                }
            }
        }
    }

    private function purge(PendingFile $file)
    {
        $disk = Storage::disk($file->disk);
        $quarantine = 'fcleaner-purge/'.$file->id.'-'.$file->path_key;
        if (!$file->detached) {
            if (!$disk->exists($quarantine) && $disk->exists($file->path)) {
                if ($this->stillReferenced($file->path)) {
                    $file->delete();
                    return;
                }
                if (!$disk->move($file->path, $quarantine)) {
                    throw new RuntimeException("FCleaner cannot move pending attachment {$file->id}.");
                }
            }
            // After this is recorded a retry only touches the quarantine path, even if the original path is reused.
            $file->detached = true;
            $file->save();
        }
        if ($disk->exists($quarantine)) {
            $disk->delete($quarantine);
            if ($disk->exists($quarantine)) {
                throw new RuntimeException("FCleaner cannot delete pending attachment {$file->id}.");
            }
        }
        $file->delete();
    }

    private function stillReferenced(string $path)
    {
        $relative = substr($path, strlen(Attachment::DIRECTORY) + 1);
        $name = basename($relative);
        $directory = substr($relative, 0, -strlen($name));
        return Attachment::where('file_name', $name)->where(function ($query) use ($directory) {
            $query->where('file_dir', $directory);
            if ($directory === '') {
                $query->orWhereNull('file_dir');
            }
        })->exists();
    }
}
