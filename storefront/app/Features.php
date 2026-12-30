<?php

namespace App;

/** What of STORE_ENTERPRISE is on, see config/enterprise.php. The one place that asks. A module adds its features and groups to that config */
class Features
{
    /** @var array{array, string[]}|null the config and what is on by it: a page asks many times */
    protected ?array $known = null;

    /** Is one of them on? */
    public function isOn(string ...$features): bool
    {
        return (bool) array_intersect($features, $this->all());
    }

    /** @return string[] */
    public function all(): array
    {
        $config = config('enterprise');
        if ($this->known === null || $this->known[0] !== $config) {
            $asked = array_merge([], ...array_map(fn ($name) => $config['groups'][$name] ?? [$name], $config['on']));
            $this->known = [$config, array_values(array_intersect($config['features'], $asked))];
        }

        return $this->known[1];
    }
}
