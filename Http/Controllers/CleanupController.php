<?php

namespace Modules\FCleaner\Http\Controllers;

use App\Customer;
use App\Folder;
use App\Http\Controllers\Controller;
use App\Mailbox;
use App\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use InvalidArgumentException;
use Modules\FCleaner\Models\CleanupSchedule;
use Modules\FCleaner\Services\Cleanup;
use Modules\FCleaner\Services\CleanupLocked;
use Modules\FCleaner\Services\IntakeBusy;
use Modules\FCleaner\Services\ScheduleChanged;
use Modules\FCleaner\Services\ScheduleRunner;
use RuntimeException;

class CleanupController extends Controller
{
    const PREVIEW_KEY = 'fcleaner.preview';
    const MAX_LIMIT = 100;
    const PREVIEW_LIFETIME = 900;

    private const TICKET_DEFAULTS = [
        'mailbox-id' => [], 'folder-id' => [], 'status' => [], 'state' => [], 'as-user' => null,
        'with-attachments' => false, 'delete-customers' => false, 'all' => false,
    ];

    public function index(Request $request)
    {
        $mode = $request->query('mode') === 'customers' ? 'customers' : 'tickets';
        $values = $request->session()->getOldInput();
        $scheduleId = $request->query('schedule');
        if ($scheduleId && is_scalar($scheduleId) && ctype_digit((string) $scheduleId)) {
            $schedule = CleanupSchedule::findOrFail((int) $scheduleId);
            $mode = $schedule->mode;
            if ($schedule->id != ($values['schedule-id'] ?? null)) {
                $values = [];
            } elseif (isset($values['mode'])) {
                $values += self::TICKET_DEFAULTS;
            }
            $values += $schedule->formValues();
        }

        return $this->page($mode, $values);
    }

