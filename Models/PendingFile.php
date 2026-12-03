<?php

namespace Modules\FCleaner\Models;

use Illuminate\Database\Eloquent\Model;

class PendingFile extends Model
{
    public $timestamps = false;

    protected $table = 'fcleaner_pending_files';

    protected $casts = ['detached' => 'boolean', 'attempts' => 'integer'];
}
