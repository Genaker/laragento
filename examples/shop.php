<?php

/**
 * A small shop in one file, without a framework: categories with filters, a product, its colors and sizes.
 *
 * MAGENTO=/var/www/shop php -S localhost:8080 vendor/genaker/laragento/examples/shop.php
 *
 * It only shows how the data gets to a page. The page of a product loads its main part first and asks for the rest later.
 */

use Laragento\DB;
use Laragento\Modules\Categories;
use Laragento\Modules\ModuleException;
use Laragento\Modules\Products;
use Laragento\Modules\Urls;

$root = getenv('MAGENTO') ?: getcwd();
foreach ([__DIR__.'/../../../autoload.php', __DIR__.'/../vendor/autoload.php', $root.'/vendor/autoload.php'] as $autoload) {
    if (is_file($autoload)) {
        require_once $autoload;
        break;
    }
}
DB::connectMagento($root);

$e = fn ($text) => htmlspecialchars((string) $text, ENT_QUOTES);
$money = fn (?float $price) => $price === null ? '' : '$'.number_format($price, 2);
$path = rawurldecode((string) parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH));

// the parts that a page of a product asks for later
if (preg_match('~^/data/(\d+)/(configurations|swatches|gallery|related|attributes)$~', $path, $match)) {
    $isOpen = Products::make()->get((int) $match[1]) !== null;
    http_response_code($isOpen ? 200 : 404);
    header('Content-Type: application/json');
    echo json_encode($isOpen ? Products::{$match[2]}((int) $match[1]) : null);

    return;
}

$found = $path === '/' ? ['type' => 'home', 'id' => 0, 'redirect' => null] : Urls::make()->find($path);
if ($found && $found['redirect'] !== null) {
    $isOutside = preg_match('~^https?://~i', $found['redirect']);
    header('Location: '.($isOutside ? '' : '/').$found['redirect'], true, $found['code']);

    return;
}
$product = $found && $found['type'] === 'product' ? Products::make()->get($found['id']) : null;
$category = $found && $found['type'] === 'category' ? Categories::make()->get($found['id']) : null;
$list = null;
if ($category) {
    $filters = array_filter(array_diff_key($_GET, ['page' => 1, 'sort' => 1]));
    $sort = is_string($_GET['sort'] ?? null) ? $_GET['sort'] : 'position';
    try {
        $list = Categories::make()->products($category['id'], $filters, $sort, (int) ($_GET['page'] ?? 1));
    } catch (ModuleException $wrong) {
        $category = null; // a filter or an order that does not exist
    }
}
$isHere = $product || $category || ($found['type'] ?? '') === 'home';
http_response_code($isHere ? 200 : 404);
$title = $product['meta_title'] ?? $category['meta_title'] ?? ($isHere ? 'Shop' : 'Not found');

