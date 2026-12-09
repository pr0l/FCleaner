<?php

namespace Modules\FCleaner\Http\Controllers;

use App\Http\Controllers\Controller;
use Carbon\Carbon;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use InvalidArgumentException;
use Modules\FCleaner\Models\CleanupRun;
use Modules\FCleaner\Models\CleanupSchedule;
use Modules\FCleaner\Models\PendingFile;
use Modules\FCleaner\Services\Cleanup;
use Modules\FCleaner\Services\CleanupLocked;
use Modules\FCleaner\Services\ScheduleChanged;

class ScheduleController extends Controller
{
    public function index()
    {
        return view('fcleaner::schedules', ['schedules' => CleanupSchedule::orderBy('id')->paginate(30)]);
    }

    public function history(Request $request)
    {
        $scheduleId = filter_var($request->query('schedule'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $query = CleanupRun::orderBy('id', 'desc');
        if ($scheduleId) {
            $query->where('schedule_id', $scheduleId);
        }

        return view('fcleaner::history', [
            'runs' => $query->paginate(30)->appends($scheduleId ? ['schedule' => $scheduleId] : []),
            'scheduleId' => $scheduleId,
        ]);
    }

    public function run($id)
    {
        $run = CleanupRun::findOrFail($id);

        return view('fcleaner::run', [
            'run' => $run,
            'batches' => $run->batches()->orderBy('id')->paginate(10),
            'pendingFiles' => PendingFile::where('run_id', $run->id)->count(),
        ]);
    }

    public function save(Request $request)
    {
        $preview = CleanupController::reviewed($request);
        if (!$preview || isset($preview['schedule-key'])) {
            return redirect()->route('fcleaner.index')->with('fcleaner-error', 'Откройте свежий предварительный просмотр.');
        }

        return $this->persist($request, $preview['form']['schedule-id'] ?? null, $preview);
    }

    public function update(Request $request, $id)
    {
        return $this->persist($request, $id);
    }

    public function saveFilters(Request $request, $id)
    {
        $back = redirect()->route('fcleaner.index', ['schedule' => $id]);
        $preview = CleanupController::reviewed($request);
        if (!$preview || isset($preview['schedule-key']) || ($preview['form']['schedule-id'] ?? null) != $id) {
            return $back->with('fcleaner-error', 'Откройте свежий предварительный просмотр фильтров.');
        }

        if ($request->exists('schedule-name')) {
            return $this->persist($request, $id, $preview);
        }

        return $this->change(function () use ($request, $id, $preview) {
            $schedule = CleanupSchedule::where('mode', $preview['mode'])->findOrFail($id);
            $schedule->checkRevision($preview['form']['schedule-revision'] ?? null);
            $schedule->options = $preview['options'];
            $schedule->saveEdit();
            $request->session()->forget(CleanupController::PREVIEW_KEY);

            return 'Фильтры задания сохранены.';
        }, $back, $back, $preview['form']);
    }

    private function persist(Request $request, $existingId, ?array $preview = null)
    {
        $editRoute = ['schedule' => $existingId];
        $back = redirect()->route('fcleaner.index', $editRoute + ['mode' => $preview['mode'] ?? null]);
        $scheduleFields = ['schedule-name', 'schedule-start', 'schedule-interval', 'schedule-unit', 'schedule-limit', 'schedule-enabled', 'schedule-original-start'];
        $input = $request->only($scheduleFields);
        $revision = $preview ? ($preview['form']['schedule-revision'] ?? null) : $request->input('schedule-revision');
        $oldInput = $input + ($preview['form'] ?? ['schedule-id' => $existingId, 'schedule-revision' => $revision]);
        if ($existingId !== null) {
            unset($oldInput['schedule-enabled']);
        }
        $validator = Validator::make($input, [
            'schedule-name' => 'required|string|max:120',
            'schedule-start' => 'required|date_format:Y-m-d\TH:i',
            'schedule-interval' => 'required|integer|min:1|max:65535',
            'schedule-unit' => 'required|in:hours,days',
            'schedule-limit' => 'required|integer|min:1|max:2147483647',
            'schedule-enabled' => $existingId === null ? 'required|boolean' : 'boolean',
        ], [], [
            'schedule-name' => 'название задания',
            'schedule-start' => 'дата и время запуска',
            'schedule-interval' => 'интервал',
            'schedule-unit' => 'единица интервала',
            'schedule-limit' => 'лимит записей',
            'schedule-enabled' => 'состояние задания',
        ]);
        if ($validator->fails()) {
            return $back->withErrors($validator)->withInput($oldInput);
        }
        $start = Carbon::createFromFormat('Y-m-d\TH:i', $input['schedule-start'], CleanupSchedule::timezone())
            ->second(0)->timestamp;

        return $this->change(function () use ($existingId, $input, $preview, $request, $start, $revision) {
            if ($existingId !== null) {
                $schedule = CleanupSchedule::findOrFail($existingId);
                $schedule->checkRevision($revision);
            } else {
                $creationKey = hash('sha256', $preview['token']);
                if (CleanupSchedule::where('creation_key', $creationKey)->exists()) {
                    $request->session()->forget(CleanupController::PREVIEW_KEY);
                    return 'Задание уже сохранено.';
                }
                $schedule = new CleanupSchedule();
                $schedule->creation_key = $creationKey;
            }
            $now = time();
            $storedStart = $schedule->next_run_at;
            if ($existingId !== null && ($input['schedule-original-start'] ?? null) === $input['schedule-start']) {
                $start = $storedStart;
            }
            $sameStart = $storedStart !== null && intdiv($storedStart, 60) === intdiv($start, 60);
            if ($start <= $now && !$sameStart) {
                throw new InvalidArgumentException('Укажите дату и время запуска в будущем.');
            }
            $wasEnabled = $schedule->enabled;
            $schedule->name = $input['schedule-name'];
            if ($preview !== null) {
                $schedule->mode = $preview['mode'];
                $schedule->options = $preview['options'];
            }
            $schedule->record_limit = $input['schedule-limit'];
            $schedule->interval_value = $input['schedule-interval'];
            $schedule->interval_unit = $input['schedule-unit'];
            $schedule->next_run_at = $sameStart ? $storedStart : $start;
            if (array_key_exists('schedule-enabled', $input)) {
                $schedule->enabled = $input['schedule-enabled'];
            }
            if (!$wasEnabled && $schedule->enabled) {
                $schedule->next_run_at = $schedule->nextAfter($now);
            }
            $schedule->saveEdit();
            $request->session()->forget(CleanupController::PREVIEW_KEY);

            if ($wasEnabled !== null && $wasEnabled !== $schedule->enabled) {
                return $schedule->enabled ? 'Расписание сохранено. Задание включено.' : 'Расписание сохранено. Задание на паузе.';
            }

            return 'Задание сохранено.';
        }, $back, $existingId === null ? null : redirect()->route('fcleaner.index', $editRoute), $oldInput);
    }

    public function toggle(Request $request, $id)
    {
        $data = $request->validate(['enabled' => 'required|boolean']);
        $enabled = (bool) $data['enabled'];

        return $this->change(function () use ($request, $id, $enabled) {
            $schedule = CleanupSchedule::findOrFail($id);
            $schedule->checkRevision($request->input('schedule-revision'));
            if ($schedule->enabled !== $enabled) {
                $schedule->enabled = $enabled;
                if ($enabled) {
                    $schedule->next_run_at = $schedule->nextAfter(time());
                }
                $schedule->saveEdit();
            }

            return $enabled ? 'Задание включено.' : 'Задание приостановлено.';
        });
    }

    public function destroy(Request $request, $id)
    {
        return $this->change(function () use ($request, $id) {
            $schedule = CleanupSchedule::findOrFail($id);
            $schedule->checkRevision($request->input('schedule-revision'));
            $schedule->delete();

            return 'Задание удалено.';
        });
    }

    private function change(callable $change, $back = null, $success = null, ?array $oldInput = null)
    {
        try {
            $message = (new Cleanup())->exclusively($change);
            return ($success ?: redirect()->route('fcleaner.schedules'))->with('fcleaner-result', $message);
        } catch (CleanupLocked $error) {
            $message = 'Очистка выполняется. Повторите после её завершения.';
        } catch (ScheduleChanged $error) {
            session()->forget(CleanupController::PREVIEW_KEY);
            return ($back ?: redirect()->route('fcleaner.schedules'))->with('fcleaner-error', $error->getMessage());
        } catch (InvalidArgumentException $error) {
            $message = $error->getMessage();
        } catch (QueryException $error) {
            report($error);
            $message = 'Не удалось сохранить изменение. Подробности доступны в журнале FreeScout.';
        }

        $response = ($back ?: redirect()->route('fcleaner.schedules'))->with('fcleaner-error', $message);
        return $oldInput === null ? $response : $response->withInput($oldInput);
    }
}
