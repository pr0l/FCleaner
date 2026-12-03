@extends('layouts.app')

@section('title', 'FCleaner')

@section('stylesheets')
<style {!! \Helper::cspNonceAttr() !!}>
    #fcleaner-filters select[multiple].form-control {
        height: auto;
    }
    .fcleaner-actions {
        display: flex;
        flex-wrap: wrap;
        align-items: center;
        gap: 8px;
    }
    .fcleaner-preview-records {
        margin-bottom: 15px;
    }
    .fcleaner-preview-records > summary {
        cursor: pointer;
        font-weight: 600;
        padding: 8px 0;
    }
</style>
@endsection

@section('content')
@php
    $statusLabels = ['active' => 'Активный', 'pending' => 'В ожидании', 'closed' => 'Закрытый', 'spam' => 'Спам'];
    $stateLabels = ['draft' => 'Черновик', 'published' => 'Опубликован', 'deleted' => 'В корзине'];
    $scheduleId = $values['schedule-id'] ?? null;
    $editing = $scheduleId && empty($manualSchedule);
@endphp
<div class="container">
    <div class="row">
        <div class="col-md-10 col-md-offset-1">
            <h1>FCleaner</h1>
            <ul class="nav nav-tabs" style="margin-bottom: 20px;">
                <li class="{{ $mode === 'tickets' && empty($values['schedule-id']) ? 'active' : '' }}">
                    <a href="{{ route('fcleaner.index', ['mode' => 'tickets']) }}">Тикеты</a>
                </li>
                <li class="{{ $mode === 'customers' && empty($values['schedule-id']) ? 'active' : '' }}">
                    <a href="{{ route('fcleaner.index', ['mode' => 'customers']) }}">Клиенты без тикетов</a>
                </li>
                <li class="{{ empty($values['schedule-id']) ? '' : 'active' }}">
                    <a href="{{ route('fcleaner.schedules') }}">Расписание</a>
                </li>
            </ul>

            @if ($editing)
                <h2>Редактирование задания {{ is_scalar($values['schedule-name'] ?? null) ? $values['schedule-name'] : '' }}</h2>
            @endif
            @if ($errors->any())
                <div class="alert alert-danger" role="alert">
                    <ul>
                        @foreach ($errors->all() as $error)
                            <li>{{ $error }}</li>
                        @endforeach
                    </ul>
                </div>
            @endif
            @if (!empty($selectionError) || session('fcleaner-error'))
                <div class="alert alert-danger" role="alert">{{ $selectionError ?? session('fcleaner-error') }}</div>
            @endif
            @if (session('fcleaner-result'))
                <div class="alert alert-success" role="status">{{ session('fcleaner-result') }}</div>
            @endif

            @if (!empty($manualSchedule))
                <p><a href="{{ route('fcleaner.index', ['schedule' => $manualSchedule->id]) }}">К настройкам задания</a></p>
            @elseif ($editing)
                <form method="post" action="{{ route('fcleaner.schedules.preview', ['id' => $scheduleId]) }}" class="form-inline">
                    {{ csrf_field() }}
                    <button type="submit" class="btn btn-link">Запустить вручную</button>
                    <a href="{{ route('fcleaner.schedules.history', ['schedule' => $scheduleId]) }}">Журнал запусков</a>
                </form>
            @endif
            @if (empty($manualSchedule))
            <form id="fcleaner-filters" method="post" action="{{ route('fcleaner.preview') }}">
                {{ csrf_field() }}
                <input type="hidden" name="mode" value="{{ $mode }}">
                @if ($editing)
                    <input type="hidden" name="schedule-id" value="{{ $scheduleId }}">
                    <input type="hidden" name="schedule-revision" value="{{ $values['schedule-revision'] }}">
                    <input type="hidden" name="schedule-original-start" value="{{ is_string($values['schedule-original-start'] ?? null) ? $values['schedule-original-start'] : '' }}">
                    @include('fcleaner::schedule_form')
                    <hr>
                    <h3>Фильтры задания</h3>
                @else
                    @foreach (['schedule-name', 'schedule-start', 'schedule-interval', 'schedule-unit', 'schedule-limit', 'schedule-enabled'] as $field)
                        @if (is_scalar($values[$field] ?? null))
                            <input type="hidden" name="{{ $field }}" value="{{ $values[$field] === false ? '0' : $values[$field] }}">
                        @endif
                    @endforeach
                @endif
                <div id="fcleaner-filter-fields">
                @if ($mode === 'tickets')
                    <div class="row">
                        <div class="col-sm-4 form-group">
                            <label for="cleanup-mailboxes">Ящики</label>
                            <select class="form-control" id="cleanup-mailboxes" name="mailbox-id[]" multiple size="6"
                                    aria-describedby="cleanup-mailboxes-help">
                                @foreach ($mailboxes as $mailbox)
                                    <option value="{{ $mailbox->id }}" @if (in_array($mailbox->id, $selectedMailboxes)) selected @endif>
                                        {{ $mailbox->name }}
                                    </option>
                                @endforeach
                                @foreach (array_diff($selectedMailboxes, $mailboxes->pluck('id')->all()) as $id)
                                    <option value="{{ $id }}" selected>Ящик №{{ $id }} недоступен</option>
                                @endforeach
                            </select>
                            <p id="cleanup-mailboxes-help" class="help-block">Если ящики не выбраны, поиск идёт по всем ящикам с учётом остальных фильтров.</p>
                        </div>
                        <div class="col-sm-8 form-group">
                            <label for="cleanup-folders">Папки</label>
                            <select class="form-control" id="cleanup-folders" name="folder-id[]" multiple size="6"
                                    aria-describedby="cleanup-folders-help">
                                @foreach ($mailboxes as $mailbox)
                                    @if ($foldersByMailbox->has($mailbox->id))
                                        <optgroup label="{{ $mailbox->name }}">
                                            @foreach ($foldersByMailbox->get($mailbox->id) as $folder)
                                                <option value="{{ $folder->id }}" data-mailbox="{{ $mailbox->id }}"
                                                        @if ($agentFolders->has($folder->id)) data-needs-agent="1" @endif
                                                        @if (in_array($folder->id, $selectedFolders)) selected @endif>
                                                    {{ $folderLabels->get($folder->id) }}
                                                </option>
                                            @endforeach
                                        </optgroup>
                                    @endif
                                @endforeach
                                @foreach (array_diff($selectedFolders, $folders->keys()->all()) as $id)
                                    <option value="{{ $id }}" selected>Папка №{{ $id }} недоступна</option>
                                @endforeach
                            </select>
                            <p id="cleanup-folders-help" class="help-block">Можно выбрать несколько папок. Чтобы искать по ящику целиком, оставьте список пустым.</p>
                            <p id="cleanup-folder-conflict" class="text-danger hidden" role="status">Некоторые выбранные папки находятся в других ящиках. Добавьте эти ящики или уберите соответствующие папки.</p>
                        </div>
                    </div>
                    <div class="row">
                        <fieldset class="col-sm-4 form-group">
                            <legend>Статус</legend>
                            @foreach ($statusLabels as $key => $label)
                                <label class="checkbox-inline">
                                    <input type="checkbox" name="status[]" value="{{ $key }}" @if (in_array($key, (array) ($values['status'] ?? []), true)) checked @endif> {{ $label }}
                                </label>
                            @endforeach
                        </fieldset>
                        <fieldset class="col-sm-4 form-group">
                            <legend>Состояние</legend>
                            @foreach ($stateLabels as $key => $label)
                                <label class="checkbox-inline">
                                    <input type="checkbox" name="state[]" value="{{ $key }}" @if (in_array($key, (array) ($values['state'] ?? []), true)) checked @endif> {{ $label }}
                                </label>
                            @endforeach
                        </fieldset>
                        @if ($agentFolders->isNotEmpty() || $selectedAgent)
                            <div id="cleanup-agent-field" class="col-sm-4 form-group">
                                <label for="cleanup-agent">Агент для папки «Только свои»</label>
                                <select class="form-control" id="cleanup-agent" name="as-user" aria-describedby="cleanup-agent-help">
                                    <option value="">Выберите сотрудника</option>
                                    @foreach ($agents as $agent)
                                        <option value="{{ $agent->id }}" @if ($agent->id == $selectedAgent) selected @endif>
                                            @if ($agent->getFullName()) {{ $agent->getFullName() }} — @endif{{ $agent->email }}@if ($agent->isDeleted()) (удалён) @endif
                                        </option>
                                    @endforeach
                                    @if ($selectedAgent && !$agents->has($selectedAgent))
                                        <option value="{{ $selectedAgent }}" selected>Сотрудник №{{ $selectedAgent }} недоступен</option>
                                    @endif
                                </select>
                                <p id="cleanup-agent-help" class="help-block">Выберите сотрудника, чьи тикеты нужно искать в этой папке.</p>
                                <p id="cleanup-agent-saved-help" class="help-block hidden">Для этих папок можно оставить агента, выбранного ранее, или очистить поле.</p>
                            </div>
                        @endif
                    </div>
                    <div class="checkbox">
                        <label><input type="checkbox" name="with-attachments" value="1" @if (!empty($values['with-attachments'])) checked @endif> Только тикеты с вложениями</label>
                    </div>
                    <div class="checkbox">
                        <label><input type="checkbox" name="delete-customers" value="1" @if (!empty($values['delete-customers'])) checked @endif> Удалить владельцев выбранных тикетов, если у них не останется связей с тикетами</label>
                    </div>
                    <div class="checkbox">
                        <label><input type="checkbox" name="all" value="1" @if (!empty($values['all'])) checked @endif> Разрешить выборку без фильтров</label>
                    </div>
                @endif

                <div class="row">
                    <div class="col-sm-{{ $mode === 'tickets' ? '6' : '8' }} form-group">
                        <label for="cleanup-customer-ids" id="cleanup-customer-label">Номера клиентов</label>
                        <input class="form-control" id="cleanup-customer-ids" name="customer-ids" type="text" maxlength="2000"
                               aria-describedby="cleanup-customer-help"
                               value="{{ is_string($values['customer-ids'] ?? null) ? $values['customer-ids'] : '' }}" placeholder="12, 34, 56">
                        @if ($canEnhanceCustomers)
                            <div id="cleanup-customer-picker" class="hidden">
                                <select class="form-control" id="cleanup-customers" multiple aria-labelledby="cleanup-customer-label"
                                        aria-describedby="cleanup-customer-help" placeholder="Введите имя или email">
                                    @foreach ($selectedCustomers as $id)
                                        <option value="{{ $id }}" selected>{{ $customerLabels->get($id, 'Клиент №'.$id.' недоступен') }}</option>
                                    @endforeach
                                </select>
                            </div>
                        @endif
                        <p id="cleanup-customer-help" class="help-block">{{ $mode === 'tickets' ? 'Фильтр по клиентам, на которых оформлены тикеты.' : 'Можно ограничить поиск конкретными клиентами.' }}</p>
                        <p id="cleanup-customer-limit" class="text-danger hidden" role="status">Выбрано слишком много клиентов. Уберите часть из списка.</p>
                    </div>
                    <div class="col-sm-{{ $mode === 'tickets' ? '3' : '2' }} form-group">
                        <label for="cleanup-age">Старше, дней с даты создания</label>
                        <input class="form-control" id="cleanup-age" name="older-than-days" type="number" min="1"
                               value="{{ is_scalar($values['older-than-days'] ?? null) ? $values['older-than-days'] : '' }}">
                    </div>
                    <div class="col-sm-{{ $mode === 'tickets' ? '3' : '2' }} form-group">
                        <label for="cleanup-limit">Лимит предпросмотра</label>
                        <input class="form-control" id="cleanup-limit" name="limit" type="number" min="1" max="100" required
                               value="{{ is_scalar($values['limit'] ?? null) ? $values['limit'] : 20 }}">
                    </div>
                </div>
                </div>
                <div class="fcleaner-actions">
                    <button type="submit" class="btn btn-primary">Предварительный просмотр</button>
                    @if ($editing)
                        @php
                            $scheduleAction = route('fcleaner.schedules.update', ['id' => $scheduleId]);
                            $enabled = !empty($values['schedule-enabled']);
                        @endphp
                        <button type="submit" class="btn btn-default" formaction="{{ $scheduleAction }}" formnovalidate>Сохранить расписание</button>
                        <button type="submit" class="btn btn-default" formaction="{{ $scheduleAction }}" formnovalidate name="schedule-enabled" value="{{ $enabled ? 0 : 1 }}">
                            {{ $enabled ? 'Сохранить и поставить на паузу' : 'Сохранить и включить по расписанию' }}
                        </button>
                    @endif
                </div>
            </form>
            @endif

            @if ($records !== null)
                <hr>
                @if (!empty($manualSchedule))
                    <h2>Ручной запуск задания «{{ $manualSchedule->name }}»</h2>
                    <p>Показана партия по сохранённым фильтрам. Лимит ручного запуска — {{ $values['limit'] }}. Следующий автоматический запуск сохранит своё время.</p>
                    @if ($mode === 'tickets' && !empty($manualSchedule->options['delete-customers']))
                        <p>FCleaner также удалит владельцев этих тикетов, если у них не останется связей с тикетами.</p>
                    @endif
                @else
                    <h2>Предварительный просмотр</h2>
                @endif
                @if ($records->isEmpty())
                    <p class="alert alert-info" role="status">По этим фильтрам ничего не найдено.</p>
                @else
                    <details class="fcleaner-preview-records">
                    <summary>Найденные записи ({{ $records->count() }})</summary>
                    @if ($mode === 'tickets')
                        <div class="table-responsive">
                            <table class="table table-striped">
                                <thead>
                                    <tr>
                                        <th>Тикет</th><th>Ящик</th><th>Основная папка</th>
                                        <th>Статус</th><th>Состояние</th><th>Клиент</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @foreach ($records as $record)
                                        <tr>
                                            <td>{{ $record->id }}</td>
                                            <td>{{ $mailboxes->firstWhere('id', $record->mailbox_id)->name ?? $record->mailbox_id }}</td>
                                            <td>{{ $record->folder_id === null ? '—' : $folderLabels->get($record->folder_id, $record->folder_id) }}</td>
                                            <td>{{ $statusLabels[array_search($record->status, \Modules\FCleaner\Services\Cleanup::STATUSES)] ?? $record->status }}</td>
                                            <td>{{ $stateLabels[array_search($record->state, \Modules\FCleaner\Services\Cleanup::STATES)] ?? $record->state }}</td>
                                            <td>{{ $record->customer_id === null ? '—' : $customerLabels->get($record->customer_id, $record->customer_id) }}</td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    @else
                        <ul>
                            @foreach ($records as $record)
                                <li>
                                    <a href="{{ route('customers.update', ['id' => $record->id]) }}" target="_blank" rel="noopener">
                                        ID {{ $record->id }} · {{ $customerLabels->get($record->id, 'Клиент') }}
                                    </a>
                                </li>
                            @endforeach
                        </ul>
                    @endif
                    </details>
                @endif
                <p id="fcleaner-review-stale" class="help-block hidden" role="status">Фильтры изменились. Обновите предварительный просмотр.</p>
                <div class="fcleaner-actions">
                    @if ($records->isNotEmpty())
                        <form method="post" action="{{ route('fcleaner.apply') }}">
                            {{ csrf_field() }}
                            <input type="hidden" name="preview-token" value="{{ $token }}">
                            <button type="submit" class="btn btn-danger" data-fcleaner-reviewed>Удалить найденные записи</button>
                        </form>
                    @endif
                    @if ($editing)
                        <button type="submit" class="btn btn-primary" form="fcleaner-filters"
                                formaction="{{ route('fcleaner.schedules.filters', ['id' => $scheduleId]) }}"
                                name="preview-token" value="{{ $token }}" data-fcleaner-reviewed>Сохранить задание и фильтры</button>
                    @endif
                </div>
                @if (!$editing && empty($manualSchedule))
                    @include('fcleaner::schedule_form')
                @endif
            @endif

            @include('fcleaner::cleanup_help', ['helpMode' => $mode])
        </div>
    </div>
</div>
@endsection

@section('javascript')
    @include('fcleaner::filter_selects')
@endsection
