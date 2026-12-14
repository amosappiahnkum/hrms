<?php

namespace Tests\Feature\Payroll;

use App\Models\Config\Setting;
use App\Models\Payroll\EmployeePayProfile;
use App\Models\Payroll\Timesheet;
use App\Models\Payroll\WorkSite;
use App\Models\User;
use App\Notifications\TimesheetReminderNotification;
use App\Notifications\TimesheetsOutstandingNotification;
use App\Services\SettingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\SetsUpAccess;
use Tests\TestCase;

/**
 * Timesheet cycle 21st – 20th with 5 grace days: from the 21st the new month is open, and the one before stays
 * open to employees until the 25th; reminders before it closes, and timekeepers told who hasn't sent theirs.
 */
class TimesheetGraceTest extends TestCase
{
    use RefreshDatabase, SetsUpAccess;

    private User $hr;
    private User $staff;
    private WorkSite $base;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-11-15 09:00:00');
        $this->setUpAccess([]);
        Setting::whereIn('key', ['features.payroll.enabled', 'features.payroll.timesheets'])->update(['value' => true]);
        $settings = app(SettingService::class);
        $settings->refreshCache();
        $settings->set('payroll.period_start_day', 21); // November: 21 Oct – 20 Nov
        $settings->set('payroll.timesheet_grace_days', 5);
        $settings->set('payroll.timesheet_reminder_days', [5, 2, 0]);
        Notification::fake();

        $this->hr = $this->userWithRole('hr');
        $this->hr->givePermissionTo(['configure-payroll', 'manage-timesheets']);
        $this->staff = $this->userWithRole('staff');
        EmployeePayProfile::create(['employee_id' => $this->staff->employee_id, 'effective_from' => '2026-01-01', 'basic_salary' => 4400, 'payment_method' => 'cash']);
        $this->base = WorkSite::create(['code' => 'TC', 'name' => 'Takoradi base']);

        Sanctum::actingAs($this->hr);
        $this->postJson('/api/v1/payroll/approval-workflows', [
            'process' => 'timesheet', 'name' => 'Timesheets', 'is_default' => true,
            'steps' => [['name' => 'Supervisor', 'approver_type' => 'permission', 'approver_value' => 'configure-payroll']],
        ])->assertCreated();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function sheet(int $month): array
    {
        Sanctum::actingAs($this->staff);

        return $this->getJson("/api/v1/payroll/my-timesheet?year=2026&month={$month}")->assertOk()->json('data');
    }

    private function day(string $uuid, string $date)
    {
        Sanctum::actingAs($this->staff);

        return $this->putJson("/api/v1/payroll/my-timesheets/{$uuid}/days/{$date}", [
            'entries' => [['work_site_uuid' => $this->base->uuid, 'hours' => 8]],
        ]);
    }

    private function fullName(User $user): string
    {
        return trim(preg_replace('/\s+/', ' ', $user->employee->name));
    }

    public function test_both_months_are_open_during_the_grace_days_then_the_old_one_closes(): void
    {
        $november = $this->sheet(11);
        $this->assertSame(['2026-11-25', true, true], [$november['closes_on'], $november['open_to_employee'], $november['can']['edit']]);

        // The 21st: December opens (the default), November stays open until the 25th.
        Carbon::setTestNow('2026-11-21 08:00:00');
        Sanctum::actingAs($this->staff);
        $list = $this->getJson('/api/v1/payroll/my-timesheets')->assertOk()->json('data');
        $this->assertSame(12, $list['month']);
        $this->assertSame([[11, '2026-11-25', true, 'draft'], [12, '2026-12-25', false, null]],
            collect($list['open_periods'])->map(fn ($p) => [$p['month'], $p['closes_on'], $p['in_grace'], $p['status']])->all());

        // The 20th's overtime goes on November; the 21st (demobilised offshore) on December.
        $this->day($november['uuid'], '2026-11-20')->assertOk();
        $december = $this->sheet(12);
        $this->assertSame('2026-11-21', $december['period_start']);
        $this->day($december['uuid'], '2026-11-21')->assertOk();

        // The 25th is the last day.
        Carbon::setTestNow('2026-11-25 17:00:00');
        $this->day($november['uuid'], '2026-11-19')->assertOk();

        // The 26th: closed to the employee; HR can still fill it in, and it's no longer offered.
        Carbon::setTestNow('2026-11-26 08:00:00');
        $this->day($november['uuid'], '2026-11-18')->assertStatus(422)->assertJsonFragment(['message' => 'The November 2026 (21 Oct – 20 Nov) timesheet closed on 25 Nov 2026. Ask your timekeeper or HR to fill it in or reopen it.']);
        Sanctum::actingAs($this->staff);
        $this->postJson("/api/v1/payroll/my-timesheets/{$november['uuid']}/submit")->assertStatus(422);
        $this->assertFalse($this->sheet(11)['can']['edit']);
        Sanctum::actingAs($this->staff);
        $this->assertSame([12], collect($this->getJson('/api/v1/payroll/my-timesheets')->json('data.open_periods'))->pluck('month')->all());

        Sanctum::actingAs($this->hr);
        $this->putJson("/api/v1/payroll/timesheets/{$november['uuid']}/days/2026-11-18", ['entries' => [['work_site_uuid' => $this->base->uuid, 'hours' => 8]]])->assertOk();
    }

