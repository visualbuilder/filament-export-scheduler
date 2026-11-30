<x-export-scheduler::layouts.email>
    <h1 style="font-size: large">{{ __('export-scheduler::scheduler.export_failed_title', ['name' => $report->name]) }}</h1>

    <p>{{ __('export-scheduler::scheduler.export_failed_body', [
        'successful' => number_format((int) $export->successful_rows),
        'total' => number_format((int) $export->total_rows),
    ]) }}</p>

    <p>Best Regards
        <br>{{ config('app.name') }}</p>
</x-export-scheduler::layouts.email>
