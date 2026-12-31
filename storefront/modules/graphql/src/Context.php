<?php

namespace Laragento\GraphQl;

use Illuminate\Http\Request;
use Laragento\GraphQl\Data\CategorySet;
use Laragento\GraphQl\Data\ProductSet;
use Laragento\Models\CustomerEntity;
use Laragento\Modules\Currencies;
use Laragento\Modules\Settings;
use Laragento\Modules\Stores;
use Laragento\Modules\Tokens;

/** Who asks: the store view, the customer with the group, and the currency. And what is read already for this question */
class Context
{
    /** @var array<string, ProductSet|CategorySet> */
    private array $sets = [];

    private ?float $rate = null;

    private ?string $base = null;

    private ?Html $html = null;

    public function __construct(public readonly array $view, public readonly ?CustomerEntity $customer, public readonly string $currency) {}

    /** The headers of Magento: Store, Content-Currency and Authorization */
    public static function of(Request $request): self
    {
        $code = (string) $request->header('Store');
        $view = $code === '' || $code === 'default' && ! isset(Stores::make()->views()[$code]) ? Stores::make()->first(config('store.website'))
            : Stores::make()->views()[$code] ?? throw new GraphQlException('Requested store is not found');
        $currency = strtoupper(trim((string) $request->header('Content-Currency'))) ?: $view['currency'];
        if ($currency !== $view['currency'] && ! isset(Currencies::make()->allowed($view['id'])[$currency])) {
            throw new GraphQlException('Please correct the target currency');
        }
        $token = $request->bearerToken();
        $customer = $token ? Tokens::make()->customer($token) : null;
        if ($token && ! $customer) {
            // wrong or too old: silence would show the prices and the cart of a guest. Magento refuses the whole question too
            throw new GraphQlException("The current customer isn't authorized.", GraphQlException::NOT_LOGGED_IN);
        }

        return new self($view, $customer, $currency);
    }

    public function store(): int
    {
        return $this->view['id'];
    }

    public function group(): int
    {
        return (int) ($this->customer->group_id ?? 0);
    }

    public function customer(): CustomerEntity
    {
        return $this->customer ?? throw new GraphQlException("The current customer isn't authorized.", GraphQlException::NOT_ALLOWED);
    }

    /** @return array{value: ?float, currency: string} a price of the catalog in the currency of the visitor */
    public function money(?float $price): array
    {
        return ['value' => $price === null ? null : $this->convert($price), 'currency' => $this->currency];
    }

    /** A text of the admin panel, with its widgets and whole addresses */
    public function html(?string $text): string
    {
        return ($this->html ??= new Html($this))->of($text);
    }

    /** The whole address of a page of the shop */
    public function address(string $path): string
    {
        $this->base ??= rtrim(str_replace('{{secure_base_url}}', $this->setting('web/secure/base_url'), $this->setting(
            Settings::make()->isOn('web/secure/use_in_frontend', $this->store()) ? 'web/secure/base_link_url' : 'web/unsecure/base_url')), '/');

        return "{$this->base}/{$path}";
    }

    private function setting(string $path): string
    {
        return (string) Settings::make()->get($path, '', $this->store());
    }

    public function convert(float $price): float
    {
        $this->rate ??= Currencies::make()->rate($this->currency, $this->store());

        return round($price * $this->rate, 2);
    }

    /**
     * Products of the same place in the question are read together, whatever they are in: the related products of twenty products are one set
     *
     * @param  string[]  $fields  what is asked about them
     */
    public function products(array $path, array $fields): ProductSet
    {
        $set = $this->sets['product '.$this->place($path)] ??= new ProductSet($this);
        $set->want($fields);

        return $set;
    }

    /** @param string[] $fields */
    public function categories(array $path, array $fields): CategorySet
    {
        $set = $this->sets['category '.$this->place($path)] ??= new CategorySet($this);
        $set->want($fields);

        return $set;
    }

    private function place(array $path): string
    {
        return implode('.', array_filter($path, 'is_string'));
    }
}
