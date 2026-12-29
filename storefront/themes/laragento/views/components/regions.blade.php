@props(['countries'])
{{-- code of a country => [[ID, name], ...] for store.js: a browser does not keep the order of an object with numbers --}}
@php
    $regions = array_map(
        fn ($country) => array_map(null, array_map('strval', array_keys($country['regions'])), array_values($country['regions'])),
        array_filter($countries, fn ($country) => $country['regions'] !== [])
    );
@endphp
<script type="application/json" id="regions">@json($regions)</script>
