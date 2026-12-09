@extends('layouts.app')

@section('title', 'FCleaner — Журнал запусков')

@section('content')
<div class="container">
    <p><a href="{{ route('fcleaner.schedules') }}">К расписанию</a></p>
    <h1>Журнал запусков FCleaner</h1>
    @if ($scheduleId)
        <p>Задание №{{ $scheduleId }} · <a href="{{ route('fcleaner.schedules.history') }}">Все задания</a></p>
    @endif
    @if ($runs->isEmpty())
        <p>Запуски пока не записаны.</p>
    @else
        <div class="table-responsive">
            <table class="table table-striped">
                <thead>
                    <tr>
                        <th>Задание</th>
                        <th>Начало ({{ \Modules\FCleaner\Models\CleanupSchedule::timezone() }})</th>
                        <th>Как запущено</th>
                        <th>Результат</th>
                        <th>Удалено</th>
                        <th>Пропущено</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($runs as $run)
                        <tr>
                            <td><a href="{{ route('fcleaner.schedules.run', ['id' => $run->id]) }}">{{ $run->schedule_name }}</a></td>
                            <td>{{ \Modules\FCleaner\Models\CleanupSchedule::localDate($run->started_at)->format('d.m.Y H:i:s') }}</td>
                            <td>{{ $run->source === 'manual' ? 'Вручную' : 'По расписанию' }}</td>
                            <td>{{ \Modules\FCleaner\Models\CleanupRun::STATUS_LABELS[$run->status] ?? $run->status }}</td>
                            <td>{{ $run->mode === 'tickets' ? $run->deleted.' тикетов, '.$run->owners.' клиентов' : $run->deleted.' клиентов' }}</td>
                            <td>{{ $run->skipped }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        {{ $runs->links() }}
    @endif
</div>
@endsection
