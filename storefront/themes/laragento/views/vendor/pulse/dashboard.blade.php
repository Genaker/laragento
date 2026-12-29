{{-- without "Application Usage": it counts users of Laravel, and the store has the customers of Magento --}}
<x-pulse>
    <livewire:pulse.servers cols="full" />
    <livewire:pulse.slow-requests cols="6" />
    <livewire:pulse.slow-queries cols="6" />
    <livewire:pulse.exceptions cols="6" />
    <livewire:pulse.slow-outgoing-requests cols="6" />
    <livewire:pulse.cache cols="6" />
    <livewire:pulse.queues cols="6" />
</x-pulse>