    public function test_a_closed_or_future_month_without_a_sheet_is_not_made(): void
    {
        Sanctum::actingAs($this->staff);
        $this->getJson('/api/v1/payroll/my-timesheet?year=2026&month=10')->assertStatus(422);
        $this->getJson('/api/v1/payroll/my-timesheet?year=2027&month=1')->assertStatus(422)
            ->assertJsonFragment(['message' => 'The January 2027 (21 Dec – 20 Jan) timesheet opens on 21 Dec 2026.']);
        $this->assertSame(0, Timesheet::count());
    }

    public function test_a_sheet_sent_back_after_it_closed_gets_the_grace_days_again(): void
    {
        $uuid = $this->sheet(11)['uuid'];
        $this->day($uuid, '2026-11-16')->assertOk();
        Sanctum::actingAs($this->staff);
        $this->postJson("/api/v1/payroll/my-timesheets/{$uuid}/submit")->assertOk();

        // Rejected on 28 Nov, after it closed: the employee can correct it until 3 Dec.
        Carbon::setTestNow('2026-11-28 10:00:00');
        Sanctum::actingAs($this->hr);
        $approval = Timesheet::where('uuid', $uuid)->sole()->approval;
        $this->postJson("/api/v1/payroll/approvals/{$approval->uuid}/decide", ['decision' => 'rejected', 'comment' => 'Add the 17th'])->assertOk();

        $sheet = $this->sheet(11);
        $this->assertSame(['2026-12-03', true], [$sheet['closes_on'], $sheet['can']['edit']]);
        $this->day($uuid, '2026-11-17')->assertOk();

        Carbon::setTestNow('2026-12-04 08:00:00');
        $this->day($uuid, '2026-11-18')->assertStatus(422);
    }

    public function test_employees_are_reminded_before_it_closes_and_timekeepers_told_who_has_not_sent(): void
    {
        // Someone who has sent theirs: no reminder, not on the list.
        $sent = $this->userWithRole('staff');
        EmployeePayProfile::create(['employee_id' => $sent->employee_id, 'effective_from' => '2026-01-01', 'basic_salary' => 3000, 'payment_method' => 'cash']);
        Sanctum::actingAs($sent);
        $uuid = $this->getJson('/api/v1/payroll/my-timesheet?year=2026&month=11')->json('data.uuid');
        $this->putJson("/api/v1/payroll/my-timesheets/{$uuid}/days/2026-11-16", ['entries' => [['work_site_uuid' => $this->base->uuid, 'hours' => 8]]])->assertOk();
        $this->postJson("/api/v1/payroll/my-timesheets/{$uuid}/submit")->assertOk();

        // Not a reminder day.
        Carbon::setTestNow('2026-11-19 08:00:00');
        $this->artisan('timesheets:send-reminders')->assertSuccessful()->run();
        Notification::assertNothingSentTo($this->staff);

        // 20 Nov (5 days before it closes), 23 Nov (2) and 25 Nov (the last day): only who hasn't sent it.
        foreach (['2026-11-20' => 5, '2026-11-23' => 2, '2026-11-25' => 0] as $date => $left) {
            Carbon::setTestNow("{$date} 08:00:00");
            $this->artisan('timesheets:send-reminders')->assertSuccessful()->run();
            Notification::assertSentTo($this->staff, TimesheetReminderNotification::class,
                fn ($n) => $n->month === 11 && $n->daysLeft === $left && $n->status === null && $n->closesOn === '2026-11-25');
        }
        Notification::assertSentToTimes($this->staff, TimesheetReminderNotification::class, 3);
        Notification::assertNotSentTo($sent, TimesheetReminderNotification::class);
        Notification::assertNotSentTo($this->hr, TimesheetsOutstandingNotification::class);

        // 26 Nov: timekeepers get the list.
        Carbon::setTestNow('2026-11-26 08:00:00');
        $this->artisan('timesheets:send-reminders')->assertSuccessful()->run();
        Notification::assertSentTo($this->hr, TimesheetsOutstandingNotification::class,
            fn ($n) => $n->month === 11 && collect($n->employees)->pluck('name')->all() === [$this->fullName($this->staff)]);
    }

    public function test_hr_sets_the_grace_days_and_reminder_days(): void
    {
        Sanctum::actingAs($this->hr);
        $this->putJson('/api/v1/payroll/settings', ['timesheet_grace_days' => 3, 'timesheet_reminder_days' => [3, 1]])->assertOk()
            ->assertJsonPath('data.timesheet_grace_days', 3)->assertJsonPath('data.timesheet_reminder_days', [3, 1]);
        $this->putJson('/api/v1/payroll/settings', ['timesheet_grace_days' => 40])->assertUnprocessable();
    }
}
