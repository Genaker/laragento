---
name: laragento-translation
description: Translate the Laragento Storefront into a language, such as German, Polish or Ukrainian, or move the translations of a Magento shop (language packs, i18n CSV files, inline translations of the admin panel) into the store. Use when somebody asks to add a language to the store, to translate it, to reuse the translations of Magento, or says that some words of the store are still in English.
---

# A language for the store

The store translates as Laravel does: `__('Add to Cart')` in a template is looked up in `lang/<two letters>.json`. It does not read the
translations of Magento at every request. A shop that has them already moves them over once, with a command, and only the rest is
translated by you.

The language of a page is the locale of the store view of Magento (Stores > Configuration > General > Locale): `de_DE` reads `lang/de.json`.

## 1. Take what Magento has

In the folder of the store:

```
php artisan laragento:translations:import de_DE                      # from MAGENTO_ROOT of .env
php artisan laragento:translations:import de_DE /var/www/magento     # the root of a Magento shop
php artisan laragento:translations:import de_DE vendor/some/language-de_de extra/de_DE.csv
```

It reads every `de_DE.csv` in the given folders (language packs in `app/i18n` and `vendor`, `i18n` of modules and themes) and the inline
translations of the admin panel (the table `translation`, only read), takes the texts that the store, its theme and its installed modules
use, and adds them to `lang/de.json`. `%1` of Magento becomes the `:name` of the text of the store. A later folder wins over an earlier
one, and the table wins over the files, as in Magento.

- What is in `lang/de.json` already stays. `--force` takes the translation of Magento instead.
- `--no-database` leaves the table out. `--to=some/file.json` writes another file.
- The shop has no language pack? Packs for Magento 2 are Composer packages or folders with one CSV; get one first, or go to step 2.

About a third of the texts of the store are texts of Magento too ("Add to Cart", "Shopping Cart", the fields of an address). The rest
are the store's own words.

## 2. Translate the rest

```
php artisan laragento:translations:import de_DE --missing
```

lists the texts without a translation. Add them to `lang/de.json` by hand, in the same file, keys in alphabetical order:

- Keep every `:name` as it is: `"Only :count left": "Nur noch :count übrig"`. Never translate the word after the colon.
- A text with `|` has forms for numbers: `":count Item|:count Items"`. Give the forms that the language needs, as Laravel's
  `trans_choice` wants them: two for German, three for Ukrainian or Polish (`":count товар|:count товари|:count товарів"`).
- Keep HTML tags and `%customer_name`-like variables of e-mail templates as they are.
- Use the words that the translations of Magento use for the same things (cart, checkout, wish list), so the store speaks one language.
  Read some rows of `lang/de.json` after step 1 before you start.
- Do not add texts that are not in the list, and do not change the English keys.

`lang/uk.json` is a full example. The names of products, categories, CMS pages and attributes are not here: they come from the store
view of Magento already.

## 3. Where a text can also be

| Where | For what |
|---|---|
| `lang/de.json` | The store and, when you want one file, everything else |
| `themes/<theme>/lang/de.json` | Words that only this theme says differently; they win |
| `modules/<module>/lang/de.json` | Words of a module, when the module is given to other shops |

One file in `lang/` is enough for a shop: the texts of modules are found there too.

## 4. Check

- `php artisan laragento:translations:import de_DE --missing` says "0 are left".
- `php -r 'json_decode(file_get_contents("lang/de.json"), flags: JSON_THROW_ON_ERROR);'` passes.
- Open a product, the cart and the checkout in the store view with this locale and read them.
- Run again after a module is installed or the store is updated: new texts are in the list of missing ones.
