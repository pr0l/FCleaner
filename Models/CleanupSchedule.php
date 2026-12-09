<?php

namespace Modules\FCleaner\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;
use Modules\FCleaner\Services\ScheduleChanged;

class CleanupSchedule extends Model
{
    protected $table = 'fcleaner_schedules';

    protected $casts = [
        'options' => 'array',
        'enabled' => 'boolean',
        'next_run_at' => 'integer',
        'last_run_at' => 'integer',
        'last_result' => 'array',
        'record_limit' => 'integer',
        'interval_value' => 'integer',
        'revision' => 'integer',
    ];

    public function scopeDue($query, $now)
    {
        return $query->where('enabled', true)->where('next_run_at', '<=', $now);
    }

    public function nextAfter($now)
    {
        if ($this->next_run_at > $now) {
            return $this->next_run_at;
        }

        if ($this->interval_unit === 'hours') {
            $interval = $this->interval_value * 3600;
            $steps = intdiv($now - $this->next_run_at, $interval) + 1;

            return $this->next_run_at + $steps * $interval;
        }

        // Day intervals keep the local wall-clock time across DST changes in the FreeScout timezone.
        // Starting one period early is enough: a DST shift is at most an hour and a period is at least a day.
        $base = self::localDate($this->next_run_at);
        $steps = max(1, intdiv($now - $this->next_run_at, $this->interval_value * 86400));
        do {
            $next = $base->copy()->addDays($steps * $this->interval_value);
            $steps++;
        } while ($next->timestamp <= $now);

        return $next->timestamp;
    }

    /**
     * Timezone from FreeScout general settings (APP_TIMEZONE).
     */
    public static function timezone()
    {
        $timezone = config('app.timezone');
        try {
            return (new \DateTimeZone(is_string($timezone) && $timezone !== '' ? $timezone : 'UTC'))->getName();
        } catch (\Exception $error) {
            return 'UTC';
        }
    }

    public static function localDate($timestamp)
    {
        return Carbon::createFromTimestamp($timestamp, self::timezone());
    }

    public function selectionKey()
    {
        return hash('sha256', serialize([$this->mode, $this->options, $this->record_limit]));
    }

    public function checkRevision($revision)
    {
        $validated = filter_var($revision, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($validated === false || $validated !== $this->revision) {
            throw new ScheduleChanged('Задание изменилось после открытия формы. Проверьте актуальные настройки.');
        }
    }

    public function saveEdit()
    {
        $this->revision = $this->exists ? $this->revision + 1 : 1;
        $this->save();
    }

    public function formValues()
    {
        return $this->options + [
            'mode' => $this->mode,
            'customer-ids' => implode(', ', $this->options['customer-id'] ?? []),
            'limit' => min(100, $this->record_limit),
            'schedule-id' => $this->id,
            'schedule-revision' => $this->revision,
            'schedule-original-start' => self::localDate($this->next_run_at)->format('Y-m-d\TH:i'),
            'schedule-name' => $this->name,
            'schedule-start' => self::localDate($this->next_run_at)->format('Y-m-d\TH:i'),
            'schedule-has-run' => $this->last_run_at !== null,
            'schedule-interval' => $this->interval_value,
            'schedule-unit' => $this->interval_unit,
            'schedule-limit' => $this->record_limit,
            'schedule-enabled' => $this->enabled,
        ];
    }
}
