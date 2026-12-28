@props(['swatch', 'label'])
@php($isText = ! in_array($swatch['type'] ?? 'text', ['color', 'image'], true))
<span {{ $attributes->class(['swatch', 'is-text' => $isText]) }} title="{{ $label }}" @style(['background:'.(($swatch['type'] ?? '') === 'color' ? $swatch['value'] : "center/cover url('".App\Shop::picture($swatch['value'] ?? '')."')") => ! $isText])>{{ $isText ? ($swatch['value'] ?? $label) : '' }}<span class="sr-only">{{ $label }}</span></span>
