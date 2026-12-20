<?php
/**
 * Legacy CartLogs compatibility route.
 * Accounts & Logs now use LogsPoll; this endpoint must never call the retired CartLogs supplier.
 * Existing /api/cartlogs/* and /api/cartlogs.php?action=... URLs are forwarded to the
 * LogsPoll handler. Its order action remains fail-closed until the wallet ledger is ready.
 */
require __DIR__ . '/logspoll.php';
