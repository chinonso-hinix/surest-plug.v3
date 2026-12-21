<?php
/**
 * Retired CartLogs compatibility helpers.
 *
 * Keep legacy function signatures for older includes, but never contact the
 * retired CartLogs supplier. Active Accounts & Logs routes use LogsPoll.
 */

function cartlogs_calculate_selling_price(float $supplierPrice): float {
    if (!is_finite($supplierPrice) || $supplierPrice <= 0) return 0.0;
    if ($supplierPrice < 10000) return round($supplierPrice * 2);
    if ($supplierPrice <= 100000) return round($supplierPrice + 5000);
    if ($supplierPrice <= 500000) return round($supplierPrice + 15000);
    return round($supplierPrice + 25000);
}

function cartlogs_is_boosting_service(string $title, string $categoryName = '', string $type = ''): bool {
    return (bool)preg_match('/boost|smm|follower|likes|views|subscriber|retweet|upvote|reaction|drip.?feed|watch.?hours|live.?stream.?viewer/i', $title . ' ' . $categoryName . ' ' . $type);
}

function cartlogs_request(string $endpoint, string $method = 'GET', array $payload = []): array {
    return ['success' => false, 'error' => 'The CartLogs supplier has been retired. Accounts & Logs now use LogsPoll.'];
}

function cartlogs_get_categories(): array {
    return ['success' => false, 'error' => 'The CartLogs supplier has been retired. Use the LogsPoll Accounts & Logs catalogue.'];
}

function cartlogs_get_products($categoryId = null): array {
    return ['success' => false, 'error' => 'The CartLogs supplier has been retired. Use the LogsPoll Accounts & Logs catalogue.'];
}

function cartlogs_create_order($productId, int $quantity = 1, string $customerEmail = ''): array {
    return ['success' => false, 'error' => 'The CartLogs supplier has been retired. Use the LogsPoll Accounts & Logs checkout.'];
}

function cartlogs_get_order_status($orderId): array {
    return ['success' => false, 'error' => 'The CartLogs supplier has been retired. Use the LogsPoll Accounts & Logs order status.'];
}
