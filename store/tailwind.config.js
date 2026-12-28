// npx tailwindcss@3.4 -i resources/css/store.css -o public/css/store.css --minify
module.exports = {
    content: ['./resources/views/**/*.php', './public/js/store.js'],
    theme: { extend: {
        colors: { ink: '#17181c', muted: '#676973', line: '#e4e2dc', soft: '#f6f5f1', accent: '#d43d12' },
        fontFamily: { sans: ['Onest', 'ui-sans-serif', 'system-ui', 'sans-serif'] },
    } },
};
