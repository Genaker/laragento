<?php

namespace Laragento\Payments;

/** A way to pay with its settings in your configuration, not in Magento: a Gateway sends the customer to a provider, a Manual one is paid later */
abstract class Method
{
    /** @param array $settings the keys, "title" and "text" for the customer, "currencies" when only some are taken, "test" */
    final public function __construct(protected array $settings = []) {}

    /** The code of the method in an order of Magento: letters, digits and "_", up to 32 */
    abstract public function code(): string;

    /** The keys that must be in the settings */
    protected function needs(): array
    {
        return [];
    }

    public function title(): string
    {
        return (string) $this->setting('title', ucfirst($this->code()));
    }

    /** A line under the method at the checkout */
    public function text(): string
    {
        return (string) $this->setting('text', '');
    }

    public function supports(string $currency): bool
    {
        $only = $this->setting('currencies', []);

        return ! $only || in_array($currency, $only, true);
    }

    final public function isReady(): bool
    {
        return ! array_filter($this->needs(), fn ($name) => (string) $this->setting($name, '') === '');
    }

    protected function setting(string $name, mixed $default = null): mixed
    {
        return $this->settings[$name] ?? $default;
    }

    protected function isTest(): bool
    {
        return (bool) $this->setting('test', false);
    }
}
