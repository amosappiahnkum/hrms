<?php

namespace App\Notifications;

use App\Models\UserNotificationPreference;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Carbon;

/** To timekeepers and HR, the day after a pay month's timesheets closed: who hasn't sent theirs. */
class TimesheetsOutstandingNotification extends Notification implements ShouldQueue
{
    use Queueable;

    /** Names listed in the email; the rest are counted. */
    private const LISTED = 30;

    /**
     * @param array<int, array{name: string, staff_id: ?string, status: ?string}> $employees
     */
    public function __construct(
        public readonly int $year,
        public readonly int $month,
        public readonly string $label,
        public readonly string $closedOn,
        public readonly array $employees,
    ) {
    }

    public function via($notifiable): array
    {
        return UserNotificationPreference::channelsFor($notifiable, 'timesheets_outstanding', ['mail']);
    }

    public function toMail($notifiable): MailMessage
    {
        $count = count($this->employees);
        $mail = (new MailMessage)
            ->subject("{$count} " . str('timesheet')->plural($count) . " not sent for {$this->label}")
            ->greeting("Dear {$notifiable->name},")
            ->line("Timesheets for {$this->label} closed on " . Carbon::parse($this->closedOn)->format('j M Y') . ". These employees haven't sent theirs; only a timekeeper or HR can fill them in or reopen them now:");

        foreach (array_slice($this->employees, 0, self::LISTED) as $e) {
            $status = match ($e['status']) {
                'rejected' => 'sent back, not sent again',
                'draft'    => 'started, not sent',
                default    => 'not started',
            };
            $mail->line('• ' . $e['name'] . ($e['staff_id'] ? " ({$e['staff_id']})" : '') . " – {$status}");
        }
        if ($count > self::LISTED) {
            $mail->line('…and ' . ($count - self::LISTED) . ' more.');
        }

        return $mail->action('View timesheets', env('FRONTEND_URL') . "/payroll/timesheets?year={$this->year}&month={$this->month}");
    }

    public function toArray($notifiable): array
    {
        return [
            'type' => 'timesheets_outstanding', 'year' => $this->year, 'month' => $this->month,
            'closed_on' => $this->closedOn, 'count' => count($this->employees),
        ];
    }
}
