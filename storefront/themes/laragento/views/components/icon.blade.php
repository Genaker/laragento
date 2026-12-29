@props(['name'])
<svg viewBox="0 0 24 24" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" {{ $attributes->merge(['class' => 'icon']) }}>{!! [
    'search' => '<circle cx="11" cy="11" r="7"/><path d="m20 20-4-4"/>',
    'user' => '<circle cx="12" cy="8" r="4"/><path d="M4 21c.8-4 4-6 8-6s7.200 2 8 6"/>',
    'bag' => '<path d="M5 8h14l1 13H4L5 8Z"/><path d="M8.500 10.500V7a3.500 3.500 0 0 1 7 0v3.500"/>',
    'menu' => '<path d="M4 7h16M4 12h16M4 17h16"/>',
    'close' => '<path d="m6 6 12 12M18 6 6 18"/>',
    'filter' => '<path d="M4 7h16M7 12h10M10 17h4"/>',
    'left' => '<path d="m14.500 5-7 7 7 7"/>',
    'right' => '<path d="m9.500 5 7 7-7 7"/>',
    'heart' => '<path d="M12 20S4 15 4 9a4.300 4.300 0 0 1 8-2 4.300 4.300 0 0 1 8 2c0 6-8 11-8 11Z"/>',
    'compare' => '<path d="M12 4v16M8 20h8M5 7h14M5 7l-3 7a3.200 3.200 0 0 0 6 0L5 7ZM19 7l-3 7a3.200 3.200 0 0 0 6 0l-3-7Z"/>',
    'truck' => '<path d="M2 6h12v11H2zM14 10h4.500L22 13.500V17h-8"/><circle cx="7" cy="18" r="2"/><circle cx="17.500" cy="18" r="2"/>',
][$name] !!}</svg>
