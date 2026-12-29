@props(['id'])
{{-- a block from Content > Blocks: <x-block id="footer_links_block" />; nothing when it is off or there is no such block --}}
@inject('shop', 'App\Shop')
<x-content :parts="Laragento\Modules\Content::make()->block($id, $shop->store(), $shop->group()) ?? []" />
