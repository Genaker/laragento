{{-- in the slot cart.bottom --}}
<details class="mt-5 border-t border-line pt-4"><summary class="cursor-pointer link">{{ __('Ask for a better price') }}</summary>
    @if (app(App\Shop::class)->customer())<form method="post" action="{{ route('quotes.ask') }}" class="mt-3 space-y-3">@csrf<label class="block">{{ __('What price do you want, and for when?') }}<textarea class="field" name="message" rows="3" maxlength="5000">{{ old('message') }}</textarea></label><button class="button-2">{{ __('Send the request') }}</button></form>
    @else<p class="mt-3"><a class="link" href="{{ route('login') }}">{{ __('Sign In') }}</a></p>@endif</details>
