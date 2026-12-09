<?php

namespace Modules\FCleaner\Services;

use App\Attachment;
use App\Conversation;
use App\Customer;
use App\CustomerChannel;
use App\Folder;
use App\Mailbox;
use App\User;
use Illuminate\Database\QueryException;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use RuntimeException;

class Cleanup
{
    /**
     * Customers younger than this are never deleted. Web, API and module flows create a customer
     * before attaching a ticket, and only mail import is covered by the intake lock.
     */
    const MIN_CUSTOMER_AGE_HOURS = 24;

    private $referenceIndexesVerified = false;

    private const CUSTOMER_REFERENCES = [
        'conversations' => ['customer_id', 'created_by_customer_id'],
        'threads' => ['customer_id', 'created_by_customer_id'],
    ];

    const STATUSES = [
        'active' => Conversation::STATUS_ACTIVE,
        'pending' => Conversation::STATUS_PENDING,
        'closed' => Conversation::STATUS_CLOSED,
        'spam' => Conversation::STATUS_SPAM,
    ];

    const STATES = [
        'draft' => Conversation::STATE_DRAFT,
        'published' => Conversation::STATE_PUBLISHED,
        'deleted' => Conversation::STATE_DELETED,
    ];

    private $options;

    public function __construct(array $options = [])
    {
        $this->options = $options;
    }

    private function option($key)
    {
        return $this->options[$key] ?? null;
    }

    public function matching($mode)
    {
        if ($mode === 'tickets') {
            return $this->tickets($this->ids('mailbox-id'), $this->ids('folder-id'));
        }

        return $this->orphanCustomers($this->ids('customer-id'), $this->cutoff());
    }

    public function key($mode)
    {
        return $mode === 'tickets' ? 'conversations.id' : 'customers.id';
    }

    public function sample($query, $mode, $size)
    {
        $key = $this->key($mode);
        $columns = $mode === 'tickets' ? [$key, 'mailbox_id', 'folder_id', 'status', 'state', 'customer_id'] : [$key];

        $sample = (clone $query)->orderBy($key)->limit($size);
        if ($mode !== 'customers') {
            return $sample->get($columns);
        }

        $builder = $sample->select($columns)->toBase();
        $rows = $this->customerPreviewRows($builder);

        return $sample->getModel()->hydrate(array_map('get_object_vars', $rows));
    }

    private function customerPreviewRows($query)
    {
        $connection = $query->getConnection();
        $version = $connection->getPdo()->getAttribute(\PDO::ATTR_SERVER_VERSION);
        $sql = $query->toSql();
        if (stripos($version, 'MariaDB') !== false) {
            $sql = 'SET STATEMENT max_statement_time = 3 FOR '.$sql;
        } else {
            $sql = preg_replace('/^select /i', 'select /*+ MAX_EXECUTION_TIME(3000) */ ', $sql, 1);
        }
        try {
            return $connection->select($sql, $query->getBindings(), false);
        } catch (QueryException $error) {
            if (in_array((int) ($error->errorInfo[1] ?? 0), [1969, 3024], true)) {
                throw new InvalidArgumentException(
                    'База остановила длительный поиск клиентов. Выберите конкретных клиентов, чтобы сузить выборку.',
                    0,
                    $error
                );
            }
            throw $error;
        }
    }

    public function applyBatches($query, $mode, $limit, ?callable $recordBatch = null, ?int $runId = null)
    {
        $key = $this->key($mode);
        $batchLimit = $mode === 'tickets' ? 100 : 1000;
        $processed = $lastId = 0;
        $maxId = $query->getModel()->max($key);
        if ($maxId === null) {
            return;
        }

        while ($limit === null || $processed < $limit) {
            $batchSize = $limit === null ? $batchLimit : min($batchLimit, $limit - $processed);
            $ids = (clone $query)->where($key, '>', $lastId)->where($key, '<=', $maxId)
                ->orderBy($key)->limit($batchSize)->pluck($key);
            if ($ids->isEmpty()) {
                break;
            }

            $lastId = $ids->last();
            $processed += $ids->count();
            [$deleted, $owners] = $this->applyBatch($query, $mode, $ids->all(), $recordBatch, $runId);
            yield ['deleted' => $deleted, 'owners' => $owners, 'skipped' => $ids->count() - $deleted];
        }
    }

