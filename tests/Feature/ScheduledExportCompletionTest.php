<?php

use Filament\Actions\Exports\Models\Export;
use Filament\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Visualbuilder\ExportScheduler\Enums\ReportType;
use Visualbuilder\ExportScheduler\Enums\ScheduleFrequency;
use Visualbuilder\ExportScheduler\Filament\Exporters\UserExporter;
use Visualbuilder\ExportScheduler\Jobs\ScheduledExportCompletion;
use Visualbuilder\ExportScheduler\Mail\ExportFailed;
use Visualbuilder\ExportScheduler\Models\CustomReport;
use Visualbuilder\ExportScheduler\Models\ScheduledReport;
use Visualbuilder\ExportScheduler\Notifications\ScheduledExportCompleteNotification;
use Visualbuilder\ExportScheduler\Notifications\ScheduledExportFailedNotification;
use Visualbuilder\ExportScheduler\Services\ScheduledExporter;
use Visualbuilder\ExportScheduler\Tests\Exporters\JoinedDocumentExporter;
use Visualbuilder\ExportScheduler\Tests\Models\Document;
use Visualbuilder\ExportScheduler\Tests\Models\User;

beforeEach(function () {
    Notification::fake();
    Log::spy();
});

function makeCompletionReport(array $overrides = []): CustomReport
{
    return CustomReport::create(array_merge([
        'name' => 'Completed Sessions',
        'report_type' => ReportType::EXPORTER,
        'exporter' => UserExporter::class,
        'columns' => [
            ['name' => 'id', 'label' => 'ID'],
            ['name' => 'email', 'label' => 'Email'],
        ],
        'owner_id' => auth()->id(),
        'owner_type' => get_class(auth()->user()),
    ], $overrides));
}

function makeCompletionSchedule(CustomReport $report, array $overrides = []): ScheduledReport
{
    return ScheduledReport::create(array_merge([
        'custom_report_id' => $report->id,
        'schedule_frequency' => ScheduleFrequency::DAILY,
        'schedule_time' => '08:00',
        'schedule_timezone' => 'UTC',
        'recipient_id' => auth()->id(),
        'recipient_type' => get_class(auth()->user()),
        'enabled' => true,
    ], $overrides));
}

function makeFinishedExport(int $total, int $processed, int $successful): Export
{
    $export = Export::create([
        'exporter' => UserExporter::class,
        'total_rows' => $total,
        'file_disk' => 'local',
        'file_name' => 'finished',
        'user_id' => auth()->id(),
        'user_type' => get_class(auth()->user()),
    ]);

    $export->forceFill(['processed_rows' => $processed, 'successful_rows' => $successful])->save();

    return $export->fresh();
}

it('does not send a scheduled report that wrote none of its rows', function () {
    $cc = User::create(['name' => 'CC User', 'email' => 'cc@domain.com', 'password' => 'password']);
    $report = makeCompletionReport();
    $schedule = makeCompletionSchedule($report, [
        'cc' => [(string) $cc->id],
        'last_successful_run_at' => '2026-06-12 19:00:00',
    ]);

    // The June 2026 failure: the query matched rows, the chunk jobs found none.
    $export = makeFinishedExport(total: 50, processed: 0, successful: 0);

    (new ScheduledExportCompletion($export, $report, $schedule))->handle();

    Notification::assertNotSentTo(auth()->user(), ScheduledExportCompleteNotification::class);
    Notification::assertSentTo(
        auth()->user(),
        ScheduledExportFailedNotification::class,
        fn (ScheduledExportFailedNotification $notification): bool => $notification->export->is($export)
            && str_contains($notification->toArray(auth()->user())['body'], '0 of 50'),
    );
    Notification::assertNothingSentTo($cc);

    expect($schedule->refresh()->last_successful_run_at->toDateTimeString())->toBe('2026-06-12 19:00:00')
        ->and(Export::count())->toBe(1);

    Log::shouldHaveReceived('error')->withArgs(
        fn (string $message, array $context): bool => $context['export_id'] === $export->getKey()
            && $context['total_rows'] === 50
            && $context['successful_rows'] === 0
    )->once();
});

it('treats rows that were processed but all failed as a failed run', function () {
    $report = makeCompletionReport();
    $schedule = makeCompletionSchedule($report);

    // Every row raised an error in the exporter: processed, none written.
    $export = makeFinishedExport(total: 20, processed: 20, successful: 0);

    (new ScheduledExportCompletion($export, $report, $schedule))->handle();

    Notification::assertNotSentTo(auth()->user(), ScheduledExportCompleteNotification::class);
    Notification::assertSentTo(auth()->user(), ScheduledExportFailedNotification::class);
    expect($schedule->refresh()->last_successful_run_at)->toBeNull();
});

