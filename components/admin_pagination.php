<?php
/*
 * Shared database-level pagination for Admin lists (10 records per page).
 *
 *   $p = adminPagination($totalRows, 'request_page');      // reads ?request_page=N
 *   ... "LIMIT {$p['per_page']} OFFSET {$p['offset']}" ...
 *   echo adminPaginationLinks($p, 'payment-requests', 'Payment request pages');
 *
 * Each list on a page uses its own query parameter, so paging one list keeps the
 * other lists (and any other query parameters) where they were.
 * The markup matches assets/js/admin-pagination.js, which renders the same
 * controls for lists that are searched and paged in the browser.
 */

if (!defined('ADMIN_PAGE_SIZE')) {
    define('ADMIN_PAGE_SIZE', 10);
}

function adminPagination(int $totalRows, string $param = 'page', int $perPage = ADMIN_PAGE_SIZE): array
{
    $totalRows = max(0, $totalRows);
    $pages = max(1, (int) ceil($totalRows / $perPage));
    $requested = filter_var($_GET[$param] ?? 1, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    $page = min($requested ?: 1, $pages);

    return [
        'param' => $param,
        'page' => $page,
        'pages' => $pages,
        'total' => $totalRows,
        'per_page' => $perPage,
        'offset' => ($page - 1) * $perPage,
    ];
}

/** Page numbers to show: first, last and the current page's neighbours; null marks a gap. */
function adminPageWindow(int $page, int $pages): array
{
    $numbers = array_unique(array_filter(
        [1, $page - 1, $page, $page + 1, $pages],
        fn($n) => $n >= 1 && $n <= $pages
    ));
    sort($numbers);

    $window = [];
    $previous = 0;
    foreach ($numbers as $n) {
        if ($previous && $n - $previous > 1) {
            $window[] = null;
        }
        $window[] = $n;
        $previous = $n;
    }
    return $window;
}

function adminPaginationLinks(array $p, string $anchor = '', string $label = 'Pagination'): string
{
    if ($p['total'] === 0) {
        return '';
    }

    $esc = fn($value) => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
    $url = function (int $page) use ($p, $anchor, $esc): string {
        $query = $_GET;
        $query[$p['param']] = $page;
        return $esc('?' . http_build_query($query) . ($anchor !== '' ? '#' . $anchor : ''));
    };

    $first = $p['offset'] + 1;
    $last = min($p['offset'] + $p['per_page'], $p['total']);
    $html = '<nav class="admin-pagination" aria-label="' . $esc($label) . '">'
        . '<span class="admin-pagination-info">Showing <strong>' . $first . '–' . $last . '</strong> of <strong>'
        . $p['total'] . '</strong> records</span>';

    if ($p['pages'] > 1) {
        $html .= '<div class="admin-pagination-controls">';
        $html .= $p['page'] > 1
            ? '<a class="admin-page-btn admin-page-nav" rel="prev" href="' . $url($p['page'] - 1) . '">Previous</a>'
            : '<span class="admin-page-btn admin-page-nav is-disabled" aria-disabled="true">Previous</span>';

        foreach (adminPageWindow($p['page'], $p['pages']) as $n) {
            if ($n === null) {
                $html .= '<span class="admin-page-ellipsis" aria-hidden="true">…</span>';
            } elseif ($n === $p['page']) {
                $html .= '<span class="admin-page-btn is-active" aria-current="page">' . $n . '</span>';
            } else {
                $html .= '<a class="admin-page-btn" href="' . $url($n) . '" aria-label="Page ' . $n . '">' . $n . '</a>';
            }
        }

        $html .= $p['page'] < $p['pages']
            ? '<a class="admin-page-btn admin-page-nav" rel="next" href="' . $url($p['page'] + 1) . '">Next</a>'
            : '<span class="admin-page-btn admin-page-nav is-disabled" aria-disabled="true">Next</span>';
        $html .= '</div>';
    }

    return $html . '</nav>';
}
