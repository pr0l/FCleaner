@php
    $nextHour = \Modules\FCleaner\Models\CleanupSchedule::localDate(time())->addHour()->minute(0)->second(0);
    $field = function ($key, $default = '') use ($values) {
        return is_scalar($values[$key] ?? null) ? $values[$key] : $default;
    };
    $scheduleId = $field('schedule-id');
    $enabled = (bool) $field('schedule-enabled', true);
@endphp
@if (!$scheduleId)
    <hr>
    <h2>Новое задание</h2>
    <p>Включённое задание автоматически удаляет записи по выбранным фильтрам.</p>
    <form method="post" action="{{ route('fcleaner.schedules.save') }}">
        {{ csrf_field() }}
        <input type="hidden" name="preview-token" value="{{ $token }}">
@else
    <h3>Расписание</h3>
    <p>Задание {{ $enabled ? 'включено' : 'на паузе' }}.</p>
@endif
    <div class="row">
        <div class="col-sm-6 form-group">
            <label for="schedule-name">Название</label>
            <input id="schedule-name" class="form-control" name="schedule-name" type="text"
                   value="{{ $field('schedule-name') }}" maxlength="120" required>
        </div>
        <div class="col-sm-6 form-group">
            <label for="schedule-start">{{ ($field('schedule-has-run') ? 'Ближайший запуск' : 'Первый запуск').' ('.\Modules\FCleaner\Models\CleanupSchedule::timezone().')' }}</label>
            <input id="schedule-start" class="form-control" name="schedule-start" type="datetime-local"
                   value="{{ $field('schedule-start', $nextHour->format('Y-m-d\TH:i')) }}" required>
        </div>
    </div>
    <div class="row">
        <div class="col-sm-3 form-group">
            <label for="schedule-interval">Повторять каждые</label>
            <input id="schedule-interval" class="form-control" name="schedule-interval" type="number" min="1" max="65535"
                   value="{{ $field('schedule-interval', 1) }}" required>
        </div>
        <div class="col-sm-3 form-group">
            <label for="schedule-unit">Единица интервала</label>
            <select id="schedule-unit" class="form-control" name="schedule-unit">
                <option value="hours" @if ($field('schedule-unit') === 'hours') selected @endif>Часы</option>
                <option value="days" @if ($field('schedule-unit', 'days') === 'days') selected @endif>Дни</option>
            </select>
        </div>
        <div class="col-sm-3 form-group">
            <label for="schedule-limit">Лимит удаления за автозапуск</label>
            <input id="schedule-limit" class="form-control" name="schedule-limit" type="number" min="1" max="2147483647"
                   value="{{ $field('schedule-limit', $values['limit'] ?? 20) }}" required>
        </div>
        @if (!$scheduleId)
            <div class="col-sm-3 form-group">
                <label for="schedule-enabled">Состояние задания</label>
                <select id="schedule-enabled" class="form-control" name="schedule-enabled">
                    <option value="1" @if ($enabled) selected @endif>Включено</option>
                    <option value="0" @if (!$enabled) selected @endif>На паузе</option>
                </select>
            </div>
        @endif
    </div>
@if (!$scheduleId)
        <button type="submit" class="btn btn-primary">Сохранить задание</button>
    </form>
@endif
