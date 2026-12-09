<?php

namespace Modules\FCleaner\Services;

use App\Attachment;
use Illuminate\Filesystem\FilesystemAdapter;
use Modules\FCleaner\Models\PendingFile;

class DeferredAttachmentDisk extends FilesystemAdapter
{
    private $diskName;
    private $runId;

    public function __construct(FilesystemAdapter $disk, string $diskName, ?int $runId)
    {
        parent::__construct($disk->getDriver());
        $this->diskName = $diskName;
        $this->runId = $runId;
    }

    public function delete($paths)
    {
        $paths = is_array($paths) ? $paths : func_get_args();
        $prefix = Attachment::DIRECTORY.'/';
        foreach ($paths as $path) {
            if (!is_string($path) || strpos($path, $prefix) !== 0 || substr($path, -1) === '/'
                || strpos($path, '\\') !== false || strpos($path, "\0") !== false
                || array_intersect(['.', '..', ''], explode('/', $path))) {
                // A malformed attachment record must not block the batch forever, and its path is not safe to delete.
                // The database rows are still removed; a file, if any, stays on disk for manual review.
                \Log::warning('FCleaner skipped deleting a file with an invalid attachment path.', [
                    'disk' => $this->diskName,
                    'path' => is_scalar($path) ? (string) $path : gettype($path),
                    'run_id' => $this->runId,
                ]);
                continue;
            }
            $key = hash('sha256', $this->diskName."\0".$path);
            if (!PendingFile::where('path_key', $key)->exists()) {
                $file = new PendingFile();
                $file->run_id = $this->runId;
                $file->path_key = $key;
                $file->disk = $this->diskName;
                $file->path = $path;
                $file->save();
            }
        }

        return true;
    }
}
