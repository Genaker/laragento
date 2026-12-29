@props(['tone' => 'gray'])
{{-- A status: wait (yellow), work (blue), good (green), bad (red), stop (orange) or gray; the colors are in public/admin-files/admin.css --}}
<span class="status status-{{ $tone }}">{{ $slot }}</span>