$card = function (array $item) use ($e, $money) { ?>
    <a class="card" href="/<?= $e($item['url']) ?>">
        <img src="<?= $e($item['image']) ?>" alt="" width="240" height="300" loading="lazy">
        <span><?= $e($item['name']) ?></span>
        <b><?= $e($money($item['price'])) ?></b>
        <?php if ($item['old_price']) { ?><s><?= $e($money($item['old_price'])) ?></s><?php } ?>
    </a>
<?php };
$menu = function (array $categories, int $levels = 2) use (&$menu, $e) { ?>
    <ul>
        <?php foreach ($categories as $one) { ?>
            <li><a href="/<?= $e($one['url']) ?>"><?= $e($one['name']) ?></a>
                <?php $one['children'] && $levels > 1 && $menu($one['children'], $levels - 1) ?></li>
        <?php } ?>
    </ul>
<?php };
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= $e($title) ?></title>
    <style>
        body { font: 16px/1.5 system-ui, sans-serif; margin: 0 auto; max-width: 1200px; padding: 1rem; color: #222 }
        a { color: inherit } img { max-width: 100%; height: auto; object-fit: contain }
        nav > ul { display: flex; flex-wrap: wrap; gap: 1.5rem; list-style: none; padding: 0 } nav ul ul { padding-left: 1rem }
        .grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(180px, 1fr)); gap: 1.5rem }
        .card { text-decoration: none } .card > * { display: block } s { color: #767676 }
        .page { display: grid; grid-template-columns: repeat(auto-fit, minmax(300px, 1fr)); gap: 2rem }
        fieldset { border: 0; padding: 0; margin: 0 0 1rem } details { margin-bottom: .5rem }
        .choice { display: inline-block; min-width: 2.2rem; height: 2.2rem; border: 1px solid #999; background: #fff; cursor: pointer }
        .choice[aria-pressed=true] { outline: 3px solid #1a6fd6 } #gallery img { width: 90px }
    </style>
</head>
<body>
<nav aria-label="Categories"><?php $menu(Categories::make()->tree()) ?></nav>

<?php if ($category) { ?>
    <p><?php foreach ($category['parents'] as $one) { ?><a href="/<?= $e($one['url']) ?>"><?= $e($one['name']) ?></a> / <?php } ?></p>
    <h1><?= $e($category['name']) ?> (<?= $list['total'] ?>)</h1>
    <div class="page">
        <form>
            <?php foreach ($list['filters'] as $filter) { ?>
                <details <?= isset($filters[$filter['code']]) ? 'open' : '' ?>>
                    <summary><?= $e($filter['label']) ?></summary>
                    <?php foreach ($filter['options'] as $option) { ?>
                        <label><input type="checkbox" name="<?= $e($filter['code']) ?>[]" value="<?= $option['id'] ?>"
                            <?= $option['is_chosen'] ? 'checked' : '' ?>> <?= $e($option['label']) ?> (<?= $option['count'] ?>)</label><br>
                    <?php } ?>
                </details>
            <?php } ?>
            <label>Sort <select name="sort">
                <?php foreach (['position' => 'Position', 'price' => 'Price', '-price' => 'Price, high to low', 'name' => 'Name', 'new' => 'New'] as $code => $label) { ?>
                    <option value="<?= $code ?>" <?= $code === $sort ? 'selected' : '' ?>><?= $label ?></option>
                <?php } ?>
            </select></label>
            <button>Show</button>
        </form>
        <div class="grid"><?php array_map($card, $list['items']) ?></div>
    </div>
    <p><?php for ($i = 1; $i <= $list['pages']; $i++) { ?>
        <a href="?<?= $e(http_build_query(['page' => $i, 'sort' => $sort] + $filters)) ?>" <?= $i === $list['page'] ? 'aria-current="page"' : '' ?>><?= $i ?></a>
    <?php } ?></p>
<?php } elseif ($product) { ?>
    <div class="page">
        <div>
            <img id="main" src="<?= $e($product['image']) ?>" alt="<?= $e($product['name']) ?>" width="600" height="750" fetchpriority="high">
            <div id="gallery"></div>
        </div>
        <div>
            <h1><?= $e($product['name']) ?></h1>
            <p><b id="price"><?= $e($money($product['price'])) ?></b> <s id="old"><?= $e($money($product['old_price'])) ?></s></p>
            <p id="stock"><?= $product['in_stock'] ? 'In stock' : 'Out of stock' ?></p>
            <div id="options"></div>
            <!-- the description is HTML that the shop has written in the admin panel -->
            <?= $product['description'] ?>
            <dl id="attributes"></dl>
        </div>
    </div>
    <h2 id="related-title" hidden>Related products</h2>
    <div class="grid" id="related"></div>
    <script>
        const load = part => fetch('/data/<?= $product['id'] ?>/' + part).then(answer => answer.json());
        const money = price => price === null ? '' : '$' + price.toFixed(2);
        const make = (tag, values = {}, ...children) => {
            const element = Object.assign(document.createElement(tag), values);
            element.append(...children);
            return element;
        };
        const $ = id => document.getElementById(id);

        load('gallery').then(pictures => $('gallery').append(...pictures.map(picture =>
            make('img', {src: picture.image, alt: picture.label || '', loading: 'lazy', onclick: () => $('main').src = picture.image}))));
        load('attributes').then(rows => rows.forEach(row =>
            $('attributes').append(make('dt', {}, make('b', {textContent: row.label})), make('dd', {textContent: row.value}))));

        <?php if ($product['type'] === 'configurable') { ?>
        Promise.all([load('configurations'), load('swatches')]).then(([{attributes, variants}, swatches]) => {
            const chosen = {};
            const show = () => {
                const fits = variants.filter(one => Object.keys(chosen).every(code => one.options[code] === chosen[code]));
                document.querySelectorAll('.choice').forEach(button => {
                    const {code, id} = button.dataset;
                    button.setAttribute('aria-pressed', chosen[code] === Number(id));
                    // is there anything with this option and the other chosen ones?
                    button.disabled = !variants.some(one => one.in_stock && one.options[code] === Number(id)
                        && Object.keys(chosen).every(other => other === code || one.options[other] === chosen[other]));
                });
                if (fits.length && Object.keys(chosen).length) {
                    $('main').src = fits[0].image || $('main').src;
                }
                if (fits.length === 1) {
                    $('price').textContent = money(fits[0].price);
                    $('old').textContent = money(fits[0].old_price);
                    $('stock').textContent = fits[0].in_stock ? 'In stock' : 'Out of stock';
                }
            };
            attributes.forEach(attribute => $('options').append(make('fieldset', {}, make('legend', {textContent: attribute.label}),
                ...attribute.options.map(option => {
                    const swatch = (swatches[attribute.code] || {})[option.id] || {type: 'text', value: option.label};
                    const button = make('button', {type: 'button', className: 'choice', title: option.label,
                        textContent: swatch.type === 'text' ? swatch.value : ''});
                    button.setAttribute('aria-label', option.label);
                    Object.assign(button.dataset, {code: attribute.code, id: option.id});
                    if (swatch.type === 'color') button.style.backgroundColor = swatch.value;
                    if (swatch.type === 'image') button.style.backgroundImage = `url(${JSON.stringify(swatch.value)})`;
                    button.onclick = () => {
                        chosen[attribute.code] === option.id ? delete chosen[attribute.code] : chosen[attribute.code] = option.id;
                        show();
                    };
                    return button;
                }))));
            show();
        });
        <?php } ?>

        // only when the visitor scrolls to them
        new IntersectionObserver((entries, observer) => {
            if (!entries.some(entry => entry.isIntersecting)) return;
            observer.disconnect();
            load('related').then(items => {
                $('related-title').hidden = !items.length;
                $('related').append(...items.map(item => make('a', {className: 'card', href: '/' + item.url},
                    make('img', {src: item.image, alt: '', loading: 'lazy', width: 240, height: 300}),
                    make('span', {textContent: item.name}), make('b', {textContent: money(item.price)}))));
            });
        }, {rootMargin: '300px'}).observe($('related'));
    </script>
<?php } elseif ($isHere) { ?>
    <h1>Shop</h1><p>Choose a category.</p>
<?php } else { ?>
    <h1>There is no such page</h1>
<?php } ?>
</body>
</html>
