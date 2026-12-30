{{-- in the slot checkout.delivery: the branch of Nova Poshta, when it is the chosen delivery. Two fields with a list that is searched while the
     customer types: the city, which only narrows the search, and the branch. The store asks the API of Nova Poshta --}}
@if (! $cart->is_virtual)<section class="mt-4 space-y-3 rounded-2xl border border-line p-4" style="display: none"
    x-data="{
        code: @js(Laragento\NovaPoshta\NovaPoshta::CODE), isOn: false, problem: '',
        city: '', cityRef: '', cities: [], text: '', branch: '', branches: [], isOpen: false, isAsked: false,
        look() { this.isOn = this.$root.closest('form').querySelector('input[name=method]:checked')?.value === this.code },
        async ask(url, query) {
            this.problem = '';
            const answer = await fetch(url + '?' + new URLSearchParams(query), { headers: { Accept: 'application/json' } });
            const data = await answer.json();
            if (! answer.ok) { this.problem = data.message || ''; return [] }
            return data;
        },
        async findCities() { this.cityRef = ''; this.cities = this.city.trim().length < 2 ? [] : await this.ask(@js(route('nova-poshta.cities')), { q: this.city }); if (! this.branch) this.findBranches(false) },
        chooseCity(one) { this.city = one.name; this.cityRef = one.ref; this.cities = []; this.branch = ''; this.text = ''; this.findBranches(true); this.$nextTick(() => document.querySelector('[data-branch]')?.focus()) },
        async findBranches(open) {
            const text = this.branch ? '' : this.text.trim();
            this.isAsked = !! this.cityRef || text.length >= 2;
            this.branches = this.isAsked ? await this.ask(@js(route('nova-poshta.branches')), { city: this.cityRef, q: text }) : [];
            this.isOpen = open;
        },
        type() { this.branch = ''; this.findBranches(true) },
        choose(one) { this.branch = one.ref; this.text = (this.cityRef ? '' : one.city + ': ') + one.name; this.isOpen = false },
    }"
    x-init="look()" x-on:change.window="$nextTick(() => look())" x-on:click.window="$nextTick(() => look())" x-on:click.outside="isOpen = false; cities = []" x-show="isOn">
    <h3 class="font-semibold">{{ __('Nova Poshta') }}</h3>
    <div class="relative">
        <label class="block">{{ __('City or village') }} <span class="text-muted">({{ __('not needed, it narrows the search') }})</span>
            <input class="field" type="search" x-model="city" x-on:input.debounce.300ms="findCities()" autocomplete="off" placeholder="{{ __('Start to write the name') }}"></label>
        <ul class="absolute z-20 max-h-56 w-full overflow-y-auto rounded-xl border border-line bg-white shadow-lg" x-show="cities.length"><template x-for="one in cities" :key="one.ref"><li><button type="button" class="block w-full px-3 py-2 text-left hover:bg-line" x-on:click.stop="chooseCity(one)" x-text="one.name"></button></li></template></ul>
    </div>
    <div class="relative">
        <label class="block">{{ __('Branch or parcel locker') }}
            <input class="field" type="search" data-branch x-model="text" x-on:input.debounce.300ms="type()" x-on:focus="findBranches(true)" x-on:keydown.escape="isOpen = false" autocomplete="off" placeholder="{{ __('Number or street') }}"></label>
        <input type="hidden" name="{{ Laragento\NovaPoshta\NovaPoshta::FIELD }}" :value="branch" :disabled="! isOn">
        <ul class="absolute z-10 max-h-64 w-full overflow-y-auto rounded-xl border border-line bg-white shadow-lg" x-show="isOpen && branches.length"><template x-for="one in branches" :key="one.ref"><li><button type="button" class="block w-full px-3 py-2 text-left hover:bg-line" :class="one.ref === branch && 'font-semibold'" x-on:click.stop="choose(one)"><span class="text-muted" x-show="! cityRef" x-text="one.city + ': '"></span><span x-text="one.name"></span></button></li></template></ul>
        <p class="mt-1 text-sm text-muted" x-show="isOpen && isAsked && ! branches.length && ! problem">{{ __('Nothing is found') }}</p>
        <p class="mt-1 text-sm text-muted" x-show="! isAsked && ! branch">{{ __('Write the number or the street of the branch, or choose a city first') }}</p>
    </div>
    <p class="text-sm text-accent" x-show="problem" x-text="problem"></p>
</section>@endif
