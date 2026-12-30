<?php

namespace Tests\Feature;

use App\Translations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

/** laragento:translations:import: the words of the store from the translations of Magento */
class TranslationsImportTest extends TestCase
{
    private string $folder;

    protected function setUp(): void
    {
        parent::setUp();
        $this->folder = sys_get_temp_dir().'/laragento-translations-'.getmypid();
        File::ensureDirectoryExists("{$this->folder}/pack/i18n");
        File::ensureDirectoryExists("{$this->folder}/module/i18n");
        // a text with a comma, a placeholder, a text that is not of the store, a text that is the same, and another language
        File::put("{$this->folder}/pack/i18n/de_DE.csv", "\"Add to Cart\",\"In den Warenkorb\",module,Magento_Catalog\n\"Shopping Cart\",Warenkorb\n"
            ."\"You added %1 to your shopping cart.\",\"%1 ist jetzt im Warenkorb, gut.\"\n\"Not a text of the store\",Nichts\nEmail,Email\n");
        File::put("{$this->folder}/pack/i18n/fr_FR.csv", "\"Add to Cart\",\"Ajouter au panier\"\n");
        File::put("{$this->folder}/module/i18n/de_DE.csv", "\"Shopping Cart\",\"Einkaufswagen\"\n");
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->folder);
        parent::tearDown();
    }

    public function test_the_texts_of_the_store_are_taken_from_the_files_and_the_table_of_magento(): void
    {
        DB::table('translation')->where('locale', 'de_DE')->delete();
        DB::table('translation')->insert(['string' => 'Checkout', 'store_id' => 0, 'translate' => 'Zur Kasse', 'locale' => 'de_DE', 'crc_string' => crc32('Checkout')]);
        $file = "{$this->folder}/lang/de.json";
        $this->artisan('laragento:translations:import', ['locale' => 'de_DE', 'from' => ["{$this->folder}/pack", "{$this->folder}/module"], '--to' => $file])
            ->expectsOutputToContain('3 are written')->assertSuccessful();
        // the later folder wins, the placeholder of Magento is the one of the text of the store
        $this->assertSame(['Add to Cart' => 'In den Warenkorb', 'Checkout' => 'Zur Kasse', 'Shopping Cart' => 'Einkaufswagen'], json_decode(File::get($file), true));

        // what is translated stays, also by hand; --force takes the one of Magento
        File::put($file, json_encode(['Add to Cart' => 'Kaufen', 'My own' => 'Mein']));
        $this->artisan('laragento:translations:import', ['locale' => 'de_DE', 'from' => ["{$this->folder}/pack"], '--to' => $file, '--no-database' => true])->assertSuccessful();
        $this->assertSame(['Add to Cart' => 'Kaufen', 'My own' => 'Mein', 'Shopping Cart' => 'Warenkorb'], json_decode(File::get($file), true));
        $this->artisan('laragento:translations:import', ['locale' => 'de_DE', 'from' => ["{$this->folder}/pack/i18n/de_DE.csv"], '--to' => $file, '--force' => true, '--missing' => true])
            ->expectsOutputToContain('Email')->assertSuccessful();
        $this->assertSame('In den Warenkorb', json_decode(File::get($file), true)['Add to Cart']);

        $this->artisan('laragento:translations:import', ['locale' => 'de_DE', 'from' => ["{$this->folder}/nothing"], '--to' => $file])->assertFailed();
    }

    public function test_a_placeholder_of_magento_becomes_the_one_of_laravel(): void
    {
        $translations = app(Translations::class);
        $this->assertSame(
            ['Hello, :name! You have :count of :all' => ':count von :all, hallo :name', 'Only :left left' => 'Nur noch :left'],
            $translations->translate(['Hello, :name! You have :count of :all', 'Only :left left', 'Same', 'Unknown'],
                ['Hello, %1! You have %2 of %3' => '%2 von %3, hallo %1', 'Only %1 left' => 'Nur noch %1', 'Same' => 'Same'])
        );
        $this->assertContains('Add to Cart', $translations->texts());
        // the texts of the modules are there too
        $this->assertContains('Nova Poshta', $translations->texts());
    }
}
