<?php
declare(strict_types=1);

/**
 * Fresh LogsPoll catalogue adapter for Surest Plug Accounts & Logs.
 * This module owns category resolution, response unwrapping, product mapping,
 * and pagination metadata. It has no dependency on the SMM or numbers services.
 */

function lpc_normalize_key($value): string {
    return strtolower(trim((string)$value));
}

function lpc_slug_key($value): string {
    return strtolower(trim((string)preg_replace('/[^a-z0-9]+/i', '-', (string)$value), '-'));
}

/** Find a list in documented LogsPoll collection envelopes. */
function lpc_find_list($value, array $preferredKeys, int $depth = 0): ?array {
    if ($depth > 5) return null;
    if (!is_array($value)) return null;
    if (array_is_list($value)) return $value;
    foreach ($preferredKeys as $key) {
        if (isset($value[$key]) && is_array($value[$key])) {
            if (array_is_list($value[$key])) return $value[$key];
            $nested = lpc_find_list($value[$key], $preferredKeys, $depth + 1);
            if ($nested !== null) return $nested;
        }
    }
    foreach (['data', 'result', 'response', 'payload', 'product'] as $key) {
        if (isset($value[$key]) && is_array($value[$key])) {
            $nested = lpc_find_list($value[$key], $preferredKeys, $depth + 1);
            if ($nested !== null) return $nested;
        }
    }
    return null;
}

function lpc_unwrap_data(array $body): array {
    $value = $body;
    $metadataKeys = ['meta','pagination','pages','total','total_pages','totalPages','page','per_page','perPage','has_next','has_more'];
    $metadata = [];
    for ($i = 0; $i < 5; $i++) {
        foreach ($metadataKeys as $key) if (array_key_exists($key, $value) && !array_key_exists($key, $metadata)) $metadata[$key] = $value[$key];
        if (isset($value['data']) && is_array($value['data'])) { $value = $value['data']; continue; }
        if (isset($value['result']) && is_array($value['result']) && !isset($value['records'], $value['products'], $value['categories'])) { $value = $value['result']; continue; }
        break;
    }
    foreach ($metadata as $key => $item) if (!array_key_exists($key, $value)) $value[$key] = $item;
    return $value;
}

function lpc_categories(array $body): array {
    $rows = lpc_find_list($body, ['records', 'categories', 'items', 'results']);
    if ($rows === null) return ['valid' => false, 'categories' => []];
    $out = [];
    foreach ($rows as $row) {
        if (!is_array($row)) continue;
        $name = trim((string)($row['name'] ?? $row['category_name'] ?? $row['short_name'] ?? ''));
        $id = trim((string)($row['id'] ?? $row['category_id'] ?? ''));
        $slug = trim((string)($row['slug'] ?? $row['category_slug'] ?? ''));
        if ($name === '' && $slug === '') continue;
        if (preg_match('/smm|boost|follower|likes|views|subscriber/i', $name . ' ' . $slug)) continue;
        $out[] = [
            'id' => $id !== '' ? $id : ($slug !== '' ? $slug : lpc_slug_key($name)),
            'name' => $name !== '' ? $name : $slug,
            'slug' => $slug !== '' ? $slug : lpc_slug_key($name),
            'product_count' => (int)($row['product_count'] ?? $row['products_count'] ?? 0)
        ];
    }
    return ['valid' => true, 'categories' => $out];
}

/** Resolve only exact ID, slug, or label matches; never fuzzy-match distinct categories. */
function lpc_resolve_category(array $categories, string $selected): ?array {
    $selected = trim($selected);
    if ($selected === '' || strtolower($selected) === 'all') return null;
    $needle = lpc_normalize_key($selected);
    $slugNeedle = lpc_slug_key($selected);
    foreach ($categories as $category) {
        if (!is_array($category)) continue;
        if ($needle === lpc_normalize_key($category['id'] ?? '')
            || $needle === lpc_normalize_key($category['slug'] ?? '')
            || $needle === lpc_normalize_key($category['name'] ?? '')
            || $slugNeedle === lpc_slug_key($category['name'] ?? '')) {
            return $category;
        }
    }
    return null;
}

function lpc_price(array $product): float {
    foreach (['price', 'selling_price', 'price_ngn', 'unit_price', 'amount'] as $key) {
        if (isset($product[$key]) && is_numeric($product[$key]) && (float)$product[$key] > 0) return (float)$product[$key];
    }
    foreach (['price_minor', 'selling_price_minor', 'amount_minor'] as $key) {
        if (isset($product[$key]) && is_numeric($product[$key]) && (float)$product[$key] > 0) return (float)$product[$key] / 100;
    }
    return 0.0;
}

