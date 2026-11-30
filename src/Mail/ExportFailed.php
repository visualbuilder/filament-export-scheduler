<?php

namespace Visualbuilder\ExportScheduler\Mail;

use Filament\Actions\Exports\Models\Export;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Visualbuilder\ExportScheduler\Contracts\ResolvesReportUsers;
use Visualbuilder\ExportScheduler\Models\CustomReport;
use Visualbuilder\ExportScheduler\Models\ScheduledReport;

/**
 * Sent in place of the report when a scheduled export wrote fewer rows than its
 * query matched. Swap it for your own through `export-scheduler.failed_mailable`.
 */
class ExportFailed extends Mailable
{
    use Queueable;
    use SerializesModels;

    public function __construct(
        public Export $export,
        public CustomReport $report,
        public ?ScheduledReport $schedule = null,
    ) {}

    public function build()
    {
        $resolver = app(ResolvesReportUsers::class);
        $userEmail = $resolver->getEmail($this->export->user) ?? $resolver->getEmail($this->report->owner);

        if (! $userEmail) {
            Log::warning('Cannot send export failed email: user has no configured email address', [
                'export_id' => $this->export->id,
                'user_type' => $this->export->user_type,
                'user_id' => $this->export->user_id,
            ]);
        }

        return $this->subject(__('export-scheduler::scheduler.export_failed_title', ['name' => $this->report->name]))
            ->to($userEmail)
            ->view('export-scheduler::emails.export-failed')
            ->with([
                'export' => $this->export,
                'report' => $this->report,
                'schedule' => $this->schedule,
            ]);
    }
}
