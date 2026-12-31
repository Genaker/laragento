<?php

namespace Laragento\GraphQl;

use Laragento\Modules\Content;
use Laragento\Modules\Currencies;

/** The texts of the admin panel for who asks: widgets become HTML, and the links that begin with "/" get the address of the shop, as who asks can be at another one */
class Html
{
    public function __construct(private readonly Context $context) {}

    /** A text of the admin panel. Who asks can be at another address, so the links that begin with "/" get the one of the shop */
    public function of(?string $text): string
    {
        if (! str_contains((string) $text, '{{')) {
            return $this->withAddresses((string) $text);
        }
        $parts = Content::make()->parts($text, $this->context->store(), $this->context->group());

        return $this->withAddresses(implode('', array_map(fn ($part) => $part['type'] === 'products' ? $this->list($part) : $part['html'] ?? '', $parts)));
    }

    private function withAddresses(string $html): string
    {
        return preg_replace('~(\s(?:href|src|action)=["\'])/(?!/)~', '${1}'.addcslashes($this->context->address(''), '\\$'), $html) ?? $html;
    }

    /** The widget "Catalog Products List" with the classes of Magento */
    private function list(array $part): string
    {
        $items = array_map(fn ($card) => '<li class="product-item"><a class="product-item-link" href="'.e('/'.ltrim((string) $card['url'], '/')).'">'
            .($card['image'] ? '<img class="product-image-photo" loading="lazy" src="'.e($card['image']).'" alt="'.e($card['name']).'">' : '')
            .'<strong class="product-item-name">'.e($card['name']).'</strong></a> <span class="price">'.e(Currencies::make()->format($this->context->convert((float) $card['price']), $this->context->currency, $this->context->view['locale'])).'</span></li>', $part['items']);

        return '<div class="block widget block-products-list grid">'.($part['title'] === '' ? '' : '<div class="block-title"><strong>'.e($part['title']).'</strong></div>')
            .'<ol class="product-items widget-product-grid">'.implode('', $items).'</ol></div>';
    }
}
