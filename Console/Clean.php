<?php

namespace Modules\FCleaner\Console;

use App\Folder;
use Illuminate\Console\Command;
use InvalidArgumentException;
use Modules\FCleaner\Services\Cleanup;

class Clean extends Command
{
    protected $signature = 'fcleaner:clean
        {mode : customers, tickets or catalog}
        {--mailbox-id=* : Mailbox ID, repeatable}
        {--folder-id=* : Folder ID, repeatable}
        {--status=* : active, pending, closed, spam or 1–4, repeatable}
        {--state=* : draft, published, deleted or 1–3, repeatable}
        {--with-attachments : Select only tickets with attachment records, including inline images}
        {--older-than-days= : Minimum age in days, measured from creation}
        {--customer-id=* : Customer ID, repeatable, matches the ticket owner in tickets mode}
        {--delete-customers : Also delete selected ticket owners who have no tickets left anywhere}
        {--as-user= : Agent ID for a personal custom folder without a fixed owner}
        {--all : Explicitly select all tickets when no filters are given}
        {--limit= : Maximum number of matching tickets or orphan customers to process}
        {--dry-run : Preview only, also the default}
        {--apply : Permanently remove the selected records and files}';

    protected $description = 'Clean FreeScout tickets and orphan customers';

    public function handle()
    {
        try {
            $mode = $this->argument('mode');
            $this->validateOptions($mode);
            $cleanup = new Cleanup($this->options());
            if ($mode === 'catalog') {
                $this->catalog($cleanup->mailboxes($cleanup->ids('mailbox-id')));
                return 0;
            }

            $limit = $cleanup->positiveInteger($this->option('limit'), '--limit');
            $query = $cleanup->matching($mode);
            if ($this->option('apply')) {
                $cleanup->exclusively(function () use ($cleanup, $query, $mode, $limit) {
                    $cleanup->withCustomerIntake($mode, function () use ($cleanup, $query, $mode, $limit) {
                        $this->process($cleanup, $query, $mode, $limit);
                    });
                });
            } else {
                $this->preview($cleanup, $query, $mode, $limit);
            }

            return 0;
        } catch (\Throwable $error) {
            $this->error($error->getMessage());
            return 1;
        }
    }

    private function validateOptions($mode)
    {
        $ticketOptions = ['folder-id', 'status', 'state', 'with-attachments', 'delete-customers', 'as-user', 'all'];
        $forbidden = [
            'tickets' => [],
            'customers' => array_merge($ticketOptions, ['mailbox-id']),
            'catalog' => array_merge($ticketOptions, ['older-than-days', 'customer-id', 'limit', 'apply', 'dry-run']),
        ];
        if (!isset($forbidden[$mode])) {
            throw new InvalidArgumentException('Use customers, tickets or catalog.');
        }
        foreach ($forbidden[$mode] as $option) {
            if ($this->option($option) || $this->option($option) === '0' || $this->option($option) === '') {
                throw new InvalidArgumentException("--{$option} cannot be used in {$mode} mode.");
            }
        }
        if ($this->option('apply') && $this->option('dry-run')) {
            throw new InvalidArgumentException('Choose either --apply or --dry-run.');
        }
        foreach (['older-than-days', 'limit', 'as-user'] as $option) {
            if ($this->option($option) === null && $this->input->hasParameterOption("--{$option}", true)) {
                throw new InvalidArgumentException("--{$option} requires a value.");
            }
        }
        if ($this->option('as-user') !== null && !$this->option('folder-id')) {
            throw new InvalidArgumentException('--as-user requires --folder-id.');
        }
    }

    private function preview(Cleanup $cleanup, $query, $mode, $limit)
    {
        $tickets = $mode === 'tickets';
        $sampleSize = min(20, $limit ?? 20);
        $sample = $cleanup->sample($query, $mode, $sampleSize);
        $matching = $sample->count();
        if ($matching === $sampleSize && ($limit === null || $limit > $sampleSize)) {
            $total = $query->count();
            $matching = $limit === null ? $total : min($total, $limit);
        }

        $this->info('Dry run');
        foreach ($sample as $record) {
            $this->line($tickets
                ? "Ticket {$record->id} | mailbox {$record->mailbox_id} | primary folder {$record->folder_id} | status {$record->status} | state {$record->state} | customer {$record->customer_id}"
                : "Customer {$record->id}");
        }
        $this->info("Matched {$matching} {$mode}.");
        if ($tickets && $this->option('delete-customers')) {
            $this->line('Ticket owners are checked for remaining references when applying.');
        }
    }

    private function process(Cleanup $cleanup, $query, $mode, $limit)
    {
        $processed = $customersDeleted = $skipped = 0;
        $this->info('Permanent cleanup');
        try {
            foreach ($cleanup->applyBatches($query, $mode, $limit) as $batch) {
                $processed += $batch['deleted'];
                $customersDeleted += $batch['owners'];
                $skipped += $batch['skipped'];
            }
        } catch (\Throwable $error) {
            $this->error("Completed batches removed {$processed} {$mode} and {$customersDeleted} ticket owners.");
            throw $error;
        }

        $this->info("Removed {$processed} {$mode}. Skipped after recheck: {$skipped}.");
        if ($mode === 'tickets' && $this->option('delete-customers')) {
            $this->line("Removed {$customersDeleted} ticket owners.");
        }
    }

    private function catalog($mailboxes)
    {
        $this->table(['Mailbox ID', 'Mailbox'], $mailboxes->map(function ($mailbox) {
            return [$mailbox->id, $mailbox->name];
        })->all());
        $folders = Folder::whereIn('mailbox_id', $mailboxes->pluck('id')->all())
            ->orderBy('mailbox_id')->orderBy('id')->get();
        $this->table(['Folder ID', 'Mailbox ID', 'Folder', 'Agent ID'], $folders->map(function ($folder) {
            return [$folder->id, $folder->mailbox_id, $folder->getTypeName(), $folder->user_id];
        })->all());
    }

}
