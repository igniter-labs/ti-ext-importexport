<?php

declare(strict_types=1);

namespace IgniterLabs\ImportExport\Tests\Fixtures;

use IgniterLabs\ImportExport\Models\MenuImport;
use Override;

/**
 * Takes just over a second for each chunk of rows.
 */
class SlowMenuImport extends MenuImport
{
    /** @var array<int, array{int, int}> First and last row of each chunk. */
    public static array $chunks = [];

    #[Override]
    public function importData(array $results): void
    {
        self::$chunks[] = [array_key_first($results), array_key_last($results)];

        parent::importData($results);

        usleep(1_050_000);
    }
}
