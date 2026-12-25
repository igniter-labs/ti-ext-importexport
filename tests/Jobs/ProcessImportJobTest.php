<?php

declare(strict_types=1);

namespace IgniterLabs\ImportExport\Tests\Jobs;

use Exception;
use Igniter\Cart\Models\Menu;
use Igniter\Flame\Support\Facades\File;
use Igniter\System\Mail\AnonymousTemplateMailable;
use Igniter\User\Models\User;
use IgniterLabs\ImportExport\Classes\ImportExportManager;
use IgniterLabs\ImportExport\Jobs\ProcessImportJob;
use IgniterLabs\ImportExport\Models\History;
use IgniterLabs\ImportExport\Notifications\ImportFinishedNotification;
use IgniterLabs\ImportExport\Tests\Fixtures\SlowMenuImport;
use Illuminate\Contracts\Queue\Job as QueueJob;
use Illuminate\Queue\Jobs\SyncJob;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Mockery;
use RuntimeException;

beforeEach(function(): void {
    Mail::fake();
    Notification::fake();
});

function queuedImportHistory(string $code, string $contents, array $attemptedData = []): History
{
    $history = History::factory()->create([
        'user_id' => User::factory()->superUser()->create(['status' => true])->getKey(),
        'type' => 'import',
        'code' => $code,
        'status' => History::STATUS_QUEUED,
        'attempted_data' => $attemptedData,
    ]);

    File::put($history->getCsvPath(), $contents);

    return $history;
}

it('runs a csv import, records progress and notifies the admin', function(): void {
    $rows = collect(range(1, 30))->map(fn(int $i): string => sprintf('Queued Item %02d,%s', $i, $i))->implode("\n");
    $history = queuedImportHistory('igniterlabs-importexport-menus', "Title,Cost\n".$rows."\n", [
        'options' => ['update_existing' => '1'],
        'columns' => [['menu_name', 'Title'], ['menu_price', 'Cost']],
        'csv' => ['delimiter' => ',', 'enclosure' => '"', 'escape' => '\\'],
    ]);

    (new ProcessImportJob($history->getKey()))->handle(resolve(ImportExportManager::class));

    $history->refresh();
    expect($history->status)->toBe(History::STATUS_COMPLETED)
        ->and($history->total_rows)->toBe(30)
        ->and($history->processed_rows)->toBe(30)
        ->and($history->progress_percent)->toBe(100)
        ->and($history->finished_at)->not->toBeNull()
        ->and($history->error_message)->toContain('Created (30)')
        ->and($history->csvExists())->toBeFalse()
        ->and(Menu::query()->where('menu_name', 'like', 'Queued Item %')->count())->toBe(30);

    Notification::assertSentTo($history->user, ImportFinishedNotification::class);
    Mail::assertQueued(AnonymousTemplateMailable::class, fn($mail): bool => $mail->getTemplateCode() === 'igniterlabs.importexport::mail.import_completed');
});

it('runs a platform source import', function(): void {
    $history = queuedImportHistory(
        'igniterlabs-importexport-ubereats_menus',
        File::get(__DIR__.'/../_fixtures/platforms/ubereats_menu.json'),
        ['options' => ['update_existing' => '1', 'import_options' => '1']],
    );

    (new ProcessImportJob($history->getKey()))->handle(resolve(ImportExportManager::class));

    expect($history->refresh()->status)->toBe(History::STATUS_COMPLETED)
        ->and($history->error_message)->toContain('Errors (0)')
        ->and(Menu::query()->where('menu_name', 'Cheeseburger')->exists())->toBeTrue();
});

it('skips imports that are missing or no longer queued', function(): void {
    $history = queuedImportHistory('igniterlabs-importexport-menus', "Name\nSkipped\n");
    $history->update(['status' => History::STATUS_PROCESSING]);

    (new ProcessImportJob($history->getKey()))->handle(resolve(ImportExportManager::class));
    (new ProcessImportJob(999999))->handle(resolve(ImportExportManager::class));

    expect($history->refresh()->status)->toBe(History::STATUS_PROCESSING);
    Notification::assertNothingSent();
});

it('throws when the import type is no longer registered', function(): void {
    $history = queuedImportHistory('unknown-import-type', "Name\nX\n");

    expect(fn() => (new ProcessImportJob($history->getKey()))->handle(resolve(ImportExportManager::class)))
        ->toThrow(RuntimeException::class);
});

it('marks the import failed, removes the file and notifies the admin', function(): void {
    $history = queuedImportHistory('igniterlabs-importexport-menus', "Name\nX\n");

    (new ProcessImportJob($history->getKey()))->failed(new Exception('Database went away'));
    (new ProcessImportJob(999999))->failed(new Exception('Ignored'));

    $history->refresh();
    expect($history->status)->toBe(History::STATUS_FAILED)
        ->and($history->error_message)->toBe('The import failed: Database went away')
        ->and($history->finished_at)->not->toBeNull()
        ->and($history->csvExists())->toBeFalse();

    Notification::assertSentTo($history->user, ImportFinishedNotification::class);
    Mail::assertQueued(AnonymousTemplateMailable::class, fn($mail): bool => $mail->getTemplateCode() === 'igniterlabs.importexport::mail.import_failed');
});