    public function preview(Request $request)
    {
        $request->session()->forget(self::PREVIEW_KEY);
        $rules = [
            'mode' => ['required', Rule::in(['tickets', 'customers'])],
            'limit' => 'required|integer|min:1|max:'.self::MAX_LIMIT,
            'older-than-days' => 'nullable|integer|min:1',
            'customer-ids' => 'nullable|string|max:2000',
            'mailbox-id' => 'array|max:100',
            'mailbox-id.*' => 'integer|min:1',
            'folder-id' => 'required_with:as-user|array|max:100',
            'folder-id.*' => 'integer|min:1',
            'status' => 'array|max:4',
            'status.*' => [Rule::in(array_keys(Cleanup::STATUSES))],
            'state' => 'array|max:3',
            'state.*' => [Rule::in(array_keys(Cleanup::STATES))],
            'as-user' => 'nullable|integer|min:1',
            'with-attachments' => 'boolean',
            'delete-customers' => 'boolean',
            'all' => 'boolean',
            'schedule-id' => 'nullable|integer|min:1',
            'schedule-revision' => 'required_with:schedule-id|integer|min:1',
        ];
        $validator = Validator::make($request->all(), $rules);
        if ($validator->fails()) {
            $scheduleId = filter_var($request->input('schedule-id'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

            return redirect()->route('fcleaner.index', [
                'mode' => $request->input('mode') === 'customers' ? 'customers' : 'tickets',
                'schedule' => $scheduleId ?: null,
            ])->withErrors($validator)->withInput();
        }
        $fields = array_filter(array_keys($rules), function ($field) {
            return strpos($field, '.') === false;
        });
        $data = $request->only($fields);
        $mode = $data['mode'];
        $schedule = null;
        if (!empty($data['schedule-id'])) {
            $schedule = CleanupSchedule::where('mode', $mode)->findOrFail($data['schedule-id']);
            try {
                $schedule->checkRevision($data['schedule-revision'] ?? null);
            } catch (ScheduleChanged $error) {
                return redirect()->route('fcleaner.index', ['schedule' => $schedule->id])
                    ->with('fcleaner-error', $error->getMessage());
            }
        }
        $options = [
            'older-than-days' => $data['older-than-days'] ?? null,
            'customer-id' => $this->splitCustomerIds($data['customer-ids'] ?? ''),
        ];
        if ($mode === 'tickets') {
            $data += self::TICKET_DEFAULTS;
            $options += array_intersect_key($data, self::TICKET_DEFAULTS);
        }

        try {
            [$records, $token] = $this->preparePreview($request, $mode, $data, $options);
            return $this->page($mode, $data + $this->scheduleOptions($request, $schedule), $records, $token);
        } catch (CleanupLocked $error) {
            return $this->page($mode, $data + $this->scheduleOptions($request, $schedule))
                ->with('selectionError', 'FCleaner уже выполняет предпросмотр или очистку. Дождитесь завершения.');
        } catch (InvalidArgumentException $error) {
            return $this->page($mode, $data + $this->scheduleOptions($request, $schedule))
                ->with('selectionError', $error->getMessage());
        }
    }

    public function previewSchedule(Request $request, $id)
    {
        $request->session()->forget(self::PREVIEW_KEY);
        $schedule = CleanupSchedule::findOrFail($id);
        $values = $schedule->formValues();
        $values['limit'] = min(self::MAX_LIMIT, $schedule->record_limit);
        try {
            [$records, $token] = $this->preparePreview($request, $schedule->mode, $values, $schedule->options, [
                'schedule-key' => $schedule->selectionKey(),
            ]);

            return $this->page($schedule->mode, $values, $records, $token)->with('manualSchedule', $schedule);
        } catch (CleanupLocked $error) {
            return redirect()->route('fcleaner.index', ['schedule' => $id])
                ->with('fcleaner-error', 'FCleaner уже выполняет предпросмотр или очистку. Дождитесь завершения.');
        } catch (InvalidArgumentException $error) {
            return redirect()->route('fcleaner.index', ['schedule' => $id])->with('fcleaner-error', $error->getMessage());
        }
    }

    private function preparePreview(Request $request, $mode, array $data, array $options, array $extra = [])
    {
        $cleanup = new Cleanup($options);
        $sample = function () use ($cleanup, $mode, $data) {
            return $cleanup->sample($cleanup->matching($mode), $mode, (int) $data['limit']);
        };
        $records = $mode === 'customers' ? $cleanup->exclusively($sample) : $sample();
        $token = bin2hex(random_bytes(32));
        $request->session()->put(self::PREVIEW_KEY, [
            'token' => $token,
            'user' => $request->user()->id,
            'expires' => time() + self::PREVIEW_LIFETIME,
            'mode' => $mode,
            'options' => $options,
            'form' => $data,
            'ids' => $records->pluck('id')->all(),
        ] + $extra);

        return [$records, $token];
    }

    public function apply(Request $request)
    {
        $preview = self::reviewed($request);
        if (!$preview || !$preview['ids']) {
            return redirect()->route('fcleaner.index')->with('fcleaner-error', 'Откройте свежий предварительный просмотр.');
        }
        $request->session()->forget(self::PREVIEW_KEY);
        if (isset($preview['schedule-key'])) {
            $id = $preview['form']['schedule-id'];
            $back = redirect()->route('fcleaner.index', ['schedule' => $id]);
            try {
                $run = (new ScheduleRunner())->manual($id, $preview);
                return redirect()->route('fcleaner.schedules.run', ['id' => $run->id]);
            } catch (IntakeBusy $error) {
                return $back->with('fcleaner-error', 'FreeScout принимает почту. Повторите очистку после завершения приёма.');
            } catch (CleanupLocked $error) {
                return $back->with('fcleaner-error', 'Очистка выполняется. Повторите после её завершения.');
            } catch (InvalidArgumentException $error) {
                return $back->with('fcleaner-error', $error->getMessage());
            }
        }

        $mode = $preview['mode'];
        $back = redirect()->route('fcleaner.index', [
            'mode' => $mode, 'schedule' => $preview['form']['schedule-id'] ?? null,
        ])->withInput($preview['form'] ?? []);
        try {
            $cleanup = new Cleanup($preview['options']);
            [$deleted, $owners] = $cleanup->exclusively(function () use ($cleanup, $preview, $mode) {
                return $cleanup->applyBatch($cleanup->matching($mode), $mode, $preview['ids']);
            });
        } catch (IntakeBusy $error) {
            return $back->with('fcleaner-error', 'FreeScout принимает почту. Повторите очистку после завершения приёма.');
        } catch (CleanupLocked $error) {
            return $back->with('fcleaner-error', 'Очистка выполняется. Повторите после её завершения.');
        } catch (InvalidArgumentException $error) {
            return $back->with('fcleaner-error', $error->getMessage());
        } catch (RuntimeException $error) {
            report($error);
            return $back->with('fcleaner-error', 'Очистка прервана. Подробности доступны в журнале FreeScout.');
        }

        $skipped = count($preview['ids']) - $deleted;
        $result = $mode === 'tickets'
            ? "Удалено тикетов: {$deleted}. Удалено клиентов: {$owners}."
            : "Удалено клиентов: {$deleted}.";
        $files = $mode === 'tickets' && $deleted ? ' Файлы вложений удаляются в фоне.' : '';

        return $back->with('fcleaner-result', $result." Пропущено после повторной проверки: {$skipped}.".$files);
    }

    public static function reviewed(Request $request)
    {
        $token = $request->input('preview-token');
        $preview = $request->session()->get(self::PREVIEW_KEY);
        if (is_string($token) && $preview && $preview['expires'] >= time()
            && $preview['user'] === $request->user()->id && hash_equals($preview['token'], $token)) {
            return $preview;
        }

        return null;
    }

    private function scheduleOptions(Request $request, ?CleanupSchedule $schedule)
    {
        $fields = ['schedule-name', 'schedule-start', 'schedule-interval', 'schedule-unit', 'schedule-limit', 'schedule-original-start'];
        if ($schedule !== null) {
            return $request->only($fields) + $schedule->formValues();
        }

        return $request->only(array_merge($fields, ['schedule-enabled']));
    }

    private function page($mode, array $values = [], $records = null, $token = null)
    {
        $mailboxes = collect();
        $folders = collect();
        $foldersByMailbox = collect();
        $agents = collect();
        $folderLabels = collect();
        $agentFolders = collect();
        $selectedMailboxes = $this->formIds($values['mailbox-id'] ?? []);
        $selectedFolders = $this->formIds($values['folder-id'] ?? []);
        $selectedAgent = $this->formIds((array) ($values['as-user'] ?? []))[0] ?? null;
        if ($mode === 'tickets') {
            $mailboxes = Mailbox::orderBy('name')->get(['id', 'name']);
            $folders = Folder::whereIn('mailbox_id', $mailboxes->pluck('id')->all())
                ->orderBy('id')->get()->keyBy('id');
            $foldersByMailbox = $folders->groupBy('mailbox_id');
            $agentFolders = $folders->filter([Cleanup::class, 'folderRequiresAgent']);
            $ownerIds = $folders->pluck('user_id')->filter()->unique();
            $users = User::nonDeleted()
                ->orWhereIn('id', $ownerIds->merge($selectedAgent ? [$selectedAgent] : [])->all())
                ->orderBy('first_name')->orderBy('last_name')->get()
                ->keyBy('id');
            $agents = $users->reject(function ($user) use ($selectedAgent) {
                return $user->isDeleted() && $user->id != $selectedAgent;
            });
            $folderLabels = $folders->map(function ($folder) use ($users) {
                $label = $folder->getTypeName() ?: 'Папка №'.$folder->id;
                if ($folder->user_id) {
                    $owner = $users->get($folder->user_id);
                    $label .= ' — '.($owner ? ($owner->getFullName() ?: $owner->email) : 'сотрудник №'.$folder->user_id);
                }

                return $label;
            });
        }

        $rawCustomerIds = $values['customer-ids'] ?? '';
        $submittedCustomerIds = is_string($rawCustomerIds) && strlen($rawCustomerIds) <= 2000
            ? $this->splitCustomerIds($rawCustomerIds) : [];
        $selectedCustomers = $this->formIds($submittedCustomerIds);
        $canEnhanceCustomers = is_string($rawCustomerIds) && strlen($rawCustomerIds) <= 2000
            && count($selectedCustomers) === count(array_unique($submittedCustomerIds));
        $recordCustomers = $records === null ? collect() : $records->pluck($mode === 'tickets' ? 'customer_id' : 'id');
        $customerLabels = Customer::with('emails')->whereIn('id', $recordCustomers->merge($selectedCustomers)->filter()->unique()->all())
            ->get()->mapWithKeys(function ($customer) {
                $name = $customer->getFullName();
                $email = optional($customer->emails->first())->email;
                $label = $name && $email ? $name.' <'.$email.'>' : ($name ?: $email);

                return [$customer->id => $label ?: 'Клиент №'.$customer->id];
            });

        return view('fcleaner::cleanup', compact(
            'mode', 'values', 'records', 'token', 'mailboxes', 'folders', 'foldersByMailbox', 'agents',
            'folderLabels', 'agentFolders', 'selectedMailboxes', 'selectedFolders', 'selectedAgent',
            'selectedCustomers', 'canEnhanceCustomers', 'customerLabels'
        ));
    }

    private function splitCustomerIds($value)
    {
        $ids = preg_split('/[\s,]+/u', $value, -1, PREG_SPLIT_NO_EMPTY);

        return $ids === false ? [$value] : $ids;
    }

    private function formIds(array $values)
    {
        return array_values(array_unique(array_filter($values, function ($value) {
            return is_scalar($value) && filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        })));
    }
}
