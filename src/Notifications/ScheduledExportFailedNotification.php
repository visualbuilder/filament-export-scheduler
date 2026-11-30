<?php

namespace Visualbuilder\ExportScheduler\Notifications;

use Filament\Actions\Exports\Models\Export;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Notifications\Notification;
use Illuminate\Queue\SerializesModels;
use InvalidArgumentException;
use Visualbuilder\ExportScheduler\Mail\ExportFailed;
use Visualbuilder\ExportScheduler\Models\CustomReport;
use Visualbuilder\ExportScheduler\Models\ScheduledReport;

/**
 * Sent in place of the report when a scheduled export wrote fewer rows than its
 * query matched, so the recipient is not handed a file that looks complete.
 */
class ScheduledExportFailedNotification extends Notification
{
    use Queueable;
    use SerializesModels;

    public function __construct(
        public Export $export,
        public CustomReport $report,
        public ?ScheduledReport $schedule = null,
    ) {}

    /**
     * @param  mixed  $notifiable
     */
    public function toMail($notifiable): Mailable
    {
        $mailableClass = config('export-scheduler.failed_mailable', ExportFailed::class);

        if (! class_exists($mailableClass)) {
            throw new InvalidArgumentException("The configured mailable class [{$mailableClass}] does not exist.");
        }

        return new $mailableClass($this->export, $this->report, $this->schedule);
    }

    /**
     * @param  mixed  $notifiable
     * @return array<string, mixed>
     */
    public function toArray($notifiable): array
    {
        return [
            'actions' => [],
            'body' => $this->body(),
            'color' => null,
            'duration' => 'persistent',
            'icon' => 'heroicon-o-exclamation-triangle',
            'iconColor' => 'danger',
            'status' => 'danger',
            'title' => $this->title(),
            'view' => 'filament-notifications::notification',
            'viewData' => [],
            'format' => 'filament',
            'sent_via' => $this->via($notifiable),
        ];
    }

    /**
     * @param  mixed  $notifiable
     * @return array<string>
     */
    public function via($notifiable): array
    {
        return ['database', 'mail'];
    }

    protected function title(): string
    {
        return __('export-scheduler::scheduler.export_failed_title', ['name' => $this->report->name]);
    }

    protected function body(): string
    {
        return __('export-scheduler::scheduler.export_failed_body', [
            'successful' => number_format((int) $this->export->successful_rows),
            'total' => number_format((int) $this->export->total_rows),
        ]);
    }
}
