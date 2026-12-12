<?php
/**
 * Pagination sederhana (jendela 2 halaman di kiri/kanan + pertama & terakhir).
 */

declare(strict_types=1);

function render_pagination(string $base_url, int $page, int $total_pages, array $extra_query = []): string
{
    if ($total_pages <= 1) {
        return '';
    }
    $page = max(1, min($total_pages, $page));
    $window = 2;

    $pages = [1];
    for ($i = max(2, $page - $window); $i <= min($total_pages - 1, $page + $window); $i++) {
        $pages[] = $i;
    }
    if ($total_pages > 1) {
        $pages[] = $total_pages;
    }
    $pages = array_values(array_unique($pages));
    sort($pages);

    $html = '<nav class="pagination">';
    $previous = null;
    foreach ($pages as $i) {
        if ($previous !== null && $i > $previous + 1) {
            $html .= '<span class="page ellipsis">…</span>';
        }
        if ($i === $page) {
            $html .= '<span class="page current">' . $i . '</span>';
        } else {
            $query = array_merge($extra_query, ['page' => $i]);
            $html .= '<a class="page" href="' . e($base_url . '?' . http_build_query($query)) . '">' . $i . '</a>';
        }
        $previous = $i;
    }
    return $html . '</nav>';
}
