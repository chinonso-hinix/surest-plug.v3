<?php
declare(strict_types=1);
require_once __DIR__ . '/../includes/logspoll_catalog.php';

function same($expected, $actual, string $label): void {
    if ($expected !== $actual) {
        fwrite(STDERR, $label . "\nExpected: " . var_export($expected, true) . "\nActual: " . var_export($actual, true) . "\n");
        exit(1);
    }
}

$categories = lpc_categories([
    'records' => [
        ['id' => 12, 'slug' => 'facebook-accounts', 'name' => 'Facebook Accounts', 'product_count' => 488],
        ['id' => 13, 'slug' => 'country-facebook', 'name' => 'Country Facebook', 'product_count' => 4],
        ['id' => 99, 'slug' => 'instagram-boost', 'name' => 'Instagram Boost']
    ],
    'categories' => ['pagination' => ['total' => 51]]
]);
same(true, $categories['valid'], 'Category envelope should be accepted.');
same(2, count($categories['categories']), 'SMM/boost categories must be excluded.');
same('Facebook Accounts', lpc_resolve_category($categories['categories'], 'facebook-accounts')['name'] ?? null, 'Category slug must resolve to exact supplier name.');
same('Country Facebook', lpc_resolve_category($categories['categories'], '13')['name'] ?? null, 'Category ID must resolve without fuzzy matching.');
same(null, lpc_resolve_category($categories['categories'], 'Facebook Account'), 'Similar but distinct category names must not be merged.');

$productsPage1 = [
    'records' => [
        ['id' => 'fb-1', 'name' => 'Facebook aged profile', 'category_name' => 'Facebook Accounts', 'price' => 250, 'available_quantity' => 5],
        ['id' => 'boost-1', 'name' => 'Facebook followers', 'category_name' => 'Boosting', 'price' => 50, 'available_quantity' => 10]
    ],
    'products' => ['not_the_product_list' => true],
    'total' => 40,
    'pages' => 2,
    'page' => 1,
    'per_page' => 20
];
$page1 = lpc_products($productsPage1, static fn(float $cost): float => $cost * 2, 1);
same(true, $page1['valid'], 'Product response with records wrapper should be accepted.');
same(1, count($page1['products']), 'Non Accounts & Logs products must be excluded.');
same('fb-1', $page1['products'][0]['id'], 'Product ID must be preserved.');
same(500.0, $page1['products'][0]['price'], 'Selling price callback must be applied.');
same(true, $page1['pagination']['has_next'], 'Page one should expose a next page.');

$productsPage2 = [
    'data' => [
        'records' => [['id' => 'fb-21', 'title' => 'Facebook profile batch 2', 'price_minor' => 12500, 'stock' => 1]],
        'pagination' => ['current_page' => 2, 'last_page' => 2, 'total' => 21, 'per_page' => 20]
    ]
];
$page2 = lpc_products($productsPage2, static fn(float $cost): float => $cost * 2, 2);
same('fb-21', $page2['products'][0]['id'], 'Nested page two product should be parsed.');
same(250.0, $page2['products'][0]['price'], 'Minor-unit supplier price must be converted to major units.');
same(false, $page2['pagination']['has_next'], 'Page two of two must not expose a next page.');

$empty = lpc_products(['records' => [], 'total' => 0, 'pages' => 0], static fn(float $cost): float => $cost, 1);
same(true, $empty['valid'], 'An empty catalogue page is valid, not an API error.');
same([], $empty['products'], 'Empty catalogue page should return no products.');

echo "LogsPoll catalogue adapter tests passed: category ID/slug/name resolution, strict category separation, response envelopes, pricing units, and page-one/page-two pagination.\n";
