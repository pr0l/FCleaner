<?php

namespace Modules\FCleaner\Models;

use Illuminate\Database\Eloquent\Model;

class CleanupRunBatch extends Model
{
    public $timestamps = false;

    protected $table = 'fcleaner_run_batches';

    protected $casts = ['deleted_ids' => 'array', 'owner_ids' => 'array'];
}
