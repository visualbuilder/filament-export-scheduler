<?php

namespace Visualbuilder\ExportScheduler\Tests\Exporters;

use Filament\Actions\Exports\ExportColumn;
use Filament\Actions\Exports\Exporter;
use Filament\Actions\Exports\Models\Export;
use Illuminate\Database\Eloquent\Builder;
use Visualbuilder\ExportScheduler\Tests\Models\Document;

/**
 * An exporter whose base query carries a join, like a model scope that joins a
 * related table. The join has to survive the query being serialized for the queue.
 */
class JoinedDocumentExporter extends Exporter
{
    protected static ?string $model = Document::class;

    public static function getColumns(): array
    {
        return [
            ExportColumn::make('id'),
            ExportColumn::make('title'),
        ];
    }

    public static function modifyQuery(Builder $query): Builder
    {
        return $query
            ->join('users', 'users.id', '=', 'documents.owner_id')
            ->select('documents.*');
    }

    public static function getCompletedNotificationBody(Export $export): string
    {
        return 'Export completed';
    }
}
