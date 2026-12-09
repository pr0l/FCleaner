@extends('layouts.app')

@section('title', 'FCleaner — Расписание')

@section('content')
<div class="container">
    <div class="row">
        <div class="col-md-10 col-md-offset-1">
            <h1>FCleaner</h1>
            <ul class="nav nav-tabs" style="margin-bottom: 20px;">
                <li><a href="{{ route('fcleaner.index', ['mode' => 'tickets']) }}">Тикеты</a></li>
                <li><a href="{{ route('fcleaner.index', ['mode' => 'customers']) }}">Клиенты без тикетов</a></li>
                <li class="active"><a href="{{ route('fcleaner.schedules') }}">Расписание</a></li>
            </ul>

            @if (session('fcleaner-error'))
                <div class="alert alert-danger" role="alert">{{ session('fcleaner-error') }}</div>
            @endif
            @if (session('fcleaner-result'))
                <div class="alert alert-success" role="status">{{ session('fcleaner-result') }}</div>
            @endif
            <p><a href="{{ route('fcleaner.schedules.history') }}">Журнал запусков</a></p>
            @if ($schedules->isEmpty())
                <p>Заданий пока нет. Откройте «Тикеты» или «Клиенты без тикетов», задайте фильтры и сохраните задание после предварительного просмотра.</p>
            @else
                <div class="table-responsive">
                    <table class="table table-striped">
                        <thead>
                            <tr>
                                <th>Задание</th>
                                <th>Интервал и лимит</th>
                                <th>Следующий запуск ({{ \Modules\FCleaner\Models\CleanupSchedule::timezone() }})</th>
                                <th>Последний запуск ({{ \Modules\FCleaner\Models\CleanupSchedule::timezone() }})</th>
                                <th>Действия</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($schedules as $job)
                                <tr>
                                    <td>
                                        <a class="btn btn-link btn-xs" href="{{ route('fcleaner.index', ['schedule' => $job->id]) }}">Редактировать</a>
                                        <a class="btn btn-link btn-xs" href="{{ route('fcleaner.schedules.history', ['schedule' => $job->id]) }}">Журнал</a>
                                        <form method="post" action="{{ route('fcleaner.schedules.preview', ['id' => $job->id]) }}">
                                            {{ csrf_field() }}
                                            <button type="submit" class="btn btn-default btn-xs">Запустить вручную</button>
                                        </form>
                                        <a href="{{ route('fcleaner.index', ['schedule' => $job->id]) }}">{{ $job->name }}</a>
                                        <div>{{ $job->mode === 'tickets' ? 'Тикеты' : 'Клиенты без тикетов' }}</div>
                                    </td>
                                    <td>
                                        {{ $job->interval_value }} {{ $job->interval_unit === 'hours' ? 'ч' : 'дн.' }}
                                        <div>До {{ $job->record_limit }} записей</div>
                                    </td>
                                    <td>
                                        @if ($job->enabled)
                                            {{ $job->localDate($job->next_run_at)->format('d.m.Y H:i') }}
                                        @else
                                            На паузе
                                        @endif
                                    </td>
                                    <td>
                                        @if ($job->last_run_at)
                                            {{ $job->localDate($job->last_run_at)->format('d.m.Y H:i') }}
                                            <div>{{ \Modules\FCleaner\Models\CleanupRun::STATUS_LABELS[$job->last_status] ?? '' }}</div>
                                            @if ($job->last_result !== null)
                                                <div>Удалено: {{ $job->last_result['deleted'] }}, пропущено: {{ $job->last_result['skipped'] }}</div>
                                                @if ($job->mode === 'tickets' && !empty($job->options['delete-customers']))
                                                    <div>Удалено клиентов: {{ $job->last_result['owners'] }}</div>
                                                @endif
                                            @endif
                                        @else
                                            —
                                        @endif
                                    </td>
                                    <td>
                                        <form method="post" action="{{ route('fcleaner.schedules.toggle', ['id' => $job->id]) }}">
                                            {{ csrf_field() }}
                                            <input type="hidden" name="enabled" value="{{ $job->enabled ? 0 : 1 }}">
                                            <input type="hidden" name="schedule-revision" value="{{ $job->revision }}">
                                            <button type="submit" class="btn btn-default btn-xs">{{ $job->enabled ? 'Пауза' : 'Включить' }}</button>
                                        </form>
                                        <form method="post" action="{{ route('fcleaner.schedules.destroy', ['id' => $job->id]) }}">
                                            {{ csrf_field() }}
                                            {{ method_field('DELETE') }}
                                            <input type="hidden" name="schedule-revision" value="{{ $job->revision }}">
                                            <button type="submit" class="btn btn-link btn-xs text-danger">Удалить задание</button>
                                        </form>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                {{ $schedules->links() }}
            @endif

            @include('fcleaner::cleanup_help', ['helpMode' => 'schedules'])
        </div>
    </div>
</div>
@endsection
