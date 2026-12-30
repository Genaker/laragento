// npx tailwindcss@3.4 -i themes/laragento/css/store.css -o public/css/store.css --minify
// For a theme with classes that the default one does not use:
// STORE_THEME=my-shop npx tailwindcss@3.4 -i themes/laragento/css/store.css -o public/themes/my-shop/css/store.css --minify
const color = name => `rgb(var(--${name}) / <alpha-value>)`;
const themes = [...new Set(['laragento', process.env.STORE_THEME || 'laragento'])];
module.exports = {
    content: [...themes.map(name => `./themes/${name}/views/**/*.php`), './modules/*/views/**/*.php', './public/js/store.js'],
    theme: { extend: {
        // the colors are in themes/*/theme.css or in :root of store.css
        colors: Object.fromEntries(['ink', 'muted', 'line', 'soft', 'accent'].map(name => [name, color(name)])),
        fontFamily: { sans: ['Onest', 'ui-sans-serif', 'system-ui', 'sans-serif'] },
    } },
};
