<?php

namespace App;

use Illuminate\Contracts\Foundation\Application;
use LogicException;
use ReflectionClass;
use ReflectionMethod;

/**
 * Your classes instead of the ones of the store and of Laragento. Two ways:
 *
 * - config/overrides.php says which class is replaced with which one, and your class is where you want;
 * - a file in overrides/ replaces the class with the same name without any configuration: overrides/Laragento/Modules/Prices.php.
 */
class Overrides
{
    private const NAMESPACES = ['App\\', 'Laragento\\'];

    /** The folder. It is asked before Composer, which finds the original */
    public static function from(string $folder): void
    {
        if (! is_dir($folder)) {
            return;
        }
        spl_autoload_register(function (string $class) use ($folder): void {
            $file = $folder.'/'.str_replace('\\', '/', $class).'.php';
            if (array_filter(self::NAMESPACES, fn ($namespace) => str_starts_with($class, $namespace)) && is_file($file)) {
                require $file;
            }
        }, prepend: true);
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
                class_exists($original, false) && throw new LogicException("{$own} has to extend {$original}, look at config/overrides.php");
                class_alias($own, $original);
            } elseif (self::isStatic($original)) {
                throw new LogicException("{$own} cannot extend {$original}: its functions are static, and the store calls them by the name of the original. "
                    .'Copy the class instead, or listen to an event of Laragento\Events');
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
