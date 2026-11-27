<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once dirname(__DIR__) . '/app/bootstrap.php';
require_once dirname(__DIR__) . '/routes/api.php';

try {
    $pdo = db();
    process_receipt_email_outbox($pdo, 10);
    process_customer_order_email_outbox($pdo, 10);
    process_manager_email_outbox($pdo, 10);
} catch (Throwable $e) {
    error_log('Email outbox worker failed: ' . $e->getMessage());
    exit(1);
}
