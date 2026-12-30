{{-- in the slot checkout.delivery: the city and the branch, when Nova Poshta is the chosen delivery. The store asks the API of Nova Poshta --}}
@if (! $cart->is_virtual)<section class="mt-4 space-y-3 rounded-2xl border border-line p-4" style="display: none"
    x-data="{
        code: @js(Laragento\NovaPoshta\NovaPoshta::CODE), isOn: false, city: '', cityRef: '', cities: [], text: '', branch: '', branches: [], problem: '',
        look() { this.isOn = this.$root.closest('form').querySelector('input[name=method]:checked')?.value === this.code },
        async ask(url, query) {
            this.problem = '';
            const answer = await fetch(url + '?' + new URLSearchParams(query), { headers: { Accept: 'application/json' } });
            const data = await answer.json();
            if (! answer.ok) { this.problem = data.message || ''; return [] }
            return data;
        },
        async findCities() { this.cityRef = ''; this.branch = ''; this.branches = []; this.cities = this.city.trim().length < 2 ? [] : await this.ask(@js(route('nova-poshta.cities')), { q: this.city }) },
        async choose(one) { this.city = one.name; this.cityRef = one.ref; this.cities = []; this.text = ''; await this.findBranches() },
        async findBranches() { this.branch = ''; this.branches = await this.ask(@js(route('nova-poshta.branches')), { city: this.cityRef, q: this.text }) },
    }"
    x-init="look()" x-on:change.window="$nextTick(() => look())" x-on:click.window="$nextTick(() => look())" x-show="isOn">
    <h3 class="font-semibold">{{ __('Nova Poshta') }}</h3>
    <label class="block">{{ __('City or village') }}<input class="field" x-model="city" x-on:input.debounce.400ms="findCities()" autocomplete="off" placeholder="{{ __('Start to write the name') }}"></label>
    <ul class="max-h-56 overflow-y-auto rounded-xl border border-line" x-show="cities.length"><template x-for="one in cities" :key="one.ref"><li><button type="button" class="block w-full px-3 py-2 text-left hover:bg-line" x-on:click.stop="choose(one)" x-text="one.name"></button></li></template></ul>
    <div class="space-y-3" x-show="cityRef">
        <label class="block">{{ __('Number or street of the branch') }}<input class="field" x-model="text" x-on:input.debounce.400ms="findBranches()" autocomplete="off"></label>
        <label class="block">{{ __('Branch or parcel locker') }}<select class="field" name="{{ Laragento\NovaPoshta\NovaPoshta::FIELD }}" x-model="branch" :disabled="! isOn"><option value="">{{ __('Choose') }}</option><template x-for="one in branches" :key="one.ref"><option :value="one.ref" x-text="one.name"></option></template></select></label>
        <p class="text-sm text-muted" x-show="! branches.length && ! problem">{{ __('Nothing is found') }}</p>
    </div>
    <p class="text-sm text-accent" x-show="problem" x-text="problem"></p>
</section>@endif
