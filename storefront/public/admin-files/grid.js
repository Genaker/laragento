/**
 * The table of the panel with Grid.js, from the module Mage Grid (https://github.com/Genaker/magento_gridjs). The server filters, sorts and
 * counts; this script keeps the state in the address of the page, so a filtered table can be reloaded, bookmarked and sent to somebody.
 */
document.addEventListener('DOMContentLoaded', () => {
    const root = document.getElementById('grid');
    const config = JSON.parse(root.dataset.config);
    const text = config.text;
    const find = role => root.querySelector(`[data-role=${role}]`);
    const filters = find('filters');

    /** page, pageSize, sortField, sortOrder and filter[...] of an address */
    const read = params => {
        const state = {
            page: Math.max(1, parseInt(params.get('page'), 10) || 1), pageSize: parseInt(params.get('pageSize'), 10) || config.pageSize,
            sortField: params.get('sortField') || '', sortOrder: params.get('sortOrder') === 'desc' ? 'desc' : 'asc', filter: {},
        };
        params.forEach((value, key) => {
            const parts = key.match(/^filter\[([^\]]+)\](\[\d*\])?$/);
            if (parts && value !== '') state.filter[parts[1]] = parts[2] ? [...(state.filter[parts[1]] || []), value] : value;
        });
        return state;
    };
    const write = params => {
        [...params.keys()].forEach(key => params.delete(key));
        if (state.page > 1) params.set('page', state.page);
        if (state.pageSize !== config.pageSize) params.set('pageSize', state.pageSize);
        if (state.sortField) { params.set('sortField', state.sortField); params.set('sortOrder', state.sortOrder); }
        Object.entries(state.filter).forEach(([name, value]) => Array.isArray(value)
            ? value.forEach(one => params.append(`filter[${name}][]`, one)) : params.set(`filter[${name}]`, value));
    };
    const state = read(new URLSearchParams(location.search));
    let grid = null, isLimited = false;

    const show = message => { find('message').textContent = message || ''; find('message').hidden = !message; };

    async function load() {
        const page = new URL(location.href), data = new URL(config.dataUrl, location.href);
        write(page.searchParams);
        write(data.searchParams);
        history.replaceState(null, '', page);
        try {
            const response = await fetch(data, {headers: {Accept: 'application/json'}});
            // the time of the visit is over
            if (response.status === 401) location.reload();
            const answer = await response.json().catch(() => ({}));
            if (!response.ok) throw new Error(answer.message || text.error);
            isLimited = answer.totalIsLimited;
            show('');
            return {data: answer.data.map(row => config.columns.map(({id}) => ({text: row[id], id: row.id}))), total: answer.total};
        } catch (error) {
            show(error.message);
            return {data: [], total: 0};
        }
    }

    const first = config.columns.findIndex(column => !column.hidden);
    const picture = src => src && gridjs.h('img', {src, alt: '', width: 48, height: 60, loading: 'lazy', className: 'is-picture'});
    const cell = index => ({text, id}) => config.columns[index].isPicture ? picture(text)
        : config.columns[index].tones[text] ? gridjs.h('span', {className: `status status-${config.columns[index].tones[text]}`}, text) : index === first
        ? gridjs.h('a', {href: config.rowUrl.replace(/0$/, id), className: 'link'}, text || id) : text;

    function render() {
        // the first answer of Grid.js is about the sorting that it does not know yet
        let isFirstSort = true;
        grid?.destroy();
        find('table').replaceChildren();
        grid = new gridjs.Grid({
            columns: config.columns.map((column, index) => ({
                id: column.id, name: column.name, hidden: column.hidden, sort: column.sortable, formatter: cell(index),
                // the header asks for its attributes too, without a cell
                attributes: value => (value && column.isNumber ? {className: 'gridjs-td is-number'} : {}),
            })),
            server: {url: config.dataUrl, data: load},
            pagination: {
                limit: state.pageSize, page: state.page - 1, resetPageOnUpdate: false,
                server: {url: (previous, page) => { state.page = page + 1; return previous; }},
            },
            sort: {multiColumn: false, server: {url: (previous, sorted) => {
                if (sorted.length) {
                    state.sortField = config.columns[sorted[0].index].id;
                    state.sortOrder = sorted[0].direction === 1 ? 'asc' : 'desc';
                } else if (!isFirstSort) {
                    state.sortField = '';
                }
                isFirstSort = false;
                return previous;
            }}},
            language: {
                loading: text.loading, noRecordsFound: text.nothing, error: text.error,
                pagination: {previous: text.previous, next: text.next, showing: text.showing, to: text.to, of: text.of,
                    results: () => (isLimited ? `(${text.moreThan}) ` : '') + text.records},
            },
        });
        grid.render(find('table'));
    }
    const reload = () => { state.page = 1; render(); };

    const names = () => root.querySelectorAll('[data-role=list]').forEach(list => {
        list.querySelector('[data-role=chosen]').textContent = [...list.querySelectorAll('input:checked')].map(one => one.nextElementSibling.textContent).join(', ') || text.any;
    });
    const fill = () => {
        find('page-size').value = state.pageSize;
        [...filters.elements].filter(one => one.name).forEach(one => {
            const value = [].concat(state.filter[one.name.match(/^filter\[([^\]]+)\]/)[1]] ?? []);
            if (one.type === 'checkbox') one.checked = value.includes(one.value); else one.value = value[0] ?? '';
        });
        names();
    };

    filters.addEventListener('submit', event => {
        event.preventDefault();
        state.filter = read(new URLSearchParams(new FormData(filters))).filter;
        reload();
    });
    filters.addEventListener('change', names);
    find('clear').addEventListener('click', () => { state.filter = {}; fill(); reload(); });
    find('page-size').addEventListener('change', event => { state.pageSize = Number(event.target.value); reload(); });
    document.addEventListener('click', event => filters.querySelectorAll('[data-role=list][open]').forEach(list => { list.open = list.contains(event.target); }));
    fill();
    render();
});
