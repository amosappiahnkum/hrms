<?php

namespace App\Http\Controllers;

use App\Exports\ArrayExport;
use App\Models\SelfService\Employee;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Maatwebsite\Excel\Facades\Excel;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * GET /employees/id-cards: the staff ID card list as Excel, for the staff the list shows (same filters as Export).
 * Current staff only (not archived, no termination date). Each row carries the card code the QR needs
 * (scan/{card_token}), so only export-id-cards may download it (super admins; no role) and each download is logged.
 */
class StaffIdCardExportController extends Controller
{
    public function __invoke(Request $request): BinaryFileResponse
    {
        $employees = Employee::query()
            ->whereNull('termination_date')
            ->department($request->department)
            ->gender($request->gender)
            ->maritalStatus($request->marital_status)
            ->rank($request->rank_id)
            ->jobCategory($request->job_category_id)
            ->jobType($request->job_type)
            ->search($request->search)
            ->with(['rank', 'department', 'jobDetail.position'])
            ->orderBy('last_name')->orderBy('first_name')
            ->get();

        // Anyone without a card code yet (added outside the model, e.g. an import) gets one now, so every row has a link.
        $employees->whereNull('card_token')->each(fn (Employee $employee) => $employee->forceFill(['card_token' => (string) Str::uuid()])->saveQuietly());

        activity()->causedBy($request->user())
            ->withProperties(['count' => $employees->count(), 'filters' => $request->except('page', 'per_page')])
            ->log('Downloaded the staff ID card list');

        return Excel::download(new ArrayExport(
            ['First name', 'Last name', 'Other names', 'Rank', 'Position', 'Department', 'Staff ID', 'Card token', 'Scan link'],
            $employees->map(fn (Employee $employee) => [
                $employee->first_name,
                $employee->last_name,
                $employee->middle_name,
                $employee->rank?->name,
                $employee->jobDetail?->position?->name,
                $employee->department?->name,
                $employee->staff_id,
                $employee->card_token,
                // What the QR code holds: the page it opens.
                route('staff-card.scan', $employee->card_token),
            ])->all(),
            'ID cards',
        ), 'staff-id-cards.xlsx');
    }
}