    public function exclusively(callable $run)
    {
        $lock = LockUnavailable::open(storage_path('app/fcleaner.lock'));

        $deleteEmails = config('gdpr.delete_emails');
        try {
            if (!flock($lock, LOCK_EX | LOCK_NB)) {
                throw new CleanupLocked('Another cleanup is already running.');
            }
            // This cleanup targets FreeScout storage, independently of IMAP retention.
            config(['gdpr.delete_emails' => false]);
            return $run();
        } finally {
            config(['gdpr.delete_emails' => $deleteEmails]);
            fclose($lock);
        }
    }

    public function withCustomerIntake($mode, callable $run, int $waitSeconds = 0)
    {
        if ($mode === 'customers' || $this->option('delete-customers')) {
            return app(CustomerIntakeLock::class)->forDeletion($run, $waitSeconds);
        }

        return $run();
    }

    private function tickets(array $mailboxIds, array $folderIds)
    {
        $statuses = $this->enumValues('status', self::STATUSES);
        $states = $this->enumValues('state', self::STATES);
        $customers = $this->ids('customer-id');
        $cutoff = $this->cutoff();
        $withAttachments = $this->option('with-attachments');
        $hasFilters = $mailboxIds || $folderIds || $statuses || $states || $customers || $cutoff || $withAttachments;
        if (!$hasFilters && !$this->option('all')) {
            throw new InvalidArgumentException('Select tickets with filters or explicitly pass --all.');
        }
        if ($mailboxIds) {
            $this->mailboxes($mailboxIds);
        }

        $query = Conversation::query();
        foreach ([
            'mailbox_id' => $mailboxIds, 'status' => $statuses,
            'state' => $states, 'customer_id' => $customers,
        ] as $column => $values) {
            if ($values) {
                $query->whereIn("conversations.{$column}", $values);
            }
        }
        if ($cutoff !== null) {
            $query->where('conversations.created_at', '<', $cutoff);
        }
        if ($folderIds) {
            $this->filterByFolders($query, $folderIds, $mailboxIds);
        }
        if ($withAttachments) {
            $query->whereExists(function ($attachments) {
                $attachments->selectRaw('1')->from('threads')
                    ->join('attachments', 'attachments.thread_id', '=', 'threads.id')
                    ->whereColumn('threads.conversation_id', 'conversations.id');
            });
        }

        return $query;
    }

    private function filterByFolders($query, array $folderIds, array $mailboxIds)
    {
        $folders = Folder::whereIn('id', $folderIds)->get();
        if ($folders->count() !== count($folderIds)) {
            throw new InvalidArgumentException('At least one folder ID does not exist. See catalog.');
        }
        $actorId = $this->positiveInteger($this->option('as-user'), '--as-user');
        $actor = $actorId === null ? null : User::find($actorId);
        if ($actorId !== null && !$actor) {
            throw new InvalidArgumentException('Unknown agent ID for --as-user.');
        }
        $query->where(function ($matches) use ($folders, $mailboxIds, $actor) {
            foreach ($folders as $folder) {
                if ($mailboxIds && !in_array((int) $folder->mailbox_id, $mailboxIds, true)) {
                    throw new InvalidArgumentException("Folder {$folder->id} belongs to a mailbox outside --mailbox-id.");
                }
                $members = $this->folderMembers($folder, $actor);
                if ($members instanceof Relation) {
                    $members = $members->getQuery();
                }
                $matches->orWhereIn('conversations.id', $members->select('conversations.id')->toBase());
            }
        });
    }

