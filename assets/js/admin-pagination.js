/*
 * Shared Admin pagination (10 records per page).
 *
 * 1. In-browser lists: add data-admin-paginate to a <table>. Every data row is
 *    paged; a page's search/filter marks rows with data-match="0" (excluded) or
 *    "1" (included) and then calls AdminPagination.refresh('#tableId', { reset: true }),
 *    so search keeps covering the whole list and pagination pages through the matches.
 *    Single-cell placeholder rows (e.g. "No records found") are never paged.
 * 2. Server-paged lists refreshed by AJAX: AdminPagination.render(container, state, onPage)
 *    draws the same controls as components/admin_pagination.php.
 */
(function () {
    'use strict';

    const PER_PAGE = 10;
    const pagers = new WeakMap();

    function pageWindow(page, pages) {
        const numbers = [...new Set([1, page - 1, page, page + 1, pages])]
            .filter(n => n >= 1 && n <= pages)
            .sort((a, b) => a - b);
        const result = [];
        numbers.forEach((n, i) => {
            if (i > 0 && n - numbers[i - 1] > 1) result.push(null);
            result.push(n);
        });
        return result;
    }

    function button(label, page, onPage, { active = false, disabled = false, nav = false, ariaLabel = '' } = {}) {
        const el = document.createElement(active ? 'span' : 'button');
        el.className = 'admin-page-btn' + (nav ? ' admin-page-nav' : '') + (active ? ' is-active' : '') + (disabled ? ' is-disabled' : '');
        el.textContent = label;
        if (active) {
            el.setAttribute('aria-current', 'page');
        } else {
            el.type = 'button';
            if (ariaLabel) el.setAttribute('aria-label', ariaLabel);
            if (disabled) {
                el.disabled = true;
                el.setAttribute('aria-disabled', 'true');
            } else {
                el.addEventListener('click', () => onPage(page));
            }
        }
        return el;
    }

    /** state: { page, pages, total, perPage, emptyText } */
    function render(container, state, onPage) {
        container.replaceChildren();
        container.classList.add('admin-pagination');
        if (!container.getAttribute('aria-label')) container.setAttribute('aria-label', 'Pagination');

        const info = document.createElement('span');
        info.className = 'admin-pagination-info';
        if (state.total === 0) {
            info.textContent = state.emptyText || 'No matching records found.';
            container.appendChild(info);
            container.hidden = !state.emptyText;
            return;
        }
        container.hidden = false;
        const perPage = state.perPage || PER_PAGE;
        const first = (state.page - 1) * perPage + 1;
        const last = Math.min(state.page * perPage, state.total);
        const range = document.createElement('strong');
        range.textContent = `${first}–${last}`;
        const total = document.createElement('strong');
        total.textContent = String(state.total);
        info.append('Showing ', range, ' of ', total, ' records');
        container.appendChild(info);

        if (state.pages <= 1) return;
        const controls = document.createElement('div');
        controls.className = 'admin-pagination-controls';
        controls.appendChild(button('Previous', state.page - 1, onPage, { nav: true, disabled: state.page <= 1 }));
        pageWindow(state.page, state.pages).forEach(n => {
            if (n === null) {
                const gap = document.createElement('span');
                gap.className = 'admin-page-ellipsis';
                gap.setAttribute('aria-hidden', 'true');
                gap.textContent = '…';
                controls.appendChild(gap);
            } else {
                controls.appendChild(button(String(n), n, onPage, { active: n === state.page, ariaLabel: 'Page ' + n }));
            }
        });
        controls.appendChild(button('Next', state.page + 1, onPage, { nav: true, disabled: state.page >= state.pages }));
        container.appendChild(controls);
    }

    function isPlaceholder(row) {
        return row.cells.length === 1 && row.cells[0].colSpan > 1;
    }

    class TablePager {
        constructor(table) {
            this.table = table;
            this.page = 1;
            this.nav = document.createElement('nav');
            this.nav.setAttribute('aria-label', table.dataset.paginationLabel || 'Table pages');
            // Place the controls below the table's own scroll wrapper, if it has one.
            const wrapper = table.parentElement;
            const anchor = wrapper && wrapper.tagName === 'DIV' && wrapper.children.length === 1
                && !wrapper.classList.contains('card') ? wrapper : table;
            anchor.insertAdjacentElement('afterend', this.nav);
            this.refresh();
        }

        rows() {
            return Array.from(this.table.tBodies).flatMap(body => Array.from(body.rows)).filter(row => !isPlaceholder(row));
        }

        refresh({ reset = false } = {}) {
            const rows = this.rows();
            const matched = rows.filter(row => row.dataset.match !== '0');
            const pages = Math.max(1, Math.ceil(matched.length / PER_PAGE));
            this.page = reset ? 1 : Math.min(Math.max(this.page, 1), pages);
            const start = (this.page - 1) * PER_PAGE;
            const visible = new Set(matched.slice(start, start + PER_PAGE));
            rows.forEach(row => { row.style.display = visible.has(row) ? '' : 'none'; });
            render(this.nav, {
                page: this.page,
                pages,
                total: matched.length,
                perPage: PER_PAGE,
                // Only say "no matches" when a search/filter removed every row.
                emptyText: rows.length > 0 ? 'No matching records found.' : ''
            }, page => this.goTo(page));
        }

        goTo(page) {
            this.page = page;
            this.refresh();
        }
    }

    function resolveTable(target) {
        const el = typeof target === 'string' ? document.querySelector(target) : target;
        if (!el) return null;
        return el.tagName === 'TABLE' ? el : el.closest('table');
    }

    function attach(target) {
        const table = resolveTable(target);
        if (!table) return null;
        if (!pagers.has(table)) pagers.set(table, new TablePager(table));
        return pagers.get(table);
    }

    function refresh(target, options) {
        const pager = attach(target);
        if (pager) pager.refresh(options);
    }

    window.AdminPagination = { perPage: PER_PAGE, attach, refresh, render, pageWindow };

    function init() {
        document.querySelectorAll('table[data-admin-paginate]').forEach(table => attach(table));
    }
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
})();
