@props(['address'])
<address class="not-italic">{{ $address['name'] ?? trim("{$address['firstname']} {$address['lastname']}") }}<br>{{ str_replace("\n", ', ', $address['street']) }}<br>{{ $address['city'] }}, {{ $address['region'] }} {{ $address['postcode'] }}<br>{{ $address['country'] ?? $address['country_id'] }}<br>{{ $address['phone'] ?? $address['telephone'] }}</address>
