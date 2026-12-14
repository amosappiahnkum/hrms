<?php

namespace App\Notifications;

use App\Models\UserNotificationPreference;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Carbon;

/** The employee's timesheet for a pay month closes soon and hasn't been sent. */
class TimesheetReminderNotification extends Notification implements ShouldQueue
{
    use Queueable;

    /**
     * @param string  $label    the pay month, e.g. "November 2026 (21 Oct – 20 Nov)"
     * @param ?string $status   their sheet's status (draft | rejected), or null when they haven't started one
     */
    public function __construct(
        public readonly int $year,
        public readonly int $month,
        public readonly string $label,
        public readonly string $closesOn,
        public readonly int $daysLeft,
        public readonly ?string $status,
    ) {
    }

    public function via($notifiable): array
    {
        return UserNotificationPreference::channelsFor($notifiable, 'timesheet_reminder', ['mail']);
    }

    public function toMail($notifiable): MailMessage
    {
        $closes = Carbon::parse($this->closesOn)->format('l, j M Y');
        $when = match (true) {
            $this->daysLeft <= 0 => 'today',
            $this->daysLeft === 1 => 'tomorrow',
            default => "in {$this->daysLeft} days",
        };

        return (new MailMessage)
            ->subject("Timesheet reminder: {$this->label} closes {$when}")
            ->greeting("Dear {$notifiable->name},")
            ->line(match ($this->status) {
                'rejected' => "Your timesheet for {$this->label} was sent back and hasn't been sent again.",
                'draft'    => "Your timesheet for {$this->label} hasn't been sent for approval yet.",
                default    => "You haven't started your timesheet for {$this->label}.",
            })
            ->line("Fill in every day, including any overtime, and send it by {$closes}. After that only your timekeeper or HR can change it.")
            ->action('Open my timesheet', env('FRONTEND_URL') . "/self-service/timesheet?year={$this->year}&month={$this->month}");
    }

    public function toArray($notifiable): array
    {
        return [
            'type' => 'timesheet_reminder', 'year' => $this->year, 'month' => $this->month,
            'closes_on' => $this->closesOn, 'days_left' => $this->daysLeft, 'status' => $this->status,
        ];
    }
}
