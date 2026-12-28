<?php

namespace Laragento\Casts;

use Illuminate\Contracts\Database\Eloquent\CastsAttributes;

/**
 * Binary column as a string, the same on MySQL and PostgreSQL.
 *
 * PostgreSQL gives such a column as a stream, and a text written to it must not have backslashes, so it is written as hex.
 */
class Blob implements CastsAttributes
{
    public function get($model, string $key, $value, array $attributes)
    {
        if (is_resource($value)) {
            return stream_get_contents($value, -1, 0);
        }

        return $this->isPostgres($model) && is_string($value) && str_starts_with($value, '\x') ? hex2bin(substr($value, 2)) : $value;
    }

    public function set($model, string $key, $value, array $attributes)
    {
        return $value !== null && $this->isPostgres($model) ? '\x'.bin2hex((string) $value) : $value;
    }

    private function isPostgres($model): bool
    {
        return $model->getConnection()->getDriverName() === 'pgsql';
    }
}
