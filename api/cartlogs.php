<?php
/**
 * Legacy CartLogs API compatibility alias.
 * All Accounts & Logs API actions now run through LogsPoll.
 * The LogsPoll checkout handler remains fail-closed until production verification is approved.
 */
require __DIR__ . '/logspoll.php';
