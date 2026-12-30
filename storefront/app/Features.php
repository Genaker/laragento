<?php

namespace App;

/** What of STORE_ENTERPRISE is on, see config/enterprise.php. The one place that asks */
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
        return config('enterprise.on');
    }
}
