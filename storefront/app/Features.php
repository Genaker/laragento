<?php

namespace App;

/** What of STORE_ENTERPRISE is on, see config/enterprise.php. The one place that asks. A module adds its features and groups to that config */
class Features
{
    /** Is one of them on? */
    public function isOn(string ...$features): bool
    {
        return (bool) array_intersect($features, $this->all());
    }

    /** @return string[] */
    public function all(): array
    {
        $asked = array_merge([], ...array_map(fn ($name) => config('enterprise.groups')[$name] ?? [$name], config('enterprise.on')));

        return array_values(array_intersect(config('enterprise.features'), $asked));
    }
}
