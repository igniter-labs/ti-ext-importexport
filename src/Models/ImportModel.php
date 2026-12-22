<?php

declare(strict_types=1);

namespace IgniterLabs\ImportExport\Models;

use Closure;
use Igniter\Flame\Database\Model;
use IgniterLabs\ImportExport\Classes\Sources\ImportSource;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use League\Csv\Reader as CsvReader;
use League\Csv\Statement as CsvStatement;

/**
 * Import Model
 */
#[Unguarded]
abstract class ImportModel extends Model
{
    /**
     * @var array Import statistics store.
     */
    protected $resultStats = [
        'updated' => 0,
        'created' => 0,
        'errorCount' => 0,
        'errors' => [],
    ];

    /**
     * Called when data has being imported.
     * The $results array should be in the format of:
     *
     *    [
     *        'db_name1' => 'Some value',
     *        'db_name2' => 'Another value'
     *    ],
     *    [...]
     */
    abstract public function importData(array $results): void;

    /**
     * Number of rows imported between progress updates.
     */
    protected int $progressChunkSize = 25;

    protected ?Closure $progressCallback = null;

    /**
     * Register a callback receiving ($processedRows, $totalRows) as the import progresses.
     */
    public function onProgress(Closure $callback): static
    {
        $this->progressCallback = $callback;

        return $this;
    }

    /**
     * Import data based on column names matching header indexes in the CSV.
     */
    public function import($columns, $options = [], ?string $importCsvFile = null): void
    {
        $data = $this->processImportData($importCsvFile, $columns, $options);

        $this->importInChunks($data);
    }

    /**
     * Imports the rows in chunks, reporting progress after each chunk. Row keys are
     * preserved so errors still reference the original row numbers.
     */
    protected function importInChunks(array $rows): void
    {
        $total = count($rows);
        $processed = 0;

        $this->reportProgress($processed, $total);

        foreach (array_chunk($rows, max(1, $this->progressChunkSize), true) as $chunk) {
            $this->importData($chunk);
            $processed += count($chunk);
            $this->reportProgress($processed, $total);
        }
    }

    protected function reportProgress(int $processed, int $total): void
    {
        if ($this->progressCallback instanceof Closure) {
            ($this->progressCallback)($processed, $total);
        }
    }

    /**
     * Import data parsed from another platform's export file.
     */
    public function importFromSource(ImportSource $source, string $method, string $path): void
    {
        $this->importInChunks($source->parse($method, $path));
    }

    /**
     * Converts column index to database column map to an array containing
     * database column names and values pulled from the CSV file.
     */
    protected function processImportData(string $filePath, $columns, $options): array
    {
        $csvReader = $this->prepareCsvReader($options, $filePath);

        $result = [];
        $csvStatement = new CsvStatement;
        $contents = $csvStatement->process($csvReader);
        foreach ($contents as $row) {
            $result[] = $this->processImportRow($row, $columns);
        }

        return $result;
    }

    protected function prepareCsvReader($options, string $filePath): CsvReader
    {
        $defaultOptions = [
            'delimiter' => null,
            'enclosure' => null,
            'escape' => null,
        ];

        $options = array_merge($defaultOptions, $options);

        $csvReader = CsvReader::createFromPath($filePath, 'r+');

        if (!is_null($options['delimiter'])) {
            $csvReader->setDelimiter($options['delimiter']);
        }

        if (!is_null($options['enclosure'])) {
            $csvReader->setEnclosure($options['enclosure']);
        }

        if (!is_null($options['escape'])) {
            $csvReader->setEscape($options['escape']);
        }

        $csvReader->setHeaderOffset(0);

        return $csvReader;
    }

    /**
     * Converts a single row of CSV data to the column map.
     */
    protected function processImportRow(array $rowData, $columns): array
    {
        $newRow = [];

        foreach ($columns as [$dbName, $fileColumn]) {
            $newRow[$dbName] = $rowData[$fileColumn] ?? null;
        }

        return $newRow;
    }

    protected function decodeArrayValue($value, string $delimiter = '|'): array
    {
        if (!str_contains((string)$value, $delimiter)) {
            return [$value];
        }

        $data = preg_split('~(?<!\\\)'.preg_quote($delimiter, '~').'~', (string)$value);
        $newData = [];

        foreach ($data as $_value) {
            $newData[] = str_replace('\\'.$delimiter, $delimiter, $_value);
        }

        return $newData;
    }

    /**
     * Converts common truthy/falsy spreadsheet values (yes/no, active/inactive, 1/0...) to a boolean.
     */
    protected function castBoolean(mixed $value): ?bool
    {
        if (is_bool($value) || is_null($value)) {
            return $value;
        }

        $value = strtolower(trim((string)$value));

        return match (true) {
            in_array($value, ['1', 'true', 'yes', 'y', 'on', 'active', 'enabled', 'published'], true) => true,
            in_array($value, ['0', 'false', 'no', 'n', 'off', 'inactive', 'disabled', 'unpublished', 'draft', '-1'], true) => false,
            default => null,
        };
    }

    public function getEncodingOptions(): array
    {
        $options = [
            'utf-8',
            'us-ascii',
            'iso-8859-1',
            'iso-8859-2',
            'iso-8859-3',
            'iso-8859-4',
            'iso-8859-5',
            'iso-8859-6',
            'iso-8859-7',
            'iso-8859-8',
            'iso-8859-0',
            'iso-8859-10',
            'iso-8859-11',
            'iso-8859-13',
            'iso-8859-14',
            'iso-8859-15',
            'Windows-1251',
            'Windows-1252',
        ];

        $translated = array_map(fn(string $option): string => lang('igniterlabs.importexport::default.encodings.'.str_slug($option, '_')), $options);

        return array_combine($options, $translated);
    }

    //
    // Result logging
    //
    public function getResultStats(): array
    {
        return $this->resultStats;
    }

    protected function logUpdated(): void
    {
        $this->resultStats['updated']++;
    }

    protected function logCreated(): void
    {
        $this->resultStats['created']++;
    }

    protected function logError($rowIndex, $message): void
    {
        $this->resultStats['errorCount']++;
        $this->resultStats['errors'][$rowIndex] = $message;
    }
}
