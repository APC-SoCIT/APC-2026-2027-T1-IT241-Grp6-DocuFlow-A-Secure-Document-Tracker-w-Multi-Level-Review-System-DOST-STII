<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\Role;
use App\Models\User;
use App\Services\AuditService;
use App\Services\AuditTrailService;
use App\Services\TatService;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * UC-03.1: View Audit Trail and Export (Super Admin).
 */
class AuditTrailController extends Controller
{
    public function __construct(
        private AuditTrailService $trail,
        private AuditService $audit,
    ) {}

    /**
     * The records, newest first, 50 per page, with the filters applied.
     */
    public function index(Request $request): Response
    {
        $filters = $this->filtersFrom($request);

        try {
            $records = $this->trail->query($filters)
                ->paginate(AuditTrailService::PER_PAGE)
                ->withQueryString()
                ->through(fn (AuditLog $log) => $this->trail->row($log));
        } catch (\Throwable $e) {
            report($e);
            $records = null;
        }

        return Inertia::render('Admin/AuditTrail', [
            'records' => $records,
            'loadError' => $records === null,
            'filters' => (object) $filters,
            'accounts' => User::orderBy('full_name')->get(['id', 'full_name'])
                ->map(fn (User $u) => ['id' => $u->id, 'name' => $u->full_name]),
            'roles' => Role::orderBy('id')->get()->map(fn (Role $r) => ['id' => $r->id, 'label' => $r->label()]),
            'actions' => AuditLog::LABELS,
        ]);
    }

    /**
     * Export every record that matches the filters (not only this page) as
     * CSV or PDF. The export is recorded in the audit trail.
     */
    public function export(Request $request): HttpResponse|RedirectResponse
    {
        $filters = $this->filtersFrom($request);
        $format = $request->validate(['format' => ['required', Rule::in(['csv', 'pdf'])]])['format'];

        try {
            $logs = $this->trail->query($filters)->get();
            $now = now(TatService::TIMEZONE);
            $fileName = "docuflow-audit-trail-{$now->format('Y-m-d')}.{$format}";
            $content = $format === 'csv'
                ? $this->trail->csv($logs)
                : Pdf::loadView('pdf.audit-trail', [
                    'rows' => $logs->map(fn (AuditLog $log) => $this->trail->exportRow($log)),
                    'filters' => $this->trail->describeFilters($filters),
                    'exportedAt' => $now->format('F j, Y g:i A'),
                ])->setPaper('a4', 'landscape')->output();

            $this->audit->record(AuditLog::AUDIT_TRAIL_EXPORTED, $request->user(),
                new: ['format' => strtoupper($format), 'filters' => $filters, 'records' => $logs->count()],
                details: 'Format: '.strtoupper($format).'. Filters: '.$this->trail->describeFilters($filters).'.');
        } catch (\Throwable $e) {
            report($e);

            return redirect()->route('audit-trail.index', $filters)->with('error', 'The audit trail could not be exported. Please try again.');
        }

        return response($content, 200, [
            'Content-Type' => $format === 'csv' ? 'text/csv; charset=UTF-8' : 'application/pdf',
            'Content-Disposition' => "attachment; filename=\"{$fileName}\"",
        ]);
    }

    /**
     * @return array<string, string>
     */
    private function filtersFrom(Request $request): array
    {
        $filters = $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
            'account' => ['nullable', 'integer'],
            'role' => ['nullable', 'integer'],
            'action' => ['nullable', Rule::in(array_keys(AuditLog::LABELS))],
            'reference' => ['nullable', 'string', 'max:30'],
        ]);

        return array_filter($filters, fn ($value) => $value !== null && $value !== '');
    }
}
