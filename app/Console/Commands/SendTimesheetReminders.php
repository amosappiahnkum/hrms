<?php

namespace App\Console\Commands;

use App\Models\Payroll\EmployeePayProfile;
use App\Models\Payroll\Timesheet;
use App\Models\SelfService\Employee;
use App\Models\User;
use App\Notifications\TimesheetReminderNotification;
use App\Notifications\TimesheetsOutstandingNotification;
use App\Services\Payroll\PayPeriod;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Timesheet reminders, daily:
 * - employees whose timesheet closes in one of the reminder days (setting `payroll.timesheet_reminder_days`, days
 *   before the deadline; 0 = its last day) and isn't sent: not started (staff paid that month), a draft, or sent
 *   back. A sheet sent back or reopened late has its own deadline;
 * - the day after a period's timesheets close, timekeepers and HR (`manage-timesheets`) get the list of who
 *   hasn't sent theirs.
 */
class SendTimesheetReminders extends Command
{
    protected $signature = 'timesheets:send-reminders';

    protected $description = 'Remind employees to send their timesheets before they close, and tell timekeepers who has not';

    /** Who has been reminded about which month today (a freelancer with several sheets gets one). */
    private array $reminded = [];

    public function handle(): void
    {
        if (!feature('payroll.timesheets')) {
            $this->info('Timesheets are switched off; no reminders sent.');

            return;
        }

        $today = Carbon::today();
        $this->reminded = [];
        $sent = $this->remindEmployees($today);
        $sent += $this->tellTimekeepers($today);

        $this->info("Sent {$sent} timesheet reminder(s).");
    }

    private function remindEmployees(Carbon $today): int
    {
        $days = collect((array) setting('payroll.timesheet_reminder_days', [5, 2, 0]))->map(fn ($d) => (int) $d)->unique();
        if ($days->isEmpty()) {
            return 0;
        }
        $sent = 0;
        $periods = collect(PayPeriod::openOn($today));
        foreach ($periods as $period) {
            foreach ($this->outstanding($period) as $row) {
                $sent += $this->remind($row['employee'], $period, $row['sheet'], $today, $days);
            }
        }

        // Sheets sent back or reopened after their period closed: open until their own date.
        $open = $periods->map(fn (PayPeriod $p) => "{$p->year}-{$p->month}")->all();
        Timesheet::whereIn('status', [Timesheet::DRAFT, Timesheet::REJECTED])->whereDate('open_until', '>=', $today)
            ->with('employee.userAccount')->get()
            ->reject(fn (Timesheet $t) => in_array("{$t->year}-{$t->month}", $open, true))
            ->each(function (Timesheet $t) use (&$sent, $today, $days) {
                if ($t->employee && !$t->employee->trashed()) {
                    $sent += $this->remind($t->employee, PayPeriod::ofSheet($t), $t, $today, $days);
                }
            });

        return $sent;
    }

    /** One reminder when the sheet's deadline is one of the reminder days away. */
    private function remind(Employee $employee, PayPeriod $period, ?Timesheet $sheet, Carbon $today, Collection $days): int
    {
        $user = $employee->userAccount;
        $closes = $sheet?->closesOn() ?? $period->closesOn();
        $left = (int) $today->diffInDays($closes, false);
        $key = "{$employee->id}:{$period->year}-{$period->month}";
        if (!$user || !$days->contains($left) || isset($this->reminded[$key])) {
            return 0;
        }
        $this->reminded[$key] = true;
        $user->notify(new TimesheetReminderNotification($period->year, $period->month, $period->label(), $closes->toDateString(), $left, $sheet?->status));

        return 1;
    }

    /** The day after a period's timesheets closed: who hasn't sent theirs, to timekeepers and HR. */
    private function tellTimekeepers(Carbon $today): int
    {
        $closed = PayPeriod::containing($today)->previous();
        if (!$closed->closesOn()->addDay()->isSameDay($today)) {
            return 0;
        }
        $missing = $this->outstanding($closed)
            // Sent back or reopened late: still open to the employee, not missing yet.
            ->reject(fn ($row) => $row['sheet'] && $row['sheet']->closesOn()->gte($today))
            ->map(fn ($row) => [
                'name' => trim(preg_replace('/\s+/', ' ', (string) $row['employee']->name)),
                'staff_id' => $row['employee']->staff_id,
                'status' => $row['sheet']?->status,
            ])->unique(fn ($e) => $e['name'] . '|' . $e['staff_id'])->sortBy('name')->values()->all();
        if (!$missing) {
            return 0;
        }

        $keepers = User::permission('manage-timesheets')->get();
        foreach ($keepers as $user) {
            $user->notify(new TimesheetsOutstandingNotification($closed->year, $closed->month, $closed->label(), $closed->closesOn()->toDateString(), $missing));
        }

        return $keepers->count();
    }

    /**
     * Who hasn't sent a timesheet for a period: staff paid that month without a sheet, or with a draft or one sent
     * back; and freelancers' drafts and sheets sent back (a freelancer with no sheet may not have worked).
     *
     * @return Collection<int, array{employee: Employee, sheet: ?Timesheet}>
     */
    private function outstanding(PayPeriod $period): Collection
    {
        $sheets = Timesheet::where(['year' => $period->year, 'month' => $period->month])->get()->groupBy('employee_id');
        $paid = EmployeePayProfile::inForceOn($period->end)->pluck('employee_id');
        $employees = Employee::query()->whereIn('id', $paid->merge($sheets->keys())->unique())->with('userAccount')->get();

        return $employees->flatMap(function (Employee $e) use ($sheets) {
            $list = $sheets->get($e->id) ?? collect();
            if ($e->job_type === 'freelance') {
                return $list->filter(fn (Timesheet $t) => $t->isEditable())->map(fn ($t) => ['employee' => $e, 'sheet' => $t])->values();
            }
            $staff = $list->firstWhere('template', Timesheet::STAFF);

            return !$staff || $staff->isEditable() ? [['employee' => $e, 'sheet' => $staff]] : [];
        })->values();
    }
}
