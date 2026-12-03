<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\Role;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * The Audit Trail: filtering the records, how each one reads, and the
 * CSV and PDF exports. No file name or link is ever shown: a record's
 * target is an account's name or a document's reference number.
 */
class AuditTrailService
{
    public const PER_PAGE = 50;

    /**
     * Records matching the filters, newest first.
     *
     * @param  array<string, string>  $filters  from, to (Y-m-d), account (user id), role (role id), action, reference
     */
    public function query(array $filters): Builder
    {
        return AuditLog::query()
            ->with(['actor:id,full_name', 'actorRole:id,name', 'targetUser:id,full_name', 'document:id,reference_number'])
            ->when($filters['from'] ?? null, fn (Builder $q, string $from) => $q
                ->where('created_at', '>=', Carbon::parse($from, TatService::TIMEZONE)->startOfDay()->utc()))
            ->when($filters['to'] ?? null, fn (Builder $q, string $to) => $q
                ->where('created_at', '<=', Carbon::parse($to, TatService::TIMEZONE)->endOfDay()->utc()))
            ->when($filters['account'] ?? null, fn (Builder $q, string $id) => $q->where('actor_id', $id))
            ->when($filters['role'] ?? null, fn (Builder $q, string $id) => $q->where('actor_role_id', $id))
            ->when($filters['action'] ?? null, fn (Builder $q, string $action) => $q->where('action', $action))
            ->when($filters['reference'] ?? null, fn (Builder $q, string $ref) => $q
                ->whereHas('document', fn (Builder $d) => $d->where('reference_number', 'like', "%{$ref}%")))
            ->orderByDesc('created_at')
            ->orderByDesc('id');
    }

    /**
     * One record as the table and the details panel show it.
     *
     * @return array<string, mixed>
     */
    public function row(AuditLog $log): array
    {
        return [
            'id' => $log->id,
            'at' => $log->created_at,
            'account' => $log->actor?->full_name ?? '—',
            'role' => $log->actorRole?->label() ?? '—',
            'action' => $log->label(),
            'target' => $log->targetUser?->full_name ?? $log->document?->reference_number ?? '—',
            'details' => $log->details,
            'old_values' => $log->old_values,
            'new_values' => $log->new_values,
        ];
    }

    /**
     * The columns of the exports: the table's columns.
     *
     * @return list<string>
     */
    public function exportRow(AuditLog $log): array
    {
        $row = $this->row($log);

        return [
            $log->created_at->setTimezone(TatService::TIMEZONE)->format('Y-m-d H:i'),
            $row['account'],
            $row['role'],
            $row['action'],
            $row['target'],
        ];
    }

    /**
     * @param  Collection<int, AuditLog>  $logs
     */
    public function csv(Collection $logs): string
    {
        $out = fopen('php://temp', 'r+');
        fputcsv($out, ['Date and time', 'Account name', 'Role', 'Action', 'Affected Account or Document'], escape: '');
        foreach ($logs as $log) {
            fputcsv($out, $this->exportRow($log), escape: '');
        }
        rewind($out);
        $csv = stream_get_contents($out);
        fclose($out);

        // A byte order mark, so Excel opens it as UTF-8 (names with ñ, the "—").
        return "\u{FEFF}".$csv;
    }

    /**
     * The filters in words, e.g. "Date from 2026-12-01, Role Super Admin",
     * or "None".
     *
     * @param  array<string, string>  $filters
     */
    public function describeFilters(array $filters): string
    {
        $parts = array_filter([
            isset($filters['from']) ? "Date from {$filters['from']}" : null,
            isset($filters['to']) ? "Date to {$filters['to']}" : null,
            isset($filters['account']) ? 'Account '.(User::whereKey($filters['account'])->value('full_name') ?? $filters['account']) : null,
            isset($filters['role']) ? 'Role '.(Role::find($filters['role'])?->label() ?? $filters['role']) : null,
            isset($filters['action']) ? 'Action '.(AuditLog::LABELS[$filters['action']] ?? $filters['action']) : null,
            isset($filters['reference']) ? "Reference number {$filters['reference']}" : null,
        ]);

        return $parts === [] ? 'None' : implode(', ', $parts);
    }
}
