<?php

declare(strict_types=1);

namespace IgniterLabs\ImportExport\Models;

use Closure;
use Generator;
use Igniter\Flame\Database\Model;
use Igniter\System\Models\Country;
use Illuminate\Database\Eloquent\Builder;
use League\Csv\Writer as CsvWriter;
use SplTempFileObject;

/**
 * Export Model
 */
abstract class ExportModel extends Model
{
    /**
     * Called when data is being exported.
     * The return value should be an array in the format of:
     *
     *   [
     *       'db_column_name1' => 'Column label',
     *       'db_column_name2' => 'Another label',
     *   ],
     *   [...]
     */
    abstract public function exportData(array $columns, array $options = []): array;

    /**
     * The rows to export, one at a time. Override it to read the records in chunks, so a large
     * export does not hold every row in memory; by default it gives the rows of exportData().
     */
    public function exportRows(array $columns, array $options = []): iterable
    {
        yield from $this->exportData($columns, $options);
    }

    /**
     * Export data based on column names and labels.
     * The $columns array should be in the format of:
     */
    public function export($columns, $options): CsvWriter
    {
        $data = $this->exportRows(array_keys($columns), $options);

        return $this->processExportData($columns, $data, $options);
    }

    /**
     * Writes the export to a CSV file row by row. A long-running worker keeps the peak memory
     * of every request it serves, so a large export must not be built in memory first.
     */
    public function exportToFile(array $columns, array $options, string $path): void
    {
        $data = $this->exportRows(array_keys($columns), $options);

        // The writer adds its byte order mark only when it outputs the whole document, so write
        // it first: spreadsheet apps need it to read the file as UTF-8.
        file_put_contents($path, CsvWriter::BOM_UTF8);

        $this->prepareCsvWriter($options, $this->exportExtendColumns($columns), $data, CsvWriter::createFromPath($path, 'a'));
    }

    /**
     * Converts a data collection to a CSV file.
     */
    protected function processExportData($columns, $results, $options): CsvWriter
    {
        $columns = $this->exportExtendColumns($columns);

        return $this->prepareCsvWriter($options, $columns, $results);
    }

    /**
     * Reads the query's records a chunk at a time, keeping its offset and limit options, and
     * gives each one mapped to an export row.
     */
    protected function chunkedRows(Builder $query, array $options, Closure $map, int $chunkSize = 500): Generator
    {
        $offset = (int)array_get($options, 'offset', 0);
        $remaining = array_get($options, 'limit') ? (int)array_get($options, 'limit') : null;

        while ($remaining === null || $remaining > 0) {
            $take = $remaining === null ? $chunkSize : min($chunkSize, $remaining);
            $records = (clone $query)->offset($offset)->limit($take)->get();

            foreach ($records as $record) {
                yield $map($record);
            }

            if ($records->count() < $take) {
                break;
            }

            $offset += $take;
            if ($remaining !== null) {
                $remaining -= $take;
            }
        }
    }

    /**
     * Used to override column definitions at export time.
     * @return array
     */
    protected function exportExtendColumns($columns)
    {
        return $columns;
    }

    protected function prepareCsvWriter($options, $columns, $results, ?CsvWriter $csvWriter = null): CsvWriter
    {
        $options = array_merge([
            'delimiter' => null,
            'enclosure' => null,
            'escape' => null,
        ], $options);

        $csvWriter ??= CsvWriter::createFromFileObject(new SplTempFileObject);

        $csvWriter->setOutputBOM(CsvWriter::BOM_UTF8);

        if (!is_null($options['delimiter'])) {
            $csvWriter->setDelimiter($options['delimiter']);
        }

        if (!is_null($options['enclosure'])) {
            $csvWriter->setEnclosure($options['enclosure']);
        }

        if (!is_null($options['escape'])) {
            $csvWriter->setEscape($options['escape']);
        }

        // Insert headers
        $csvWriter->insertOne($columns);

        // Insert records
        foreach ($results as $result) {
            $csvWriter->insertOne($this->processExportRow($columns, $result));
        }

        return $csvWriter;
    }

    protected function processExportRow($columns, $record): array
    {
        $results = [];
        foreach ($columns as $column => $label) {
            $results[] = array_get($record, $column);
        }

        return $results;
    }

    protected ?array $countryCodes = null;

    /**
     * Returns the two-letter ISO code for a country ID.
     */
    protected function countryCode(mixed $countryId): ?string
    {
        $this->countryCodes ??= Country::query()->pluck('iso_code_2', 'country_id')->all();

        return $this->countryCodes[$countryId] ?? null;
    }

    /**
     * Implodes a single dimension array using pipes (|)
     * Multi dimensional arrays are not allowed.
     */
    protected function encodeArrayValue($data, string $delimiter = '|'): string
    {
        $newData = [];
        foreach ($data as $value) {
            $newData[] = is_array($value) ? 'Array' : str_replace($delimiter, '\\'.$delimiter, $value);
        }

        return implode($delimiter, $newData);
    }
}
