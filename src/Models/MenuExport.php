<?php

declare(strict_types=1);

namespace IgniterLabs\ImportExport\Models;

use Igniter\Cart\Models\Category;
use Igniter\Flame\Database\Model;
use Illuminate\Database\Eloquent\Attributes\Appends;
use Illuminate\Database\Eloquent\Attributes\Table;
use Override;

/**
 * MenuExport Model Class
 *
 * @property int $menu_id
 * @property string $menu_name
 * @property string $menu_description
 * @property string $menu_price
 * @property int $minimum_qty
 * @property bool $menu_status
 * @property int $menu_priority
 * @property string|null $created_at
 * @property string|null $updated_at
 * @property-read mixed $menu_categories
 * @mixin Model
 */
#[Appends([
    'categories',
])]
#[Table(name: 'menus', key: 'menu_id')]
class MenuExport extends ExportModel
{
    public $relation = [
        'belongsToMany' => [
            'menu_categories' => [Category::class, 'table' => 'menu_categories', 'foreignKey' => 'menu_id'],
        ],
    ];

    #[Override]
    public function exportData(array $columns, array $options = []): array
    {
        $query = self::query()->with([
            'menu_categories',
        ]);

        if ($offset = array_get($options, 'offset')) {
            $query->offset($offset);
        }

        if ($limit = array_get($options, 'limit')) {
            $query->limit($limit);
        }

        return $query->get()->toArray();
    }

    public function getCategoriesAttribute(): string
    {
        return $this->encodeArrayValue($this->menu_categories?->pluck('name')->all() ?? []);
    }
}
