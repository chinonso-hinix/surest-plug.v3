    }

    if ($action === 'test' && $method === 'GET') {
        if (!isAdmin()) lpJson(['success' => false, 'error' => 'Administrator access required.'], 403);
        $balance = lpRequest('/balance', true);
        if (!$balance['ok']) lpJson(['success' => false, 'error' => $balance['error']], 503);
        $cats = lpRequest('/categories');
        $prods = lpRequest('/products?limit=1');
        if (!$cats['ok'] || !$prods['ok']) {
            $error = !$cats['ok'] ? $cats['error'] : $prods['error'];
            lpJson(['success' => false, 'error' => $error ?: 'LogsPoll catalogue check failed.'], 503);
        }
        $catData = lpData($cats['body']);
        $productData = lpData($prods['body']);
        // Confirm credentials without exposing the supplier's private wallet balance in admin diagnostics.
        lpJson(['success' => true, 'data' => ['connected' => true, 'provider' => 'LogsPoll', 'categories_count' => count($catData['records'] ?? $catData['categories'] ?? []), 'products_count' => (int)($productData['total'] ?? count($productData['products'] ?? []))]]);
    }

    if ($action === 'order' && $method === 'POST') {
        lpJson([
            'success' => false,
            'code' => 'WALLET_LEDGER_NOT_READY',
            'error' => 'Accounts & Logs purchases are temporarily unavailable while the customer wallet and refund ledger are being unified. No money has been deducted.'
        ], 503);
    }