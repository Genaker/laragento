<?php

namespace Laragento\Blog\Admin;

use App\Admin\Grid;
use Illuminate\Database\Query\Builder;

class CategoryGrid extends Grid
{
    protected string $key = 'id';

    public function title(): string
    {
        return __('Blog categories');
    }

    public function resource(): string
    {
        return 'Magento_Cms::page';
    }

    protected function describe(): array
    {
        return [
            'name' => __('Name'),
            'url_key' => __('URL key'),
            'is_active' => ['label' => __('Status'), 'element' => 'select', 'options' => [1 => __('Enabled'), 0 => __('Disabled')], 'tones' => [1 => 'good', 0 => 'gray']],
            'position' => ['label' => __('Position'), 'type' => 'number'],
            'posts' => ['label' => __('Posts'), 'type' => 'number'],
        ];
    }

    protected function query(): Builder
    {
        $true = $this->db()->getDriverName() === 'pgsql' ? 'true' : '1';

        return $this->db()->query()->fromSub($this->db()->table('laragento_blog_category as c')->select(['c.id', 'c.name', 'c.url_key', 'c.position'])
            ->selectRaw("case when c.is_active = {$true} then 1 else 0 end as is_active, (select count(*) from laragento_blog_post_category l where l.category_id = c.id) as posts"), 'categories');
    }

    public function find(int $id): ?array
    {
        $category = $this->db()->table('laragento_blog_category')->find($id);

        return $category ? ['title' => $category->name, 'category' => $category] : null;
    }
}