it('treats a partly written report as a failed run', function () {
    $report = makeCompletionReport();
    $schedule = makeCompletionSchedule($report);

    $export = makeFinishedExport(total: 4895, processed: 2400, successful: 2400);

    (new ScheduledExportCompletion($export, $report, $schedule))->handle();

    Notification::assertNotSentTo(auth()->user(), ScheduledExportCompleteNotification::class);
    Notification::assertSentTo(
        auth()->user(),
        ScheduledExportFailedNotification::class,
        fn (ScheduledExportFailedNotification $notification): bool => str_contains(
            $notification->toArray(auth()->user())['body'],
            '2,400 of 4,895',
        ),
    );
    expect($schedule->refresh()->last_successful_run_at)->toBeNull();
});

it('sends the report and records the successful run when every row was written', function () {
    $report = makeCompletionReport();
    $schedule = makeCompletionSchedule($report);

    $export = makeFinishedExport(total: 12, processed: 12, successful: 12);

    (new ScheduledExportCompletion($export, $report, $schedule))->handle();

    Notification::assertSentTo(auth()->user(), ScheduledExportCompleteNotification::class);
    Notification::assertNotSentTo(auth()->user(), ScheduledExportFailedNotification::class);
    expect($schedule->refresh()->last_successful_run_at)->not->toBeNull();
    Log::shouldNotHaveReceived('error');
});

it('counts a suppressed empty report as a successful run', function () {
    $report = makeCompletionReport();
    $schedule = makeCompletionSchedule($report, ['send_empty_report' => false]);

    $export = makeFinishedExport(total: 0, processed: 0, successful: 0);

    (new ScheduledExportCompletion($export, $report, $schedule))->handle();

    Notification::assertNothingSent();
    expect($schedule->refresh()->last_successful_run_at)->not->toBeNull();
});

it('tells the requester an on demand download failed instead of offering the file', function () {
    $report = makeCompletionReport();
    $schedule = makeCompletionSchedule($report);

    $export = makeFinishedExport(total: 30, processed: 30, successful: 0);

    (new ScheduledExportCompletion($export, $report, $schedule, isAdHoc: true, formats: ['csv']))->handle();

    Notification::assertSentTo(
        auth()->user(),
        DatabaseNotification::class,
        fn (DatabaseNotification $notification): bool => $notification->data['status'] === 'danger'
            && $notification->data['actions'] === []
            && str_contains($notification->data['body'], '0 of 30'),
    );
    Notification::assertNotSentTo(auth()->user(), ScheduledExportFailedNotification::class);
    expect($schedule->refresh()->last_successful_run_at)->toBeNull();
});

it('writes every row of a report whose query has a join', function () {
    Storage::fake('local');

    $owner = auth()->user();
    foreach (range(1, 7) as $number) {
        Document::create(['title' => "Document {$number}", 'owner_id' => $owner->id, 'owner_type' => get_class($owner)]);
    }
    // No matching user, so the join leaves it out.
    Document::create(['title' => 'Orphan', 'owner_id' => 999999, 'owner_type' => get_class($owner)]);

    $report = makeCompletionReport([
        'exporter' => JoinedDocumentExporter::class,
        'columns' => [
            ['name' => 'id', 'label' => 'ID'],
            ['name' => 'title', 'label' => 'Title'],
        ],
    ]);
    $schedule = makeCompletionSchedule($report);

    $exporter = new ScheduledExporter($report, $schedule);

    expect($exporter->run())->toBeTrue();

    // The whole chain ran on the sync queue: the join survived serialization, the
    // chunk jobs found their rows and the completion job sent the report.
    expect($exporter->getExport()->refresh())
        ->total_rows->toBe(7)
        ->processed_rows->toBe(7)
        ->successful_rows->toBe(7);

    Notification::assertSentTo($owner, ScheduledExportCompleteNotification::class);
    Notification::assertNotSentTo($owner, ScheduledExportFailedNotification::class);
    expect($schedule->refresh()->last_successful_run_at)->not->toBeNull();
});

it('emails the failure through the configured mailable', function () {
    config(['mail.default' => 'array']);

    $report = makeCompletionReport();
    $export = makeFinishedExport(total: 5, processed: 5, successful: 3);

    $mail = (new ScheduledExportFailedNotification($export, $report, makeCompletionSchedule($report)))
        ->toMail(auth()->user());

    expect($mail)->toBeInstanceOf(ExportFailed::class);

    $mail->assertHasSubject('Completed Sessions could not be exported');
    $mail->assertSeeInHtml('The export wrote 3 of 5 rows, so the report was not sent.');
});
