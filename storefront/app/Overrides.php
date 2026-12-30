<?php

namespace App;

use Illuminate\Contracts\Foundation\Application;
use Laragento\Modules\Module;
use LogicException;
use Symfony\Component\Finder\Finder;

/**
 * Your classes instead of the ones of the store and of Laragento. Yours extends the original and has only what is different.
 *
 * - A file in overrides/ needs no configuration: overrides/Laragento/Modules/Prices.php has the class Overrides\Laragento\Modules\Prices.
 * - A class in any other place is named in config/overrides.php.
 */
class Overrides
{
    public const FOLDER = 'overrides';

    /** @return array<class-string, class-string> the original => yours; the configuration is more important than the folder */
    public function all(): array
    {
        return config('overrides', []) + $this->ofFolder();
    }

    public function bind(Application $app): void
    {
        foreach ($this->all() as $original => $own) {
            if (! class_exists($own) || ! is_subclass_of($own, $original)) {
                throw new LogicException("{$own} has to be a class that extends {$original}, look at overrides/ and config/overrides.php");
            }
            match (true) {
                is_subclass_of($original, Module::class) => $app->singleton($original, $own),
                // one for a request stays one for a request
                $app->isShared($original) => $app->scoped($original, $own),
                default => $app->bind($original, $own),
            };
        }
    }

    /** The class of the store by its short or full name: "Prices" is Laragento\Modules\Prices */
    public function find(string $name): ?string
    {
        $name = trim(str_replace('/', '\\', $name), '\\');
        foreach (['', 'Laragento\Modules\\', 'App\\', 'App\Http\Controllers\\', 'App\Pages\\', ...config('store.module_namespaces', [])] as $namespace) {
            if (class_exists($namespace.$name)) {
                return $namespace.$name;
            }
        }

        return null;
    }

    protected function ofFolder(): array
    {
        $found = [];
        if (is_dir($folder = base_path(self::FOLDER))) {
            foreach (Finder::create()->files()->in($folder)->name('*.php') as $file) {
                $original = str_replace('/', '\\', substr($file->getRelativePathname(), 0, -strlen('.php')));
                $found[$original] = "Overrides\\{$original}";
            }
        }

        return $found;
    }
}
