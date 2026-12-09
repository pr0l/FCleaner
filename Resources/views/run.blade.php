@extends('layouts.app')

@section('title', 'FCleaner — Результат запуска')

@section('content')
<div class="container">
    <p><a href="{{ route('fcleaner.schedules.history', ['schedule' => $run->schedule_id]) }}">К журналу задания</a></p>
    <h1>{{ $run->schedule_name }} · запуск №{{ $run->id }}</h1>
    <p>{{ $run->source === 'manual' ? 'Вручную' : 'По расписанию' }} · {{ \Modules\FCleaner\Models\CleanupRun::STATUS_LABELS[$run->status] ?? $run->status }}</p>
    <p>Начало {{ \Modules\FCleaner\Models\CleanupSchedule::localDate($run->started_at)->format('d.m.Y H:i:s') }} ({{ \Modules\FCleaner\Models\CleanupSchedule::timezone() }}).
        @if ($run->finished_at)
            Завершение {{ \Modules\FCleaner\Models\CleanupSchedule::localDate($run->finished_at)->format('d.m.Y H:i:s') }} ({{ \Modules\FCleaner\Models\CleanupSchedule::timezone() }}).
        @endif
    </p>
    <p>Удалено {{ $run->mode === 'tickets' ? $run->deleted.' тикетов и '.$run->owners.' клиентов' : $run->deleted.' клиентов' }}.
        Пропущено после повторной проверки {{ $run->skipped }}.</p>
    @if (!empty($pendingFiles))
        <p>Вложений в очереди на удаление файлов: {{ $pendingFiles }}.</p>
    @endif
    @if ($run->status === 'failed')
        <p class="alert alert-danger" role="status">Очистка завершилась с ошибкой. Ниже показаны ID из завершённых партий. Подробности ошибки доступны в журнале FreeScout.</p>
    @endif
    @if ($batches->isNotEmpty())
        <h2>Удалённые записи</h2>
        @foreach ($batches as $batch)
            <div class="panel panel-default">
                <div class="panel-body">
                    <p><strong>{{ $run->mode === 'tickets' ? 'ID тикетов' : 'ID клиентов' }}</strong></p>
                    <p>{{ implode(', ', $batch->deleted_ids) }}</p>
                    @if ($batch->owner_ids)
                        <p><strong>ID клиентов</strong></p>
                        <p>{{ implode(', ', $batch->owner_ids) }}</p>
                    @endif
                </div>
            </div>
        @endforeach
        {{ $batches->links() }}
    @endif
</div>
@endsection
