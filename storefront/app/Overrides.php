<?php

namespace App;

/**
 * A file in overrides/ is used instead of the class with the same name: overrides/Laragento/Modules/Prices.php is
 * Laragento\Modules\Prices. Classes with static functions cannot be replaced in Laravel's container, and this is for them;
 * for all others see AppServiceProvider.
 */
class Overrides
{
    private const NAMESPACES = ['App\\', 'Laragento\\'];

    public static function from(string $folder): void
    {
        if (! is_dir($folder)) {
            return;
        }
        // asked before Composer, which finds the original
        spl_autoload_register(function (string $class) use ($folder): void {
            $file = $folder.'/'.str_replace('\\', '/', $class).'.php';
            if (array_filter(self::NAMESPACES, fn ($namespace) => str_starts_with($class, $namespace)) && is_file($file)) {
                require $file;
            }
        }, prepend: true);
    }
}
