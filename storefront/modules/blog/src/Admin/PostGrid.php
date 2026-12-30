<?php

namespace Laragento\Blog\Admin;

use App\Admin\Grid;
use Illuminate\Database\Query\Builder;
use Laragento\Blog\Checklist;

class PostGrid extends Grid
{
    protected string $key = 'id';

    public function title(): string
    {
        return __('Blog posts');
    }

    /** Whoever may edit the pages of Magento */
    public function resource(): string
    {
        return 'Magento_Cms::page';
    }

    protected function describe(): array
    {
        return [
            'title' => __('Title'),
            'url_key' => __('URL key'),
            'is_active' => ['label' => __('Status'), 'element' => 'select', 'options' => [1 => __('Enabled'), 0 => __('Disabled')], 'tones' => [1 => 'good', 0 => 'gray']],
            'store_id' => ['label' => __('Store View'), 'element' => 'select', 'options' => [0 => __('All Store Views')] + $this->stores()],
            'author' => __('Author'),
            'published_at' => ['label' => __('Published'), 'type' => 'datetime'],
        ];
    }

    protected function query(): Builder
    {
        $true = $this->db()->getDriverName() === 'pgsql' ? 'true' : '1';

        return $this->db()->query()->fromSub($this->db()->table('laragento_blog_post')->select(['id', 'title', 'url_key', 'store_id', 'author', 'published_at'])
            ->selectRaw("case when is_active = {$true} then 1 else 0 end as is_active"), 'posts');
    }

    public function find(int $id): ?array
    {
        $post = $this->db()->table('laragento_blog_post')->find($id);
        $of = fn (string $what) => $this->db()->table("laragento_blog_post_{$what}")->where('post_id', $id)->pluck("{$what}_id")->all();

        return $post ? [
            'title' => $post->title, 'post' => $post, 'checks' => app(Checklist::class)->of($post, count($of('category')), count($of('product'))), 'stores' => [0 => __('All Store Views')] + $this->stores(), 'chosen' => $of('category'),
            'categories' => $this->db()->table('laragento_blog_category')->orderBy('position')->orderBy('name')->pluck('name', 'id')->all(),
            'tags' => $this->db()->table('laragento_blog_tag')->whereIn('id', $of('tag'))->orderBy('name')->pluck('name')->implode(', '),
            'skus' => $this->db()->table('catalog_product_entity')->whereIn('entity_id', $of('product'))->orderBy('sku')->pluck('sku')->implode(', '),
        ] : null;
    }
}
