<?php

namespace App;

use Illuminate\Support\Facades\DB;
use Illuminate\Translation\FileLoader;
use Symfony\Component\Finder\Finder;

/**
 * The words of the store in another language from the translations that a shop on Magento already has: the CSV files of language packs,
 * modules and themes (i18n/de_DE.csv) and the inline translations of the admin panel (the table "translation", only read).
 * The store itself translates as Laravel does, from lang/de.json. The command laragento:translations:import uses this class.
 */
class Translations
{
    /** @return array<int, string> every text of the store, its themes and modules: the keys of all their lang/*.json files */
    public function texts(): array
    {
        // the modules add their folders when the translator is made
        /** @var FileLoader $loader */
        $loader = app('translator')->getLoader();
        $texts = [];
        foreach (array_filter([lang_path(), app(Theme::class)->path('lang'), ...$loader->jsonPaths()], 'is_dir') as $path) {
            foreach (glob("{$path}/*.json") as $file) {
                $texts += array_fill_keys(array_keys(json_decode(file_get_contents($file), true) ?: []), true);
            }
        }
        ksort($texts);

        return array_map('strval', array_keys($texts));
    }

    /**
     * @param  array<int, string>  $from  folders (the root of Magento, a language pack) and .csv files; a later one wins
     * @return array<string, string> text of Magento => its translation
     */
    public function ofMagento(string $locale, array $from, bool $withDatabase = true): array
    {
        $found = [];
        foreach ($from as $path) {
            $files = is_file($path) ? [$path] : array_keys(iterator_to_array(
                (new Finder)->files()->in($path)->name("{$locale}.csv")->exclude(['node_modules', 'generated', 'var', 'pub', 'dev'])->ignoreUnreadableDirs()->sortByName()
            ));
            foreach ($files as $file) {
                $found = $this->read($file) + $found;
            }
        }
        if ($withDatabase) {
            // what an admin has translated on the pages: the newest and the one of a store view win over the files, as in Magento
            $found = DB::table('translation')->where('locale', $locale)->whereNotNull('translate')->orderBy('store_id')->orderBy('key_id')
                ->pluck('translate', 'string')->all() + $found;
        }

        return $found;
    }

    /**
     * ":name" of Laravel is "%1" of Magento: "Hello, :name!" is found as "Hello, %1!"
     *
     * @param  array<int, string>  $texts
     * @param  array<string, string>  $magento
     * @return array<string, string> text of the store => translation, only what is found and is not the text itself
     */
    public function translate(array $texts, array $magento): array
    {
        $translated = [];
        foreach ($texts as $text) {
            $names = [];
            $key = preg_replace_callback('/:[A-Za-z_]+/', function (array $name) use (&$names) {
                $names[] = $name[0];

                return '%'.count($names);
            }, $text);
            $translation = $magento[$text] ?? $magento[$key] ?? null;
            if ($translation === null || $translation === '') {
                continue;
            }
            // the longest number first: %10 is not %1 and a zero
            foreach (array_reverse($names, true) as $i => $name) {
                $translation = str_replace('%'.($i + 1), $name, $translation);
            }
            if ($translation !== $text) {
                $translated[$text] = $translation;
            }
        }

        return $translated;
    }

    /**
     * Adds the translations to a lang file and keeps what is there, unless $isForced
     *
     * @return int how many texts are new or changed in the file
     */
    public function write(string $file, array $translated, bool $isForced = false): int
    {
        $old = is_file($file) ? (json_decode(file_get_contents($file), true) ?: []) : [];
        $new = $isForced ? $translated + $old : $old + $translated;
        ksort($new);
        if ($new !== $old || ! is_file($file)) {
            is_dir(dirname($file)) || mkdir(dirname($file), 0755, true);
            file_put_contents($file, json_encode($new, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)."\n");
        }

        return count(array_diff_assoc($new, $old));
    }

    /** @return array<string, string> one CSV of Magento: "text","translation"[,"module","Magento_Checkout"] */
    protected function read(string $file): array
    {
        $rows = [];
        $handle = fopen($file, 'r');
        while (($row = fgetcsv($handle, null, ',', '"', '"')) !== false) {
            if (isset($row[0], $row[1])) {
                $rows[(string) $row[0]] = (string) $row[1];
            }
        }
        fclose($handle);

        return $rows;
    }
}
