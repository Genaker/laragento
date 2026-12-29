<?php

namespace App;

use Composer\Autoload\ClassLoader;

/**
 * A file in overrides/ is used instead of the class with the same name: overrides/Laragento/Modules/Prices.php is
 * Laragento\Modules\Prices. It can extend the original, which then has the name PricesOriginal:
 *
 * class Prices extends PricesOriginal { ... only the functions that are different ... }
 *
 * Classes with static functions cannot be replaced in Laravel's container, and this is for them; for others see AppServiceProvider.
 */
class Overrides
{
    private const NAMESPACES = ['App\\', 'Laragento\\'];

    private const ORIGINAL = 'Original';

    private function __construct(private string $folder, private string $cache) {}

    /** @param  string  $cache  a folder for the originals with the other name */
    public static function from(string $folder, string $cache): void
    {
        if (is_dir($folder)) {
            // asked before Composer, which finds the original
            spl_autoload_register((new self($folder, $cache))->load(...), prepend: true);
        }
    }

    private function load(string $class): void
    {
        if (! array_filter(self::NAMESPACES, fn ($namespace) => str_starts_with($class, $namespace))) {
            return;
        }
        if (is_file($file = $this->file($class))) {
            require $file;
        } elseif (str_ends_with($class, self::ORIGINAL) && is_file($this->file($name = substr($class, 0, -strlen(self::ORIGINAL))))) {
            require $this->original($name);
        }
    }

    private function file(string $class): string
    {
        return $this->folder.'/'.str_replace('\\', '/', $class).'.php';
    }

    /** A copy of the original, where only the name of the class is another one. A new version of the original makes a new copy */
    private function original(string $class): string
    {
        $path = array_first(array_filter(array_map(fn ($loader) => $loader->findFile($class), ClassLoader::getRegisteredLoaders())))
            ?? throw new \LogicException("There is no original of {$class}, look at the name of the file in overrides/");
        $code = file_get_contents($path);
        $name = substr(strrchr($class, '\\'), 1);
        $copy = "{$this->cache}/{$name}-".md5($path.$code).'.php';
        if (! is_file($copy)) {
            $code = preg_replace("/^(?:final )?((?:abstract |readonly )*class {$name})\\b/m", '$1'.self::ORIGINAL, $code, 1);
            $code = str_replace('__DIR__', var_export(dirname($path), true), $code);
            // another request may write the same file now
            file_put_contents($part = $copy.'.'.getmypid(), $code);
            rename($part, $copy);
        }

        return $copy;
    }
}
