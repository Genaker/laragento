<?php

namespace App;

use Composer\Autoload\ClassLoader;
use Illuminate\Contracts\Foundation\Application;
use LogicException;
use ReflectionClass;
use ReflectionMethod;

/**
 * Your classes instead of the ones of the store and of Laragento. Two ways:
 *
 * - config/overrides.php says which class is replaced with which one, and your class is where you want;
 * - a file in overrides/ replaces the class with the same name without any configuration: overrides/Laragento/Modules/Prices.php.
 *
 * The agreement: the original has the same name with "Original" at the end, so your class can extend it and have only what is different:
 * class Prices extends \Laragento\Modules\PricesOriginal
 */
class Overrides
{
    private const NAMESPACES = ['App\\', 'Laragento\\'];

    private const ORIGINAL = 'Original';

    /**
     * The folder, and the names with "Original". Both are asked before Composer
     *
     * @param  string  $cache  where the originals with the other name are written
     */
    public static function from(string $folder, string $cache): void
    {
        spl_autoload_register(function (string $class) use ($folder, $cache): void {
            if (! array_filter(self::NAMESPACES, fn ($namespace) => str_starts_with($class, $namespace))) {
                return;
            }
            if (is_file($file = self::fileOf($class, $folder))) {
                require $file;
            } elseif (str_ends_with($class, self::ORIGINAL) && $path = self::pathOf(substr($class, 0, -strlen(self::ORIGINAL)))) {
                require self::original($class, $path, $cache);
            }
        }, prepend: true);
    }

    private static function fileOf(string $class, string $folder): string
    {
        return $folder.'/'.str_replace('\\', '/', $class).'.php';
    }

    /** Where Composer has the class */
    private static function pathOf(string $class): ?string
    {
        foreach (ClassLoader::getRegisteredLoaders() as $loader) {
            if ($path = $loader->findFile($class)) {
                return $path;
            }
        }

        return null;
    }

    /**
     * A copy of the original where only the name of the class is another one; the file of the original stays as it is.
     * The copy is a usual file, so an editor finds the class too. A new version of the original makes a new copy
     */
    private static function original(string $class, string $path, string $cache): string
    {
        $name = substr(class_basename($class), 0, -strlen(self::ORIGINAL));
        $code = preg_replace("/^(?:final )?((?:abstract |readonly )*class {$name})\\b/m", '$1'.self::ORIGINAL, file_get_contents($path), 1);
        $code = str_replace('__DIR__', var_export(dirname($path), true), $code);
        $copy = self::fileOf($class, $cache);
        if (! is_file($copy) || file_get_contents($copy) !== $code) {
            is_dir(dirname($copy)) || @mkdir(dirname($copy), 0755, true);
            // another request may write the same file now
            file_put_contents($part = $copy.'.'.getmypid(), $code);
            rename($part, $copy);
            function_exists('opcache_invalidate') && opcache_invalidate($copy, true);
        }

        return $copy;
    }

    /**
     * The configuration, for classes with static functions: from now on the name of the original means your class.
     * It has to be before the originals are used. Classes that extend the original are for bind()
     *
     * @param  array<class-string, string>  $overrides  the original => your class or the path of its file
     */
    public static function replace(array $overrides, string $root): void
    {
        foreach ($overrides as $original => $own) {
            if (str_ends_with($own, '.php')) {
                require_once str_starts_with($own, '/') ? $own : "{$root}/{$own}";
                class_exists($original, false) || throw new LogicException("The file {$own} has no class {$original}, look at config/overrides.php");
            } elseif (! class_exists($own)) {
                throw new LogicException("There is no class {$own}, look at config/overrides.php");
            } elseif (! is_subclass_of($own, $original)) {
                class_exists($original, false) && throw new LogicException("{$original} is used already, so {$own} has to extend it, look at config/overrides.php");
                class_alias($own, $original);
            } elseif (self::isStatic($original)) {
                throw new LogicException("{$own} cannot extend {$original}: its functions are static, and the store calls them by the name of the original. "
                    ."Extend {$original}Original, it is the same class");
            }
        }
    }

    /** The configuration, for all other classes: Laravel makes yours when the original is asked for */
    public static function bind(Application $app, array $overrides): void
    {
        foreach ($overrides as $original => $own) {
            if (is_subclass_of($own, $original)) {
                // one for a request stays one for a request
                $app->isShared($original) ? $app->scoped($original, $own) : $app->bind($original, $own);
            }
        }
    }

    private static function isStatic(string $class): bool
    {
        $functions = array_filter((new ReflectionClass($class))->getMethods(ReflectionMethod::IS_PUBLIC), fn ($one) => ! $one->isConstructor());

        return $functions && ! array_filter($functions, fn ($one) => ! $one->isStatic());
    }
}
