@props(['percent'])
<span class="relative inline-block whitespace-nowrap leading-none text-line" role="img" aria-label="{{ round($percent / 20, 1) }} / 5">★★★★★<span class="absolute left-0 top-0 overflow-hidden text-ink" style="width:{{ (int) $percent }}%">★★★★★</span></span>