    public static function folderRequiresAgent(Folder $folder)
    {
        return !empty($folder->meta['own_only']) && empty($folder->meta['unassigned']) && !$folder->user_id;
    }

    private function folderMembers(Folder $folder, ?User $actor)
    {
        $userId = $folder->user_id ?: ($actor->id ?? null);
        if (!self::folderRequiresAgent($folder)) {
            return Conversation::getQueryByFolder($folder, $userId);
        }
        if (!$actor) {
            throw new InvalidArgumentException("Folder {$folder->id} requires --as-user.");
        }
        $current = Auth::user();
        Auth::setUser($actor);
        try {
            return Conversation::getQueryByFolder($folder, $userId);
        } finally {
            if ($current) {
                Auth::setUser($current);
            } else {
                $this->forgetAuthUser();
            }
        }
    }

    /**
     * Console runs start without a user. Deletion and module hooks must not run as the folder agent.
     */
    private function forgetAuthUser()
    {
        $guard = Auth::guard();
        if (method_exists($guard, 'forgetUser')) {
            $guard->forgetUser();
            return;
        }
        (function () {
            $this->user = null;
        })->call($guard);
    }

    private function orphanCustomers(array $ids, $cutoff = null)
    {
        $this->assertCustomerReferenceIndexes();
        $query = Customer::query();
        if ($ids) {
            $query->whereIn('customers.id', $ids);
        }
        $minimumAge = now()->subHours(self::MIN_CUSTOMER_AGE_HOURS);
        $query->where('customers.created_at', '<', $cutoff !== null && $cutoff->lt($minimumAge) ? $cutoff : $minimumAge);
        foreach (self::CUSTOMER_REFERENCES as $table => $columns) {
            foreach ($columns as $column) {
                $reference = DB::table($table)->selectRaw('1')
                    ->whereColumn("{$table}.{$column}", 'customers.id')->limit(1);
                $query->whereRaw('('.$reference->toSql().') is null', $reference->getBindings());
            }
        }

        return $query;
    }

    private function assertCustomerReferenceIndexes()
    {
        if ($this->referenceIndexesVerified) {
            return;
        }
        $prefix = DB::getTablePrefix();
        $indexes = DB::query()->from(DB::raw('information_schema.statistics'))
            ->whereRaw('table_schema = database()')->where('seq_in_index', 1)
            ->whereIn('table_name', [$prefix.'conversations', $prefix.'threads'])
            ->selectRaw('table_name AS table_name, column_name AS column_name')
            ->get()->groupBy('table_name');
        foreach (self::CUSTOMER_REFERENCES as $table => $columns) {
            $indexed = ($indexes->get($prefix.$table) ?? collect())->pluck('column_name')->all();
            if (array_diff($columns, $indexed)) {
                throw new InvalidArgumentException(
                    'Поиск клиентов остановлен: в базе не хватает индексов FCleaner. Завершите миграцию модуля.'
                );
            }
        }
        $this->referenceIndexesVerified = true;
    }

    public function applyBatch($query, $mode, array $ids, ?callable $recordBatch = null, ?int $runId = null)
    {
        return $this->withCustomerIntake($mode, function () use ($query, $mode, $ids, $recordBatch, $runId) {
            return $this->deleteBatch($query, $mode, $ids, $recordBatch, $runId);
        });
    }

    private function deleteBatch($query, $mode, array $ids, ?callable $recordBatch, ?int $runId)
    {
        $tickets = $mode === 'tickets';
        $key = $this->key($mode);
        return DB::transaction(function () use ($query, $ids, $key, $tickets, $recordBatch, $runId) {
            $records = (clone $query)->whereIn($key, $ids)->orderBy($key)->lockForUpdate()->get();
            $deletedIds = $records->pluck('id')->all();
            $ownerIds = [];
            if ($tickets && $deletedIds) {
                $ownerIds = $this->deleteTickets($records, $deletedIds, $runId);
            } elseif (!$tickets) {
                $deletedIds = $this->deleteCustomers($records);
            }
            if ($recordBatch !== null) {
                $recordBatch($deletedIds, $ownerIds, count($ids) - count($deletedIds));
            }

            return [count($deletedIds), count($ownerIds)];
        });
    }

