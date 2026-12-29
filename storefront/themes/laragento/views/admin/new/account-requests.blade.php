<form method="post" action="{{ route('admin.requests.create') }}" class="mb-5 rounded-2xl bg-white p-5 md:p-6">@csrf<h2 class="mb-3 font-semibold">{{ __('New customer without a request') }}</h2>
    @include('b2b.customer-form')<button class="button">{{ __('Create') }}</button></form>