/**
 * Runs the job the way a queue worker does, always out of time after the first chunk of rows.
 */
function runInWorker(ProcessImportJob $job, int $retryAfter = 90): void
{
    config(['queue.connections.database.retry_after' => $retryAfter]);
    $queueJob = Mockery::mock(QueueJob::class);
    $queueJob->shouldReceive('getConnectionName')->andReturn('database');

    $job->setJob($queueJob)->handle(resolve(ImportExportManager::class));
}

it('splits a long import over several jobs and adds up their results', function(): void {
    Queue::fake();
    SlowMenuImport::$chunks = [];
    resolve(ImportExportManager::class)->registerImportExportsForType('import', 'tests', [
        'slow-menus' => ['label' => 'Slow', 'model' => SlowMenuImport::class],
    ]);

    // Row 28 has no name. All rows share a category, which is counted once for the whole import.
    $rows = collect(range(0, 59))->map(fn(int $i): string => ($i === 28 ? '' : 'Split Item '.$i).',Split Category')->implode("\n");
    $history = queuedImportHistory('tests-slow-menus', "Title,Category\n".$rows."\n", [
        'columns' => [['menu_name', 'Title'], ['categories', 'Category']],
    ]);

    runInWorker((new ProcessImportJob($history->getKey()))->onConnection('database')->onQueue('imports'), 3);

    expect($history->refresh()->status)->toBe(History::STATUS_PROCESSING)
        ->and($history->processed_rows)->toBe(25)
        ->and($history->total_rows)->toBe(60)
        ->and($history->csvExists())->toBeTrue();
    Notification::assertNothingSent();

    foreach ([25, 50] as $fromRow) {
        $next = Queue::pushed(ProcessImportJob::class)->last();
        expect($next->fromRow)->toBe($fromRow)
            ->and($next->connection)->toBe('database')
            ->and($next->queue)->toBe('imports');

        runInWorker($next, 3);
    }

    Queue::assertPushed(ProcessImportJob::class, 2);
    expect(SlowMenuImport::$chunks)->toBe([[0, 24], [25, 49], [50, 59]])
        ->and($history->refresh()->status)->toBe(History::STATUS_COMPLETED)
        ->and($history->processed_rows)->toBe(60)
        ->and($history->error_message)->toContain('Created (60)', 'Updated (0)', 'Errors (1)')
        ->and($history->csvExists())->toBeFalse()
        ->and(Menu::query()->where('menu_name', 'like', 'Split Item %')->count())->toBe(59);
    Notification::assertSentToTimes($history->user, ImportFinishedNotification::class, 1);
});

it('imports everything in one job while there is time', function(?int $retryAfter): void {
    Queue::fake();
    $rows = collect(range(1, 60))->map(fn(int $i): string => 'Quick Item '.$i)->implode("\n");
    $history = queuedImportHistory('igniterlabs-importexport-menus', "Title\n".$rows."\n", ['columns' => [['menu_name', 'Title']]]);

    runInWorker(new ProcessImportJob($history->getKey()), (int)$retryAfter);

    Queue::assertNothingPushed();
    expect($history->refresh()->status)->toBe(History::STATUS_COMPLETED)
        ->and($history->processed_rows)->toBe(60);
})->with([
    'connection with a time limit' => [90],
    'connection without one' => [null],
]);

it('does not split an import that runs inside the request', function(): void {
    Queue::fake();
    SlowMenuImport::$chunks = [];
    resolve(ImportExportManager::class)->registerImportExportsForType('import', 'tests', [
        'slow-menus' => ['label' => 'Slow', 'model' => SlowMenuImport::class],
    ]);
    $rows = collect(range(1, 30))->map(fn(int $i): string => 'Sync Item '.$i)->implode("\n");
    $history = queuedImportHistory('tests-slow-menus', "Title\n".$rows."\n", ['columns' => [['menu_name', 'Title']]]);

    (new ProcessImportJob($history->getKey()))
        ->setJob(new SyncJob(app(), '{}', 'sync', 'sync'))
        ->handle(resolve(ImportExportManager::class));

    Queue::assertNothingPushed();
    expect($history->refresh()->status)->toBe(History::STATUS_COMPLETED);
});

it('skips a follow-up job that is not next in line', function(string $status, int $processedRows): void {
    $history = queuedImportHistory('igniterlabs-importexport-menus', "Name\nSkipped\n");
    $history->update(['status' => $status, 'processed_rows' => $processedRows]);

    (new ProcessImportJob($history->getKey(), 25))->handle(resolve(ImportExportManager::class));

    expect($history->refresh()->status)->toBe($status)
        ->and($history->processed_rows)->toBe($processedRows)
        ->and($history->csvExists())->toBeTrue();
})->with([
    'already failed' => [History::STATUS_FAILED, 25],
    'already continued' => [History::STATUS_PROCESSING, 50],
]);
