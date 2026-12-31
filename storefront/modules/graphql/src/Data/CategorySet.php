<?php

namespace Laragento\GraphQl\Data;

use Illuminate\Database\Eloquent\Model;
use Laragento\Models\CatalogCategoryEntity;

class CategorySet extends NodeSet
{
    private const COLUMNS = ['path', 'position', 'level', 'created_at', 'updated_at'];

    protected function model(): Model
    {
        return new CatalogCategoryEntity;
    }

    protected function node(int $id): Category
    {
        return new Category($id, $this);
    }

    protected function codesOf(string $field): array
    {
        if ($field === 'breadcrumbs') {
            return ['path'];
        }

        return in_array($field, self::COLUMNS, true) || isset(Attributes::make()->all('catalog_category')[$field]) ? [$field] : [];
    }
}
