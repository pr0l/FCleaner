<?php

namespace Modules\FCleaner\Models;

use Illuminate\Database\Eloquent\Model;

class CleanupRun extends Model
{
    const STATUS_LABELS = [
        'running' => 'Выполняется',
        'completed' => 'Выполнено',
        'failed' => 'Ошибка',
        'interrupted' => 'Прервано',
    ];

    public $timestamps = false;

    protected $table = 'fcleaner_runs';

    protected $casts = [
        'started_at' => 'integer',
        'finished_at' => 'integer',
        'deleted' => 'integer',
        'owners' => 'integer',
        'skipped' => 'integer',
    ];

    public function batches()
    {
        return $this->hasMany(CleanupRunBatch::class, 'run_id');
    }

    public function result()
    {
        return ['deleted' => $this->deleted, 'owners' => $this->owners, 'skipped' => $this->skipped];
    }
}