    private function deleteTickets($records, array $ticketIds, ?int $runId)
    {
        $diskName = Attachment::getDiskName();
        $disk = Attachment::getDisk();
        Storage::set($diskName, new DeferredAttachmentDisk($disk, $diskName, $runId));
        try {
            Conversation::deleteConversationsForever($ticketIds);
        } finally {
            Storage::set($diskName, $disk);
        }

        $owners = $records->pluck('customer_id')->filter()->unique()->values()->all();
        if ($owners && $this->option('delete-customers')) {
            $customers = $this->orphanCustomers($owners)->orderBy('id')->lockForUpdate()->get();
            return $this->deleteCustomers($customers);
        }

        return [];
    }

    private function deleteCustomers($customers)
    {
        $ids = $customers->pluck('id')->all();
        if (!$ids) {
            return [];
        }
        $referenced = [];
        // The customer rows are already locked. Locking reads on the indexed reference columns see references
        // committed before the lock and hold gap locks that make concurrent inserts of new references wait.
        // Optional foreign keys (added only when column types allow it) additionally reject late references.
        foreach (self::CUSTOMER_REFERENCES as $table => $columns) {
            foreach ($columns as $column) {
                foreach (DB::table($table)->whereIn($column, $ids)->lockForUpdate()->pluck($column) as $id) {
                    $referenced[$id] = true;
                }
            }
        }
        $deleted = [];
        foreach ($customers as $customer) {
            if (!isset($referenced[$customer->id])) {
                $customer->deleteCustomer();
                if ($customer->exists) {
                    throw new RuntimeException("FreeScout did not delete customer {$customer->id}.");
                }
                $deleted[] = $customer->id;
            }
        }
        if ($deleted) {
            // FreeScout's deleteCustomer() keeps channel links, which would point new channel messages to a missing customer.
            CustomerChannel::whereIn('customer_id', $deleted)->delete();
        }

        return $deleted;
    }

    public function mailboxes(array $ids)
    {
        $query = Mailbox::orderBy('id');
        if ($ids) {
            $query->whereIn('id', $ids);
        }
        $mailboxes = $query->get(['id', 'name']);
        if ($ids && $mailboxes->count() !== count($ids)) {
            throw new InvalidArgumentException('At least one mailbox ID does not exist. See catalog.');
        }

        return $mailboxes;
    }

    private function cutoff()
    {
        $days = $this->positiveInteger($this->option('older-than-days'), '--older-than-days');
        return $days === null ? null : now()->subDays($days);
    }

    public function ids($option)
    {
        $ids = array_map(function ($value) use ($option) {
            if ($value === null) {
                throw new InvalidArgumentException("--{$option} requires a value.");
            }
            return $this->positiveInteger($value, "--{$option}");
        }, $this->option($option) ?? []);

        return array_values(array_unique($ids));
    }

    public function positiveInteger($value, $option)
    {
        if ($value === null) {
            return null;
        }
        $number = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($number === false) {
            throw new InvalidArgumentException("{$option} accepts positive integers only.");
        }

        return $number;
    }

    private function enumValues($option, array $choices)
    {
        $values = [];
        foreach ($this->option($option) ?? [] as $value) {
            $value = strtolower((string) $value);
            if (isset($choices[$value])) {
                $values[] = $choices[$value];
            } elseif (ctype_digit($value) && in_array((int) $value, $choices, true)) {
                $values[] = (int) $value;
            } else {
                throw new InvalidArgumentException("Invalid --{$option}: {$value}.");
            }
        }

        return array_values(array_unique($values));
    }
}