function lpc_products(array $body, callable $sellingPrice, int $currentPage = 1): array {
    $rows = lpc_find_list($body, ['records', 'products', 'items', 'results', 'listings']);
    if ($rows === null) return ['valid' => false, 'products' => [], 'pagination' => []];
    $data = lpc_unwrap_data($body);
    $meta = is_array($data['meta'] ?? null) ? $data['meta'] : [];
    $pagination = is_array($data['pagination'] ?? null) ? $data['pagination'] : (is_array($meta['pagination'] ?? null) ? $meta['pagination'] : []);
    $pagesValue = $data['pages'] ?? $data['total_pages'] ?? $data['totalPages']
        ?? $pagination['pages'] ?? $pagination['last_page'] ?? $pagination['total_pages'] ?? $pagination['totalPages']
        ?? $meta['pages'] ?? $meta['last_page'] ?? $meta['total_pages'] ?? $meta['totalPages'] ?? null;
    $totalValue = $data['total'] ?? $pagination['total'] ?? $meta['total'] ?? null;
    $perPageValue = $data['per_page'] ?? $data['perPage'] ?? $pagination['per_page'] ?? $pagination['perPage'] ?? $meta['per_page'] ?? 20;
    $perPage = is_numeric($perPageValue) && (int)$perPageValue > 0 ? (int)$perPageValue : 20;
    $pages = is_numeric($pagesValue) && (int)$pagesValue > 0 ? (int)$pagesValue : null;
    $total = is_numeric($totalValue) && (int)$totalValue >= 0 ? (int)$totalValue : null;
    $hasNextValue = $data['has_next'] ?? $data['has_more'] ?? $pagination['has_next'] ?? $pagination['has_more'] ?? $meta['has_next'] ?? $meta['has_more'] ?? null;
    if (is_bool($hasNextValue)) $hasNext = $hasNextValue;
    elseif ($hasNextValue !== null && in_array(strtolower((string)$hasNextValue), ['true','false','1','0'], true)) $hasNext = filter_var($hasNextValue, FILTER_VALIDATE_BOOLEAN);
    elseif ($pages !== null) $hasNext = (int)($data['page'] ?? $pagination['current_page'] ?? $currentPage) < $pages;
    elseif ($total !== null) $hasNext = ((int)($data['page'] ?? $pagination['current_page'] ?? $currentPage) * $perPage) < $total;
    else $hasNext = count($rows) >= $perPage;

    $products = [];
    foreach ($rows as $row) {
        if (!is_array($row)) continue;
        $name = trim((string)($row['name'] ?? $row['title'] ?? 'Account'));
        $categoryObj = is_array($row['category'] ?? null) ? $row['category'] : [];
        $category = trim((string)($row['category_name'] ?? $categoryObj['name'] ?? (is_scalar($row['category'] ?? null) ? $row['category'] : 'Accounts & Logs')));
        if ($category === '' || preg_match('/^server\d+$/i', $category)) $category = 'Accounts & Logs';
        $categorySlug = trim((string)($row['category_slug'] ?? $categoryObj['slug'] ?? ''));
        if (preg_match('/smm|boost|follower|likes|views|subscriber/i', $name . ' ' . $category . ' ' . $categorySlug)) continue;
        $id = trim((string)($row['id'] ?? $row['slug'] ?? ''));
        $cost = lpc_price($row);
        $price = $cost > 0 ? (float)$sellingPrice($cost) : 0.0;
        if ($id === '' || $price <= 0) continue;
        $stock = (int)($row['available_quantity'] ?? $row['stock'] ?? 0);
        $products[] = [
            'id' => $id,
            'title' => $name !== '' ? $name : 'Account',
            'category' => $category,
            'category_id' => (string)($row['category_id'] ?? $categoryObj['id'] ?? ''),
            'category_slug' => $categorySlug,
            'description' => (string)($row['description'] ?? ''),
            'price' => $price,
            'stock' => $stock,
            'in_stock' => $stock > 0,
            'features' => []
        ];
    }
    return ['valid' => true, 'products' => $products, 'pagination' => [
        'pages' => $pages, 'total' => $total, 'per_page' => $perPage, 'has_next' => $hasNext
    ]];
}
