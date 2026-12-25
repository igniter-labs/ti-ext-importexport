<?php

declare(strict_types=1);

namespace IgniterLabs\ImportExport\Jobs;

use Igniter\Flame\Support\Facades\File;
use IgniterLabs\ImportExport\Classes\ImportExportManager;
use IgniterLabs\ImportExport\Classes\Sources\ImportSource;
use IgniterLabs\ImportExport\Models\History;
use IgniterLabs\ImportExport\Models\ImportModel;
use IgniterLabs\ImportExport\Notifications\ImportFinishedNotification;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Jobs\SyncJob;
use RuntimeException;
use Throwable;

/**
 * Runs a prepared import in the background, recording progress on the history record
 * and notifying the admin who started it when it completes or fails.
 *
 * Queues hand a job to another worker when it runs longer than the connection's retry_after,
 * so a long import is split: each job imports rows for a short while, then queues the next one.
 *
 * The history record's attempted_data holds what the import needs:
 *  - options: values from the import options form (ImportSecondary)
 *  - columns: [[db column, file column], ...] for CSV imports
 *  - csv: delimiter/enclosure/escape for CSV imports
 *  - state: what the previous job passes on to the next one, see ImportModel::getState()
 */
class ProcessImportJob implements ShouldQueue
{
    use Queueable;

    /**
     * Imports are not retried, a retry could create duplicate records.
     */
    public int $tries = 1;

    public int $timeout = 3600;

    /**
     * Most seconds a job goes on importing before it leaves the rest to the next one.
     */
    protected const int MAX_SECONDS = 20;

    /**
     * Row to continue from. Not promoted, so jobs queued before it was added still have the default.
     */
    public int $fromRow = 0;

    public function __construct(public int $historyId, int $fromRow = 0)
    {
        $this->fromRow = $fromRow;
    }

    public function handle(ImportExportManager $manager): void
    {
        /** @var History|null $history */
        $history = History::query()->find($this->historyId);
        if (!$history || !$this->isNextFor($history)) {
            return;
        }

        $config = $manager->getRecordConfig('import', $history->code);
        throw_unless($config && ($modelClass = $config['model'] ?? null), new RuntimeException(sprintf(
            lang('igniterlabs.importexport::default.error_missing_model'), $history->code,
        )));

        $history->update(['status' => History::STATUS_PROCESSING, 'processed_rows' => $this->fromRow]);

        /** @var ImportModel $importModel */
        $importModel = new $modelClass;
        $importModel->fill((array)array_get($history->attempted_data, 'options', []));
        $importModel->onProgress(fn(int $processed, int $total): bool => $history->updateProgress($processed, $total));
        $importModel->continueFrom($this->fromRow, (array)array_get($history->attempted_data, 'state', []));

        if ($seconds = $this->secondsToImport()) {
            $importModel->stopAfter($seconds);
        }

        if ($sourceClass = $config['source'] ?? null) {
            /** @var ImportSource $source */
            $source = resolve($sourceClass);
            $importModel->importFromSource($source, $config['sourceMethod'] ?? 'parseMenu', $history->getCsvPath());
        } else {
            $importModel->import(
                (array)array_get($history->attempted_data, 'columns', []),
                (array)array_get($history->attempted_data, 'csv', []),
                $history->getCsvPath(),
            );
        }

        if ($importModel->hasRemainingRows()) {
            $history->update(['attempted_data' => array_merge((array)$history->attempted_data, ['state' => $importModel->getState()])]);

            self::dispatch($this->historyId, $history->processed_rows)
                ->onConnection($this->connection)
                ->onQueue($this->queue);

            return;
        }

        $history->markImportCompleted($importModel->getResultStats());

        File::delete($history->getCsvPath());

        ImportFinishedNotification::make()->subject($history)->broadcast();
    }

    /**
     * Whether this job is the one to start the import, or to continue it from where it is now.
     */
    protected function isNextFor(History $history): bool
    {
        return $this->fromRow === 0
            ? $history->status === History::STATUS_QUEUED
            : $history->status === History::STATUS_PROCESSING && $history->processed_rows === $this->fromRow;
    }

    /**
     * Well within the time the queue allows, as the last rows can take a while. Null without a
     * queue worker: sync jobs run inside the request, where the next job would be nested in this one.
     */
    protected function secondsToImport(): ?int
    {
        if (!$this->job || $this->job instanceof SyncJob) {
            return null;
        }

        $retryAfter = (int)config('queue.connections.'.$this->job->getConnectionName().'.retry_after');

        return $retryAfter > 0 ? max(1, min(self::MAX_SECONDS, intdiv($retryAfter, 3))) : self::MAX_SECONDS;
    }

    public function failed(Throwable $exception): void
    {
        /** @var History|null $history */
        $history = History::query()->find($this->historyId);
        if (!$history) {
            return;
        }

        $history->markFailed(sprintf(lang('igniterlabs.importexport::default.text_import_failed'), $exception->getMessage()));

        File::delete($history->getCsvPath());

        ImportFinishedNotification::make()->subject($history)->broadcast();
    }
}
