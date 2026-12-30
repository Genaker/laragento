<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\File;
use Tests\TestCase;

class ShoppingListsTranslationsTest extends TestCase
{
    public function test_every_text_of_the_module_has_a_translation(): void
    {
        $module = dirname(__DIR__);
        $read = fn (string $file) => json_decode(file_get_contents($file), true, flags: JSON_THROW_ON_ERROR);
        // the module has its own texts, and uses the ones of the store
        $known = $read("{$module}/lang/uk.json") + $read(lang_path('uk.json'));
        foreach ([...File::allFiles("{$module}/src"), ...File::allFiles("{$module}/views")] as $file) {
            preg_match_all('/(?:__|trans_choice)\(\s*(?:\'([^\']+)\'|"([^"]+)")/', $file->getContents(), $found, PREG_SET_ORDER);
            foreach ($found as $one) {
                $this->assertArrayHasKey($one[2] ?? $one[1], $known, $file->getFilename());
            }
        }
    }
}
