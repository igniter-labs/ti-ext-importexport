<?php

declare(strict_types=1);

namespace IgniterLabs\ImportExport\Tests\Models;

use IgniterLabs\ImportExport\Models\ExportModel;

it('exports the rows of exportData when an export does not read its records in chunks', function(): void {
    $export = new class extends ExportModel
    {
        public function exportData(array $columns, array $options = []): array
        {
            return [
                ['name' => 'First', 'code' => $options['code'], 'hidden' => 'x'],
                ['name' => 'Second', 'code' => implode('+', $columns), 'hidden' => 'x'],
            ];
        }
    };

    $csv = $export->export(['name' => 'Name', 'code' => 'Code'], ['code' => 'A1']);

    expect($csv->toString())->toEndWith("Name,Code\nFirst,A1\nSecond,name+code\n");
});
