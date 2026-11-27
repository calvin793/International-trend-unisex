<?php
declare(strict_types=1);

function respond(array $data, int $status = 200): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function request_data(): array
{
    if (str_starts_with($_SERVER['CONTENT_TYPE'] ?? '', 'multipart/form-data')) {
        return $_POST;
    }
    $input = file_get_contents('php://input');
    if ($input === false || $input === '') {
        return $_POST;
    }
    $data = json_decode($input, true);
    if (!is_array($data)) {
        respond(['error' => 'The submitted data could not be read.'], 400);
    }
    return $data;
}

function require_user(): array
{
    if (empty($_SESSION['user'])) {
        respond(['error' => 'Please sign in to continue.'], 401);
    }
    $user = $_SESSION['user'];
    if (!array_key_exists('permissions', $user)) {
        $stmt = db()->prepare('SELECT role, permissions FROM users WHERE id = ? AND is_active = 1');
        $stmt->execute([$user['id']]);
        $record = $stmt->fetch();
        if (!$record) respond(['error' => 'Your account is no longer active.'], 401);
        $user['permissions'] = $record['permissions'] ? (json_decode((string)$record['permissions'], true) ?: []) : default_staff_permissions((string)$record['role']);
        $_SESSION['user'] = $user;
    }
    return $user;
}

function require_manager(): array
{
    $user = require_user();
    if ($user['role'] !== 'manager') {
        respond(['error' => 'You are not allowed to perform this action.'], 403);
    }
    return $user;
}

function default_staff_permissions(string $role): array
{
    if ($role === 'manager') {
        return ['sales', 'stock_view', 'stock_adjust', 'stock_transfer', 'returns', 'cash_close', 'staff_manage', 'reports'];
    }
    return ['sales', 'stock_view', 'cash_close', 'stock_transfer'];
}

function user_has_permission(array $user, string $permission): bool
{
    if (($user['role'] ?? '') === 'manager') return true;
    $permissions = $user['permissions'] ?? [];
    if (is_string($permissions)) $permissions = json_decode($permissions, true) ?: [];
    return in_array($permission, $permissions, true);
}

function require_permission(string $permission): array
{
    $user = require_user();
    if (!user_has_permission($user, $permission)) {
        respond(['error' => 'Your account does not have permission to perform this action.'], 403);
    }
    return $user;
}

function selected_employee_id(PDO $pdo, mixed $value): ?int
{
    if ($value === null || $value === '') {
        return null;
    }
    $employeeId = filter_var($value, FILTER_VALIDATE_INT);
    if (!$employeeId || $employeeId < 1) {
        respond(['error' => 'The selected employee is invalid.'], 422);
    }
    $stmt = $pdo->prepare("SELECT id FROM users WHERE id = ? AND role = 'employee'");
    $stmt->execute([$employeeId]);
    if (!$stmt->fetchColumn()) {
        respond(['error' => 'The selected employee is invalid.'], 422);
    }
    return (int)$employeeId;
}

function require_customer(): array
{
    if (empty($_SESSION['customer'])) {
        respond(['error' => 'Please sign in or create a customer account to continue.'], 401);
    }
    return $_SESSION['customer'];
}

function catalog_data(PDO $pdo): array
{
    return [
        'branches' => $pdo->query('SELECT id, name, code FROM branches WHERE is_active = 1 ORDER BY name')->fetchAll(),
        'categories' => $pdo->query('SELECT id, name FROM categories WHERE is_active = 1 ORDER BY name')->fetchAll(),
        'colors' => $pdo->query('SELECT id, name, hex_code FROM colors ORDER BY name')->fetchAll(),
        'sizes' => $pdo->query('SELECT id, name, sort_order FROM sizes ORDER BY sort_order, name')->fetchAll(),
    ];
}

function require_shop_csrf(): void
{
    $token = $_SERVER['HTTP_X_SHOP_CSRF_TOKEN'] ?? '';
    if (!is_string($token) || !hash_equals($_SESSION['shop_csrf_token'] ?? '', $token)) {
        respond(['error' => 'Your shopping session expired. Refresh the page and try again.'], 419);
    }
}

function require_csrf(): void
{
    $token = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
    if (!is_string($token) || !hash_equals($_SESSION['csrf_token'] ?? '', $token)) {
        respond(['error' => 'Your session expired or the request is invalid. Please refresh the page.'], 419);
    }
}

function audit(PDO $pdo, ?array $user, string $action, ?string $entity = null, ?int $entityId = null, array $details = []): void
{
    $stmt = $pdo->prepare(
        'INSERT INTO activity_logs (user_id, branch_id, action, entity_type, entity_id, details, ip_address, user_agent)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
    );
    $stmt->execute([
        $user['id'] ?? null,
        $user['branch_id'] ?? null,
        $action,
        $entity,
        $entityId,
        $details ? json_encode($details, JSON_UNESCAPED_UNICODE) : null,
        $_SERVER['REMOTE_ADDR'] ?? null,
        substr($_SERVER['HTTP_USER_AGENT'] ?? '', 0, 255),
    ]);
}

function create_notification(PDO $pdo, ?int $userId, ?int $branchId, string $title, string $message, string $type = 'info'): void
{
    $stmt = $pdo->prepare('INSERT INTO app_notifications (user_id, branch_id, title, message, type) VALUES (?, ?, ?, ?, ?)');
    $stmt->execute([$userId, $branchId, $title, $message, $type]);
}

function notify_managers(PDO $pdo, ?int $branchId, string $title, string $message, string $type = 'info'): void
{
    $stmt = $pdo->prepare("SELECT id FROM users WHERE role = 'manager' AND is_active = 1 AND (? IS NULL OR branch_id = ? OR branch_id IS NULL)");
    $stmt->execute([$branchId, $branchId]);
    foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $managerId) create_notification($pdo, (int)$managerId, $branchId, $title, $message, $type);
}

function login_is_locked(PDO $pdo, string $username, string $ip): bool
{
    $stmt = $pdo->prepare('SELECT COUNT(*) FROM login_attempts WHERE username = ? AND ip_address = ? AND succeeded = 0 AND created_at >= DATE_SUB(NOW(), INTERVAL 15 MINUTE)');
    $stmt->execute([$username, $ip]);
    return (int)$stmt->fetchColumn() >= 5;
}

function record_login_attempt(PDO $pdo, string $username, string $ip, bool $succeeded): void
{
    $pdo->prepare('INSERT INTO login_attempts (username, ip_address, succeeded) VALUES (?, ?, ?)')->execute([$username, $ip, $succeeded ? 1 : 0]);
    if ($succeeded) $pdo->prepare('DELETE FROM login_attempts WHERE username = ? AND ip_address = ?')->execute([$username, $ip]);
}

function notification_settings(PDO $pdo): array
{
    $settings = [
        'manager_notification_email' => 'hashunique8@gmail.com',
        'mail_sender_name' => 'International Trend Unisex',
        'smtp_password_encrypted' => '',
        'sale_receipt_email_enabled' => '1',
        'stock_added_notice_enabled' => '1',
        'stock_added_email_enabled' => '1',
        'low_stock_email_enabled' => '1',
        'low_stock_threshold' => '4',
    ];
    $stmt = $pdo->query(
        "SELECT setting_key, setting_value FROM app_settings
         WHERE setting_key IN ('manager_notification_email', 'mail_sender_name', 'smtp_password_encrypted', 'sale_receipt_email_enabled', 'stock_added_notice_enabled', 'stock_added_email_enabled', 'low_stock_email_enabled', 'low_stock_threshold')"
    );
    foreach ($stmt->fetchAll() as $row) {
        $settings[$row['setting_key']] = (string)$row['setting_value'];
    }
    return $settings;
}

function branding_settings(PDO $pdo): array
{
    $defaults = ['system_name' => 'International Trend Unisex', 'system_logo_path' => '/assets/shop-symbol.png', 'shop_name' => 'International Trend Unisex', 'shop_logo_path' => '/assets/shop-logo.png'];
    $stmt = $pdo->query("SELECT setting_key, setting_value FROM app_settings WHERE setting_key IN ('system_name', 'system_logo_path', 'shop_name', 'shop_logo_path')");
    foreach ($stmt->fetchAll() as $row) $defaults[$row['setting_key']] = (string)$row['setting_value'];
    return $defaults;
}

function app_encryption_key(): string
{
    $key = getenv('APP_ENCRYPTION_KEY') ?: '';
    if (!preg_match('/^[a-f0-9]{64}$/i', $key)) {
        throw new RuntimeException('APP_ENCRYPTION_KEY must be configured as 64 hexadecimal characters.');
    }
    return hex2bin($key);
}

function encrypt_smtp_password(string $password): string
{
    $nonce = random_bytes(12);
    $tag = '';
    $encrypted = openssl_encrypt($password, 'aes-256-gcm', app_encryption_key(), OPENSSL_RAW_DATA, $nonce, $tag);
    if ($encrypted === false) {
        throw new RuntimeException('Could not securely encrypt the Gmail App Password.');
    }
    return base64_encode($nonce . $tag . $encrypted);
}

function smtp_password(PDO $pdo): string
{
    $stmt = $pdo->prepare("SELECT setting_value FROM app_settings WHERE setting_key = 'smtp_password_encrypted'");
    $stmt->execute();
    $stored = (string)($stmt->fetchColumn() ?: '');
    if ($stored !== '') {
        $payload = base64_decode($stored, true);
        if ($payload === false || strlen($payload) < 29) {
            throw new RuntimeException('The saved Gmail App Password is invalid. Enter it again in manager settings.');
        }
        $password = openssl_decrypt(
            substr($payload, 28),
            'aes-256-gcm',
            app_encryption_key(),
            OPENSSL_RAW_DATA,
            substr($payload, 0, 12),
            substr($payload, 12, 16)
        );
        if ($password === false) {
            throw new RuntimeException('The saved Gmail App Password cannot be decrypted. Enter it again in manager settings.');
        }
        return $password;
    }
    return getenv('APP_SMTP_PASSWORD') ?: '';
}

function smtp_expect($socket, array $expectedCodes): string
{
    $response = '';
    do {
        $line = fgets($socket, 515);
        if ($line === false) {
            throw new RuntimeException('Gmail SMTP connection closed unexpectedly.');
        }
        $response .= $line;
    } while (strlen($line) >= 4 && $line[3] === '-');
    $code = (int)substr($line, 0, 3);
    if (!in_array($code, $expectedCodes, true)) {
        throw new RuntimeException('Gmail SMTP rejected a command with response ' . $code . '.');
    }
    return $response;
}

function smtp_command($socket, string $command, array $expectedCodes): string
{
    if (fwrite($socket, $command . "\r\n") === false) {
        throw new RuntimeException('Could not write to Gmail SMTP connection.');
    }
    return smtp_expect($socket, $expectedCodes);
}

function save_notification_email(
    string $recipient,
    string $subject,
    string $html,
    ?string $image = null,
    string $imageMime = 'image/png',
    string $imageFilename = 'sales-receipt.png'
): bool
{
    $from = getenv('APP_MAIL_FROM') ?: (getenv('APP_SMTP_USERNAME') ?: '');
    $username = getenv('APP_SMTP_USERNAME') ?: $from;
    try {
        $password = preg_replace('/\s+/', '', smtp_password(db()));
    } catch (RuntimeException $e) {
        error_log('Gmail SMTP notification configuration error: ' . $e->getMessage());
        return false;
    }
    $host = getenv('APP_SMTP_HOST') ?: 'smtp.gmail.com';
    $port = (int)(getenv('APP_SMTP_PORT') ?: 587);
    $encryption = strtolower(getenv('APP_SMTP_ENCRYPTION') ?: 'tls');
    $senderName = str_replace(["\r", "\n"], '', notification_settings(db())['mail_sender_name']);
    $encodedSenderName = '=?UTF-8?B?' . base64_encode($senderName) . '?=';
    if (!filter_var($recipient, FILTER_VALIDATE_EMAIL) || !filter_var($from, FILTER_VALIDATE_EMAIL) ||
        !filter_var($username, FILTER_VALIDATE_EMAIL) || $password === '' ||
        ($image !== null && ($imageMime !== 'image/png' || !str_ends_with(strtolower($imageFilename), '.png') || !str_starts_with($image, "\x89PNG\r\n\x1a\n"))) ||
        !preg_match('/^[a-z0-9.-]+$/i', $host) || $port < 1 || $port > 65535 ||
        !in_array($encryption, ['tls', 'ssl'], true)) {
        error_log('Notification email was not sent: configure valid Gmail SMTP settings and a valid PNG attachment.');
        return false;
    }
    $subject = trim(str_replace(["\r", "\n"], '', $subject));
    $transport = $encryption === 'ssl' ? 'ssl://' : 'tcp://';
    $context = stream_context_create(['ssl' => ['verify_peer' => true, 'verify_peer_name' => true]]);
    try {
        $socket = stream_socket_client(
            $transport . $host . ':' . $port,
            $errorCode,
            $errorMessage,
            20,
            STREAM_CLIENT_CONNECT,
            $context
        );
        if ($socket === false) {
            throw new RuntimeException('Could not connect to Gmail SMTP: ' . $errorMessage . ' (' . $errorCode . ').');
        }
        stream_set_timeout($socket, 20);
        smtp_expect($socket, [220]);
        $senderDomain = substr(strrchr($from, '@') ?: '', 1);
        $domain = preg_match('/^[a-z0-9.-]+$/i', $senderDomain) ? $senderDomain : 'localhost';
        smtp_command($socket, 'EHLO ' . $domain, [250]);
        if ($encryption === 'tls') {
            smtp_command($socket, 'STARTTLS', [220]);
            if (stream_socket_enable_crypto($socket, true, STREAM_CRYPTO_METHOD_TLS_CLIENT) !== true) {
                throw new RuntimeException('Could not establish TLS encryption with Gmail SMTP.');
            }
            smtp_command($socket, 'EHLO ' . $domain, [250]);
        }
        smtp_command($socket, 'AUTH LOGIN', [334]);
        smtp_command($socket, base64_encode($username), [334]);
        smtp_command($socket, base64_encode($password), [235]);
        smtp_command($socket, 'MAIL FROM:<' . $from . '>', [250]);
        smtp_command($socket, 'RCPT TO:<' . $recipient . '>', [250, 251]);
        smtp_command($socket, 'DATA', [354]);

        $boundary = 'itu_' . bin2hex(random_bytes(16));
        $alternativeBoundary = 'itu_alt_' . bin2hex(random_bytes(16));
        $plainTextHtml = preg_replace('/<(?:br|\/p|\/tr|\/h[1-6]|\/li)\b[^>]*>/i', "\n", $html);
        $plainText = html_entity_decode(strip_tags($plainTextHtml ?? $html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $plainText = trim(preg_replace('/[ \t]+\n|\n[ \t]+/', "\n", $plainText) ?? $plainText);
        $body = "--{$boundary}\r\nContent-Type: multipart/alternative; boundary=\"{$alternativeBoundary}\"\r\n\r\n" .
            "--{$alternativeBoundary}\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n" .
            chunk_split(base64_encode($plainText)) . "\r\n" .
            "--{$alternativeBoundary}\r\nContent-Type: text/html; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n" .
            chunk_split(base64_encode($html)) . "\r\n" .
            "--{$alternativeBoundary}--\r\n";
        if ($image !== null) {
            $body .= "--{$boundary}\r\nContent-Type: {$imageMime}; name=\"{$imageFilename}\"\r\n" .
                "Content-Transfer-Encoding: base64\r\nContent-Disposition: attachment; filename=\"{$imageFilename}\"\r\n\r\n" .
                chunk_split(base64_encode($image)) . "\r\n";
        }
        $body .= "--{$boundary}--";
        $headers = [
            'Date: ' . date(DATE_RFC2822),
            'From: ' . $encodedSenderName . ' <' . $from . '>',
            'Reply-To: ' . $from,
            'To: ' . $recipient,
            'Subject: ' . $subject,
            'MIME-Version: 1.0',
            'Content-Type: multipart/mixed; boundary="' . $boundary . '"',
        ];
        $message = implode("\r\n", $headers) . "\r\n\r\n" . $body;
        $message = preg_replace('/(^|\r\n)\./', '$1..', $message);
        if (fwrite($socket, $message . "\r\n.\r\n") === false) {
            throw new RuntimeException('Could not send the email content through Gmail SMTP.');
        }
        smtp_expect($socket, [250]);
        smtp_command($socket, 'QUIT', [221]);
        fclose($socket);
        return true;
    } catch (Throwable $e) {
        if (isset($socket) && is_resource($socket)) {
            fclose($socket);
        }
        error_log('Gmail SMTP notification failed: ' . $e->getMessage());
        return false;
    }
}

function email_escape(mixed $value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function sale_receipt_email(PDO $pdo, int $saleId): string
{
    $stmt = $pdo->prepare(
        'SELECT s.receipt_number, s.sold_at, s.subtotal, s.discount_total, s.grand_total, s.currency,
                u.full_name AS employee_name, b.name AS branch_name
         FROM sales s JOIN users u ON u.id = s.employee_id JOIN branches b ON b.id = s.branch_id
         WHERE s.id = ?'
    );
    $stmt->execute([$saleId]);
    $sale = $stmt->fetch();
    if (!$sale) {
        throw new RuntimeException('Completed sale was not available for receipt email.');
    }
    $stmt = $pdo->prepare(
        'SELECT product_name_snapshot, color_snapshot, size_snapshot, quantity, unit_price, line_total
         FROM sale_items WHERE sale_id = ? ORDER BY id'
    );
    $stmt->execute([$saleId]);
    $items = $stmt->fetchAll();
    $lines = '';
    foreach ($items as $item) {
        $name = email_escape($item['product_name_snapshot']);
        $variant = trim((string)$item['color_snapshot'] . ' ' . (string)$item['size_snapshot']);
        $lines .= '<tr><td style="padding:8px;border-bottom:1px solid #e5e9eb">' . $name .
            ($variant !== '' ? '<br><small>' . email_escape($variant) . '</small>' : '') .
            '</td><td style="padding:8px;border-bottom:1px solid #e5e9eb;text-align:center">' . (int)$item['quantity'] .
            '</td><td style="padding:8px;border-bottom:1px solid #e5e9eb;text-align:right">' .
            email_escape(number_format((float)$item['line_total'], 2)) . ' ' . email_escape($sale['currency']) . '</td></tr>';
    }
    return '<!doctype html><html><body style="font-family:Arial,sans-serif;color:#20323d">' .
        '<h2>International Trend Unisex - Sales receipt</h2>' .
        '<p><strong>Receipt:</strong> ' . email_escape($sale['receipt_number']) .
        '<br><strong>Date:</strong> ' . email_escape($sale['sold_at']) .
        '<br><strong>Branch:</strong> ' . email_escape($sale['branch_name']) .
        '<br><strong>Served by:</strong> ' . email_escape($sale['employee_name']) . '</p>' .
        '<table style="width:100%;border-collapse:collapse"><thead><tr><th style="text-align:left;padding:8px">Item</th><th>Qty</th><th style="text-align:right">Total</th></tr></thead><tbody>' . $lines . '</tbody></table>' .
        '<p style="text-align:right">Subtotal: ' . email_escape(number_format((float)$sale['subtotal'], 2)) . ' ' . email_escape($sale['currency']) .
        '<br>Discount: ' . email_escape(number_format((float)$sale['discount_total'], 2)) . ' ' . email_escape($sale['currency']) .
        '<br><strong>Total: ' . email_escape(number_format((float)$sale['grand_total'], 2)) . ' ' . email_escape($sale['currency']) . '</strong></p>' .
        '<p>Thank you.</p></body></html>';
}

function customer_order_data(PDO $pdo, int $orderId): array
{
    $stmt = $pdo->prepare(
        'SELECT o.order_number, o.created_at, o.expires_at, o.subtotal, o.grand_total,
                c.username, c.full_name, c.phone, b.name AS branch_name
         FROM customer_orders o
         JOIN customers c ON c.id = o.customer_id
         JOIN branches b ON b.id = o.branch_id
         WHERE o.id = ?'
    );
    $stmt->execute([$orderId]);
    $order = $stmt->fetch();
    if (!$order) {
        throw new RuntimeException('Customer order was not available for its email notification.');
    }
    $stmt = $pdo->prepare(
        'SELECT product_name_snapshot, sku_snapshot, color_snapshot, size_snapshot,
                quantity, unit_price, line_total
         FROM customer_order_items WHERE order_id = ? ORDER BY id'
    );
    $stmt->execute([$orderId]);
    $items = $stmt->fetchAll();
    if (!$items) {
        throw new RuntimeException('Customer order has no items to include in its email.');
    }
    return ['order' => $order, 'items' => $items];
}

function customer_order_email_html(PDO $pdo, int $orderId): string
{
    $data = customer_order_data($pdo, $orderId);
    $order = $data['order'];
    $rows = '';
    foreach ($data['items'] as $item) {
        $variant = trim((string)$item['color_snapshot'] . ' ' . (string)$item['size_snapshot']);
        $rows .= '<tr><td style="padding:8px;border-bottom:1px solid #e5e9eb">' .
            email_escape($item['product_name_snapshot']) .
            ($variant !== '' ? '<br><small>' . email_escape($variant) . '</small>' : '') .
            '<br><small>SKU: ' . email_escape($item['sku_snapshot']) . '</small></td>' .
            '<td style="padding:8px;border-bottom:1px solid #e5e9eb;text-align:center">' . (int)$item['quantity'] . '</td>' .
            '<td style="padding:8px;border-bottom:1px solid #e5e9eb;text-align:right">' .
            email_escape(number_format((float)$item['line_total'], 2)) . ' TZS</td></tr>';
    }
    $phone = preg_replace('/\D+/', '', (string)$order['phone']);
    return '<!doctype html><html><body style="font-family:Arial,sans-serif;color:#20323d">' .
        '<h2>New customer order - International Trend Unisex</h2>' .
        '<p><strong>Order:</strong> ' . email_escape($order['order_number']) .
        '<br><strong>Customer:</strong> ' . email_escape($order['full_name']) . ' (@' . email_escape($order['username']) . ')' .
        '<br><strong>WhatsApp:</strong> <a href="https://wa.me/' . email_escape($phone) . '">' . email_escape($order['phone']) . '</a>' .
        '<br><strong>Branch:</strong> ' . email_escape($order['branch_name']) .
        '<br><strong>Placed:</strong> ' . email_escape($order['created_at']) .
        '<br><strong>Reserved until:</strong> ' . email_escape($order['expires_at']) . '</p>' .
        '<table style="width:100%;border-collapse:collapse"><thead><tr><th style="text-align:left;padding:8px">Item</th><th>Qty</th><th style="text-align:right">Total</th></tr></thead><tbody>' . $rows . '</tbody></table>' .
        '<p style="text-align:right"><strong>Order total: ' . email_escape(number_format((float)$order['grand_total'], 2)) . ' TZS</strong></p>' .
        '<p>Stock is reserved for 24 hours. Contact the customer to confirm payment and fulfilment.</p></body></html>';
}

function wrap_png_text(string $value, int $maxCharacters): array
{
    $words = preg_split('/\s+/u', trim($value), -1, PREG_SPLIT_NO_EMPTY);
    if ($words === false) {
        $words = [trim($value)];
    }
    $lines = [];
    $line = '';
    foreach ($words as $word) {
        $chars = preg_split('//u', $word, -1, PREG_SPLIT_NO_EMPTY);
        if ($chars === false) {
            $chars = str_split($word);
        }
        while (count($chars) > $maxCharacters) {
            $part = implode('', array_splice($chars, 0, $maxCharacters));
            if ($line !== '') {
                $lines[] = $line;
                $line = '';
            }
            $lines[] = $part;
        }
        $word = implode('', $chars);
        $candidate = $line === '' ? $word : $line . ' ' . $word;
        $candidateChars = preg_split('//u', $candidate, -1, PREG_SPLIT_NO_EMPTY);
        if (count($candidateChars === false ? str_split($candidate) : $candidateChars) > $maxCharacters) {
            if ($line !== '') {
                $lines[] = $line;
            }
            $line = $word;
        } else {
            $line = $candidate;
        }
    }
    if ($line !== '' || !$lines) {
        $lines[] = $line;
    }
    return $lines;
}

function customer_order_image(PDO $pdo, int $orderId): array
{
    if (!function_exists('imagecreatetruecolor') || !function_exists('imagepng') || !function_exists('imagettftext')) {
        throw new RuntimeException('PHP GD and TrueType text support are required to create customer order PNGs.');
    }
    $font = null;
    foreach (['C:/Windows/Fonts/arial.ttf', '/usr/share/fonts/truetype/dejavu/DejaVuSans.ttf'] as $candidate) {
        if (is_file($candidate)) {
            $font = $candidate;
            break;
        }
    }
    if ($font === null) {
        throw new RuntimeException('A TrueType font is required to create the customer order PNG.');
    }
    $data = customer_order_data($pdo, $orderId);
    $order = $data['order'];
    $rows = [];
    $height = 315;
    foreach ($data['items'] as $item) {
        $nameLines = wrap_png_text((string)$item['product_name_snapshot'], 68);
        $variant = trim((string)$item['color_snapshot'] . ' ' . (string)$item['size_snapshot']);
        $rows[] = ['item' => $item, 'name_lines' => $nameLines, 'variant' => $variant, 'height' => max(72, count($nameLines) * 23 + 43)];
        $height += max(72, count($nameLines) * 23 + 43);
    }
    $height += 105;
    $width = 1100;
    $image = imagecreatetruecolor($width, $height);
    if ($image === false) {
        throw new RuntimeException('Could not create the customer order PNG.');
    }
    $white = imagecolorallocate($image, 255, 255, 255);
    $ink = imagecolorallocate($image, 32, 50, 61);
    $muted = imagecolorallocate($image, 117, 130, 138);
    $accent = imagecolorallocate($image, 11, 141, 115);
    $border = imagecolorallocate($image, 220, 229, 231);
    imagefill($image, 0, 0, $white);
    imagerectangle($image, 16, 16, $width - 17, $height - 17, $border);
    $draw = static function (string $text, int $size, int $x, int $y, int $color) use ($image, $font): void {
        if (imagettftext($image, $size, 0, $x, $y, $color, $font, $text) === false) {
            throw new RuntimeException('Could not draw text on the customer order PNG.');
        }
    };
    $draw('INTERNATIONAL TREND UNISEX - CUSTOMER ORDER', 23, 45, 63, $ink);
    $draw('Order ' . (string)$order['order_number'] . '  |  ' . (string)$order['created_at'], 16, 45, 98, $muted);
    $draw('Customer: ' . (string)$order['full_name'] . ' (@' . (string)$order['username'] . ')', 16, 45, 133, $ink);
    $draw('WhatsApp: ' . (string)$order['phone'] . '  |  Branch: ' . (string)$order['branch_name'], 16, 45, 163, $ink);
    $draw('Reserved until ' . (string)$order['expires_at'], 14, 45, 191, $muted);
    imageline($image, 45, 216, $width - 45, 216, $border);
    $y = 252;
    foreach ($rows as $row) {
        $item = $row['item'];
        foreach ($row['name_lines'] as $line) {
            $draw($line, 16, 45, $y, $ink);
            $y += 22;
        }
        $variant = trim($row['variant'] . '  SKU ' . (string)$item['sku_snapshot']);
        $draw('Qty ' . (int)$item['quantity'] . ($variant !== '' ? '  |  ' . $variant : ''), 13, 45, $y + 3, $muted);
        $draw(number_format((float)$item['line_total'], 2) . ' TZS', 15, 850, $y, $ink);
        $y += max(48, $row['height'] - count($row['name_lines']) * 22);
        imageline($image, 45, $y - 10, $width - 45, $y - 10, $border);
    }
    $y += 34;
    $draw('TOTAL', 20, 45, $y, $accent);
    $draw(number_format((float)$order['grand_total'], 2) . ' TZS', 20, 850, $y, $accent);
    ob_start();
    try {
        if (!imagepng($image)) {
            throw new RuntimeException('Could not encode the customer order as a PNG.');
        }
        $png = ob_get_contents();
        if ($png === false) {
            throw new RuntimeException('Could not read the generated customer order PNG.');
        }
    } finally {
        ob_end_clean();
        imagedestroy($image);
    }
    return ['data' => $png, 'mime' => 'image/png', 'filename' => 'customer-order-' . (string)$order['order_number'] . '.png'];
}

function enqueue_sale_receipt_email(PDO $pdo, int $saleId, string $recipient): int
{
    $stmt = $pdo->prepare(
        "INSERT INTO receipt_email_outbox (sale_id, recipient, subject)
         VALUES (?, ?, ?)
         ON DUPLICATE KEY UPDATE id = LAST_INSERT_ID(id)"
    );
    $stmt->execute([$saleId, $recipient, 'Sales receipt - International Trend Unisex']);
    return (int)$pdo->lastInsertId();
}

function process_receipt_email_outbox(PDO $pdo, int $limit = 1, ?int $onlyId = null): int
{
    $whereId = $onlyId === null ? '' : ' AND id = ?';
    $stmt = $pdo->prepare(
        "SELECT id, sale_id, recipient, attempts
         FROM receipt_email_outbox
         WHERE ((status = 'pending' AND next_attempt_at <= NOW())
            OR (status = 'sending' AND updated_at < DATE_SUB(NOW(), INTERVAL 5 MINUTE))){$whereId}
         ORDER BY id
         LIMIT " . max(1, min(10, $limit))
    );
    $stmt->execute($onlyId === null ? [] : [$onlyId]);
    $processed = 0;
    foreach ($stmt->fetchAll() as $message) {
        $claim = $pdo->prepare(
            "UPDATE receipt_email_outbox
             SET status = 'sending', attempts = attempts + 1
             WHERE id = ? AND (
                 (status = 'pending' AND next_attempt_at <= NOW())
                 OR (status = 'sending' AND updated_at < DATE_SUB(NOW(), INTERVAL 5 MINUTE))
             )"
        );
        $claim->execute([(int)$message['id']]);
        if ($claim->rowCount() !== 1) {
            continue;
        }
        $processed++;
        try {
            $saleId = (int)$message['sale_id'];
            $image = sale_receipt_image($pdo, $saleId);
            if ($image['mime'] !== 'image/png' || !str_starts_with($image['data'], "\x89PNG\r\n\x1a\n")) {
                throw new RuntimeException('Receipt attachment was not a valid PNG.');
            }
            $receiptStmt = $pdo->prepare('SELECT receipt_number FROM sales WHERE id = ?');
            $receiptStmt->execute([$saleId]);
            $receiptNumber = $receiptStmt->fetchColumn();
            if ($receiptNumber === false) {
                throw new RuntimeException('Sale for receipt email no longer exists.');
            }
            $subject = 'Sales receipt ' . $receiptNumber . ' - International Trend Unisex';
            $sent = save_notification_email(
                (string)$message['recipient'],
                $subject,
                sale_receipt_email($pdo, $saleId),
                $image['data'],
                'image/png',
                'sales-receipt.png'
            );
            if (!$sent) {
                throw new RuntimeException('Gmail did not accept the receipt email.');
            }
            $pdo->prepare(
                "UPDATE receipt_email_outbox
                 SET status = 'sent', subject = ?, last_error = NULL, sent_at = NOW()
                 WHERE id = ?"
            )->execute([$subject, (int)$message['id']]);
        } catch (Throwable $e) {
            $attempt = (int)$message['attempts'] + 1;
            $delaySeconds = min(3600, 30 * (2 ** min(7, $attempt - 1)));
            $pdo->prepare(
                "UPDATE receipt_email_outbox
                 SET status = 'pending',
                     next_attempt_at = DATE_ADD(NOW(), INTERVAL ? SECOND),
                     last_error = ?
                 WHERE id = ?"
            )->execute([$delaySeconds, substr($e->getMessage(), 0, 255), (int)$message['id']]);
            error_log('Receipt email queued for retry (outbox id ' . (int)$message['id'] . '): ' . $e->getMessage());
        }
    }
    return $processed;
}

function enqueue_customer_order_email(PDO $pdo, int $orderId, string $recipient): int
{
    $stmt = $pdo->prepare(
        'INSERT INTO customer_order_email_outbox (order_id, recipient) VALUES (?, ?)'
    );
    $stmt->execute([$orderId, $recipient]);
    return (int)$pdo->lastInsertId();
}

function enqueue_manager_email(PDO $pdo, string $recipient, string $subject, string $html): int
{
    $stmt = $pdo->prepare(
        'INSERT INTO manager_email_outbox (recipient, subject, html_body) VALUES (?, ?, ?)'
    );
    $stmt->execute([$recipient, $subject, $html]);
    return (int)$pdo->lastInsertId();
}

function process_manager_email_outbox(PDO $pdo, int $limit = 10): int
{
    $stmt = $pdo->prepare(
        "SELECT id, recipient, subject, html_body, attempts
         FROM manager_email_outbox
         WHERE (status = 'pending' AND next_attempt_at <= NOW())
            OR (status = 'sending' AND updated_at < DATE_SUB(NOW(), INTERVAL 5 MINUTE))
         ORDER BY id
         LIMIT " . max(1, min(50, $limit))
    );
    $stmt->execute();
    $processed = 0;
    foreach ($stmt->fetchAll() as $message) {
        $claim = $pdo->prepare(
            "UPDATE manager_email_outbox
             SET status = 'sending', attempts = attempts + 1
             WHERE id = ? AND (
                 (status = 'pending' AND next_attempt_at <= NOW())
                 OR (status = 'sending' AND updated_at < DATE_SUB(NOW(), INTERVAL 5 MINUTE))
             )"
        );
        $claim->execute([(int)$message['id']]);
        if ($claim->rowCount() !== 1) {
            continue;
        }
        $processed++;
        try {
            if (!save_notification_email(
                (string)$message['recipient'],
                (string)$message['subject'],
                (string)$message['html_body']
            )) {
                throw new RuntimeException('Gmail did not accept the manager notification email.');
            }
            $pdo->prepare(
                "UPDATE manager_email_outbox
                 SET status = 'sent', last_error = NULL, sent_at = NOW()
                 WHERE id = ?"
            )->execute([(int)$message['id']]);
        } catch (Throwable $e) {
            $attempt = (int)$message['attempts'] + 1;
            $delaySeconds = min(3600, 30 * (2 ** min(7, $attempt - 1)));
            $pdo->prepare(
                "UPDATE manager_email_outbox
                 SET status = 'pending',
                     next_attempt_at = DATE_ADD(NOW(), INTERVAL ? SECOND),
                     last_error = ?
                 WHERE id = ?"
            )->execute([$delaySeconds, substr($e->getMessage(), 0, 255), (int)$message['id']]);
            error_log('Manager email queued for retry (outbox id ' . (int)$message['id'] . '): ' . $e->getMessage());
        }
    }
    return $processed;
}

function process_customer_order_email_outbox(PDO $pdo, int $limit = 1, ?int $onlyId = null): int
{
    $whereId = $onlyId === null ? '' : ' AND id = ?';
    $stmt = $pdo->prepare(
        "SELECT id, order_id, recipient, attempts
         FROM customer_order_email_outbox
         WHERE ((status = 'pending' AND next_attempt_at <= NOW())
            OR (status = 'sending' AND updated_at < DATE_SUB(NOW(), INTERVAL 5 MINUTE))){$whereId}
         ORDER BY id
         LIMIT " . max(1, min(10, $limit))
    );
    $stmt->execute($onlyId === null ? [] : [$onlyId]);
    $processed = 0;
    foreach ($stmt->fetchAll() as $message) {
        $claim = $pdo->prepare(
            "UPDATE customer_order_email_outbox
             SET status = 'sending', attempts = attempts + 1
             WHERE id = ? AND (
                 (status = 'pending' AND next_attempt_at <= NOW())
                 OR (status = 'sending' AND updated_at < DATE_SUB(NOW(), INTERVAL 5 MINUTE))
             )"
        );
        $claim->execute([(int)$message['id']]);
        if ($claim->rowCount() !== 1) {
            continue;
        }
        $processed++;
        try {
            $orderId = (int)$message['order_id'];
            $image = customer_order_image($pdo, $orderId);
            if ($image['mime'] !== 'image/png' || !str_starts_with($image['data'], "\x89PNG\r\n\x1a\n")) {
                throw new RuntimeException('Customer order attachment was not a valid PNG.');
            }
            $data = customer_order_data($pdo, $orderId);
            $subject = 'Customer order ' . (string)$data['order']['order_number'] . ' - International Trend Unisex';
            $sent = save_notification_email(
                (string)$message['recipient'],
                $subject,
                customer_order_email_html($pdo, $orderId),
                $image['data'],
                'image/png',
                $image['filename']
            );
            if (!$sent) {
                throw new RuntimeException('Gmail did not accept the customer order email.');
            }
            $pdo->prepare(
                "UPDATE customer_order_email_outbox
                 SET status = 'sent', last_error = NULL, sent_at = NOW()
                 WHERE id = ?"
            )->execute([(int)$message['id']]);
        } catch (Throwable $e) {
            $attempt = (int)$message['attempts'] + 1;
            $delaySeconds = min(3600, 30 * (2 ** min(7, $attempt - 1)));
            $pdo->prepare(
                "UPDATE customer_order_email_outbox
                 SET status = 'pending',
                     next_attempt_at = DATE_ADD(NOW(), INTERVAL ? SECOND),
                     last_error = ?
                 WHERE id = ?"
            )->execute([$delaySeconds, substr($e->getMessage(), 0, 255), (int)$message['id']]);
            error_log('Customer order email queued for retry (outbox id ' . (int)$message['id'] . '): ' . $e->getMessage());
        }
    }
    return $processed;
}

function send_stock_added_alert(PDO $pdo, array $items, array $settings): ?bool
{
    if (!$items || $settings['stock_added_email_enabled'] !== '1') {
        return null;
    }
    $stmt = $pdo->prepare(
        'SELECT p.name AS product_name, co.name AS color, si.name AS size, b.name AS branch_name
         FROM product_variants v JOIN products p ON p.id = v.product_id
         LEFT JOIN colors co ON co.id = v.color_id LEFT JOIN sizes si ON si.id = v.size_id
         JOIN branches b ON b.id = ? WHERE v.id = ?'
    );
    $rows = '';
    foreach ($items as $item) {
        $stmt->execute([(int)$item['branch_id'], (int)$item['variant_id']]);
        $product = $stmt->fetch();
        if (!$product) {
            continue;
        }
        $name = email_escape($product['product_name']);
        $variant = trim((string)($product['color'] ?? '') . ' ' . (string)($product['size'] ?? ''));
        $rows .= '<tr><td style="padding:8px;border-bottom:1px solid #e5e9eb">' . $name .
            ($variant !== '' ? '<br><small>' . email_escape($variant) . '</small>' : '') .
            '</td><td style="padding:8px;border-bottom:1px solid #e5e9eb">' . email_escape($product['branch_name']) .
            '</td><td style="padding:8px;border-bottom:1px solid #e5e9eb;text-align:right">+' . (int)$item['change'] .
            '</td><td style="padding:8px;border-bottom:1px solid #e5e9eb;text-align:right">' . (int)$item['quantity'] . '</td></tr>';
    }
    if ($rows === '') {
        error_log('Restock email was not sent: no matching product details were available.');
        return false;
    }
    $html = '<!doctype html><html><body style="font-family:Arial,sans-serif;color:#20323d">' .
        '<h2>Stock restocked - International Trend Unisex</h2><p>Stock has been added to the following products:</p>' .
        '<table style="width:100%;border-collapse:collapse"><thead><tr><th style="text-align:left;padding:8px">Product</th><th style="text-align:left;padding:8px">Branch</th><th style="text-align:right;padding:8px">Added</th><th style="text-align:right;padding:8px">New stock</th></tr></thead><tbody>' .
        $rows . '</tbody></table></body></html>';
    enqueue_manager_email(
        $pdo,
        $settings['manager_notification_email'],
        'Stock restocked - International Trend Unisex',
        $html
    );
    return true;
}

function sale_receipt_svg(PDO $pdo, int $saleId): string
{
    $stmt = $pdo->prepare(
        'SELECT s.receipt_number, s.sold_at, s.subtotal, s.discount_total, s.grand_total, s.currency,
                u.full_name AS employee_name, b.name AS branch_name
         FROM sales s JOIN users u ON u.id = s.employee_id JOIN branches b ON b.id = s.branch_id
         WHERE s.id = ?'
    );
    $stmt->execute([$saleId]);
    $sale = $stmt->fetch();
    if (!$sale) {
        throw new RuntimeException('Completed sale was not available for receipt image.');
    }
    $stmt = $pdo->prepare(
        'SELECT product_name_snapshot, color_snapshot, size_snapshot, quantity, line_total
         FROM sale_items WHERE sale_id = ? ORDER BY id'
    );
    $stmt->execute([$saleId]);
    $items = $stmt->fetchAll();
    $height = 430 + count($items) * 58;
    $text = static fn(string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_XML1, 'UTF-8');
    $lines = '';
    $y = 265;
    foreach ($items as $item) {
        $variant = trim((string)$item['color_snapshot'] . ' ' . (string)$item['size_snapshot']);
        $description = (int)$item['quantity'] . ' x ' . ($variant !== '' ? $variant : 'Item');
        $lines .= '<text x="54" y="' . $y . '" font-size="20" font-weight="700">' . $text((string)$item['product_name_snapshot']) . '</text>' .
            '<text x="54" y="' . ($y + 27) . '" font-size="15" fill="#75828a">' . $text($description) . '</text>' .
            '<text x="586" y="' . ($y + 12) . '" font-size="17" text-anchor="end">' . $text(number_format((float)$item['line_total'], 2)) . '</text>';
        $y += 58;
    }
    $subtotalY = $y + 26;
    $discountY = $subtotalY + 38;
    $totalY = $discountY + 52;
    $height = $totalY + 95;
    return '<svg xmlns="http://www.w3.org/2000/svg" width="640" height="' . $height . '" viewBox="0 0 640 ' . $height . '">' .
        '<rect width="640" height="' . $height . '" rx="22" fill="#ffffff"/><rect x="20" y="20" width="600" height="' . ($height - 40) . '" rx="16" fill="none" stroke="#dce5e7" stroke-width="2"/>' .
        '<g font-family="Arial, sans-serif" fill="#20323d"><text x="320" y="78" text-anchor="middle" font-size="26" font-weight="700">INTERNATIONAL TREND UNISEX</text>' .
        '<text x="320" y="111" text-anchor="middle" font-size="17" fill="#75828a">' . $text((string)$sale['branch_name']) . '</text>' .
        '<text x="54" y="160" font-size="16" fill="#75828a">RECEIPT</text><text x="586" y="160" text-anchor="end" font-size="17" font-weight="700">' . $text((string)$sale['receipt_number']) . '</text>' .
        '<text x="54" y="193" font-size="15" fill="#75828a">' . $text((string)$sale['sold_at']) . ' · ' . $text((string)$sale['employee_name']) . '</text>' .
        '<path d="M54 220H586" stroke="#dce5e7" stroke-width="2"/>' . $lines .
        '<path d="M54 ' . ($subtotalY + 14) . 'H586" stroke="#dce5e7" stroke-width="2"/>' .
        '<text x="54" y="' . $subtotalY . '" font-size="17">Subtotal</text><text x="586" y="' . $subtotalY . '" text-anchor="end" font-size="17">' . $text(number_format((float)$sale['subtotal'], 2)) . ' ' . $text((string)$sale['currency']) . '</text>' .
        '<text x="54" y="' . $discountY . '" font-size="17">Discount</text><text x="586" y="' . $discountY . '" text-anchor="end" font-size="17">' . $text(number_format((float)$sale['discount_total'], 2)) . ' ' . $text((string)$sale['currency']) . '</text>' .
        '<text x="54" y="' . $totalY . '" font-size="21" font-weight="700">TOTAL</text><text x="586" y="' . $totalY . '" text-anchor="end" font-size="21" font-weight="700">' . $text(number_format((float)$sale['grand_total'], 2)) . ' ' . $text((string)$sale['currency']) . '</text>' .
        '<text x="320" y="' . ($totalY + 52) . '" text-anchor="middle" font-size="16" fill="#0b8d73">Thank you for shopping with us!</text></g></svg>';
}

function sale_receipt_image(PDO $pdo, int $saleId): array
{
    if (!function_exists('imagecreatetruecolor') || !function_exists('imagepng')) {
        throw new RuntimeException('PHP GD is required to send receipt images as PNG.');
    }

    $font = null;
    foreach (['C:/Windows/Fonts/arial.ttf', '/usr/share/fonts/truetype/dejavu/DejaVuSans.ttf'] as $candidate) {
        if (is_file($candidate)) {
            $font = $candidate;
            break;
        }
    }
    if ($font === null || !function_exists('imagettftext')) {
        throw new RuntimeException('A TrueType font is required to create the PNG receipt image.');
    }

    $saleStmt = $pdo->prepare(
        'SELECT s.receipt_number, s.sold_at, s.subtotal, s.discount_total, s.grand_total, s.currency,
                u.full_name AS employee_name, b.name AS branch_name
         FROM sales s JOIN users u ON u.id = s.employee_id JOIN branches b ON b.id = s.branch_id WHERE s.id = ?'
    );
    $saleStmt->execute([$saleId]);
    $sale = $saleStmt->fetch();
    $itemsStmt = $pdo->prepare(
        'SELECT product_name_snapshot, color_snapshot, size_snapshot, quantity, line_total FROM sale_items WHERE sale_id = ? ORDER BY id'
    );
    $itemsStmt->execute([$saleId]);
    $items = $itemsStmt->fetchAll();
    if (!$sale) {
        throw new RuntimeException('Completed sale was not available for receipt image.');
    }

    $width = 840;
    $height = 410 + count($items) * 78;
    $receipt = imagecreatetruecolor($width, $height);
    if ($receipt === false) {
        throw new RuntimeException('Could not create the sale receipt image.');
    }
    $white = imagecolorallocate($receipt, 255, 255, 255);
    $ink = imagecolorallocate($receipt, 32, 50, 61);
    $muted = imagecolorallocate($receipt, 117, 130, 138);
    $accent = imagecolorallocate($receipt, 11, 141, 115);
    $border = imagecolorallocate($receipt, 220, 229, 231);
    imagefill($receipt, 0, 0, $white);
    imagerectangle($receipt, 16, 16, $width - 17, $height - 17, $border);
    $draw = static function (string $value, int $size, int $x, int $y, int $color, bool $bold = false) use ($receipt, $font): void {
        if (imagettftext($receipt, $size, 0, $x, $y, $color, $font, $value) === false) {
            throw new RuntimeException('Could not draw text on the sale receipt image.');
        }
    };
    $draw('INTERNATIONAL TREND UNISEX', 25, 50, 70, $ink, true);
    $draw((string)$sale['branch_name'], 16, 50, 102, $muted);
    $draw('RECEIPT ' . (string)$sale['receipt_number'], 18, 50, 148, $ink, true);
    $draw((string)$sale['sold_at'] . '  |  Served by ' . (string)$sale['employee_name'], 14, 50, 176, $muted);
    imageline($receipt, 50, 195, $width - 50, 195, $border);
    $y = 235;
    foreach ($items as $item) {
        $name = substr((string)$item['product_name_snapshot'], 0, 48);
        $variant = trim((string)$item['color_snapshot'] . ' ' . (string)$item['size_snapshot']);
        $draw($name, 17, 50, $y, $ink, true);
        $draw((int)$item['quantity'] . ' x ' . ($variant !== '' ? $variant : 'Item'), 13, 50, $y + 24, $muted);
        $draw(number_format((float)$item['line_total'], 2) . ' ' . (string)$sale['currency'], 16, 570, $y + 9, $ink);
        $y += 78;
    }
    imageline($receipt, 50, $y, $width - 50, $y, $border);
    $y += 32;
    $draw('Subtotal', 16, 50, $y, $muted);
    $draw(number_format((float)$sale['subtotal'], 2) . ' ' . (string)$sale['currency'], 16, 570, $y, $ink);
    $y += 32;
    $draw('Discount', 16, 50, $y, $muted);
    $draw(number_format((float)$sale['discount_total'], 2) . ' ' . (string)$sale['currency'], 16, 570, $y, $ink);
    $y += 46;
    $draw('TOTAL', 20, 50, $y, $accent, true);
    $draw(number_format((float)$sale['grand_total'], 2) . ' ' . (string)$sale['currency'], 20, 570, $y, $accent, true);
    $draw('Thank you for shopping with us!', 15, 50, $y + 42, $accent);

    ob_start();
    try {
        if (!imagepng($receipt)) {
            throw new RuntimeException('Could not encode the sale receipt as PNG.');
        }
        $png = ob_get_contents();
        if ($png === false) {
            throw new RuntimeException('Could not read the generated sale receipt image.');
        }
    } finally {
        ob_end_clean();
        imagedestroy($receipt);
    }
    return ['data' => $png, 'mime' => 'image/png', 'filename' => 'sales-receipt.png'];
}

function low_stock_email(array $items, int $threshold): string
{
    $rows = '';
    foreach ($items as $item) {
        $name = email_escape($item['product_name']);
        $variant = trim((string)($item['color'] ?? '') . ' ' . (string)($item['size'] ?? ''));
        $rows .= '<tr><td style="padding:8px;border-bottom:1px solid #e5e9eb">' . $name .
            ($variant !== '' ? '<br><small>' . email_escape($variant) . '</small>' : '') .
            '</td><td style="padding:8px;border-bottom:1px solid #e5e9eb">' . email_escape($item['branch_name']) .
            '</td><td style="padding:8px;border-bottom:1px solid #e5e9eb;text-align:right">' . (int)$item['quantity'] . '</td></tr>';
    }
    return '<!doctype html><html><body style="font-family:Arial,sans-serif;color:#20323d">' .
        '<h2>Low stock alert</h2><p>The following stock reached ' . $threshold . ' units or fewer:</p>' .
        '<table style="width:100%;border-collapse:collapse"><thead><tr><th style="text-align:left;padding:8px">Product</th><th style="text-align:left;padding:8px">Branch</th><th style="text-align:right;padding:8px">Remaining</th></tr></thead><tbody>' .
        $rows . '</tbody></table></body></html>';
}

function send_low_stock_alert(PDO $pdo, array $items, array $settings): ?bool
{
    if (!$items) return null;
    $threshold = max(0, (int)$settings['low_stock_threshold']);
    $stmt = $pdo->prepare(
        'SELECT p.name AS product_name, co.name AS color, si.name AS size, b.name AS branch_name
         FROM product_variants v JOIN products p ON p.id = v.product_id
         LEFT JOIN colors co ON co.id = v.color_id LEFT JOIN sizes si ON si.id = v.size_id
         JOIN branches b ON b.id = ? WHERE v.id = ?'
    );
    $details = [];
    foreach ($items as $item) {
        $stmt->execute([(int)$item['branch_id'], (int)$item['variant_id']]);
        $product = $stmt->fetch();
        if ($product) {
            $details[] = $product + ['quantity' => (int)$item['quantity']];
        }
    }
    if (!$details) {
        error_log('Low-stock email was not sent: no matching product details were available.');
        return false;
    }
    foreach (array_unique(array_map(static fn(array $item): int => (int)$item['branch_id'], $items)) as $branchId) {
        create_notification($pdo, null, $branchId, 'Low stock alert', 'One or more products reached the reorder threshold.', 'stock');
    }
    if ($settings['low_stock_email_enabled'] !== '1') return null;
    enqueue_manager_email(
        $pdo,
        $settings['manager_notification_email'],
        'Low stock alert - International Trend Unisex',
        low_stock_email($details, $threshold)
    );
    return true;
}

function required_string(array $data, string $key, int $max = 180): string
{
    $value = trim((string)($data[$key] ?? ''));
    if ($value === '' || strlen($value) > $max) {
        respond(['error' => "Please enter a valid {$key}."], 422);
    }
    return $value;
}

function expense_category_labels(): array
{
    return [
        'salary' => 'Staff salaries / wages',
        'rent' => 'Rent',
        'utilities' => 'Utilities',
        'transport' => 'Transport',
        'maintenance' => 'Maintenance',
        'communications' => 'Communications',
        'supplies' => 'Office / shop supplies',
        'other' => 'Other',
    ];
}

function parse_calendar_date(mixed $value, string $label): DateTimeImmutable
{
    if (!is_string($value) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
        respond(['error' => "The {$label} date is invalid."], 422);
    }
    $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
    if (!$date || $date->format('Y-m-d') !== $value) {
        respond(['error' => "The {$label} date is invalid."], 422);
    }
    return $date;
}

function current_branch_filter(array $user): array
{
    if ($user['role'] === 'manager') {
        $branchId = filter_var($_GET['branch_id'] ?? '', FILTER_VALIDATE_INT);
        return [$branchId ?: null, ''];
    }
    return [(int)$user['branch_id'], ' AND i.branch_id = ?'];
}

function require_active_branch(PDO $pdo, int $branchId): void
{
    $stmt = $pdo->prepare('SELECT id FROM branches WHERE id = ? AND is_active = 1');
    $stmt->execute([$branchId]);
    if (!$stmt->fetchColumn()) {
        respond(['error' => 'This branch does not exist or is currently inactive.'], 422);
    }
}

function expire_pending_customer_orders(PDO $pdo): void
{
    $pdo->exec(
        "UPDATE customer_orders
         SET status = 'expired', processed_at = NOW()
         WHERE status = 'pending' AND expires_at <= NOW()"
    );
}

function reserved_customer_order_quantity(PDO $pdo, int $branchId, int $variantId): int
{
    $stmt = $pdo->prepare(
        "SELECT COALESCE(SUM(i.quantity), 0)
         FROM customer_order_items i
         JOIN customer_orders o ON o.id = i.order_id
         WHERE o.branch_id = ? AND i.variant_id = ?
           AND o.status = 'pending' AND o.expires_at > NOW()"
    );
    $stmt->execute([$branchId, $variantId]);
    return (int)$stmt->fetchColumn();
}

function api_dispatch(): never
{
    $pdo = db();
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    $path = rtrim(parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH), '/') ?: '/';
    $data = in_array($method, ['POST', 'PUT', 'PATCH', 'DELETE'], true) ? request_data() : [];

    if ($method === 'GET' && $path === '/api/bootstrap') {
        $hasUsers = (int)$pdo->query('SELECT COUNT(*) FROM users')->fetchColumn() > 0;
        if (empty($_SESSION['csrf_token'])) {
            $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
        }
        $user = $_SESSION['user'] ?? null;
        respond([
            'setup_required' => !$hasUsers,
            'csrf_token' => $_SESSION['csrf_token'],
            'app_name' => branding_settings($pdo)['system_name'],
            'branding' => branding_settings($pdo),
            'user' => $user,
            'catalog' => $user ? catalog_data($pdo) : null,
        ]);
    }

    if ($method === 'GET' && $path === '/api/shop/bootstrap') {
        if (empty($_SESSION['shop_csrf_token'])) {
            $_SESSION['shop_csrf_token'] = bin2hex(random_bytes(32));
        }
        $branches = $pdo->query('SELECT id, name, address, phone FROM branches WHERE is_active = 1 ORDER BY name')->fetchAll();
        $branding = branding_settings($pdo);
        respond([
            'csrf_token' => $_SESSION['shop_csrf_token'],
            'branches' => $branches,
            'currency' => getenv('APP_CURRENCY') ?: 'TZS',
            'branding' => ['name' => $branding['shop_name'], 'logo_path' => $branding['shop_logo_path']],
        ]);
    }

    if ($method === 'GET' && $path === '/api/shop/products') {
        $branchId = filter_var($_GET['branch_id'] ?? '', FILTER_VALIDATE_INT);
        if (!$branchId || $branchId < 1) {
            respond(['error' => 'Choose an active branch to view its available products.'], 422);
        }
        require_active_branch($pdo, (int)$branchId);
        $stmt = $pdo->prepare(
            "SELECT p.id AS product_id, p.name, p.description, p.image_path, p.category_id, c.name AS category,
                    v.id AS variant_id, v.sku, v.selling_price, co.id AS color_id, co.name AS color, co.hex_code,
                    si.id AS size_id, si.name AS size, i.quantity - COALESCE(reserved.quantity, 0) AS quantity,
                    b.id AS branch_id, b.name AS branch_name
             FROM products p
             JOIN categories c ON c.id = p.category_id
             JOIN product_variants v ON v.product_id = p.id AND v.is_active = 1
             JOIN inventory i ON i.variant_id = v.id AND i.branch_id = ?
             JOIN branches b ON b.id = i.branch_id AND b.is_active = 1
             LEFT JOIN colors co ON co.id = v.color_id
             LEFT JOIN sizes si ON si.id = v.size_id
             LEFT JOIN (
                 SELECT oi.variant_id, SUM(oi.quantity) AS quantity
                 FROM customer_order_items oi
                 JOIN customer_orders o ON o.id = oi.order_id
                 WHERE o.branch_id = ? AND o.status = 'pending' AND o.expires_at > NOW()
                 GROUP BY oi.variant_id
             ) reserved ON reserved.variant_id = v.id
             WHERE p.is_active = 1 AND i.quantity > COALESCE(reserved.quantity, 0)
             ORDER BY p.name, p.category_id, p.id, co.name, si.sort_order, si.name"
        );
        $stmt->execute([(int)$branchId, (int)$branchId]);
        $rows = $stmt->fetchAll();
        $products = [];
        foreach ($rows as $row) {
            $productId = (int)$row['product_id'];
            $groupKey = strtolower(trim((string)$row['name'])) . "\0" . (int)$row['category_id'];
            if (!isset($products[$groupKey])) {
                $products[$groupKey] = [
                    'product_id' => $productId,
                    'name' => $row['name'],
                    'description' => $row['description'],
                    'image_path' => $row['image_path'],
                    'image_paths' => [],
                    'gallery_product_id' => $productId,
                    'category' => $row['category'],
                    'category_id' => (int)$row['category_id'],
                    'branch_id' => (int)$row['branch_id'],
                    'branch_name' => $row['branch_name'],
                    'variants_by_option' => [],
                ];
            }
            $colorId = $row['color_id'] === null ? null : (int)$row['color_id'];
            $sizeId = $row['size_id'] === null ? null : (int)$row['size_id'];
            $optionKey = ($colorId ?? 'null') . ':' . ($sizeId ?? 'null');
            if (!isset($products[$groupKey]['variants_by_option'][$optionKey])) {
                $products[$groupKey]['variants_by_option'][$optionKey] = [
                    'variant_id' => (int)$row['variant_id'],
                    'sku' => $row['sku'],
                    'selling_price' => $row['selling_price'],
                    'color_id' => $colorId,
                    'color' => $row['color'],
                    'hex_code' => $row['hex_code'],
                    'size_id' => $sizeId,
                    'size' => $row['size'],
                    'quantity' => 0,
                    'stock_sources' => [],
                ];
            }
            $products[$groupKey]['variants_by_option'][$optionKey]['quantity'] += (int)$row['quantity'];
            $products[$groupKey]['variants_by_option'][$optionKey]['stock_sources'][] = [
                'variant_id' => (int)$row['variant_id'],
                'quantity' => (int)$row['quantity'],
            ];
        }
        if ($products) {
            $productIds = array_values(array_map(
                static fn(array $product): int => (int)$product['gallery_product_id'],
                $products
            ));
            $placeholders = implode(',', array_fill(0, count($productIds), '?'));
            $imageStmt = $pdo->prepare(
                "SELECT product_id, image_path FROM product_images
                 WHERE product_id IN ($placeholders) ORDER BY product_id, sort_order, id"
            );
            $imageStmt->execute($productIds);
            $galleryProducts = [];
            foreach ($products as $groupKey => $product) {
                $galleryProducts[(int)$product['gallery_product_id']] = $groupKey;
            }
            foreach ($imageStmt->fetchAll() as $image) {
                $groupKey = $galleryProducts[(int)$image['product_id']] ?? null;
                if ($groupKey !== null) {
                    $products[$groupKey]['image_paths'][] = $image['image_path'];
                }
            }
            foreach ($products as &$product) {
                if (!$product['image_paths'] && $product['image_path']) {
                    $product['image_paths'][] = $product['image_path'];
                }
                $product['variants'] = array_values($product['variants_by_option']);
                unset($product['variants_by_option'], $product['gallery_product_id'], $product['category_id']);
            }
            unset($product);
        }
        respond(['products' => array_values($products)]);
    }

    if ($method === 'GET' && $path === '/api/customer/me') {
        respond(['customer' => $_SESSION['customer'] ?? null]);
    }

    if ($method === 'POST' && $path === '/api/customer/register') {
        require_shop_csrf();
        $fullName = required_string($data, 'full_name', 160);
        $username = strtolower(required_string($data, 'username', 60));
        $password = (string)($data['password'] ?? '');
        $phone = preg_replace('/[\s().-]+/', '', trim((string)($data['phone'] ?? '')));
        if (!preg_match('/^[a-z0-9._-]{3,60}$/', $username)) {
            respond(['error' => 'Username must be 3 to 60 characters using letters, numbers, dots, underscores, or hyphens.'], 422);
        }
        if (strlen($password) < 10 || strlen($password) > 200) {
            respond(['error' => 'Password must be 10 to 200 characters long.'], 422);
        }
        if (preg_match('/^0[0-9]{9}$/', $phone)) {
            $phone = '+255' . substr($phone, 1);
        } elseif (preg_match('/^255[0-9]{9}$/', $phone)) {
            $phone = '+' . $phone;
        }
        if (!preg_match('/^\+[1-9][0-9]{7,14}$/', $phone)) {
            respond(['error' => 'Enter a valid WhatsApp number, including country code (for example +255712345678).'], 422);
        }
        try {
            $stmt = $pdo->prepare('INSERT INTO customers (username, full_name, phone, password_hash) VALUES (?, ?, ?, ?)');
            $stmt->execute([$username, $fullName, $phone, password_hash($password, PASSWORD_DEFAULT)]);
        } catch (PDOException $e) {
            if ((string)$e->getCode() === '23000') {
                respond(['error' => 'That username is already in use. Choose another username.'], 409);
            }
            throw $e;
        }
        $customer = ['id' => (int)$pdo->lastInsertId(), 'username' => $username, 'full_name' => $fullName, 'phone' => $phone];
        session_regenerate_id(true);
        $_SESSION['customer'] = $customer;
        $_SESSION['shop_csrf_token'] = bin2hex(random_bytes(32));
        respond(['customer' => $customer, 'csrf_token' => $_SESSION['shop_csrf_token']], 201);
    }

    if ($method === 'POST' && $path === '/api/customer/login') {
        require_shop_csrf();
        $username = strtolower(trim((string)($data['username'] ?? '')));
        $stmt = $pdo->prepare('SELECT id, username, full_name, phone, password_hash FROM customers WHERE username = ? AND is_active = 1 LIMIT 1');
        $stmt->execute([$username]);
        $record = $stmt->fetch();
        if (!$record || !password_verify((string)($data['password'] ?? ''), $record['password_hash'])) {
            respond(['error' => 'The customer username or password is incorrect.'], 401);
        }
        unset($record['password_hash']);
        $record['id'] = (int)$record['id'];
        session_regenerate_id(true);
        $_SESSION['customer'] = $record;
        $_SESSION['shop_csrf_token'] = bin2hex(random_bytes(32));
        respond(['customer' => $record, 'csrf_token' => $_SESSION['shop_csrf_token']]);
    }

    if ($method === 'POST' && $path === '/api/customer/logout') {
        require_customer();
        require_shop_csrf();
        unset($_SESSION['customer']);
        $_SESSION['shop_csrf_token'] = bin2hex(random_bytes(32));
        respond(['ok' => true]);
    }

    if ($method === 'POST' && $path === '/api/customer/orders') {
        $customer = require_customer();
        require_shop_csrf();
        $branchId = filter_var($data['branch_id'] ?? '', FILTER_VALIDATE_INT);
        $items = $data['items'] ?? null;
        if (!$branchId || $branchId < 1 || !is_array($items) || count($items) < 1 || count($items) > 50) {
            respond(['error' => 'Choose a branch and add at least one product to your order.'], 422);
        }
        $seenVariants = [];
        $orderItems = [];
        $subtotal = 0.0;
        $pdo->beginTransaction();
        try {
            $branchStmt = $pdo->prepare('SELECT id FROM branches WHERE id = ? AND is_active = 1 FOR UPDATE');
            $branchStmt->execute([(int)$branchId]);
            if (!$branchStmt->fetchColumn()) {
                throw new InvalidArgumentException('This branch is not available. Choose another branch.');
            }
            $stockStmt = $pdo->prepare(
                'SELECT v.id AS variant_id, v.sku, v.selling_price, p.name,
                        p.is_active AS product_active, v.is_active AS variant_active,
                        co.name AS color, si.name AS size, i.quantity
                 FROM inventory i
                 JOIN product_variants v ON v.id = i.variant_id
                 JOIN products p ON p.id = v.product_id
                 LEFT JOIN colors co ON co.id = v.color_id
                 LEFT JOIN sizes si ON si.id = v.size_id
                 WHERE i.branch_id = ? AND v.id = ? FOR UPDATE'
            );
            foreach ($items as $item) {
                if (!is_array($item)) {
                    throw new InvalidArgumentException('The order item data is invalid.');
                }
                $variantId = filter_var($item['variant_id'] ?? '', FILTER_VALIDATE_INT);
                $quantity = filter_var($item['quantity'] ?? '', FILTER_VALIDATE_INT);
                if (!$variantId || !$quantity || $quantity < 1 || isset($seenVariants[$variantId])) {
                    throw new InvalidArgumentException('Each product must have a valid quantity and appear only once.');
                }
                $seenVariants[$variantId] = true;
                $stockStmt->execute([(int)$branchId, (int)$variantId]);
                $product = $stockStmt->fetch();
                if (!$product || (int)$product['product_active'] !== 1 || (int)$product['variant_active'] !== 1) {
                    throw new InvalidArgumentException('One of the selected products is no longer available.');
                }
                $reserved = reserved_customer_order_quantity($pdo, (int)$branchId, (int)$variantId);
                $available = (int)$product['quantity'] - $reserved;
                if ($available < $quantity) {
                    throw new InvalidArgumentException($product['name'] . ' has only ' . max(0, $available) . ' available at this branch.');
                }
                $unitPrice = round((float)$product['selling_price'], 2);
                $lineTotal = round($unitPrice * (int)$quantity, 2);
                $subtotal += $lineTotal;
                $orderItems[] = [
                    'product' => $product,
                    'variant_id' => (int)$variantId,
                    'quantity' => (int)$quantity,
                    'unit_price' => $unitPrice,
                    'line_total' => $lineTotal,
                ];
            }
            if ($subtotal <= 0 || $subtotal > 999999999999.99) {
                throw new InvalidArgumentException('The order total is invalid.');
            }
            $orderNumber = 'WEB-' . date('ymd') . '-' . strtoupper(bin2hex(random_bytes(4)));
            $stmt = $pdo->prepare(
                "INSERT INTO customer_orders (order_number, customer_id, branch_id, subtotal, grand_total, expires_at)
                 VALUES (?, ?, ?, ?, ?, DATE_ADD(NOW(), INTERVAL 24 HOUR))"
            );
            $stmt->execute([$orderNumber, $customer['id'], (int)$branchId, $subtotal, $subtotal]);
            $orderId = (int)$pdo->lastInsertId();
            $itemInsert = $pdo->prepare(
                'INSERT INTO customer_order_items
                    (order_id, variant_id, product_name_snapshot, sku_snapshot, color_snapshot, size_snapshot,
                     quantity, listed_unit_price, unit_price, line_total)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
            );
            foreach ($orderItems as $item) {
                $product = $item['product'];
                $itemInsert->execute([
                    $orderId,
                    $item['variant_id'],
                    $product['name'],
                    $product['sku'],
                    $product['color'],
                    $product['size'],
                    $item['quantity'],
                    $item['unit_price'],
                    $item['unit_price'],
                    $item['line_total'],
                ]);
            }
            $recipient = notification_settings($pdo)['manager_notification_email'];
            $emailId = enqueue_customer_order_email($pdo, $orderId, $recipient);
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            if ($e instanceof InvalidArgumentException) {
                respond(['error' => $e->getMessage()], 422);
            }
            throw $e;
        }
        respond([
            'ok' => true,
            'order_id' => $orderId,
            'order_number' => $orderNumber,
            'grand_total' => $subtotal,
            'expires_at' => date('Y-m-d H:i:s', time() + 86400),
            'email_sent' => false,
            'email_queued' => true,
        ], 201);
    }

    if ($method === 'GET' && $path === '/api/customer/orders') {
        $customer = require_customer();
        expire_pending_customer_orders($pdo);
        $stmt = $pdo->prepare(
            "SELECT o.id, o.order_number, o.status, o.grand_total, o.expires_at, o.created_at, b.name AS branch_name
             FROM customer_orders o JOIN branches b ON b.id = o.branch_id
             WHERE o.customer_id = ?
               AND (o.status <> 'completed' OR o.processed_at >= DATE_SUB(NOW(), INTERVAL 24 HOUR))
             ORDER BY o.id DESC LIMIT 50"
        );
        $stmt->execute([$customer['id']]);
        $orders = $stmt->fetchAll();
        if ($orders) {
            $ids = array_map(static fn(array $order): int => (int)$order['id'], $orders);
            $placeholders = implode(',', array_fill(0, count($ids), '?'));
            $itemsStmt = $pdo->prepare(
                "SELECT order_id, product_name_snapshot, color_snapshot, size_snapshot, quantity, unit_price, line_total
                 FROM customer_order_items WHERE order_id IN ({$placeholders}) ORDER BY id"
            );
            $itemsStmt->execute($ids);
            $itemsByOrder = [];
            foreach ($itemsStmt->fetchAll() as $item) {
                $itemsByOrder[(int)$item['order_id']][] = $item;
            }
            foreach ($orders as &$order) {
                $order['items'] = $itemsByOrder[(int)$order['id']] ?? [];
            }
            unset($order);
        }
        respond(['orders' => $orders]);
    }

    if ($method === 'POST' && $path === '/api/setup') {
        require_csrf();
        if ((int)$pdo->query('SELECT COUNT(*) FROM users')->fetchColumn() > 0) {
            respond(['error' => 'Initial setup is already complete. Please sign in as a manager.'], 409);
        }
        $name = required_string($data, 'full_name');
        $username = strtolower(required_string($data, 'username', 60));
        $password = (string)($data['password'] ?? '');
        if (!preg_match('/^[a-z0-9._-]{3,60}$/', $username)) {
            respond(['error' => 'Username must be at least 3 characters and may contain letters, numbers, dots, underscores, and hyphens.'], 422);
        }
        if (strlen($password) < 10) {
            respond(['error' => 'Password must be at least 10 characters long.'], 422);
        }
        $pdo->beginTransaction();
        try {
            $branch = $pdo->query('SELECT id, name FROM branches WHERE is_active = 1 ORDER BY id LIMIT 1')->fetch();
            if (!$branch) {
                $pdo->prepare('INSERT INTO branches (name, code) VALUES (?, ?)')->execute(['Main Branch', 'MAIN-001']);
                $branch = ['id' => (int)$pdo->lastInsertId(), 'name' => 'Main Branch'];
            }
            $stmt = $pdo->prepare(
                "INSERT INTO users (branch_id, full_name, username, password_hash, role, discount_limit_percent) VALUES (?, ?, ?, ?, 'manager', 100)"
            );
            $stmt->execute([(int)$branch['id'], $name, $username, password_hash($password, PASSWORD_DEFAULT)]);
            $userId = (int)$pdo->lastInsertId();
            $pdo->commit();
            session_regenerate_id(true);
            $_SESSION['user'] = ['id' => $userId, 'full_name' => $name, 'username' => $username, 'role' => 'manager', 'branch_id' => (int)$branch['id'], 'branch_name' => $branch['name'], 'discount_limit_percent' => 100, 'permissions' => default_staff_permissions('manager')];
            $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
            respond(['user' => $_SESSION['user'], 'csrf_token' => $_SESSION['csrf_token']], 201);
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    if ($method === 'POST' && $path === '/api/login') {
        require_csrf();
        $username = strtolower(trim((string)($data['username'] ?? '')));
        $ip = $_SERVER['REMOTE_ADDR'] ?? '';
        if (login_is_locked($pdo, $username, $ip)) {
            respond(['error' => 'Too many failed login attempts. Try again in 15 minutes.'], 429);
        }
        $stmt = $pdo->prepare(
            'SELECT u.id, u.full_name, u.username, u.password_hash, u.role, u.branch_id, u.discount_limit_percent, u.permissions, u.profile_picture_path, b.name AS branch_name
             FROM users u LEFT JOIN branches b ON b.id = u.branch_id
             WHERE u.username = ? AND u.is_active = 1 LIMIT 1'
        );
        $stmt->execute([$username]);
        $record = $stmt->fetch();
        if (!$record || !password_verify((string)($data['password'] ?? ''), $record['password_hash'])) {
            record_login_attempt($pdo, $username, $ip, false);
            respond(['error' => 'The username or password is incorrect.'], 401);
        }
        record_login_attempt($pdo, $username, $ip, true);
        $pdo->prepare('UPDATE users SET last_login_at = NOW() WHERE id = ?')->execute([$record['id']]);
        session_regenerate_id(true);
        unset($record['password_hash']);
        $record['permissions'] = $record['permissions'] ? (json_decode((string)$record['permissions'], true) ?: []) : default_staff_permissions((string)$record['role']);
        $_SESSION['user'] = $record;
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
        audit($pdo, $record, 'login');
        respond(['user' => $record, 'csrf_token' => $_SESSION['csrf_token']]);
    }

    if ($method === 'POST' && $path === '/api/logout') {
        require_user();
        require_csrf();
        $_SESSION = [];
        if (ini_get('session.use_cookies')) {
            $params = session_get_cookie_params();
            setcookie(session_name(), '', time() - 42000, $params['path'], $params['domain'], $params['secure'], $params['httponly']);
        }
        session_destroy();
        respond(['ok' => true]);
    }

    if ($method === 'GET' && $path === '/api/me') {
        respond(['user' => $_SESSION['user'] ?? null]);
    }

    $user = require_user();
    if ($method !== 'GET') {
        require_csrf();
    }

    if ($method === 'GET' && $path === '/api/customer-lookup') {
        $by = (string)($_GET['by'] ?? '');
        $query = trim((string)($_GET['query'] ?? ''));
        if (!in_array($by, ['name', 'phone'], true) || strlen($query) > 160) {
            respond(['error' => 'The customer search is invalid.'], 422);
        }
        if ($by === 'phone') {
            $digits = preg_replace('/\D/', '', $query);
            if (strlen($digits) < 3) {
                respond(['customers' => []]);
            }
            $stmt = $pdo->prepare(
                "SELECT s.customer_phone AS phone,
                        (SELECT s2.customer_name FROM sales s2
                         WHERE s2.customer_phone = s.customer_phone
                           AND s2.status = 'completed'
                           AND s2.customer_name IS NOT NULL AND s2.customer_name <> ''
                         ORDER BY s2.sold_at DESC, s2.id DESC LIMIT 1) AS name,
                        COUNT(CASE WHEN s.status = 'completed' THEN 1 END) AS purchase_count,
                        COALESCE(SUM(CASE WHEN s.status = 'completed' THEN s.grand_total ELSE 0 END), 0) AS total_spent,
                        MAX(CASE WHEN s.status = 'completed' THEN s.sold_at END) AS last_sale_at
                 FROM sales s
                 WHERE s.customer_phone IS NOT NULL AND s.customer_phone <> ''
                   AND REGEXP_REPLACE(s.customer_phone, '[^0-9]', '') LIKE ?
                 GROUP BY s.customer_phone
                 ORDER BY last_sale_at DESC LIMIT 10"
            );
            $stmt->execute([$digits . '%']);
        } else {
            if (strlen($query) < 2) {
                respond(['customers' => []]);
            }
            $escapedQuery = strtr($query, ['\\' => '\\\\', '%' => '\\%', '_' => '\\_']);
            $stmt = $pdo->prepare(
                "SELECT s.customer_phone AS phone,
                        (SELECT s2.customer_name FROM sales s2
                         WHERE s2.customer_phone = s.customer_phone
                           AND s2.status = 'completed'
                           AND s2.customer_name IS NOT NULL AND s2.customer_name <> ''
                         ORDER BY s2.sold_at DESC, s2.id DESC LIMIT 1) AS name,
                        COUNT(CASE WHEN s.status = 'completed' THEN 1 END) AS purchase_count,
                        COALESCE(SUM(CASE WHEN s.status = 'completed' THEN s.grand_total ELSE 0 END), 0) AS total_spent,
                        MAX(CASE WHEN s.status = 'completed' THEN s.sold_at END) AS last_sale_at
                 FROM sales s
                 WHERE s.customer_phone IS NOT NULL AND s.customer_phone <> ''
                   AND s.customer_name LIKE ? ESCAPE '\\\\'
                 GROUP BY s.customer_phone
                 ORDER BY last_sale_at DESC LIMIT 10"
            );
            $stmt->execute(['%' . $escapedQuery . '%']);
        }
        respond(['customers' => $stmt->fetchAll()]);
    }

    if ($method === 'GET' && $path === '/api/orders') {
        require_manager();
        expire_pending_customer_orders($pdo);
        $status = (string)($_GET['status'] ?? 'pending');
        if (!in_array($status, ['pending', 'all'], true)) {
            respond(['error' => 'Choose pending or all orders.'], 422);
        }
        $where = $status === 'pending' ? "WHERE o.status = 'pending'" : '';
        $stmt = $pdo->query(
            "SELECT o.id, o.order_number, o.status, o.subtotal, o.grand_total, o.expires_at, o.created_at,
                    c.username, c.full_name AS customer_name, c.phone AS customer_phone,
                    b.id AS branch_id, b.name AS branch_name,
                    u.full_name AS processed_by_name, o.processed_at, o.sale_id,
                    mail.status AS email_status
             FROM customer_orders o
             JOIN customers c ON c.id = o.customer_id
             JOIN branches b ON b.id = o.branch_id
             LEFT JOIN users u ON u.id = o.processed_by
             LEFT JOIN customer_order_email_outbox mail ON mail.order_id = o.id
             {$where}
             ORDER BY CASE WHEN o.status = 'pending' THEN 0 ELSE 1 END, o.id DESC
             LIMIT 101"
        );
        $orders = $stmt->fetchAll();
        $hasMore = count($orders) > 100;
        if ($hasMore) {
            array_pop($orders);
        }
        if ($orders) {
            $ids = array_map(static fn(array $order): int => (int)$order['id'], $orders);
            $placeholders = implode(',', array_fill(0, count($ids), '?'));
            $itemsStmt = $pdo->prepare(
                "SELECT order_id, product_name_snapshot, sku_snapshot, color_snapshot, size_snapshot,
                        quantity, unit_price, line_total
                 FROM customer_order_items WHERE order_id IN ({$placeholders}) ORDER BY id"
            );
            $itemsStmt->execute($ids);
            $itemsByOrder = [];
            foreach ($itemsStmt->fetchAll() as $item) {
                $itemsByOrder[(int)$item['order_id']][] = $item;
            }
            foreach ($orders as &$order) {
                $order['items'] = $itemsByOrder[(int)$order['id']] ?? [];
            }
            unset($order);
        }
        respond(['orders' => $orders, 'has_more' => $hasMore]);
    }

    if ($method === 'POST' && preg_match('#^/api/orders/(\d+)/(complete|reject)$#', $path, $match)) {
        $manager = require_manager();
        $orderId = (int)$match[1];
        $action = $match[2];
        if ($action === 'reject') {
            $pdo->beginTransaction();
            try {
                $stmt = $pdo->prepare('SELECT status, expires_at FROM customer_orders WHERE id = ? FOR UPDATE');
                $stmt->execute([$orderId]);
                $order = $stmt->fetch();
                if (!$order) {
                    throw new InvalidArgumentException('This customer order was not found.');
                }
                if ($order['status'] !== 'pending') {
                    throw new InvalidArgumentException('Only pending orders can be rejected.');
                }
                $pdo->prepare(
                    "UPDATE customer_orders SET status = 'rejected', processed_by = ?, processed_at = NOW() WHERE id = ?"
                )->execute([$manager['id'], $orderId]);
                audit($pdo, $manager, 'customer_order_rejected', 'customer_order', $orderId);
                $pdo->commit();
                respond(['ok' => true, 'status' => 'rejected']);
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                if ($e instanceof InvalidArgumentException) {
                    respond(['error' => $e->getMessage()], 422);
                }
                throw $e;
            }
        }

        $paymentMethod = (string)($data['payment_method'] ?? '');
        if (!in_array($paymentMethod, ['cash', 'mobile_money', 'bank', 'card', 'other'], true)) {
            respond(['error' => 'Choose a valid payment method after payment has been confirmed.'], 422);
        }
        $paymentReference = trim((string)($data['payment_reference'] ?? ''));
        if (strlen($paymentReference) > 120) {
            respond(['error' => 'The payment reference must be 120 characters or fewer.'], 422);
        }
        $notificationSettings = notification_settings($pdo);
        $lowStockItems = [];
        $pdo->beginTransaction();
        try {
            $stmt = $pdo->prepare(
                "SELECT o.*, b.is_active AS branch_active
                 FROM customer_orders o JOIN branches b ON b.id = o.branch_id
                 WHERE o.id = ? FOR UPDATE"
            );
            $stmt->execute([$orderId]);
            $order = $stmt->fetch();
            if (!$order) {
                throw new InvalidArgumentException('This customer order was not found.');
            }
            if ($order['status'] !== 'pending') {
                throw new InvalidArgumentException('Only pending orders can be completed.');
            }
            if (strtotime((string)$order['expires_at']) <= time()) {
                $pdo->prepare("UPDATE customer_orders SET status = 'expired', processed_at = NOW() WHERE id = ?")->execute([$orderId]);
                $pdo->commit();
                respond(['error' => 'This order reservation has expired. The customer needs to place a new order.'], 409);
            }
            if ((int)$order['branch_active'] !== 1) {
                throw new InvalidArgumentException('The selected branch is no longer active.');
            }
            $itemsStmt = $pdo->prepare(
                'SELECT oi.*, v.is_active AS variant_active, v.buying_price, p.is_active AS product_active,
                        i.quantity AS stock_quantity
                 FROM customer_order_items oi
                 JOIN product_variants v ON v.id = oi.variant_id
                 JOIN products p ON p.id = v.product_id
                 JOIN inventory i ON i.variant_id = oi.variant_id AND i.branch_id = ?
                 WHERE oi.order_id = ? ORDER BY oi.variant_id FOR UPDATE'
            );
            $itemsStmt->execute([(int)$order['branch_id'], $orderId]);
            $items = $itemsStmt->fetchAll();
            if (!$items) {
                throw new InvalidArgumentException('This customer order has no available items.');
            }
            $subtotal = 0.0;
            foreach ($items as $item) {
                if ((int)$item['stock_quantity'] < (int)$item['quantity']) {
                    throw new InvalidArgumentException('There is not enough stock to complete this order.');
                }
                $lineTotal = round((float)$item['unit_price'] * (int)$item['quantity'], 2);
                if (abs($lineTotal - (float)$item['line_total']) > 0.01) {
                    throw new RuntimeException('The saved customer order totals do not match its items.');
                }
                $subtotal += $lineTotal;
            }
            $subtotal = round($subtotal, 2);
            if (abs($subtotal - (float)$order['grand_total']) > 0.01) {
                throw new RuntimeException('The saved customer order total does not match its items.');
            }
            $receipt = 'ITU-' . date('ymd') . '-' . strtoupper(bin2hex(random_bytes(3)));
            $stmt = $pdo->prepare(
                "INSERT INTO sales (receipt_number, branch_id, employee_id, subtotal, discount_total, grand_total, currency, notes)
                 VALUES (?, ?, ?, ?, 0, ?, ?, ?)"
            );
            $stmt->execute([
                $receipt,
                (int)$order['branch_id'],
                $manager['id'],
                $subtotal,
                $subtotal,
                getenv('APP_CURRENCY') ?: 'TZS',
                'Customer order ' . (string)$order['order_number'],
            ]);
            $saleId = (int)$pdo->lastInsertId();
            $saleItemInsert = $pdo->prepare(
                'INSERT INTO sale_items
                    (sale_id, variant_id, listed_unit_price, buying_unit_price, product_name_snapshot, sku_snapshot,
                     color_snapshot, size_snapshot, quantity, unit_price, discount_percent, discount_amount, line_total)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 0, 0, ?)'
            );
            $inventoryUpdate = $pdo->prepare('UPDATE inventory SET quantity = quantity - ? WHERE branch_id = ? AND variant_id = ?');
            $movementInsert = $pdo->prepare(
                "INSERT INTO stock_movements
                    (branch_id, variant_id, user_id, movement_type, quantity_change, quantity_before,
                     quantity_after, reference_type, reference_id, reason)
                 VALUES (?, ?, ?, 'sale', ?, ?, ?, 'customer_order', ?, ?)"
            );
            foreach ($items as $item) {
                $quantity = (int)$item['quantity'];
                $before = (int)$item['stock_quantity'];
                $after = $before - $quantity;
                $saleItemInsert->execute([
                    $saleId,
                    (int)$item['variant_id'],
                    $item['listed_unit_price'],
                    $item['buying_price'],
                    $item['product_name_snapshot'],
                    $item['sku_snapshot'],
                    $item['color_snapshot'],
                    $item['size_snapshot'],
                    $quantity,
                    $item['unit_price'],
                    $item['line_total'],
                ]);
                $inventoryUpdate->execute([$quantity, (int)$order['branch_id'], (int)$item['variant_id']]);
                $movementInsert->execute([
                    (int)$order['branch_id'],
                    (int)$item['variant_id'],
                    (int)$manager['id'],
                    -$quantity,
                    $before,
                    $after,
                    $orderId,
                    'Completed customer order ' . (string)$order['order_number'],
                ]);
                $threshold = max(0, (int)$notificationSettings['low_stock_threshold']);
                if ($before > $threshold && $after <= $threshold) {
                    $lowStockItems[] = [
                        'variant_id' => (int)$item['variant_id'],
                        'branch_id' => (int)$order['branch_id'],
                        'quantity' => $after,
                    ];
                }
            }
            $pdo->prepare('INSERT INTO payments (sale_id, method, amount, reference) VALUES (?, ?, ?, ?)')->execute([
                $saleId,
                $paymentMethod,
                $subtotal,
                $paymentReference !== '' ? $paymentReference : null,
            ]);
            $pdo->prepare(
                "UPDATE customer_orders
                 SET status = 'completed', sale_id = ?, processed_by = ?, processed_at = NOW()
                 WHERE id = ?"
            )->execute([$saleId, $manager['id'], $orderId]);
            audit($pdo, $manager, 'customer_order_completed', 'customer_order', $orderId, [
                'sale_id' => $saleId,
                'receipt' => $receipt,
                'grand_total' => $subtotal,
            ]);
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            if ($e instanceof InvalidArgumentException) {
                respond(['error' => $e->getMessage()], 422);
            }
            throw $e;
        }
        $receiptEmailSent = null;
        $receiptEmailQueued = false;
        if ($notificationSettings['sale_receipt_email_enabled'] === '1') {
            try {
                $outboxId = enqueue_sale_receipt_email($pdo, $saleId, $notificationSettings['manager_notification_email']);
                $receiptEmailSent = false;
                $receiptEmailQueued = true;
            } catch (Throwable $e) {
                error_log('Customer-order sale receipt email queue failed: ' . $e->getMessage());
                $receiptEmailSent = false;
            }
        }
        try {
            $lowStockEmailSent = send_low_stock_alert($pdo, $lowStockItems, $notificationSettings);
        } catch (PDOException | RuntimeException $e) {
            error_log('Customer-order low-stock email preparation failed: ' . $e->getMessage());
            $lowStockEmailSent = false;
        }
        respond([
            'ok' => true,
            'status' => 'completed',
            'sale_id' => $saleId,
            'receipt_number' => $receipt,
            'grand_total' => $subtotal,
            'notifications' => [
                'receipt_email_sent' => $receiptEmailSent,
                'receipt_email_queued' => $receiptEmailQueued,
                'low_stock_email_queued' => $lowStockEmailSent,
            ],
        ]);
    }

    if ($method === 'GET' && $path === '/api/settings') {
        require_manager();
        $settings = notification_settings($pdo);
        $branding = branding_settings($pdo);
        respond(['settings' => [
            'system_name' => $branding['system_name'],
            'system_logo_path' => $branding['system_logo_path'],
            'shop_name' => $branding['shop_name'],
            'shop_logo_path' => $branding['shop_logo_path'],
            'manager_notification_email' => $settings['manager_notification_email'],
            'mail_sender_name' => $settings['mail_sender_name'],
            'smtp_password_configured' => $settings['smtp_password_encrypted'] !== '' || (getenv('APP_SMTP_PASSWORD') ?: '') !== '',
            'sale_receipt_email_enabled' => $settings['sale_receipt_email_enabled'] === '1',
            'stock_added_notice_enabled' => $settings['stock_added_notice_enabled'] === '1',
            'stock_added_email_enabled' => $settings['stock_added_email_enabled'] === '1',
            'low_stock_email_enabled' => $settings['low_stock_email_enabled'] === '1',
        ]]);
    }

    if ($method === 'POST' && $path === '/api/settings') {
        $manager = require_manager();
        $systemName = trim((string)($data['system_name'] ?? branding_settings($pdo)['system_name']));
        $logoPath = trim((string)($data['system_logo_path'] ?? branding_settings($pdo)['system_logo_path']));
        $shopName = trim((string)($data['shop_name'] ?? branding_settings($pdo)['shop_name']));
        $shopLogoPath = trim((string)($data['shop_logo_path'] ?? branding_settings($pdo)['shop_logo_path']));
        if ($systemName === '' || strlen($systemName) > 120 || preg_match('/[\r\n]/', $systemName)) respond(['error' => 'Enter a valid system name.'], 422);
        if ($shopName === '' || strlen($shopName) > 120 || preg_match('/[\r\n]/', $shopName)) respond(['error' => 'Enter a valid Shop name.'], 422);
        if (!preg_match('#^/(?:uploads|assets)/[A-Za-z0-9._-]+\.(?:jpg|jpeg|png|webp)$#i', $logoPath)) respond(['error' => 'The system logo path is invalid.'], 422);
        if (!preg_match('#^/(?:uploads|assets)/[A-Za-z0-9._-]+\.(?:jpg|jpeg|png|webp)$#i', $shopLogoPath)) respond(['error' => 'The Shop logo path is invalid.'], 422);
        $email = trim((string)($data['manager_notification_email'] ?? ''));
        if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 190) {
            respond(['error' => 'Enter a valid manager notification email address.'], 422);
        }
        $senderName = trim((string)($data['mail_sender_name'] ?? ''));
        if ($senderName === '' || strlen($senderName) > 120 || preg_match('/[\r\n]/', $senderName)) {
            respond(['error' => 'Enter a valid sender name (1 to 120 characters).'], 422);
        }
        $settings = [
            'system_name' => $systemName,
            'system_logo_path' => $logoPath,
            'shop_name' => $shopName,
            'shop_logo_path' => $shopLogoPath,
            'manager_notification_email' => $email,
            'mail_sender_name' => $senderName,
        ];
        foreach (['sale_receipt_email_enabled', 'stock_added_notice_enabled', 'stock_added_email_enabled', 'low_stock_email_enabled'] as $key) {
            if (!array_key_exists($key, $data)) {
                respond(['error' => 'All notification options must be provided.'], 422);
            }
            $enabled = filter_var($data[$key], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
            if ($enabled === null) {
                respond(['error' => 'Notification options must be enabled or disabled.'], 422);
            }
            $settings[$key] = $enabled ? '1' : '0';
        }
        $newPassword = preg_replace('/\s+/', '', (string)($data['smtp_app_password'] ?? ''));
        if ($newPassword !== '') {
            if (strlen($newPassword) < 12 || strlen($newPassword) > 128) {
                respond(['error' => 'The Gmail App Password must contain 12 to 128 characters.'], 422);
            }
            try {
                $settings['smtp_password_encrypted'] = encrypt_smtp_password($newPassword);
            } catch (RuntimeException $e) {
                error_log('Gmail App Password encryption failed: ' . $e->getMessage());
                respond(['error' => 'Secure email storage is not configured. Ask your administrator to set APP_ENCRYPTION_KEY.'], 500);
            }
        }
        $stmt = $pdo->prepare(
            'INSERT INTO app_settings (setting_key, setting_value, updated_by) VALUES (?, ?, ?)
             ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value), updated_by = VALUES(updated_by)'
        );
        foreach ($settings as $key => $value) {
            $stmt->execute([$key, $value, $manager['id']]);
        }
        audit($pdo, $manager, 'notification_settings_updated');
        respond(['ok' => true]);
    }

    if ($method === 'POST' && $path === '/api/settings/test-email') {
        require_manager();
        $settings = notification_settings($pdo);
        $sent = save_notification_email(
            $settings['manager_notification_email'],
            'Gmail delivery test - International Trend Unisex',
            '<!doctype html><html><body style="font-family:Arial,sans-serif;color:#20323d">' .
            '<h2>Email notifications are connected</h2><p>This test confirms that International Trend Unisex can send manager notifications through Gmail SMTP.</p>' .
            '</body></html>'
        );
        if (!$sent) {
            respond(['error' => 'Gmail did not accept the test email. Check APP_SMTP_PASSWORD and the SMTP settings in .env, then restart Apache.'], 503);
        }
        respond(['ok' => true, 'recipient' => $settings['manager_notification_email']]);
    }

    if ($method === 'POST' && $path === '/api/uploads') {
        require_manager();
        $file = $_FILES['image'] ?? null;
        if (!$file || $file['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name'])) {
            respond(['error' => 'Please select a valid image to upload.'], 422);
        }
        if ($file['size'] > 4 * 1024 * 1024) {
            respond(['error' => 'Image size must not exceed 4 MB.'], 422);
        }
        $image = false;
        set_error_handler(static function (int $severity, string $message): never {
            throw new ErrorException($message, 0, $severity);
        }, E_WARNING);
        try {
            $image = getimagesize($file['tmp_name']);
        } catch (ErrorException) {
            $image = false;
        } finally {
            restore_error_handler();
        }
        $extensions = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];
        $mime = is_array($image) ? ($image['mime'] ?? '') : '';
        if (!isset($extensions[$mime])) {
            respond(['error' => 'Image must be JPG, PNG, or WebP.'], 422);
        }
        if ($image[0] > 6000 || $image[1] > 6000 || $image[0] * $image[1] > 25000000) {
            respond(['error' => 'Image dimensions are too large.'], 422);
        }
        $filename = bin2hex(random_bytes(20)) . '.' . $extensions[$mime];
        $destination = dirname(__DIR__) . '/public/uploads/' . $filename;
        if (!move_uploaded_file($file['tmp_name'], $destination)) {
            error_log('Unable to move uploaded product image to ' . $destination);
            respond(['error' => 'The image could not be saved.'], 500);
        }
        respond(['image_path' => '/uploads/' . $filename], 201);
    }

    if ($method === 'POST' && $path === '/api/uploads/profile-picture') {
        require_manager();
        $file = $_FILES['image'] ?? null;
        if (!$file || $file['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name'])) {
            respond(['error' => 'Please select a valid profile picture.'], 422);
        }
        if ($file['size'] > 4 * 1024 * 1024) {
            respond(['error' => 'Image size must not exceed 4 MB.'], 422);
        }
        $image = false;
        set_error_handler(static function (int $severity, string $message): never {
            throw new ErrorException($message, 0, $severity);
        }, E_WARNING);
        try {
            $image = getimagesize($file['tmp_name']);
        } catch (ErrorException) {
            $image = false;
        } finally {
            restore_error_handler();
        }
        $extensions = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];
        $mime = is_array($image) ? ($image['mime'] ?? '') : '';
        if (!isset($extensions[$mime])) {
            respond(['error' => 'Image must be JPG, PNG, or WebP.'], 422);
        }
        if ($image[0] > 6000 || $image[1] > 6000 || $image[0] * $image[1] > 25000000) {
            respond(['error' => 'Image dimensions are too large.'], 422);
        }
        $filename = bin2hex(random_bytes(20)) . '.' . $extensions[$mime];
        $destination = dirname(__DIR__) . '/public/uploads/' . $filename;
        if (!move_uploaded_file($file['tmp_name'], $destination)) {
            error_log('Unable to move uploaded profile picture to ' . $destination);
            respond(['error' => 'The profile picture could not be saved.'], 500);
        }
        respond(['image_path' => '/uploads/' . $filename], 201);
    }

    if ($method === 'POST' && $path === '/api/uploads/system-logo') {
        $manager = require_manager();
        $brandingKind = ($_POST['kind'] ?? '') === 'shop' ? 'shop_logo_path' : 'system_logo_path';
        $file = $_FILES['image'] ?? null;
        if (!$file || $file['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name']) || $file['size'] > 4 * 1024 * 1024) respond(['error' => 'Please select a valid logo image up to 4 MB.'], 422);
        $image = @getimagesize($file['tmp_name']);
        $extensions = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];
        $mime = is_array($image) ? ($image['mime'] ?? '') : '';
        if (!isset($extensions[$mime]) || $image[0] > 6000 || $image[1] > 6000) respond(['error' => 'Logo must be a valid JPG, PNG, or WebP image.'], 422);
        $filename = 'system-logo-' . bin2hex(random_bytes(12)) . '.' . $extensions[$mime];
        $destination = dirname(__DIR__) . '/public/uploads/' . $filename;
        if (!move_uploaded_file($file['tmp_name'], $destination)) respond(['error' => 'The system logo could not be saved.'], 500);
        $pathValue = '/uploads/' . $filename;
        $pdo->prepare("INSERT INTO app_settings (setting_key, setting_value, updated_by) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value), updated_by = VALUES(updated_by)")->execute([$brandingKind, $pathValue, $manager['id']]);
        audit($pdo, $manager, $brandingKind === 'shop_logo_path' ? 'shop_logo_updated' : 'system_logo_updated');
        respond(['ok' => true, 'image_path' => $pathValue], 201);
    }

    if ($method === 'GET' && $path === '/api/notifications') {
        $user = require_user();
        $stmt = $pdo->prepare('SELECT id, title, message, type, read_at, created_at FROM app_notifications WHERE (user_id = ? OR (user_id IS NULL AND (branch_id = ? OR branch_id IS NULL))) ORDER BY created_at DESC LIMIT 40');
        $stmt->execute([$user['id'], $user['branch_id']]);
        respond(['notifications' => $stmt->fetchAll()]);
    }

    if ($method === 'POST' && preg_match('#^/api/notifications/(\d+)/read$#', $path, $match)) {
        $user = require_user();
        $pdo->prepare('UPDATE app_notifications SET read_at = NOW() WHERE id = ? AND (user_id = ? OR (user_id IS NULL AND (branch_id = ? OR branch_id IS NULL)))')->execute([(int)$match[1], $user['id'], $user['branch_id']]);
        respond(['ok' => true]);
    }

    if ($method === 'POST' && $path === '/api/notifications/read-all') {
        $user = require_user();
        $pdo->prepare('UPDATE app_notifications SET read_at = NOW() WHERE read_at IS NULL AND (user_id = ? OR (user_id IS NULL AND (branch_id = ? OR branch_id IS NULL)))')->execute([$user['id'], $user['branch_id']]);
        respond(['ok' => true]);
    }

    if ($method === 'GET' && $path === '/api/staff/targets') {
        require_manager();
        $month = (string)($_GET['month'] ?? date('Y-m-01'));
        $month = parse_calendar_date($month, 'target month')->modify('first day of this month')->format('Y-m-d');
        $stmt = $pdo->prepare("SELECT t.*, u.full_name, u.username, b.name AS branch_name FROM employee_targets t JOIN users u ON u.id = t.user_id JOIN branches b ON b.id = t.branch_id WHERE t.target_month = ? ORDER BY b.name, u.full_name");
        $stmt->execute([$month]);
        respond(['targets' => $stmt->fetchAll(), 'month' => $month]);
    }

    if ($method === 'GET' && $path === '/api/my-target') {
        $user = require_user();
        $month = date('Y-m-01'); $nextMonth = date('Y-m-d', strtotime('+1 month', strtotime($month)));
        $targetStmt = $pdo->prepare('SELECT revenue_target, commission_percent FROM employee_targets WHERE user_id = ? AND target_month = ? LIMIT 1');
        $targetStmt->execute([$user['id'], $month]); $target = $targetStmt->fetch();
        if (!$target) respond(['target' => null, 'month' => $month]);
        $salesStmt = $pdo->prepare("SELECT COUNT(*) AS sales_count, COALESCE(SUM(grand_total), 0) AS revenue FROM sales WHERE employee_id = ? AND status = 'completed' AND sold_at >= ? AND sold_at < ?");
        $salesStmt->execute([$user['id'], $month . ' 00:00:00', $nextMonth . ' 00:00:00']); $actual = $salesStmt->fetch();
        $target['month'] = $month; $target['sales_count'] = (int)$actual['sales_count']; $target['revenue'] = (float)$actual['revenue']; $target['revenue_progress'] = (float)$target['revenue_target'] > 0 ? round((float)$actual['revenue'] / (float)$target['revenue_target'] * 100, 1) : 0; $target['commission_amount'] = round((float)$actual['revenue'] * (float)$target['commission_percent'] / 100, 2);
        respond(['target' => $target, 'month' => $month]);
    }

    if ($method === 'POST' && $path === '/api/staff/targets') {
        $manager = require_manager();
        $userId = filter_var($data['user_id'] ?? '', FILTER_VALIDATE_INT); $branchId = filter_var($data['branch_id'] ?? '', FILTER_VALIDATE_INT);
        $month = parse_calendar_date($data['target_month'] ?? date('Y-m-01'), 'target month')->modify('first day of this month')->format('Y-m-d');
        $revenue = filter_var($data['revenue_target'] ?? 0, FILTER_VALIDATE_FLOAT); $commission = filter_var($data['commission_percent'] ?? 0, FILTER_VALIDATE_FLOAT);
        if (!$userId || !$branchId || $revenue === false || $revenue < 0 || $commission === false || $commission < 0 || $commission > 100) respond(['error' => 'Enter valid employee target details.'], 422);
        $stmt = $pdo->prepare("SELECT id FROM users WHERE id = ? AND role = 'employee' AND is_active = 1"); $stmt->execute([$userId]); if (!$stmt->fetchColumn()) respond(['error' => 'The selected employee is invalid.'], 422);
        $pdo->prepare('INSERT INTO employee_targets (user_id, branch_id, target_month, revenue_target, commission_percent, created_by) VALUES (?, ?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE branch_id = VALUES(branch_id), revenue_target = VALUES(revenue_target), commission_percent = VALUES(commission_percent), created_by = VALUES(created_by)')->execute([$userId, $branchId, $month, $revenue, $commission, $manager['id']]);
        create_notification($pdo, $userId, $branchId, 'New sales target', 'Your manager has set a new target for ' . date('F Y', strtotime($month)) . '.', 'target');
        audit($pdo, $manager, 'staff_target_updated', 'user', $userId, ['month' => $month, 'revenue_target' => $revenue, 'commission_percent' => $commission]);
        respond(['ok' => true]);
    }

    if ($method === 'GET' && $path === '/api/backups') {
        require_manager();
        $files = [];
        foreach (glob(dirname(__DIR__) . '/storage/backups/database-*.sql') ?: [] as $file) $files[] = ['name' => basename($file), 'size' => filesize($file), 'modified_at' => date(DATE_ATOM, filemtime($file)), 'download_url' => '/api/backups/download/' . rawurlencode(basename($file))];
        usort($files, static fn(array $a, array $b): int => strcmp($b['modified_at'], $a['modified_at']));
        respond(['backups' => array_slice($files, 0, 20)]);
    }

    if ($method === 'POST' && $path === '/api/backups/create') {
        $manager = require_manager();
        $script = dirname(__DIR__) . '/scripts/backup_database.bat';
        if (!is_file($script)) respond(['error' => 'The backup script is not configured.'], 503);
        $command = 'cmd /c "' . str_replace('"', '', $script) . '"';
        $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (is_resource($process)) { if (isset($pipes[1])) stream_get_contents($pipes[1]); if (isset($pipes[2])) stream_get_contents($pipes[2]); $exitCode = proc_close($process); } else $exitCode = 1;
        if ($exitCode !== 0) respond(['error' => 'The database backup could not be created.'], 500);
        audit($pdo, $manager, 'database_backup_created'); respond(['ok' => true]);
    }

    if ($method === 'GET' && preg_match('#^/api/backups/download/([A-Za-z0-9._-]+)$#', $path, $match)) {
        require_manager();
        $file = basename($match[1]); $fullPath = dirname(__DIR__) . '/storage/backups/' . $file;
        if (!is_file($fullPath) || !str_ends_with($file, '.sql')) respond(['error' => 'Backup not found.'], 404);
        header('Content-Type: application/sql'); header('Content-Disposition: attachment; filename="' . $file . '"'); header('Content-Length: ' . filesize($fullPath)); readfile($fullPath); exit;
    }

    if ($method === 'POST' && $path === '/api/password-reset-request') {
        require_csrf();
        $email = trim((string)($data['email'] ?? ''));
        if (filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $stmt = $pdo->prepare("SELECT id, full_name FROM users WHERE email = ? AND is_active = 1 LIMIT 1"); $stmt->execute([$email]); $person = $stmt->fetch();
            if ($person) {
                $raw = bin2hex(random_bytes(32)); $hash = hash('sha256', $raw); $pdo->prepare('UPDATE password_reset_tokens SET used_at = NOW() WHERE user_id = ? AND used_at IS NULL')->execute([$person['id']]); $pdo->prepare('INSERT INTO password_reset_tokens (user_id, token_hash, expires_at) VALUES (?, ?, DATE_ADD(NOW(), INTERVAL 30 MINUTE))')->execute([$person['id'], $hash]);
                $url = rtrim(getenv('APP_URL') ?: 'http://127.0.0.1:8000', '/') . '/?reset_token=' . $raw;
                try { save_notification_email($email, 'Password reset - International Trend Unisex', '<p>Hello ' . htmlspecialchars((string)$person['full_name'], ENT_QUOTES, 'UTF-8') . ',</p><p>Use this link within 30 minutes to reset your password:</p><p><a href="' . htmlspecialchars($url, ENT_QUOTES, 'UTF-8') . '">Reset password</a></p>'); } catch (Throwable $e) { error_log('Password reset email failed: ' . $e->getMessage()); }
            }
        }
        respond(['ok' => true, 'message' => 'If that email is registered, a password reset link has been sent.']);
    }

    if ($method === 'POST' && $path === '/api/password-reset') {
        require_csrf(); $token = trim((string)($data['token'] ?? '')); $password = (string)($data['new_password'] ?? '');
        if (!preg_match('/^[a-f0-9]{64}$/i', $token) || strlen($password) < 10 || strlen($password) > 200) respond(['error' => 'The reset link or new password is invalid.'], 422);
        $stmt = $pdo->prepare('SELECT id, user_id FROM password_reset_tokens WHERE token_hash = ? AND used_at IS NULL AND expires_at > NOW() LIMIT 1'); $stmt->execute([hash('sha256', $token)]); $reset = $stmt->fetch(); if (!$reset) respond(['error' => 'This reset link has expired or was already used.'], 422);
        $pdo->prepare('UPDATE users SET password_hash = ? WHERE id = ?')->execute([password_hash($password, PASSWORD_DEFAULT), $reset['user_id']]); $pdo->prepare('UPDATE password_reset_tokens SET used_at = NOW() WHERE id = ?')->execute([$reset['id']]); audit($pdo, null, 'password_reset', 'user', (int)$reset['user_id']); respond(['ok' => true]);
    }

    if ($method === 'GET' && $path === '/api/dashboard') {
        [$selectedBranch] = current_branch_filter($user);
        $branch = $user['role'] === 'employee' ? (int)$user['branch_id'] : $selectedBranch;
        $branchWhere = $branch ? ' AND branch_id = ?' : '';
        $employeeWhere = $user['role'] === 'employee' ? ' AND employee_id = ?' : '';
        $salesStmt = $pdo->prepare(
            "SELECT COUNT(*) AS sale_count, COALESCE(SUM(grand_total), 0) AS revenue
             FROM sales
             WHERE status = 'completed' AND sold_at >= CURDATE()
               AND sold_at < CURDATE() + INTERVAL 1 DAY{$branchWhere}{$employeeWhere}"
        );
        $salesParams = $branch ? [$branch] : [];
        if ($user['role'] === 'employee') {
            $salesParams[] = $user['id'];
        }
        $salesStmt->execute($salesParams);
        $today = $salesStmt->fetch();
        $trendStart = (new DateTimeImmutable('today'))->modify('-6 days');
        $trendEnd = (new DateTimeImmutable('tomorrow'));
        $trendSalesStmt = $pdo->prepare(
            "SELECT DATE(sold_at) AS sale_date, COALESCE(SUM(grand_total), 0) AS revenue
             FROM sales
             WHERE status = 'completed' AND sold_at >= ? AND sold_at < ?{$branchWhere}{$employeeWhere}
             GROUP BY DATE(sold_at)"
        );
        $trendSalesParams = [$trendStart->format('Y-m-d 00:00:00'), $trendEnd->format('Y-m-d 00:00:00')];
        if ($branch) $trendSalesParams[] = $branch;
        if ($user['role'] === 'employee') $trendSalesParams[] = $user['id'];
        $trendSalesStmt->execute($trendSalesParams);
        $trendSalesByDate = [];
        foreach ($trendSalesStmt->fetchAll() as $row) {
            $trendSalesByDate[$row['sale_date']] = (float)$row['revenue'];
        }
        $trendExpensesByDate = [];
        if ($user['role'] === 'manager') {
            $expenseWhere = ' WHERE is_voided = 0 AND expense_date >= ? AND expense_date < ?';
            $expenseParams = [$trendStart->format('Y-m-d'), $trendEnd->format('Y-m-d')];
            if ($branch) {
                $expenseWhere .= ' AND branch_id = ?';
                $expenseParams[] = $branch;
            }
            $trendExpensesStmt = $pdo->prepare(
                "SELECT expense_date, COALESCE(SUM(amount), 0) AS total
                 FROM expenses{$expenseWhere}
                 GROUP BY expense_date"
            );
            $trendExpensesStmt->execute($expenseParams);
            foreach ($trendExpensesStmt->fetchAll() as $row) {
                $trendExpensesByDate[$row['expense_date']] = (float)$row['total'];
            }
        }
        $daily_trend = [];
        for ($day = 0; $day < 7; $day++) {
            $date = $trendStart->modify("+{$day} days");
            $dateKey = $date->format('Y-m-d');
            $daily_trend[] = [
                'date' => $dateKey,
                'label' => $date->format('D'),
                'sales' => $trendSalesByDate[$dateKey] ?? 0,
                'expenses' => $trendExpensesByDate[$dateKey] ?? 0,
            ];
        }
        $stockSql = 'SELECT COALESCE(SUM(i.quantity), 0) FROM inventory i JOIN branches b ON b.id = i.branch_id WHERE b.is_active = 1';
        $lowSql = 'SELECT COUNT(*) FROM inventory i JOIN branches b ON b.id = i.branch_id WHERE b.is_active = 1 AND i.quantity <= i.reorder_level';
        $args = [];
        if ($branch) {
            $stockSql .= ' AND i.branch_id = ?';
            $lowSql .= ' AND i.branch_id = ?';
            $args[] = $branch;
        }
        $stockStmt = $pdo->prepare($stockSql);
        $stockStmt->execute($args);
        $lowStmt = $pdo->prepare($lowSql);
        $lowStmt->execute($args);
        $latestBranchWhere = $branch ? ' AND s.branch_id = ?' : '';
        $latestEmployeeWhere = $user['role'] === 'employee' ? ' AND s.employee_id = ?' : '';
        $latest = $pdo->prepare(
            "SELECT s.id, s.receipt_number, s.grand_total, s.sold_at, u.full_name AS employee_name
             FROM sales s JOIN users u ON u.id = s.employee_id
             WHERE s.status = 'completed'{$latestBranchWhere}{$latestEmployeeWhere}
             ORDER BY s.sold_at DESC LIMIT 8"
        );
        $latest->execute($salesParams);
        respond([
            'today' => ['sales' => (int)$today['sale_count'], 'revenue' => (float)$today['revenue']],
            'stock_units' => (int)$stockStmt->fetchColumn(),
            'low_stock' => (int)$lowStmt->fetchColumn(),
            'stock_scope' => $branch ? 'selected_branch' : 'all_active_branches',
            'staff_count' => $user['role'] === 'manager' ? (int)$pdo->query("SELECT COUNT(*) FROM users WHERE role = 'employee' AND is_active = 1")->fetchColumn() : null,
            'latest_sales' => $latest->fetchAll(),
            'daily_trend' => $daily_trend,
        ]);
    }

    if ($method === 'GET' && $path === '/api/finance/summary') {
        require_manager();
        $period = (string)($_GET['period'] ?? 'month');
        if (!in_array($period, ['week', 'month', 'year'], true)) {
            respond(['error' => 'Choose a weekly, monthly, or yearly summary.'], 422);
        }
        $reference = parse_calendar_date($_GET['date'] ?? date('Y-m-d'), 'reference');
        $start = match ($period) {
            'week' => $reference->modify('monday this week'),
            'month' => $reference->modify('first day of this month'),
            'year' => $reference->setDate((int)$reference->format('Y'), 1, 1),
        };
        $end = match ($period) {
            'week' => $start->modify('+1 week'),
            'month' => $start->modify('+1 month'),
            'year' => $start->modify('+1 year'),
        };
        $from = $start->format('Y-m-d');
        $to = $end->modify('-1 day')->format('Y-m-d');
        $salesStmt = $pdo->prepare(
            "SELECT COUNT(*) AS sale_count, COALESCE(SUM(grand_total), 0) AS revenue
             FROM sales
             WHERE status = 'completed' AND sold_at >= ? AND sold_at < ?"
        );
        $salesStmt->execute([$start->format('Y-m-d 00:00:00'), $end->format('Y-m-d 00:00:00')]);
        $sales = $salesStmt->fetch();
        $cogsStmt = $pdo->prepare(
            "SELECT COALESCE(SUM(si.buying_unit_price * si.quantity), 0)
             FROM sale_items si JOIN sales s ON s.id = si.sale_id
             WHERE s.status = 'completed' AND s.sold_at >= ? AND s.sold_at < ?"
        );
        $cogsStmt->execute([$start->format('Y-m-d 00:00:00'), $end->format('Y-m-d 00:00:00')]);
        $costOfGoods = (float)$cogsStmt->fetchColumn();
        $expensesStmt = $pdo->prepare(
            'SELECT COUNT(*) AS expense_count, COALESCE(SUM(amount), 0) AS total
             FROM expenses WHERE is_voided = 0 AND expense_date >= ? AND expense_date < ?'
        );
        $expensesStmt->execute([$from, $end->format('Y-m-d')]);
        $expenses = $expensesStmt->fetch();
        $revenue = (float)$sales['revenue'];
        $expenseTotal = (float)$expenses['total'];
        $trendDate = $reference->modify('first day of this month')->modify('-11 months');
        $trendEnd = $reference->modify('first day of next month');
        $salesTrendStmt = $pdo->prepare(
            "SELECT DATE_FORMAT(sold_at, '%Y-%m') AS period_key, COALESCE(SUM(grand_total), 0) AS total
             FROM sales
             WHERE status = 'completed' AND sold_at >= ? AND sold_at < ?
             GROUP BY DATE_FORMAT(sold_at, '%Y-%m')
             ORDER BY period_key"
        );
        $salesTrendStmt->execute([$trendDate->format('Y-m-d 00:00:00'), $trendEnd->format('Y-m-d 00:00:00')]);
        $salesTrend = [];
        foreach ($salesTrendStmt->fetchAll() as $row) $salesTrend[$row['period_key']] = (float)$row['total'];
        $expenseTrendStmt = $pdo->prepare(
            "SELECT DATE_FORMAT(expense_date, '%Y-%m') AS period_key, COALESCE(SUM(amount), 0) AS total
             FROM expenses
             WHERE is_voided = 0 AND expense_date >= ? AND expense_date < ?
             GROUP BY DATE_FORMAT(expense_date, '%Y-%m')
             ORDER BY period_key"
        );
        $expenseTrendStmt->execute([$trendDate->format('Y-m-d'), $trendEnd->format('Y-m-d')]);
        $expenseTrend = [];
        foreach ($expenseTrendStmt->fetchAll() as $row) $expenseTrend[$row['period_key']] = (float)$row['total'];
        $trend = [];
        for ($month = 0; $month < 12; $month++) {
            $monthDate = $trendDate->modify("+{$month} months");
            $key = $monthDate->format('Y-m');
            $trend[] = [
                'month' => $monthDate->format('M'),
                'sales' => $salesTrend[$key] ?? 0,
                'expenses' => $expenseTrend[$key] ?? 0,
            ];
        }
        $categoryStmt = $pdo->prepare(
            'SELECT category, COALESCE(SUM(amount), 0) AS total
             FROM expenses
             WHERE is_voided = 0 AND expense_date >= ? AND expense_date < ?
             GROUP BY category
             ORDER BY total DESC'
        );
        $categoryStmt->execute([$from, $end->format('Y-m-d')]);
        $categoryTotals = $categoryStmt->fetchAll();
        respond([
            'period' => $period,
            'reference_date' => $reference->format('Y-m-d'),
            'from' => $from,
            'to' => $to,
            'sales' => ['count' => (int)$sales['sale_count'], 'revenue' => $revenue],
            'cost_of_goods' => $costOfGoods,
            'gross_profit' => $revenue - $costOfGoods,
            'expenses' => ['count' => (int)$expenses['expense_count'], 'total' => $expenseTotal],
            'balance_after_expenses' => $revenue - $expenseTotal,
            'trend' => $trend,
            'expense_categories' => $categoryTotals,
        ]);
    }

    if ($method === 'GET' && $path === '/api/cash-closing') {
        $user = require_user();
        $date = parse_calendar_date($_GET['date'] ?? date('Y-m-d'), 'closing date')->format('Y-m-d');
        $branchId = $user['role'] === 'employee' ? (int)$user['branch_id'] : (filter_var($_GET['branch_id'] ?? '', FILTER_VALIDATE_INT) ?: null);
        if (!$branchId) respond(['error' => 'Select a branch for the cash closing.'], 422);
        $expectedStmt = $pdo->prepare(
            "SELECT COALESCE(SUM(pay.amount), 0)
             FROM payments pay JOIN sales s ON s.id = pay.sale_id
             WHERE pay.method = 'cash' AND s.status = 'completed' AND s.branch_id = ?
               AND s.sold_at >= ? AND s.sold_at < DATE_ADD(?, INTERVAL 1 DAY)"
        );
        $expectedStmt->execute([$branchId, $date, $date]);
        $closingStmt = $pdo->prepare(
            'SELECT cc.*, u.full_name AS closed_by_name, b.name AS branch_name
             FROM cash_closings cc JOIN users u ON u.id = cc.closed_by JOIN branches b ON b.id = cc.branch_id
             WHERE cc.branch_id = ? AND cc.closing_date = ? LIMIT 1'
        );
        $closingStmt->execute([$branchId, $date]);
        $closing = $closingStmt->fetch() ?: null;
        respond(['date' => $date, 'branch_id' => $branchId, 'expected_cash' => (float)$expectedStmt->fetchColumn(), 'closing' => $closing, 'opening_cash' => (float)($closing['opening_cash'] ?? 0)]);
    }

    if ($method === 'POST' && $path === '/api/cash-closing') {
        $user = require_permission('cash_close');
        $date = parse_calendar_date($data['date'] ?? date('Y-m-d'), 'closing date')->format('Y-m-d');
        $branchId = $user['role'] === 'employee' ? (int)$user['branch_id'] : (int)($data['branch_id'] ?? 0);
        $openingCash = filter_var($data['opening_cash'] ?? 0, FILTER_VALIDATE_FLOAT);
        $counted = filter_var($data['counted_cash'] ?? '', FILTER_VALIDATE_FLOAT);
        if (!$branchId || $openingCash === false || $openingCash < 0 || $counted === false || $counted < 0) respond(['error' => 'Enter valid opening and counted cash amounts.'], 422);
        $expectedStmt = $pdo->prepare(
            "SELECT COALESCE(SUM(pay.amount), 0)
             FROM payments pay JOIN sales s ON s.id = pay.sale_id
             WHERE pay.method = 'cash' AND s.status = 'completed' AND s.branch_id = ?
               AND s.sold_at >= ? AND s.sold_at < DATE_ADD(?, INTERVAL 1 DAY)"
        );
        $expectedStmt->execute([$branchId, $date, $date]);
        $expected = round((float)$expectedStmt->fetchColumn(), 2);
        $expected = round($expected + (float)$openingCash, 2);
        $variance = round((float)$counted - $expected, 2);
        $stmt = $pdo->prepare(
            'INSERT INTO cash_closings (branch_id, closed_by, closing_date, opening_cash, expected_cash, counted_cash, variance, notes)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE closed_by = VALUES(closed_by), opening_cash = VALUES(opening_cash), expected_cash = VALUES(expected_cash), counted_cash = VALUES(counted_cash), variance = VALUES(variance), notes = VALUES(notes)'
        );
        $stmt->execute([$branchId, $user['id'], $date, $openingCash, $expected, $counted, $variance, trim((string)($data['notes'] ?? '')) ?: null]);
        audit($pdo, $user, 'cash_closing_recorded', 'cash_closing', null, ['branch_id' => $branchId, 'date' => $date, 'expected' => $expected, 'counted' => (float)$counted, 'variance' => $variance]);
        if (abs($variance) >= 0.01) notify_managers($pdo, $branchId, 'Cash variance detected', 'Cash closing for ' . $date . ' has a variance of ' . number_format($variance, 2) . ' TZS.', 'cash');
        respond(['ok' => true, 'date' => $date, 'expected_cash' => $expected, 'counted_cash' => (float)$counted, 'variance' => $variance]);
    }

    if ($method === 'GET' && $path === '/api/expenses') {
        require_manager();
        $from = parse_calendar_date($_GET['from'] ?? null, 'start');
        $to = parse_calendar_date($_GET['to'] ?? null, 'end');
        if ($from > $to) {
            respond(['error' => 'The start date must be on or before the end date.'], 422);
        }
        $stmt = $pdo->prepare(
            'SELECT e.id, e.branch_id, e.category, e.description, e.amount, e.expense_date,
                    e.is_voided, e.created_at, b.name AS branch_name,
                    creator.full_name AS created_by_name, voider.full_name AS voided_by_name
             FROM expenses e
             LEFT JOIN branches b ON b.id = e.branch_id
             LEFT JOIN users creator ON creator.id = e.created_by
             LEFT JOIN users voider ON voider.id = e.voided_by
             WHERE e.expense_date >= ? AND e.expense_date <= ?
             ORDER BY e.expense_date DESC, e.id DESC
             LIMIT 201'
        );
        $stmt->execute([$from->format('Y-m-d'), $to->format('Y-m-d')]);
        $expenses = $stmt->fetchAll();
        $hasMore = count($expenses) > 200;
        if ($hasMore) {
            array_pop($expenses);
        }
        respond(['expenses' => $expenses, 'has_more' => $hasMore, 'categories' => expense_category_labels()]);
    }

    if ($method === 'POST' && $path === '/api/expenses') {
        $manager = require_manager();
        $category = (string)($data['category'] ?? '');
        if (!array_key_exists($category, expense_category_labels())) {
            respond(['error' => 'Choose a valid expense category.'], 422);
        }
        $amount = $data['amount'] ?? null;
        if ((!is_string($amount) && !is_int($amount) && !is_float($amount)) ||
            !preg_match('/^\d{1,12}(?:\.\d{1,2})?$/D', (string)$amount) || (float)$amount <= 0) {
            respond(['error' => 'Enter an expense amount greater than zero with up to two decimal places.'], 422);
        }
        $expenseDate = parse_calendar_date($data['expense_date'] ?? null, 'expense');
        $description = required_string($data, 'description', 255);
        $branchId = null;
        if (isset($data['branch_id']) && (string)$data['branch_id'] !== '') {
            $branchId = filter_var($data['branch_id'], FILTER_VALIDATE_INT);
            if (!$branchId || $branchId < 1) {
                respond(['error' => 'Choose a valid branch or select General / shared.'], 422);
            }
            require_active_branch($pdo, (int)$branchId);
        }
        $pdo->beginTransaction();
        try {
            $stmt = $pdo->prepare(
                'INSERT INTO expenses (branch_id, category, description, amount, expense_date, created_by)
                 VALUES (?, ?, ?, ?, ?, ?)'
            );
            $stmt->execute([
                $branchId,
                $category,
                $description,
                number_format((float)$amount, 2, '.', ''),
                $expenseDate->format('Y-m-d'),
                $manager['id'],
            ]);
            $expenseId = (int)$pdo->lastInsertId();
            audit($pdo, $manager, 'expense_recorded', 'expense', $expenseId, [
                'category' => $category,
                'amount' => number_format((float)$amount, 2, '.', ''),
                'expense_date' => $expenseDate->format('Y-m-d'),
            ]);
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
        respond(['ok' => true, 'expense_id' => $expenseId], 201);
    }

    if ($method === 'POST' && $path === '/api/expenses/reset') {
        $manager = require_manager();
        if (($data['confirmation'] ?? '') !== 'RESET') {
            respond(['error' => 'Type RESET to permanently delete all expense records.'], 422);
        }
        $pdo->beginTransaction();
        try {
            $expenseCount = (int)$pdo->query('SELECT COUNT(*) FROM expenses')->fetchColumn();
            $pdo->exec('DELETE FROM expenses');
            audit($pdo, $manager, 'expenses_reset', 'expenses', null, [
                'record_count' => $expenseCount,
            ]);
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
        respond(['ok' => true, 'deleted_count' => $expenseCount]);
    }

    if ($method === 'DELETE' && preg_match('#^/api/expenses/(\d+)$#', $path, $match)) {
        $manager = require_manager();
        $expenseId = (int)$match[1];
        $pdo->beginTransaction();
        try {
            $stmt = $pdo->prepare('SELECT branch_id, is_voided FROM expenses WHERE id = ? FOR UPDATE');
            $stmt->execute([$expenseId]);
            $expense = $stmt->fetch();
            if (!$expense) {
                $pdo->rollBack();
                respond(['error' => 'This expense could not be found.'], 404);
            }
            if ((int)$expense['is_voided'] === 1) {
                $pdo->rollBack();
                respond(['error' => 'This expense has already been voided.'], 409);
            }
            $pdo->prepare(
                'UPDATE expenses SET is_voided = 1, voided_by = ?, voided_at = NOW() WHERE id = ?'
            )->execute([$manager['id'], $expenseId]);
            audit($pdo, $manager, 'expense_voided', 'expense', $expenseId, [
                'branch_id' => $expense['branch_id'] === null ? null : (int)$expense['branch_id'],
            ]);
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
        respond(['ok' => true]);
    }

    if ($method === 'GET' && $path === '/api/catalog') {
        respond(catalog_data($pdo));
    }

    if ($method === 'GET' && $path === '/api/products') {
        $user = require_permission('stock_view');
        [$branch] = current_branch_filter($user);
        if ($user['role'] === 'employee' && !$branch) {
            respond(['error' => 'This account is not assigned to a branch. Please contact a manager.'], 422);
        }
        $sql = 'SELECT p.id AS product_id, p.name, p.description, p.image_path, c.name AS category, c.id AS category_id,
                v.id AS variant_id, v.sku, v.barcode, v.buying_price, v.selling_price, co.id AS color_id, co.name AS color, co.hex_code,
                si.id AS size_id, si.name AS size, COALESCE(i.quantity, 0) AS quantity,
                COALESCE(i.quantity - (
                    SELECT COALESCE(SUM(oi.quantity), 0)
                    FROM customer_order_items oi
                    JOIN customer_orders o ON o.id = oi.order_id
                    WHERE o.branch_id = i.branch_id AND oi.variant_id = v.id
                      AND o.status = \'pending\' AND o.expires_at > NOW()
                ), 0) AS available_quantity,
                COALESCE(i.reorder_level, 5) AS reorder_level, b.name AS branch_name, b.id AS branch_id
                FROM products p JOIN categories c ON c.id = p.category_id
                JOIN product_variants v ON v.product_id = p.id AND v.is_active = 1
                LEFT JOIN colors co ON co.id = v.color_id LEFT JOIN sizes si ON si.id = v.size_id';
        $params = [];
        if ($user['role'] === 'employee') {
            $sql .= ' LEFT JOIN inventory i ON i.variant_id = v.id AND i.branch_id = ?
                      JOIN branches b ON b.id = i.branch_id AND b.is_active = 1
                      WHERE p.is_active = 1';
            $params[] = $branch;
        } elseif ($branch) {
            require_active_branch($pdo, (int)$branch);
            $sql .= ' LEFT JOIN inventory i ON i.variant_id = v.id AND i.branch_id = ?
                      JOIN branches b ON b.id = ? AND b.is_active = 1
                      WHERE p.is_active = 1';
            $params[] = $branch;
            $params[] = $branch;
        } else {
            $sql .= ' LEFT JOIN inventory i ON i.variant_id = v.id
                      LEFT JOIN branches b ON b.id = i.branch_id AND b.is_active = 1
                      WHERE p.is_active = 1';
        }
        $sql .= ' ORDER BY p.name, co.name, si.sort_order, si.name';
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        respond(['products' => $stmt->fetchAll()]);
    }

    if ($method === 'POST' && $path === '/api/products') {
        $manager = require_manager();
        $branchId = filter_var($data['branch_id'] ?? '', FILTER_VALIDATE_INT);
        $categoryId = filter_var($data['category_id'] ?? '', FILTER_VALIDATE_INT);
        $variants = $data['variants'] ?? null;
        if (!$branchId || !$categoryId || !is_array($variants) || count($variants) < 1) {
            respond(['error' => 'Select a branch, category, and at least one size/color variant.'], 422);
        }
        require_active_branch($pdo, (int)$branchId);
        $categoryCheck = $pdo->prepare('SELECT id FROM categories WHERE id = ? AND is_active = 1');
        $categoryCheck->execute([$categoryId]);
        if (!$categoryCheck->fetchColumn()) {
            respond(['error' => 'This category does not exist or is currently inactive.'], 422);
        }
        $name = required_string($data, 'name');
        $imagePaths = $data['image_paths'] ?? null;
        if (!is_array($imagePaths) || count($imagePaths) < 2) {
            respond(['error' => 'Upload at least two product images.'], 422);
        }
        $imagePaths = array_map(static fn($path): string => is_string($path) ? trim($path) : '', $imagePaths);
        if (count(array_unique($imagePaths)) !== count($imagePaths)) {
            respond(['error' => 'Choose different images for the product gallery.'], 422);
        }
        foreach ($imagePaths as $path) {
            if (
                !preg_match('#^/uploads/[A-Za-z0-9]+\.(jpg|png|webp)$#i', $path) ||
                !is_file(dirname(__DIR__) . '/public' . $path)
            ) {
                respond(['error' => 'Please upload each product image using the image upload form.'], 422);
            }
        }
        $imagePath = $imagePaths[0];
        $notificationSettings = notification_settings($pdo);
        $lowStockItems = [];
        $stockAddedItems = [];
        $stockAdded = false;
        $pdo->beginTransaction();
        try {
            $stmt = $pdo->prepare('INSERT INTO products (category_id, name, description, image_path, created_by) VALUES (?, ?, ?, ?, ?)');
            $stmt->execute([$categoryId, $name, trim((string)($data['description'] ?? '')) ?: null, $imagePath ?: null, $manager['id']]);
            $productId = (int)$pdo->lastInsertId();
            $imageInsert = $pdo->prepare('INSERT INTO product_images (product_id, image_path, sort_order) VALUES (?, ?, ?)');
            foreach ($imagePaths as $index => $path) {
                $imageInsert->execute([$productId, $path, $index]);
            }
            foreach ($variants as $variant) {
                if (!is_array($variant)) {
                    throw new InvalidArgumentException('The color and size details are invalid.');
                }
                $colorId = filter_var($variant['color_id'] ?? '', FILTER_VALIDATE_INT);
                $sizeId = filter_var($variant['size_id'] ?? '', FILTER_VALIDATE_INT);
                $quantity = filter_var($variant['quantity'] ?? '', FILTER_VALIDATE_INT);
                $price = filter_var($variant['selling_price'] ?? '', FILTER_VALIDATE_FLOAT);
                $buying = filter_var($variant['buying_price'] ?? 0, FILTER_VALIDATE_FLOAT);
                $barcode = trim((string)($variant['barcode'] ?? ''));
                if ($barcode !== '' && (strlen($barcode) > 100 || !preg_match('/^[A-Za-z0-9._-]+$/', $barcode))) {
                    throw new InvalidArgumentException('Barcode must contain only letters, numbers, dots, dashes, or underscores.');
                }
                if (!$colorId || !$sizeId || $quantity === false || $quantity < 0 || $price === false || $price <= 0 || $buying === false || $buying < 0) {
                    throw new InvalidArgumentException('Check the product color, size, price, and quantity.');
                }
                $sku = strtoupper(substr(preg_replace('/[^A-Za-z0-9]+/', '-', $name), 0, 24) . '-' . $colorId . '-' . $sizeId . '-' . bin2hex(random_bytes(2)));
                $stmt = $pdo->prepare('INSERT INTO product_variants (product_id, color_id, size_id, sku, barcode, buying_price, selling_price) VALUES (?, ?, ?, ?, ?, ?, ?)');
                $stmt->execute([$productId, $colorId, $sizeId, $sku, $barcode !== '' ? $barcode : $sku, $buying, $price]);
                $variantId = (int)$pdo->lastInsertId();
                $stmt = $pdo->prepare('INSERT INTO inventory (branch_id, variant_id, quantity, reorder_level) VALUES (?, ?, ?, ?)');
                $stmt->execute([$branchId, $variantId, $quantity, max(0, (int)($data['reorder_level'] ?? 5))]);
                if ($quantity > 0) {
                    $stockAdded = true;
                    $stockAddedItems[] = ['variant_id' => $variantId, 'branch_id' => (int)$branchId, 'change' => $quantity, 'quantity' => $quantity];
                    if ($quantity <= max(0, (int)$notificationSettings['low_stock_threshold'])) {
                        $lowStockItems[] = ['variant_id' => $variantId, 'branch_id' => (int)$branchId, 'quantity' => $quantity];
                    }
                }
                $stmt = $pdo->prepare(
                    "INSERT INTO stock_movements (branch_id, variant_id, user_id, movement_type, quantity_change, quantity_before, quantity_after, reason)
                     VALUES (?, ?, ?, 'opening', ?, 0, ?, 'Stock ya mwanzo')"
                );
                $stmt->execute([$branchId, $variantId, $manager['id'], $quantity, $quantity]);
            }
            audit($pdo, $manager, 'product_created', 'product', $productId, ['name' => $name]);
            $pdo->commit();
            try {
                $lowStockEmailSent = send_low_stock_alert($pdo, $lowStockItems, $notificationSettings);
            } catch (PDOException | RuntimeException $e) {
                error_log('Low-stock email preparation failed: ' . $e->getMessage());
                $lowStockEmailSent = false;
            }
            try {
                $stockAddedEmailSent = send_stock_added_alert($pdo, $stockAddedItems, $notificationSettings);
            } catch (PDOException | RuntimeException $e) {
                error_log('Restock email preparation failed: ' . $e->getMessage());
                $stockAddedEmailSent = false;
            }
            respond(['ok' => true, 'product_id' => $productId, 'notifications' => [
                'stock_added_notice' => $stockAdded && $notificationSettings['stock_added_notice_enabled'] === '1',
                'stock_added_email_queued' => $stockAddedEmailSent,
                'low_stock_email_queued' => $lowStockEmailSent,
            ]], 201);
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            if ($e instanceof InvalidArgumentException) {
                respond(['error' => $e->getMessage()], 422);
            }
            if ($e instanceof PDOException && (string)$e->getCode() === '23000') {
                respond(['error' => 'The same color and size combination was entered more than once.'], 409);
            }
            throw $e;
        }
    }

    if ($method === 'PATCH' && preg_match('#^/api/products/(\d+)$#', $path, $match)) {
        $manager = require_manager();
        $productId = (int)$match[1];
        $name = required_string($data, 'name');
        $categoryId = filter_var($data['category_id'] ?? '', FILTER_VALIDATE_INT);
        $variantId = filter_var($data['variant_id'] ?? '', FILTER_VALIDATE_INT);
        $buyingPrice = filter_var($data['buying_price'] ?? '', FILTER_VALIDATE_FLOAT);
        $sellingPrice = filter_var($data['selling_price'] ?? '', FILTER_VALIDATE_FLOAT);
        $barcode = trim((string)($data['barcode'] ?? ''));
        if ($barcode !== '' && (strlen($barcode) > 100 || !preg_match('/^[A-Za-z0-9._-]+$/', $barcode))) {
            respond(['error' => 'Barcode must contain only letters, numbers, dots, dashes, or underscores.'], 422);
        }
        if (!$categoryId || !$variantId || $buyingPrice === false || $buyingPrice < 0 || $sellingPrice === false || $sellingPrice <= 0) {
            respond(['error' => 'The product category and prices are invalid.'], 422);
        }
        $pdo->beginTransaction();
        try {
            $stmt = $pdo->prepare('UPDATE products SET name = ?, category_id = ?, description = ? WHERE id = ? AND is_active = 1');
            $stmt->execute([$name, $categoryId, trim((string)($data['description'] ?? '')) ?: null, $productId]);
            $stmt = $pdo->prepare('UPDATE product_variants SET barcode = ?, buying_price = ?, selling_price = ? WHERE id = ? AND product_id = ? AND is_active = 1');
            $stmt->execute([$barcode !== '' ? $barcode : null, $buyingPrice, $sellingPrice, $variantId, $productId]);
            if ($stmt->rowCount() === 0) {
                $check = $pdo->prepare('SELECT id FROM product_variants WHERE id = ? AND product_id = ? AND is_active = 1');
                $check->execute([$variantId, $productId]);
                if (!$check->fetchColumn()) {
                    throw new InvalidArgumentException('This variant does not belong to the selected product.');
                }
            }
            audit($pdo, $manager, 'product_updated', 'product', $productId);
            $pdo->commit();
            respond(['ok' => true]);
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            if ($e instanceof InvalidArgumentException) {
                respond(['error' => $e->getMessage()], 422);
            }
            throw $e;
        }
    }

    if ($method === 'POST' && preg_match('#^/api/products/(\d+)/variants$#', $path, $match)) {
        $manager = require_manager();
        $productId = (int)$match[1];
        $branchId = filter_var($data['branch_id'] ?? '', FILTER_VALIDATE_INT);
        $colorId = filter_var($data['color_id'] ?? '', FILTER_VALIDATE_INT);
        $sizeId = filter_var($data['size_id'] ?? '', FILTER_VALIDATE_INT);
        $quantity = filter_var($data['quantity'] ?? '', FILTER_VALIDATE_INT);
        $buying = filter_var($data['buying_price'] ?? '', FILTER_VALIDATE_FLOAT);
        $selling = filter_var($data['selling_price'] ?? '', FILTER_VALIDATE_FLOAT);
        $barcode = trim((string)($data['barcode'] ?? ''));
        if ($barcode !== '' && (strlen($barcode) > 100 || !preg_match('/^[A-Za-z0-9._-]+$/', $barcode))) {
            respond(['error' => 'Barcode must contain only letters, numbers, dots, dashes, or underscores.'], 422);
        }
        if (!$branchId || !$colorId || !$sizeId || $quantity === false || $quantity < 0 || $buying === false || $buying < 0 || $selling === false || $selling <= 0) {
            respond(['error' => 'Check the branch, color, size, prices, and quantity.'], 422);
        }
        require_active_branch($pdo, (int)$branchId);
        $notificationSettings = notification_settings($pdo);
        $lowStockItems = [];
        $stockAddedItems = [];
        $pdo->beginTransaction();
        try {
            $stmt = $pdo->prepare('SELECT name FROM products WHERE id = ? AND is_active = 1');
            $stmt->execute([$productId]);
            $productName = $stmt->fetchColumn();
            if (!$productName) {
                throw new InvalidArgumentException('Product not found.');
            }
            $sku = strtoupper(substr(preg_replace('/[^A-Za-z0-9]+/', '-', $productName), 0, 24) . '-' . $colorId . '-' . $sizeId . '-' . bin2hex(random_bytes(2)));
            $stmt = $pdo->prepare('INSERT INTO product_variants (product_id, color_id, size_id, sku, barcode, buying_price, selling_price) VALUES (?, ?, ?, ?, ?, ?, ?)');
            $stmt->execute([$productId, $colorId, $sizeId, $sku, $barcode !== '' ? $barcode : $sku, $buying, $selling]);
            $variantId = (int)$pdo->lastInsertId();
            $stmt = $pdo->prepare('INSERT INTO inventory (branch_id, variant_id, quantity, reorder_level) VALUES (?, ?, ?, ?)');
            $stmt->execute([$branchId, $variantId, $quantity, max(0, (int)($data['reorder_level'] ?? 5))]);
            if ($quantity > 0) {
                $stockAddedItems[] = ['variant_id' => $variantId, 'branch_id' => (int)$branchId, 'change' => $quantity, 'quantity' => $quantity];
            }
            if ($quantity > 0 && $quantity <= max(0, (int)$notificationSettings['low_stock_threshold'])) {
                $lowStockItems[] = ['variant_id' => $variantId, 'branch_id' => (int)$branchId, 'quantity' => $quantity];
            }
            $stmt = $pdo->prepare(
                "INSERT INTO stock_movements (branch_id, variant_id, user_id, movement_type, quantity_change, quantity_before, quantity_after, reason)
                 VALUES (?, ?, ?, 'opening', ?, 0, ?, 'Variant mpya')"
            );
            $stmt->execute([$branchId, $variantId, $manager['id'], $quantity, $quantity]);
            audit($pdo, $manager, 'product_variant_created', 'variant', $variantId, ['product_id' => $productId]);
            $pdo->commit();
            try {
                $lowStockEmailSent = send_low_stock_alert($pdo, $lowStockItems, $notificationSettings);
            } catch (PDOException | RuntimeException $e) {
                error_log('Low-stock email preparation failed: ' . $e->getMessage());
                $lowStockEmailSent = false;
            }
            try {
                $stockAddedEmailSent = send_stock_added_alert($pdo, $stockAddedItems, $notificationSettings);
            } catch (PDOException | RuntimeException $e) {
                error_log('Restock email preparation failed: ' . $e->getMessage());
                $stockAddedEmailSent = false;
            }
            respond(['ok' => true, 'variant_id' => $variantId, 'notifications' => [
                'stock_added_notice' => $quantity > 0 && $notificationSettings['stock_added_notice_enabled'] === '1',
                'stock_added_email_queued' => $stockAddedEmailSent,
                'low_stock_email_queued' => $lowStockEmailSent,
            ]], 201);
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            if ($e instanceof InvalidArgumentException) {
                respond(['error' => $e->getMessage()], 422);
            }
            if ($e instanceof PDOException && (string)$e->getCode() === '23000') {
                respond(['error' => 'That color and size combination already exists.'], 409);
            }
            throw $e;
        }
    }

    if ($method === 'DELETE' && preg_match('#^/api/products/(\d+)$#', $path, $match)) {
        $manager = require_manager();
        $productId = (int)$match[1];
        $stmt = $pdo->prepare('UPDATE products SET is_active = 0 WHERE id = ?');
        $stmt->execute([$productId]);
        $pdo->prepare('UPDATE product_variants SET is_active = 0 WHERE product_id = ?')->execute([$productId]);
        audit($pdo, $manager, 'product_archived', 'product', $productId);
        respond(['ok' => true]);
    }

    if ($method === 'POST' && $path === '/api/products/archive') {
        $manager = require_manager();
        $productIds = $data['product_ids'] ?? null;
        if (!is_array($productIds) || count($productIds) < 1 || count($productIds) > 100) {
            respond(['error' => 'Select at least one product to delete.'], 422);
        }
        $productIds = array_values(array_unique(array_map('intval', $productIds)));
        if (in_array(0, $productIds, true)) {
            respond(['error' => 'The selected products are invalid.'], 422);
        }
        $placeholders = implode(',', array_fill(0, count($productIds), '?'));
        $pdo->beginTransaction();
        try {
            $stmt = $pdo->prepare("UPDATE products SET is_active = 0 WHERE id IN ($placeholders)");
            $stmt->execute($productIds);
            $affectedCount = $stmt->rowCount();
            $variantStmt = $pdo->prepare("UPDATE product_variants SET is_active = 0 WHERE product_id IN ($placeholders)");
            $variantStmt->execute($productIds);
            audit($pdo, $manager, 'products_archived', 'products', null, [
                'product_ids' => $productIds,
                'record_count' => $affectedCount,
            ]);
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
        respond(['ok' => true, 'archived_count' => $affectedCount]);
    }

    if ($method === 'POST' && preg_match('#^/api/stock/(\d+)/adjust$#', $path, $match)) {
        $manager = require_manager();
        $variantId = (int)$match[1];
        $branchId = filter_var($data['branch_id'] ?? '', FILTER_VALIDATE_INT);
        $change = filter_var($data['quantity_change'] ?? '', FILTER_VALIDATE_INT);
        $reason = required_string($data, 'reason', 255);
        if (!$branchId || $change === false || $change === 0) {
            respond(['error' => 'A branch and a non-zero quantity adjustment are required.'], 422);
        }
        require_active_branch($pdo, (int)$branchId);
        $notificationSettings = notification_settings($pdo);
        $lowStockItems = [];
        $stockAddedItems = [];
        $pdo->beginTransaction();
        try {
            $variantCheck = $pdo->prepare('SELECT id FROM product_variants WHERE id = ? AND is_active = 1');
            $variantCheck->execute([$variantId]);
            if (!$variantCheck->fetchColumn()) {
                throw new InvalidArgumentException('Product variant not found.');
            }
            $pdo->prepare('INSERT IGNORE INTO inventory (branch_id, variant_id, quantity, reorder_level) VALUES (?, ?, 0, ?)')->execute([
                $branchId, $variantId, max(0, (int)($data['reorder_level'] ?? 5)),
            ]);
            $stmt = $pdo->prepare('SELECT quantity FROM inventory WHERE branch_id = ? AND variant_id = ? FOR UPDATE');
            $stmt->execute([$branchId, $variantId]);
            $before = $stmt->fetchColumn();
            if ($before === false) {
                throw new RuntimeException('Inventory record haikuweza kupatikana baada ya kuanzishwa.');
            }
            $before = (int)$before;
            $after = $before + $change;
            if ($after < 0) {
                throw new InvalidArgumentException('Stock cannot be less than zero.');
            }
            $reserved = reserved_customer_order_quantity($pdo, (int)$branchId, $variantId);
            if ($after < $reserved) {
                throw new InvalidArgumentException(
                    'Stock cannot be reduced below the ' . $reserved . ' units reserved for pending customer orders. Reject or complete those orders first.'
                );
            }
            $threshold = max(0, (int)$notificationSettings['low_stock_threshold']);
            if ($before > $threshold && $after <= $threshold) {
                $lowStockItems[] = ['variant_id' => $variantId, 'branch_id' => (int)$branchId, 'quantity' => $after];
            }
            if ($change > 0) {
                $stockAddedItems[] = ['variant_id' => $variantId, 'branch_id' => (int)$branchId, 'change' => $change, 'quantity' => $after];
            }
            $pdo->prepare('UPDATE inventory SET quantity = ? WHERE branch_id = ? AND variant_id = ?')->execute([$after, $branchId, $variantId]);
            $pdo->prepare(
                "INSERT INTO stock_movements (branch_id, variant_id, user_id, movement_type, quantity_change, quantity_before, quantity_after, reason)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?)"
            )->execute([$branchId, $variantId, $manager['id'], $change > 0 ? 'adjustment_in' : 'adjustment_out', $change, $before, $after, $reason]);
            audit($pdo, $manager, 'stock_adjusted', 'variant', $variantId, ['change' => $change, 'branch_id' => $branchId, 'reason' => $reason]);
            $pdo->commit();
            try {
                $lowStockEmailSent = send_low_stock_alert($pdo, $lowStockItems, $notificationSettings);
            } catch (PDOException | RuntimeException $e) {
                error_log('Low-stock email preparation failed: ' . $e->getMessage());
                $lowStockEmailSent = false;
            }
            try {
                $stockAddedEmailSent = send_stock_added_alert($pdo, $stockAddedItems, $notificationSettings);
            } catch (PDOException | RuntimeException $e) {
                error_log('Restock email preparation failed: ' . $e->getMessage());
                $stockAddedEmailSent = false;
            }
            respond(['ok' => true, 'quantity' => $after, 'notifications' => [
                'stock_added_notice' => $change > 0 && $notificationSettings['stock_added_notice_enabled'] === '1',
                'stock_added_email_queued' => $stockAddedEmailSent,
                'low_stock_email_queued' => $lowStockEmailSent,
            ]]);
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            if ($e instanceof InvalidArgumentException) {
                respond(['error' => $e->getMessage()], 422);
            }
            throw $e;
        }
    }

    if ($method === 'GET' && $path === '/api/staff') {
        require_manager();
        $stmt = $pdo->query(
            'SELECT u.id, u.full_name, u.username, u.phone, u.email, u.profile_picture_path, u.role, u.branch_id, u.discount_limit_percent, u.permissions, u.is_active,
             b.name AS branch_name, u.last_login_at FROM users u LEFT JOIN branches b ON b.id = u.branch_id ORDER BY u.created_at DESC'
        );
        $staff = $stmt->fetchAll();
        foreach ($staff as &$person) $person['permissions'] = $person['permissions'] ? (json_decode((string)$person['permissions'], true) ?: []) : default_staff_permissions((string)$person['role']);
        unset($person);
        respond(['staff' => $staff]);
    }

    if ($method === 'POST' && $path === '/api/staff') {
        $manager = require_manager();
        $name = required_string($data, 'full_name');
        $username = strtolower(required_string($data, 'username', 60));
        $password = (string)($data['password'] ?? '');
        $branchId = filter_var($data['branch_id'] ?? '', FILTER_VALIDATE_INT);
        $role = ($data['role'] ?? 'employee') === 'manager' ? 'manager' : 'employee';
        $discount = filter_var($data['discount_limit_percent'] ?? 0, FILTER_VALIDATE_FLOAT);
        $profilePicture = trim((string)($data['profile_picture_path'] ?? '')) ?: null;
        $permissions = is_array($data['permissions'] ?? null) ? array_values(array_intersect($data['permissions'], ['sales', 'stock_view', 'stock_adjust', 'stock_transfer', 'returns', 'cash_close', 'reports'])) : default_staff_permissions($role);
        if (!preg_match('/^[a-z0-9._-]{3,60}$/', $username) || strlen($password) < 10 || !$branchId || $discount === false || $discount < 0 || $discount > 100) {
            respond(['error' => 'Enter a valid username, a password of at least 10 characters, a branch, and a discount limit from 0 to 100.'], 422);
        }
        if ($profilePicture !== null && !preg_match('#^/uploads/[A-Za-z0-9]+\.(jpg|png|webp)$#i', $profilePicture)) {
            respond(['error' => 'Upload the profile picture using the profile picture form.'], 422);
        }
        require_active_branch($pdo, (int)$branchId);
        $stmt = $pdo->prepare(
            'INSERT INTO users (branch_id, full_name, username, email, phone, profile_picture_path, password_hash, role, discount_limit_percent, permissions)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        try {
            $stmt->execute([$branchId, $name, $username, trim((string)($data['email'] ?? '')) ?: null, trim((string)($data['phone'] ?? '')) ?: null, $profilePicture, password_hash($password, PASSWORD_DEFAULT), $role, $discount, json_encode($permissions)]);
        } catch (PDOException $e) {
            if ((string)$e->getCode() === '23000') {
                respond(['error' => 'That username or email is already in use.'], 409);
            }
            throw $e;
        }
        $id = (int)$pdo->lastInsertId();
        audit($pdo, $manager, 'staff_created', 'user', $id);
        respond(['ok' => true, 'id' => $id], 201);
    }

    if ($method === 'PATCH' && preg_match('#^/api/staff/(\d+)$#', $path, $match)) {
        $manager = require_manager();
        $id = (int)$match[1];
        if ($id === (int)$manager['id'] && isset($data['is_active']) && !(bool)$data['is_active']) {
            respond(['error' => 'You cannot deactivate your own account.'], 422);
        }
        if (isset($data['is_active'])) {
            $pdo->prepare('UPDATE users SET is_active = ? WHERE id = ?')->execute([(int)(bool)$data['is_active'], $id]);
        } else {
            $name = required_string($data, 'full_name');
            $branchId = filter_var($data['branch_id'] ?? '', FILTER_VALIDATE_INT);
            $discount = filter_var($data['discount_limit_percent'] ?? 0, FILTER_VALIDATE_FLOAT);
            $role = ($data['role'] ?? 'employee') === 'manager' ? 'manager' : 'employee';
            $permissions = is_array($data['permissions'] ?? null) ? array_values(array_intersect($data['permissions'], ['sales', 'stock_view', 'stock_adjust', 'stock_transfer', 'returns', 'cash_close', 'reports'])) : default_staff_permissions($role);
            if (!$branchId || $discount === false || $discount < 0 || $discount > 100) {
                respond(['error' => 'The branch or discount limit is invalid.'], 422);
            }
            require_active_branch($pdo, (int)$branchId);
            if ($id === (int)$manager['id'] && $role !== 'manager') {
                respond(['error' => 'You cannot change your own account role.'], 422);
            }
            $sql = 'UPDATE users SET full_name = ?, phone = ?, email = ?, branch_id = ?, role = ?, discount_limit_percent = ?, permissions = ?';
            $params = [$name, trim((string)($data['phone'] ?? '')) ?: null, trim((string)($data['email'] ?? '')) ?: null, $branchId, $role, $discount, json_encode($permissions)];
            if (array_key_exists('profile_picture_path', $data)) {
                $profilePicture = trim((string)$data['profile_picture_path']) ?: null;
                if ($profilePicture !== null && !preg_match('#^/uploads/[A-Za-z0-9]+\.(jpg|png|webp)$#i', $profilePicture)) {
                    respond(['error' => 'Upload the profile picture using the profile picture form.'], 422);
                }
                $sql .= ', profile_picture_path = ?';
                $params[] = $profilePicture;
            }
            if (!empty($data['password'])) {
                if (strlen((string)$data['password']) < 10) {
                    respond(['error' => 'Password must be at least 10 characters long.'], 422);
                }
                $sql .= ', password_hash = ?';
                $params[] = password_hash((string)$data['password'], PASSWORD_DEFAULT);
            }
            $sql .= ' WHERE id = ?';
            $params[] = $id;
            $pdo->prepare($sql)->execute($params);
            if ($id === (int)$manager['id'] && array_key_exists('profile_picture_path', $data)) {
                $_SESSION['user']['profile_picture_path'] = $profilePicture;
            }
        }
        audit($pdo, $manager, 'staff_updated', 'user', $id);
        respond(['ok' => true]);
    }

    if ($method === 'DELETE' && preg_match('#^/api/staff/(\d+)$#', $path, $match)) {
        $manager = require_manager();
        $id = (int)$match[1];
        if ($id === (int)$manager['id']) {
            respond(['error' => 'You cannot deactivate your own account.'], 422);
        }
        $pdo->prepare('UPDATE users SET is_active = 0 WHERE id = ?')->execute([$id]);
        audit($pdo, $manager, 'staff_deactivated', 'user', $id);
        respond(['ok' => true]);
    }

    if ($method === 'GET' && $path === '/api/operations') {
        $user = require_user();
        $from = $_GET['from'] ?? date('Y-m-01');
        $to = $_GET['to'] ?? date('Y-m-d');
        parse_calendar_date($from, 'from');
        parse_calendar_date($to, 'to');
        $branchId = $user['role'] === 'manager' ? (filter_var($_GET['branch_id'] ?? '', FILTER_VALIDATE_INT) ?: null) : (int)$user['branch_id'];
        $params = [$from, $to];
        $where = 'a.work_date BETWEEN ? AND ?';
        if ($branchId) { $where .= ' AND a.branch_id = ?'; $params[] = $branchId; }
        if ($user['role'] === 'employee') { $where .= ' AND a.user_id = ?'; $params[] = $user['id']; }
        $stmt = $pdo->prepare("SELECT a.*, u.full_name, u.username, b.name AS branch_name FROM attendance_records a JOIN users u ON u.id = a.user_id JOIN branches b ON b.id = a.branch_id WHERE {$where} ORDER BY a.work_date DESC, u.full_name");
        $stmt->execute($params);
        $attendance = $stmt->fetchAll();
        $shiftParams = [$from, $to];
        $shiftWhere = 's.shift_date BETWEEN ? AND ?';
        if ($branchId) { $shiftWhere .= ' AND s.branch_id = ?'; $shiftParams[] = $branchId; }
        if ($user['role'] === 'employee') { $shiftWhere .= ' AND s.user_id = ?'; $shiftParams[] = $user['id']; }
        $stmt = $pdo->prepare("SELECT s.*, u.full_name, u.username, b.name AS branch_name FROM staff_shifts s JOIN users u ON u.id = s.user_id JOIN branches b ON b.id = s.branch_id WHERE {$shiftWhere} ORDER BY s.shift_date DESC, s.start_time");
        $stmt->execute($shiftParams);
        $shifts = $stmt->fetchAll();
        $leaveParams = [];
        $leaveWhere = '1=1';
        if ($user['role'] === 'employee') { $leaveWhere .= ' AND l.user_id = ?'; $leaveParams[] = $user['id']; }
        elseif ($branchId) { $leaveWhere .= ' AND l.branch_id = ?'; $leaveParams[] = $branchId; }
        $stmt = $pdo->prepare("SELECT l.*, u.full_name, u.username, r.full_name AS reviewer_name, b.name AS branch_name FROM leave_requests l JOIN users u ON u.id = l.user_id JOIN branches b ON b.id = l.branch_id LEFT JOIN users r ON r.id = l.reviewed_by WHERE {$leaveWhere} ORDER BY l.created_at DESC LIMIT 200");
        $stmt->execute($leaveParams);
        $leave = $stmt->fetchAll();
        respond(['attendance' => $attendance, 'shifts' => $shifts, 'leave_requests' => $leave, 'from' => $from, 'to' => $to]);
    }

    if ($method === 'GET' && $path === '/api/staff/performance') {
        require_manager();
        $from = $_GET['from'] ?? date('Y-m-01'); $to = $_GET['to'] ?? date('Y-m-d');
        parse_calendar_date($from, 'from'); parse_calendar_date($to, 'to');
        $branchId = filter_var($_GET['branch_id'] ?? '', FILTER_VALIDATE_INT);
        $sql = "SELECT u.id, u.full_name, u.username, b.name AS branch_name,
                       COUNT(DISTINCT s.id) AS sales_count, COALESCE(SUM(s.grand_total), 0) AS revenue,
                       COALESCE(SUM(s.discount_total), 0) AS discounts,
                       COALESCE(SUM(si.quantity), 0) AS units_sold,
                       COALESCE(t.revenue_target, 0) AS revenue_target,
                       COALESCE(t.commission_percent, 0) AS commission_percent
                FROM users u LEFT JOIN branches b ON b.id = u.branch_id
                LEFT JOIN sales s ON s.employee_id = u.id AND s.status = 'completed' AND s.sold_at >= ? AND s.sold_at < DATE_ADD(?, INTERVAL 1 DAY)
                LEFT JOIN sale_items si ON si.sale_id = s.id
                LEFT JOIN employee_targets t ON t.user_id = u.id AND t.target_month = ?
                WHERE u.role = 'employee' AND u.is_active = 1";
        $params = [$from, $to, date('Y-m-01', strtotime($from))];
        if ($branchId) { $sql .= ' AND u.branch_id = ?'; $params[] = $branchId; }
        $sql .= ' GROUP BY u.id, u.full_name, u.username, b.name ORDER BY revenue DESC, sales_count DESC';
        $stmt = $pdo->prepare($sql); $stmt->execute($params); $performance = $stmt->fetchAll(); foreach ($performance as &$person) { $person['revenue_progress'] = (float)$person['revenue_target'] > 0 ? round((float)$person['revenue'] / (float)$person['revenue_target'] * 100, 1) : 0; $person['commission_amount'] = round((float)$person['revenue'] * (float)$person['commission_percent'] / 100, 2); } unset($person); respond(['performance' => $performance, 'from' => $from, 'to' => $to]);
    }

    if ($method === 'POST' && $path === '/api/attendance/clock-in') {
        $user = require_user();
        if (!$user['branch_id']) respond(['error' => 'Your account is not assigned to a branch.'], 422);
        $date = date('Y-m-d');
        $stmt = $pdo->prepare('SELECT id, clock_in, clock_out FROM attendance_records WHERE user_id = ? AND work_date = ?');
        $stmt->execute([$user['id'], $date]);
        $existing = $stmt->fetch();
        if ($existing && $existing['clock_in']) respond(['error' => 'You have already clocked in today.'], 422);
        if ($existing) $pdo->prepare("UPDATE attendance_records SET clock_in = NOW(), status = 'present' WHERE id = ?")->execute([$existing['id']]);
        else $pdo->prepare("INSERT INTO attendance_records (user_id, branch_id, work_date, clock_in) VALUES (?, ?, ?, NOW())")->execute([$user['id'], $user['branch_id'], $date]);
        $attendanceId = (int)($existing['id'] ?? $pdo->lastInsertId());
        $pdo->prepare("INSERT INTO attendance_events (attendance_id, user_id, branch_id, event_type, recorded_by) VALUES (?, ?, ?, 'clock_in', ?)")->execute([$attendanceId, $user['id'], $user['branch_id'], $user['id']]);
        audit($pdo, $user, 'attendance_clock_in', 'attendance', $attendanceId);
        if ($user['role'] === 'employee') notify_managers($pdo, (int)$user['branch_id'], 'Employee clocked in', $user['full_name'] . ' clocked in at ' . date('H:i') . '.', 'attendance');
        respond(['ok' => true]);
    }

    if ($method === 'GET' && $path === '/api/attendance/status') {
        $user = require_user();
        $stmt = $pdo->prepare('SELECT id, work_date, clock_in, clock_out, reopen_count FROM attendance_records WHERE user_id = ? AND work_date = ? LIMIT 1');
        $stmt->execute([$user['id'], date('Y-m-d')]);
        $attendance = $stmt->fetch() ?: null;
        respond(['attendance' => $attendance, 'can_use_pos' => $user['role'] === 'manager' || (bool)($attendance && $attendance['clock_in'] && !$attendance['clock_out'])]);
    }

    if ($method === 'POST' && $path === '/api/attendance/clock-out') {
        $user = require_user();
        $stmt = $pdo->prepare('SELECT id, clock_in, clock_out FROM attendance_records WHERE user_id = ? AND work_date = ?');
        $stmt->execute([$user['id'], date('Y-m-d')]);
        $existing = $stmt->fetch();
        if (!$existing || !$existing['clock_in']) respond(['error' => 'Clock in before clocking out.'], 422);
        if ($existing['clock_out']) respond(['error' => 'You have already clocked out today.'], 422);
        $pdo->prepare('UPDATE attendance_records SET clock_out = NOW() WHERE id = ?')->execute([$existing['id']]);
        $pdo->prepare("INSERT INTO attendance_events (attendance_id, user_id, branch_id, event_type, recorded_by) VALUES (?, ?, ?, 'clock_out', ?)")->execute([$existing['id'], $user['id'], $user['branch_id'], $user['id']]);
        audit($pdo, $user, 'attendance_clock_out', 'attendance', (int)$existing['id']);
        if ($user['role'] === 'employee') notify_managers($pdo, (int)$user['branch_id'], 'Employee clocked out', $user['full_name'] . ' clocked out at ' . date('H:i') . '.', 'attendance');
        respond(['ok' => true]);
    }

    if ($method === 'POST' && $path === '/api/attendance/reopen') {
        $manager = require_manager();
        $userId = filter_var($data['user_id'] ?? '', FILTER_VALIDATE_INT); $date = parse_calendar_date($data['date'] ?? date('Y-m-d'), 'attendance date')->format('Y-m-d');
        if (!$userId) respond(['error' => 'Choose a valid employee.'], 422);
        $stmt = $pdo->prepare("SELECT * FROM attendance_records WHERE user_id = ? AND work_date = ? AND clock_out IS NOT NULL LIMIT 1"); $stmt->execute([$userId, $date]); $attendance = $stmt->fetch();
        if (!$attendance) respond(['error' => 'There is no clocked-out attendance record to reopen for this date.'], 422);
        $pdo->prepare('UPDATE attendance_records SET clock_in = NULL, clock_out = NULL, reopen_count = reopen_count + 1, last_reopened_at = NOW(), last_reopened_by = ? WHERE id = ?')->execute([$manager['id'], $attendance['id']]);
        $pdo->prepare("INSERT INTO attendance_events (attendance_id, user_id, branch_id, event_type, recorded_by) VALUES (?, ?, ?, 'reopened', ?)")->execute([$attendance['id'], $userId, $attendance['branch_id'], $manager['id']]);
        create_notification($pdo, $userId, $attendance['branch_id'], 'Shift reopened', 'Your manager reopened your shift. You can clock in again today.', 'attendance');
        audit($pdo, $manager, 'attendance_reopened', 'attendance', (int)$attendance['id'], ['user_id' => $userId, 'date' => $date]);
        respond(['ok' => true]);
    }

    if ($method === 'POST' && $path === '/api/leave-requests') {
        $user = require_user();
        $start = (string)($data['start_date'] ?? ''); $end = (string)($data['end_date'] ?? '');
        parse_calendar_date($start, 'start'); parse_calendar_date($end, 'end');
        if ($end < $start) respond(['error' => 'The leave end date must be on or after the start date.'], 422);
        $reason = required_string($data, 'reason', 500);
        $pdo->prepare("INSERT INTO leave_requests (user_id, branch_id, start_date, end_date, reason) VALUES (?, ?, ?, ?, ?)")->execute([$user['id'], $user['branch_id'], $start, $end, $reason]);
        $id = (int)$pdo->lastInsertId();
        notify_managers($pdo, (int)$user['branch_id'], 'New leave request', $user['full_name'] . ' requested leave from ' . $start . ' to ' . $end . '.', 'leave');
        audit($pdo, $user, 'leave_requested', 'leave_request', $id, ['start_date' => $start, 'end_date' => $end]);
        respond(['ok' => true, 'id' => $id], 201);
    }

    if ($method === 'PATCH' && preg_match('#^/api/leave-requests/(\d+)$#', $path, $match)) {
        $manager = require_manager();
        $id = (int)$match[1]; $status = (string)($data['status'] ?? '');
        if (!in_array($status, ['approved', 'rejected', 'cancelled'], true)) respond(['error' => 'Invalid leave request status.'], 422);
        $stmt = $pdo->prepare('SELECT id FROM leave_requests WHERE id = ?'); $stmt->execute([$id]);
        if (!$stmt->fetchColumn()) respond(['error' => 'Leave request not found.'], 404);
        $pdo->prepare('UPDATE leave_requests SET status = ?, reviewed_by = ?, reviewed_at = NOW(), review_note = ? WHERE id = ?')->execute([$status, $manager['id'], trim((string)($data['review_note'] ?? '')) ?: null, $id]);
        $requestStmt = $pdo->prepare('SELECT user_id, branch_id FROM leave_requests WHERE id = ?'); $requestStmt->execute([$id]); $request = $requestStmt->fetch();
        if ($request) create_notification($pdo, (int)$request['user_id'], (int)$request['branch_id'], 'Leave request ' . $status, 'Your leave request has been ' . $status . '.', 'leave');
        audit($pdo, $manager, 'leave_' . $status, 'leave_request', $id);
        respond(['ok' => true]);
    }

    if ($method === 'POST' && $path === '/api/shifts') {
        $manager = require_manager();
        $userId = filter_var($data['user_id'] ?? '', FILTER_VALIDATE_INT); $branchId = filter_var($data['branch_id'] ?? '', FILTER_VALIDATE_INT);
        $date = (string)($data['shift_date'] ?? ''); parse_calendar_date($date, 'shift');
        $start = (string)($data['start_time'] ?? ''); $end = (string)($data['end_time'] ?? '');
        if (!$userId || !$branchId || !preg_match('/^\d{2}:\d{2}$/', $start) || !preg_match('/^\d{2}:\d{2}$/', $end)) respond(['error' => 'Enter a valid employee, branch, date and shift times.'], 422);
        require_active_branch($pdo, (int)$branchId);
        $stmt = $pdo->prepare("SELECT id FROM users WHERE id = ? AND role = 'employee' AND is_active = 1"); $stmt->execute([$userId]);
        if (!$stmt->fetchColumn()) respond(['error' => 'The selected employee is invalid.'], 422);
        try { $pdo->prepare('INSERT INTO staff_shifts (user_id, branch_id, shift_date, start_time, end_time, notes, created_by) VALUES (?, ?, ?, ?, ?, ?, ?)')->execute([$userId, $branchId, $date, $start, $end, trim((string)($data['notes'] ?? '')) ?: null, $manager['id']]); }
        catch (PDOException $e) { if ((string)$e->getCode() === '23000') respond(['error' => 'This employee already has a shift on that date.'], 409); throw $e; }
        audit($pdo, $manager, 'shift_created', 'shift', (int)$pdo->lastInsertId()); respond(['ok' => true], 201);
    }

    if ($method === 'PATCH' && preg_match('#^/api/shifts/(\d+)$#', $path, $match)) {
        $manager = require_manager(); $status = (string)($data['status'] ?? '');
        if (!in_array($status, ['scheduled', 'completed', 'cancelled'], true)) respond(['error' => 'Invalid shift status.'], 422);
        $pdo->prepare('UPDATE staff_shifts SET status = ? WHERE id = ?')->execute([$status, (int)$match[1]]);
        audit($pdo, $manager, 'shift_' . $status, 'shift', (int)$match[1]); respond(['ok' => true]);
    }

    if ($method === 'POST' && $path === '/api/me/password') {
        $user = require_user(); $current = (string)($data['current_password'] ?? ''); $next = (string)($data['new_password'] ?? '');
        $stmt = $pdo->prepare('SELECT password_hash FROM users WHERE id = ?'); $stmt->execute([$user['id']]);
        if (!password_verify($current, (string)$stmt->fetchColumn())) respond(['error' => 'The current password is incorrect.'], 422);
        if (strlen($next) < 10 || strlen($next) > 200) respond(['error' => 'The new password must be between 10 and 200 characters.'], 422);
        $pdo->prepare('UPDATE users SET password_hash = ? WHERE id = ?')->execute([password_hash($next, PASSWORD_DEFAULT), $user['id']]);
        audit($pdo, $user, 'password_changed', 'user', (int)$user['id']); respond(['ok' => true]);
    }

    if ($method === 'GET' && $path === '/api/stock-counts') {
        $user = require_user(); $branchId = $user['role'] === 'manager' ? (filter_var($_GET['branch_id'] ?? '', FILTER_VALIDATE_INT) ?: null) : (int)$user['branch_id'];
        $sql = 'SELECT c.*, b.name AS branch_name, u.full_name AS counted_by_name, a.full_name AS approved_by_name FROM stock_counts c JOIN branches b ON b.id = c.branch_id JOIN users u ON u.id = c.counted_by LEFT JOIN users a ON a.id = c.approved_by'; $params = [];
        if ($branchId) { $sql .= ' WHERE c.branch_id = ?'; $params[] = $branchId; } $sql .= ' ORDER BY c.created_at DESC LIMIT 100';
        $stmt = $pdo->prepare($sql); $stmt->execute($params); respond(['counts' => $stmt->fetchAll()]);
    }

    if ($method === 'POST' && $path === '/api/stock-counts') {
        $user = require_permission('stock_view'); $branchId = $user['role'] === 'manager' ? (int)($data['branch_id'] ?? 0) : (int)$user['branch_id']; $items = $data['items'] ?? null;
        if (!$branchId || !is_array($items) || !$items) respond(['error' => 'Choose a branch and add at least one counted product.'], 422);
        require_active_branch($pdo, $branchId); $pdo->beginTransaction();
        try {
            $pdo->prepare("INSERT INTO stock_counts (branch_id, counted_by, status, notes) VALUES (?, ?, 'submitted', ?)")->execute([$branchId, $user['id'], trim((string)($data['notes'] ?? '')) ?: null]); $countId = (int)$pdo->lastInsertId();
            $find = $pdo->prepare('SELECT quantity FROM inventory WHERE branch_id = ? AND variant_id = ? FOR UPDATE'); $insert = $pdo->prepare('INSERT INTO stock_count_items (stock_count_id, variant_id, system_quantity, counted_quantity, variance, reason) VALUES (?, ?, ?, ?, ?, ?)');
            foreach ($items as $item) { $variantId = filter_var($item['variant_id'] ?? '', FILTER_VALIDATE_INT); $counted = filter_var($item['counted_quantity'] ?? '', FILTER_VALIDATE_INT); if (!$variantId || $counted === false || $counted < 0) throw new InvalidArgumentException('Stock count item is invalid.'); $find->execute([$branchId, $variantId]); $system = $find->fetchColumn(); if ($system === false) throw new InvalidArgumentException('The selected product is not stocked at this branch.'); $insert->execute([$countId, $variantId, $system, $counted, $counted - (int)$system, trim((string)($item['reason'] ?? '')) ?: null]); }
            audit($pdo, $user, 'stock_count_submitted', 'stock_count', $countId); $pdo->commit(); respond(['ok' => true, 'id' => $countId], 201);
        } catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); if ($e instanceof InvalidArgumentException) respond(['error' => $e->getMessage()], 422); throw $e; }
    }

    if ($method === 'POST' && preg_match('#^/api/stock-counts/(\d+)/approve$#', $path, $match)) {
        $manager = require_manager(); $countId = (int)$match[1]; $pdo->beginTransaction();
        try {
            $stmt = $pdo->prepare("SELECT * FROM stock_counts WHERE id = ? AND status = 'submitted' FOR UPDATE"); $stmt->execute([$countId]); $count = $stmt->fetch(); if (!$count) throw new InvalidArgumentException('Only submitted stock counts can be approved.');
            $itemsStmt = $pdo->prepare('SELECT * FROM stock_count_items WHERE stock_count_id = ? FOR UPDATE'); $itemsStmt->execute([$countId]); $items = $itemsStmt->fetchAll(); $update = $pdo->prepare('UPDATE inventory SET quantity = ? WHERE branch_id = ? AND variant_id = ?'); $movement = $pdo->prepare("INSERT INTO stock_movements (branch_id, variant_id, user_id, movement_type, quantity_change, quantity_before, quantity_after, reference_type, reference_id, reason) VALUES (?, ?, ?, ?, ?, ?, ?, 'stock_count', ?, ?)");
            foreach ($items as $item) { if ((int)$item['variance'] === 0) continue; $type = (int)$item['variance'] > 0 ? 'adjustment_in' : 'adjustment_out'; $update->execute([$item['counted_quantity'], $count['branch_id'], $item['variant_id']]); $movement->execute([$count['branch_id'], $item['variant_id'], $manager['id'], $type, $item['variance'], $item['system_quantity'], $item['counted_quantity'], $countId, 'Approved stock count']); }
            $pdo->prepare("UPDATE stock_counts SET status = 'approved', approved_by = ?, approved_at = NOW() WHERE id = ?")->execute([$manager['id'], $countId]); audit($pdo, $manager, 'stock_count_approved', 'stock_count', $countId); $pdo->commit(); respond(['ok' => true]);
        } catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); if ($e instanceof InvalidArgumentException) respond(['error' => $e->getMessage()], 422); throw $e; }
    }

    if ($method === 'GET' && $path === '/api/stock-transfers') {
        $user = require_permission('stock_transfer');
        $sql = 'SELECT t.*, fb.name AS from_branch_name, tb.name AS to_branch_name, u.full_name AS requested_by_name, a.full_name AS approved_by_name
                FROM stock_transfers t JOIN branches fb ON fb.id = t.from_branch_id JOIN branches tb ON tb.id = t.to_branch_id
                JOIN users u ON u.id = t.requested_by LEFT JOIN users a ON a.id = t.approved_by';
        $params = [];
        if ($user['role'] === 'employee') {
            $sql .= ' WHERE t.from_branch_id = ? OR t.to_branch_id = ?';
            $params = [(int)$user['branch_id'], (int)$user['branch_id']];
        }
        $sql .= ' ORDER BY t.created_at DESC LIMIT 200';
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $transfers = $stmt->fetchAll();
        $itemStmt = $pdo->prepare('SELECT ti.*, v.sku, p.name AS product_name, co.name AS color, si.name AS size FROM stock_transfer_items ti JOIN product_variants v ON v.id = ti.variant_id JOIN products p ON p.id = v.product_id LEFT JOIN colors co ON co.id = v.color_id LEFT JOIN sizes si ON si.id = v.size_id WHERE ti.transfer_id = ? ORDER BY ti.id');
        foreach ($transfers as &$transfer) {
            $itemStmt->execute([(int)$transfer['id']]);
            $transfer['items'] = $itemStmt->fetchAll();
        }
        unset($transfer);
        respond(['transfers' => $transfers]);
    }

    if ($method === 'POST' && $path === '/api/stock-transfers') {
        $user = require_permission('stock_transfer');
        $fromBranch = (int)($data['from_branch_id'] ?? ($user['branch_id'] ?? 0));
        $toBranch = (int)($data['to_branch_id'] ?? 0);
        $items = $data['items'] ?? null;
        if ($user['role'] === 'employee' && $fromBranch !== (int)$user['branch_id']) $fromBranch = (int)$user['branch_id'];
        if (!$fromBranch || !$toBranch || $fromBranch === $toBranch || !is_array($items) || !$items) respond(['error' => 'Choose two different branches and at least one item.'], 422);
        $pdo->beginTransaction();
        try {
            require_active_branch($pdo, $fromBranch);
            require_active_branch($pdo, $toBranch);
            $number = 'TRF-' . date('ymd') . '-' . strtoupper(bin2hex(random_bytes(3)));
            $pdo->prepare('INSERT INTO stock_transfers (transfer_number, from_branch_id, to_branch_id, requested_by, status, notes) VALUES (?, ?, ?, ?, \'pending\', ?)')->execute([$number, $fromBranch, $toBranch, $user['id'], trim((string)($data['notes'] ?? '')) ?: null]);
            $transferId = (int)$pdo->lastInsertId();
            $insert = $pdo->prepare('INSERT INTO stock_transfer_items (transfer_id, variant_id, quantity) VALUES (?, ?, ?)');
            foreach ($items as $item) {
                $variantId = filter_var($item['variant_id'] ?? '', FILTER_VALIDATE_INT);
                $quantity = filter_var($item['quantity'] ?? '', FILTER_VALIDATE_INT);
                if (!$variantId || !$quantity || $quantity < 1) throw new InvalidArgumentException('Transfer item quantity is invalid.');
                $insert->execute([$transferId, $variantId, $quantity]);
            }
            audit($pdo, $user, 'stock_transfer_requested', 'stock_transfer', $transferId, ['transfer_number' => $number, 'from_branch_id' => $fromBranch, 'to_branch_id' => $toBranch]);
            $pdo->commit();
            respond(['ok' => true, 'transfer_id' => $transferId, 'transfer_number' => $number], 201);
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            if ($e instanceof InvalidArgumentException) respond(['error' => $e->getMessage()], 422);
            throw $e;
        }
    }

    if ($method === 'POST' && preg_match('#^/api/stock-transfers/(\d+)/(approve|receive)$#', $path, $match)) {
        $user = require_permission('stock_transfer');
        $transferId = (int)$match[1];
        $action = $match[2];
        if ($action === 'approve' && $user['role'] !== 'manager') respond(['error' => 'Only a manager can approve a stock transfer.'], 403);
        $pdo->beginTransaction();
        try {
            $stmt = $pdo->prepare('SELECT * FROM stock_transfers WHERE id = ? FOR UPDATE');
            $stmt->execute([$transferId]);
            $transfer = $stmt->fetch();
            if (!$transfer) throw new InvalidArgumentException('Stock transfer not found.');
            $itemsStmt = $pdo->prepare('SELECT * FROM stock_transfer_items WHERE transfer_id = ? ORDER BY variant_id FOR UPDATE');
            $itemsStmt->execute([$transferId]);
            $items = $itemsStmt->fetchAll();
            if ($action === 'approve') {
                if ($transfer['status'] !== 'pending') throw new InvalidArgumentException('Only pending transfers can be approved.');
                $stock = $pdo->prepare('SELECT quantity FROM inventory WHERE branch_id = ? AND variant_id = ? FOR UPDATE');
                foreach ($items as $item) {
                    $stock->execute([$transfer['from_branch_id'], $item['variant_id']]);
                    $quantity = $stock->fetchColumn();
                    if ($quantity === false || (int)$quantity < (int)$item['quantity']) throw new InvalidArgumentException('There is not enough stock to dispatch this transfer.');
                }
                $update = $pdo->prepare('UPDATE inventory SET quantity = quantity - ? WHERE branch_id = ? AND variant_id = ?');
                $movement = $pdo->prepare("INSERT INTO stock_movements (branch_id, variant_id, user_id, movement_type, quantity_change, quantity_before, quantity_after, reference_type, reference_id, reason) VALUES (?, ?, ?, 'transfer_out', ?, ?, ?, 'stock_transfer', ?, ?)");
                foreach ($items as $item) {
                    $beforeStmt = $pdo->prepare('SELECT quantity FROM inventory WHERE branch_id = ? AND variant_id = ? FOR UPDATE');
                    $beforeStmt->execute([$transfer['from_branch_id'], $item['variant_id']]);
                    $before = (int)$beforeStmt->fetchColumn(); $after = $before - (int)$item['quantity'];
                    $update->execute([$item['quantity'], $transfer['from_branch_id'], $item['variant_id']]);
                    $movement->execute([$transfer['from_branch_id'], $item['variant_id'], $user['id'], -(int)$item['quantity'], $before, $after, $transferId, 'Dispatched ' . $transfer['transfer_number']]);
                }
                $pdo->prepare("UPDATE stock_transfers SET status = 'in_transit', approved_by = ? WHERE id = ?")->execute([$user['id'], $transferId]);
            } else {
                if ($transfer['status'] !== 'in_transit') throw new InvalidArgumentException('Only in-transit transfers can be received.');
                $find = $pdo->prepare('SELECT quantity FROM inventory WHERE branch_id = ? AND variant_id = ? FOR UPDATE');
                $insert = $pdo->prepare('INSERT INTO inventory (branch_id, variant_id, quantity, reorder_level) VALUES (?, ?, ?, 0) ON DUPLICATE KEY UPDATE quantity = quantity + VALUES(quantity)');
                $movement = $pdo->prepare("INSERT INTO stock_movements (branch_id, variant_id, user_id, movement_type, quantity_change, quantity_before, quantity_after, reference_type, reference_id, reason) VALUES (?, ?, ?, 'transfer_in', ?, ?, ?, 'stock_transfer', ?, ?)");
                foreach ($items as $item) {
                    $find->execute([$transfer['to_branch_id'], $item['variant_id']]);
                    $before = (int)($find->fetchColumn() ?: 0); $after = $before + (int)$item['quantity'];
                    $insert->execute([$transfer['to_branch_id'], $item['variant_id'], $item['quantity']]);
                    $movement->execute([$transfer['to_branch_id'], $item['variant_id'], $user['id'], (int)$item['quantity'], $before, $after, $transferId, 'Received ' . $transfer['transfer_number']]);
                }
                $pdo->prepare("UPDATE stock_transfers SET status = 'received' WHERE id = ?")->execute([$transferId]);
            }
            audit($pdo, $user, 'stock_transfer_' . $action, 'stock_transfer', $transferId, ['transfer_number' => $transfer['transfer_number']]);
            $pdo->commit();
            respond(['ok' => true, 'status' => $action === 'approve' ? 'in_transit' : 'received']);
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            if ($e instanceof InvalidArgumentException) respond(['error' => $e->getMessage()], 422);
            throw $e;
        }
    }

    if ($method === 'GET' && $path === '/api/activity-logs') {
        require_manager();
        $from = $_GET['from'] ?? date('Y-m-01');
        $to = $_GET['to'] ?? date('Y-m-d');
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $from) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $to)) respond(['error' => 'The audit date range is invalid.'], 422);
        $stmt = $pdo->prepare(
            'SELECT a.id, a.action, a.entity_type, a.entity_id, a.details, a.ip_address, a.created_at,
                    u.full_name AS user_name, u.username, b.name AS branch_name
             FROM activity_logs a LEFT JOIN users u ON u.id = a.user_id LEFT JOIN branches b ON b.id = a.branch_id
             WHERE a.created_at >= ? AND a.created_at < DATE_ADD(?, INTERVAL 1 DAY)
             ORDER BY a.created_at DESC LIMIT 500'
        );
        $stmt->execute([$from, $to]);
        $logs = $stmt->fetchAll();
        foreach ($logs as &$log) $log['details'] = $log['details'] ? json_decode((string)$log['details'], true) : null;
        unset($log);
        respond(['logs' => $logs, 'from' => $from, 'to' => $to]);
    }

    if ($method === 'GET' && $path === '/api/branches') {
        require_manager();
        respond(['branches' => $pdo->query('SELECT id, name, code, address, phone, is_active FROM branches ORDER BY name')->fetchAll()]);
    }

    if ($method === 'POST' && $path === '/api/branches') {
        $manager = require_manager();
        $name = required_string($data, 'name', 120);
        $code = strtoupper(required_string($data, 'code', 20));
        $stmt = $pdo->prepare('INSERT INTO branches (name, code, address, phone) VALUES (?, ?, ?, ?)');
        try {
            $stmt->execute([$name, $code, trim((string)($data['address'] ?? '')) ?: null, trim((string)($data['phone'] ?? '')) ?: null]);
        } catch (PDOException $e) {
            if ((string)$e->getCode() === '23000') {
                respond(['error' => 'That branch code is already in use.'], 409);
            }
            throw $e;
        }
        $id = (int)$pdo->lastInsertId();
        audit($pdo, $manager, 'branch_created', 'branch', $id);
        respond(['ok' => true, 'id' => $id], 201);
    }

    if ($method === 'PATCH' && preg_match('#^/api/branches/(\d+)$#', $path, $match)) {
        $manager = require_manager();
        $id = (int)$match[1];
        if (isset($data['is_active'])) {
            $active = (bool)$data['is_active'];
            if (!$active) {
                $stmt = $pdo->prepare("SELECT COUNT(*) FROM users WHERE branch_id = ? AND is_active = 1");
                $stmt->execute([$id]);
                if ((int)$stmt->fetchColumn() > 0) {
                    respond(['error' => 'Move or deactivate the accounts assigned to this branch first.'], 422);
                }
            }
            $pdo->prepare('UPDATE branches SET is_active = ? WHERE id = ?')->execute([(int)$active, $id]);
        } else {
            $pdo->prepare('UPDATE branches SET name = ?, address = ?, phone = ? WHERE id = ?')->execute([
                required_string($data, 'name', 120),
                trim((string)($data['address'] ?? '')) ?: null,
                trim((string)($data['phone'] ?? '')) ?: null,
                $id,
            ]);
        }
        audit($pdo, $manager, 'branch_updated', 'branch', $id);
        respond(['ok' => true]);
    }

    if ($method === 'GET' && $path === '/api/customer-phones/sales') {
        require_manager();
        $phone = trim((string)($_GET['phone'] ?? ''));
        $digits = preg_replace('/\D/', '', $phone);
        if (strlen($phone) > 24 || !preg_match('/^\+?[0-9][0-9 ().-]{5,22}[0-9]$/', $phone) || strlen($digits) < 7 || strlen($digits) > 15) {
            respond(['error' => 'The customer phone number is invalid.'], 422);
        }
        $stmt = $pdo->prepare(
            'SELECT s.id, s.receipt_number, s.grand_total, s.sold_at, s.status, s.archived_at,
                    b.name AS branch_name, u.full_name AS employee_name
             FROM sales s JOIN users u ON u.id = s.employee_id JOIN branches b ON b.id = s.branch_id
             WHERE s.customer_phone = ? ORDER BY s.sold_at DESC'
        );
        $stmt->execute([$phone]);
        respond(['sales' => $stmt->fetchAll()]);
    }

    if ($method === 'GET' && $path === '/api/customer-phones') {
        require_manager();
        $phones = $pdo->query(
            'SELECT s.customer_phone AS phone,
                    COALESCE(NULLIF(MAX(c.customer_name), \'\'), (
                        SELECT s2.customer_name
                        FROM sales s2
                        WHERE s2.customer_phone = s.customer_phone
                          AND s2.customer_name IS NOT NULL AND s2.customer_name <> \'\'
                        ORDER BY s2.sold_at DESC, s2.id DESC LIMIT 1
                    )) AS customer_name,
                    MAX(s.sold_at) AS last_sale_at, COUNT(*) AS sale_count,
                    MAX(c.id IS NOT NULL) AS is_saved
             FROM sales s
             LEFT JOIN saved_customer_contacts c ON c.phone = s.customer_phone
             WHERE s.customer_phone IS NOT NULL AND s.customer_phone <> \'\'
             GROUP BY s.customer_phone
             ORDER BY last_sale_at DESC'
        )->fetchAll();
        respond(['phones' => $phones]);
    }

    if ($method === 'POST' && $path === '/api/customer-phones/save') {
        $manager = require_manager();
        $phones = $data['phones'] ?? null;
        if (!is_array($phones) || count($phones) < 1 || count($phones) > 500) {
            respond(['error' => 'Select between 1 and 500 phone numbers to save.'], 422);
        }
        $uniquePhones = [];
        foreach ($phones as $phone) {
            if (!is_string($phone)) {
                respond(['error' => 'One of the phone numbers is invalid.'], 422);
            }
            $phone = trim($phone);
            $digits = preg_replace('/\D/', '', $phone);
            if (strlen($phone) > 24 || !preg_match('/^\+?[0-9][0-9 ().-]{5,22}[0-9]$/', $phone) || strlen($digits) < 7 || strlen($digits) > 15) {
                respond(['error' => 'One of the phone numbers is invalid.'], 422);
            }
            $uniquePhones[$phone] = true;
        }
        $insert = $pdo->prepare(
            'INSERT INTO saved_customer_contacts (phone, customer_name, saved_by)
             VALUES (?, (
                 SELECT s.customer_name FROM sales s
                 WHERE s.customer_phone = ?
                   AND s.customer_name IS NOT NULL AND s.customer_name <> \'\'
                 ORDER BY s.sold_at DESC, s.id DESC LIMIT 1
             ), ?)
             ON DUPLICATE KEY UPDATE
                 customer_name = COALESCE(NULLIF(VALUES(customer_name), \'\'), customer_name),
                 saved_by = VALUES(saved_by), saved_at = CURRENT_TIMESTAMP'
        );
        $pdo->beginTransaction();
        try {
            foreach (array_keys($uniquePhones) as $phone) {
                $insert->execute([$phone, $phone, $manager['id']]);
            }
            audit($pdo, $manager, 'customer_contacts_saved', 'customer_contacts', null, ['count' => count($uniquePhones)]);
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
        respond(['ok' => true, 'saved_count' => count($uniquePhones)]);
    }

    if ($method === 'POST' && preg_match('#^/api/sales/(\d+)/refund$#', $path, $match)) {
        $manager = require_manager();
        $saleId = (int)$match[1];
        $reason = trim((string)($data['reason'] ?? ''));
        if ($reason === '' || strlen($reason) > 255) {
            respond(['error' => 'Enter a reason for the return.'], 422);
        }
        $refundMethod = (string)($data['refund_method'] ?? 'none');
        if (!in_array($refundMethod, ['cash', 'mobile_money', 'bank', 'card', 'store_credit', 'none'], true)) {
            respond(['error' => 'The refund method is invalid.'], 422);
        }
        $requestedItems = $data['items'] ?? null;
        if ($requestedItems !== null && !is_array($requestedItems)) {
            respond(['error' => 'Return items are invalid.'], 422);
        }
        $pdo->beginTransaction();
        try {
            $saleStmt = $pdo->prepare("SELECT * FROM sales WHERE id = ? FOR UPDATE");
            $saleStmt->execute([$saleId]);
            $sale = $saleStmt->fetch();
            if (!$sale || !in_array($sale['status'], ['completed', 'refunded'], true)) {
                throw new InvalidArgumentException('Only a completed sale can be returned.');
            }
            $itemsStmt = $pdo->prepare(
                'SELECT si.*, COALESCE((SELECT SUM(ri.quantity) FROM sale_return_items ri WHERE ri.sale_item_id = si.id), 0) AS returned_quantity,
                        i.quantity AS stock_quantity
                 FROM sale_items si
                 JOIN inventory i ON i.variant_id = si.variant_id AND i.branch_id = ?
                 WHERE si.sale_id = ? ORDER BY si.id FOR UPDATE'
            );
            $itemsStmt->execute([(int)$sale['branch_id'], $saleId]);
            $saleItems = $itemsStmt->fetchAll();
            if (!$saleItems) {
                throw new InvalidArgumentException('This sale has no returnable items.');
            }
            $requested = [];
            foreach ($requestedItems ?? [] as $item) {
                $itemId = filter_var($item['sale_item_id'] ?? '', FILTER_VALIDATE_INT);
                $quantity = filter_var($item['quantity'] ?? '', FILTER_VALIDATE_INT);
                if (!$itemId || !$quantity || $quantity < 1) {
                    throw new InvalidArgumentException('Each returned item needs a valid quantity.');
                }
                $requested[$itemId] = ($requested[$itemId] ?? 0) + $quantity;
            }
            if ($requestedItems === null) {
                foreach ($saleItems as $item) {
                    $remaining = (int)$item['quantity'] - (int)$item['returned_quantity'];
                    if ($remaining > 0) $requested[(int)$item['id']] = $remaining;
                }
            }
            if (!$requested) {
                throw new InvalidArgumentException('There are no remaining quantities to return.');
            }
            $returnNumber = 'RET-' . date('ymd') . '-' . strtoupper(bin2hex(random_bytes(3)));
            $returnRows = [];
            $refundAmount = 0.0;
            $allReturned = true;
            $movementInsert = $pdo->prepare(
                "INSERT INTO stock_movements (branch_id, variant_id, user_id, movement_type, quantity_change, quantity_before, quantity_after, reference_type, reference_id, reason)
                 VALUES (?, ?, ?, 'return_in', ?, ?, ?, 'sale_return', ?, ?)"
            );
            $inventoryUpdate = $pdo->prepare('UPDATE inventory SET quantity = quantity + ? WHERE branch_id = ? AND variant_id = ?');
            foreach ($saleItems as $item) {
                $remaining = (int)$item['quantity'] - (int)$item['returned_quantity'];
                $quantity = (int)($requested[(int)$item['id']] ?? 0);
                if ($quantity > $remaining) {
                    throw new InvalidArgumentException('A return quantity exceeds the quantity sold.');
                }
                if ($quantity > 0) {
                    $unitRefund = (float)$item['unit_price'] * (1 - (float)$item['discount_percent'] / 100);
                    $lineRefund = round($unitRefund * $quantity, 2);
                    $refundAmount += $lineRefund;
                    $returnRows[] = [$item, $quantity, $unitRefund, $lineRefund];
                }
                if ($quantity < $remaining) $allReturned = false;
            }
            if ($refundAmount <= 0) throw new InvalidArgumentException('The refund amount must be greater than zero.');
            $returnStmt = $pdo->prepare('INSERT INTO sale_returns (return_number, sale_id, branch_id, processed_by, refund_method, refund_amount, reason, notes) VALUES (?, ?, ?, ?, ?, ?, ?, ?)');
            $returnStmt->execute([$returnNumber, $saleId, $sale['branch_id'], $manager['id'], $refundMethod, $refundAmount, $reason, trim((string)($data['notes'] ?? '')) ?: null]);
            $returnId = (int)$pdo->lastInsertId();
            $itemInsert = $pdo->prepare('INSERT INTO sale_return_items (return_id, sale_item_id, variant_id, quantity, unit_refund, line_refund) VALUES (?, ?, ?, ?, ?, ?)');
            foreach ($returnRows as [$item, $quantity, $unitRefund, $lineRefund]) {
                $before = (int)$item['stock_quantity'];
                $after = $before + $quantity;
                $itemInsert->execute([$returnId, $item['id'], $item['variant_id'], $quantity, $unitRefund, $lineRefund]);
                $inventoryUpdate->execute([$quantity, $sale['branch_id'], $item['variant_id']]);
                $movementInsert->execute([$sale['branch_id'], $item['variant_id'], $manager['id'], $quantity, $before, $after, $returnId, 'Returned sale item ' . $sale['receipt_number']]);
            }
            if ($allReturned) {
                $pdo->prepare("UPDATE sales SET status = 'refunded' WHERE id = ?")->execute([$saleId]);
            }
            audit($pdo, $manager, 'sale_refunded', 'sale', $saleId, ['return_id' => $returnId, 'return_number' => $returnNumber, 'amount' => $refundAmount, 'full_return' => $allReturned]);
            $pdo->commit();
            respond(['ok' => true, 'return_id' => $returnId, 'return_number' => $returnNumber, 'refund_amount' => $refundAmount, 'sale_status' => $allReturned ? 'refunded' : 'completed'], 201);
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            if ($e instanceof InvalidArgumentException) respond(['error' => $e->getMessage()], 422);
            throw $e;
        }
    }

    if ($method === 'GET' && $path === '/api/sales') {
        $user = require_user();
        $branchId = $user['role'] === 'employee' ? (int)$user['branch_id'] : (filter_var($_GET['branch_id'] ?? '', FILTER_VALIDATE_INT) ?: null);
        $employeeId = $user['role'] === 'manager' ? selected_employee_id($pdo, $_GET['employee_id'] ?? null) : null;
        $archived = $user['role'] === 'manager' && ($_GET['archived'] ?? '') === '1';
        $from = $_GET['from'] ?? date('Y-m-01');
        $to = $_GET['to'] ?? date('Y-m-d');
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $from) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $to)) {
            respond(['error' => 'The date range is invalid.'], 422);
        }
        $sql = 'SELECT s.id, s.receipt_number, s.grand_total, s.discount_total, s.sold_at, s.status, u.full_name AS employee_name, b.name AS branch_name
                FROM sales s JOIN users u ON u.id = s.employee_id JOIN branches b ON b.id = s.branch_id
                WHERE s.sold_at >= ? AND s.sold_at < DATE_ADD(?, INTERVAL 1 DAY)';
        $params = [$from, $to];
        $sql .= $archived ? ' AND s.archived_at IS NOT NULL' : ' AND s.archived_at IS NULL';
        if ($branchId) {
            $sql .= ' AND s.branch_id = ?';
            $params[] = $branchId;
        }
        if ($user['role'] === 'employee') {
            $sql .= ' AND s.employee_id = ?';
            $params[] = $user['id'];
        } elseif ($employeeId !== null) {
            $sql .= ' AND s.employee_id = ?';
            $params[] = $employeeId;
        }
        $sql .= ' ORDER BY s.sold_at DESC LIMIT 200';
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        respond(['sales' => $stmt->fetchAll()]);
    }

    if ($method === 'POST' && in_array($path, ['/api/sales/archive', '/api/sales/restore'], true)) {
        $manager = require_manager();
        $employeeId = selected_employee_id($pdo, $data['employee_id'] ?? null);
        $archive = $path === '/api/sales/archive';
        $sql = $archive
            ? 'UPDATE sales SET archived_at = NOW() WHERE archived_at IS NULL'
            : 'UPDATE sales SET archived_at = NULL WHERE archived_at IS NOT NULL';
        $params = [];
        if ($employeeId !== null) {
            $sql .= ' AND employee_id = ?';
            $params[] = $employeeId;
        }
        $pdo->beginTransaction();
        try {
            $stmt = $pdo->prepare($sql);
            $stmt->execute($params);
            $affectedCount = $stmt->rowCount();
            audit($pdo, $manager, $archive ? 'pos_history_archived' : 'pos_history_restored', 'sales', null, [
                'employee_id' => $employeeId,
                'record_count' => $affectedCount,
            ]);
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
        respond(['ok' => true, $archive ? 'archived_count' : 'restored_count' => $affectedCount]);
    }

    if ($method === 'POST' && $path === '/api/sales/reset') {
        $manager = require_manager();
        if (($data['confirmation'] ?? '') !== 'RESET') {
            respond(['error' => 'Type RESET to permanently delete all sales records.'], 422);
        }
        $pdo->beginTransaction();
        try {
            $salesCount = (int)$pdo->query('SELECT COUNT(*) FROM sales')->fetchColumn();
            $pdo->exec('DELETE FROM payments');
            $pdo->exec('DELETE FROM sale_items');
            $pdo->exec('DELETE FROM sales');
            audit($pdo, $manager, 'pos_history_reset', 'sales', null, [
                'record_count' => $salesCount,
            ]);
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
        respond(['ok' => true, 'deleted_count' => $salesCount]);
    }

    if ($method === 'POST' && $path === '/api/sales') {
        $user = require_permission('sales');
        if ($user['role'] === 'employee') {
            $attendanceStmt = $pdo->prepare('SELECT id FROM attendance_records WHERE user_id = ? AND work_date = ? AND clock_in IS NOT NULL AND clock_out IS NULL LIMIT 1');
            $attendanceStmt->execute([$user['id'], date('Y-m-d')]);
            if (!$attendanceStmt->fetchColumn()) respond(['error' => 'Clock in before using the POS.'], 403);
        }
        $items = $data['items'] ?? null;
        if (!is_array($items) || count($items) < 1 || count($items) > 100) {
            respond(['error' => 'Add at least one product to the sale.'], 422);
        }
        $branchId = (int)($user['branch_id'] ?? 0);
        if ($user['role'] === 'manager' && isset($data['branch_id'])) {
            $branchId = (int)$data['branch_id'];
        }
        if ($branchId < 1) {
            respond(['error' => 'Your account is not assigned to a branch. Please contact a manager.'], 422);
        }
        $paymentMethod = (string)($data['payment_method'] ?? 'cash');
        if (!in_array($paymentMethod, ['cash', 'mobile_money', 'bank', 'card', 'other'], true)) {
            respond(['error' => 'The payment method is invalid.'], 422);
        }
        $customerPhone = trim((string)($data['customer_phone'] ?? ''));
        $phoneDigits = preg_replace('/\D/', '', $customerPhone);
        if (strlen($customerPhone) > 24 || !preg_match('/^\+?[0-9][0-9 ().-]{5,22}[0-9]$/', $customerPhone) || strlen($phoneDigits) < 7 || strlen($phoneDigits) > 15) {
            respond(['error' => 'Enter a valid customer phone number before completing the sale.'], 422);
        }
        $customerName = required_string($data, 'customer_name', 160);
        $notificationSettings = notification_settings($pdo);
        $lowStockItems = [];
        $pdo->beginTransaction();
        try {
            $branchCheck = $pdo->prepare('SELECT id FROM branches WHERE id = ? AND is_active = 1 FOR UPDATE');
            $branchCheck->execute([$branchId]);
            if (!$branchCheck->fetchColumn()) {
                throw new InvalidArgumentException('This branch does not exist or is currently inactive.');
            }
            $subtotal = 0.0;
            $discountTotal = 0.0;
            $saleItems = [];
            $seenVariants = [];
            $stockStmt = $pdo->prepare(
                'SELECT v.id AS variant_id, v.sku, v.buying_price, v.selling_price, p.name, co.name AS color, si.name AS size,
                 i.quantity FROM product_variants v JOIN products p ON p.id = v.product_id
                 LEFT JOIN colors co ON co.id = v.color_id LEFT JOIN sizes si ON si.id = v.size_id
                 JOIN inventory i ON i.variant_id = v.id
                 WHERE v.id = ? AND i.branch_id = ? AND v.is_active = 1 AND p.is_active = 1 FOR UPDATE'
            );
            foreach ($items as $item) {
                if (!is_array($item)) {
                    throw new InvalidArgumentException('The sale item data is invalid.');
                }
                $variantId = filter_var($item['variant_id'] ?? '', FILTER_VALIDATE_INT);
                $quantity = filter_var($item['quantity'] ?? '', FILTER_VALIDATE_INT);
                $discountPercent = filter_var($item['discount_percent'] ?? 0, FILTER_VALIDATE_FLOAT);
                if (!$variantId || !$quantity || $quantity < 1 || $discountPercent === false || $discountPercent < 0 || $discountPercent > (float)($user['discount_limit_percent'] ?? 0)) {
                    throw new InvalidArgumentException('The product, quantity, or discount is invalid or exceeds your permission.');
                }
                if (isset($seenVariants[$variantId])) {
                    throw new InvalidArgumentException('The same product was added more than once. Set the quantity on a single line.');
                }
                $seenVariants[$variantId] = true;
                $stockStmt->execute([$variantId, $branchId]);
                $product = $stockStmt->fetch();
                $availableQuantity = $product
                    ? (int)$product['quantity'] - reserved_customer_order_quantity($pdo, $branchId, (int)$variantId)
                    : 0;
                if (!$product || $availableQuantity < $quantity) {
                    throw new InvalidArgumentException('Insufficient stock for ' . ($product['name'] ?? 'this product') . '.');
                }
                $listedUnitPrice = (float)$product['selling_price'];
                $unitPrice = filter_var($item['unit_price'] ?? $listedUnitPrice, FILTER_VALIDATE_FLOAT);
                if ($unitPrice === false || !is_finite((float)$unitPrice) || $unitPrice <= 0 || $unitPrice > 999999999999.99) {
                    throw new InvalidArgumentException('Enter a valid selling price greater than zero.');
                }
                $unitPrice = round((float)$unitPrice, 2);
                $minimumUnitPrice = $listedUnitPrice * (1 - (float)($user['discount_limit_percent'] ?? 0) / 100);
                if ($unitPrice * (1 - $discountPercent / 100) + 0.005 < $minimumUnitPrice) {
                    throw new InvalidArgumentException(
                        'This selling price exceeds your discount limit. Your minimum allowed price is ' .
                        number_format($minimumUnitPrice, 2, '.', ',') . ' TZS.'
                    );
                }
                $lineSubtotal = $unitPrice * $quantity;
                $lineDiscount = round($lineSubtotal * $discountPercent / 100, 2);
                $lineTotal = round($lineSubtotal - $lineDiscount, 2);
                $subtotal += $lineSubtotal;
                $discountTotal += $lineDiscount;
                $saleItems[] = [
                    'variant_id' => $variantId, 'quantity' => $quantity, 'discount_percent' => $discountPercent,
                    'listed_unit_price' => $listedUnitPrice,
                    'product' => $product, 'unit_price' => $unitPrice, 'discount_amount' => $lineDiscount,
                    'line_total' => $lineTotal, 'before' => (int)$product['quantity'],
                ];
            }
            $grandTotal = round($subtotal - $discountTotal, 2);
            if ($grandTotal <= 0) {
                throw new InvalidArgumentException('The sale total must be greater than zero.');
            }
            $receipt = 'ITU-' . date('ymd') . '-' . strtoupper(bin2hex(random_bytes(3)));
            $stmt = $pdo->prepare(
                "INSERT INTO sales (receipt_number, branch_id, employee_id, subtotal, discount_total, grand_total, currency, notes, customer_phone, customer_name)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
            );
            $stmt->execute([$receipt, $branchId, $user['id'], $subtotal, $discountTotal, $grandTotal, getenv('APP_CURRENCY') ?: 'TZS', trim((string)($data['notes'] ?? '')) ?: null, $customerPhone, $customerName]);
            $saleId = (int)$pdo->lastInsertId();
            $itemInsert = $pdo->prepare(
                'INSERT INTO sale_items (sale_id, variant_id, listed_unit_price, buying_unit_price, product_name_snapshot, sku_snapshot, color_snapshot, size_snapshot, quantity, unit_price, discount_percent, discount_amount, line_total)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
            );
            $inventoryUpdate = $pdo->prepare('UPDATE inventory SET quantity = quantity - ? WHERE branch_id = ? AND variant_id = ?');
            $movementInsert = $pdo->prepare(
                "INSERT INTO stock_movements (branch_id, variant_id, user_id, movement_type, quantity_change, quantity_before, quantity_after, reference_type, reference_id)
                 VALUES (?, ?, ?, 'sale', ?, ?, ?, 'sale', ?)"
            );
            foreach ($saleItems as $item) {
                $p = $item['product'];
                $afterQuantity = $item['before'] - $item['quantity'];
                $threshold = max(0, (int)$notificationSettings['low_stock_threshold']);
                if ($item['before'] > $threshold && $afterQuantity <= $threshold) {
                    $lowStockItems[] = ['variant_id' => $item['variant_id'], 'branch_id' => $branchId, 'quantity' => $afterQuantity];
                }
                $itemInsert->execute([$saleId, $item['variant_id'], $item['listed_unit_price'], $p['buying_price'], $p['name'], $p['sku'], $p['color'], $p['size'], $item['quantity'], $item['unit_price'], $item['discount_percent'], $item['discount_amount'], $item['line_total']]);
                $inventoryUpdate->execute([$item['quantity'], $branchId, $item['variant_id']]);
                $movementInsert->execute([$branchId, $item['variant_id'], $user['id'], -$item['quantity'], $item['before'], $afterQuantity, $saleId]);
            }
            $pdo->prepare('INSERT INTO payments (sale_id, method, amount, reference) VALUES (?, ?, ?, ?)')->execute([$saleId, $paymentMethod, $grandTotal, trim((string)($data['payment_reference'] ?? '')) ?: null]);
            $contactInsert = $pdo->prepare(
                'INSERT INTO saved_customer_contacts (phone, customer_name, saved_by)
                 VALUES (?, ?, ?)
                 ON DUPLICATE KEY UPDATE
                     customer_name = VALUES(customer_name),
                     saved_by = VALUES(saved_by),
                     saved_at = CURRENT_TIMESTAMP'
            );
            $contactInsert->execute([$customerPhone, $customerName, $user['id']]);
            $priceOverrides = array_values(array_map(
                static fn(array $item): array => [
                    'variant_id' => $item['variant_id'],
                    'listed_unit_price' => $item['listed_unit_price'],
                    'sold_unit_price' => $item['unit_price'],
                ],
                array_filter($saleItems, static fn(array $item): bool => $item['listed_unit_price'] !== $item['unit_price'])
            ));
            audit($pdo, $user, 'sale_completed', 'sale', $saleId, [
                'receipt' => $receipt,
                'grand_total' => $grandTotal,
                'price_overrides' => $priceOverrides,
            ]);
            $pdo->commit();
            $receiptEmailSent = null;
            $receiptEmailQueued = false;
            if ($notificationSettings['sale_receipt_email_enabled'] === '1') {
                try {
                    $outboxId = enqueue_sale_receipt_email(
                        $pdo,
                        $saleId,
                        $notificationSettings['manager_notification_email']
                    );
                    $receiptEmailSent = false;
                    $receiptEmailQueued = true;
                } catch (Throwable $e) {
                    error_log('Sale receipt email queue failed: ' . $e->getMessage());
                    $receiptEmailSent = false;
                }
            }
            try {
                $lowStockEmailSent = send_low_stock_alert($pdo, $lowStockItems, $notificationSettings);
            } catch (PDOException | RuntimeException $e) {
                error_log('Low-stock email preparation failed: ' . $e->getMessage());
                $lowStockEmailSent = false;
            }
            respond(['ok' => true, 'sale_id' => $saleId, 'receipt_number' => $receipt, 'grand_total' => $grandTotal, 'notifications' => [
                'receipt_email_sent' => $receiptEmailSent,
                'receipt_email_queued' => $receiptEmailQueued,
                'low_stock_email_queued' => $lowStockEmailSent,
            ]], 201);
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            if ($e instanceof InvalidArgumentException) {
                respond(['error' => $e->getMessage()], 422);
            }
            throw $e;
        }
    }

    if ($method === 'GET' && preg_match('#^/api/sales/(\d+)$#', $path, $match)) {
        $id = (int)$match[1];
        $stmt = $pdo->prepare(
            'SELECT s.*, u.full_name AS employee_name, b.name AS branch_name, b.address AS branch_address, b.phone AS branch_phone
             FROM sales s JOIN users u ON u.id = s.employee_id JOIN branches b ON b.id = s.branch_id WHERE s.id = ?'
        );
        $stmt->execute([$id]);
        $sale = $stmt->fetch();
        if (!$sale || ($user['role'] === 'employee' && (int)$sale['employee_id'] !== (int)$user['id'])) {
            respond(['error' => 'Receipt not found.'], 404);
        }
        $stmt = $pdo->prepare('SELECT id, product_name_snapshot AS name, sku_snapshot AS sku, color_snapshot AS color, size_snapshot AS size, quantity, listed_unit_price, unit_price, discount_percent, discount_amount, line_total FROM sale_items WHERE sale_id = ?');
        $stmt->execute([$id]);
        $sale['items'] = $stmt->fetchAll();
        $stmt = $pdo->prepare('SELECT method, amount, reference, paid_at FROM payments WHERE sale_id = ?');
        $stmt->execute([$id]);
        $sale['payments'] = $stmt->fetchAll();
        respond(['sale' => $sale]);
    }

    if ($method === 'GET' && $path === '/api/stock/movements') {
        require_manager();
        $branch = filter_var($_GET['branch_id'] ?? '', FILTER_VALIDATE_INT);
        $archived = ($_GET['archived'] ?? '') === '1';
        $sql = 'SELECT m.*, p.name AS product_name, v.sku, co.name AS color, si.name AS size, b.name AS branch_name, u.full_name AS user_name
                FROM stock_movements m JOIN product_variants v ON v.id = m.variant_id
                JOIN products p ON p.id = v.product_id LEFT JOIN colors co ON co.id = v.color_id
                LEFT JOIN sizes si ON si.id = v.size_id JOIN branches b ON b.id = m.branch_id
                LEFT JOIN users u ON u.id = m.user_id';
        $sql .= $archived ? ' WHERE m.archived_at IS NOT NULL' : ' WHERE m.archived_at IS NULL';
        $params = [];
        if ($branch) {
            $sql .= ' AND m.branch_id = ?';
            $params[] = $branch;
        }
        $sql .= ' ORDER BY m.created_at DESC LIMIT 100';
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        respond(['movements' => $stmt->fetchAll()]);
    }

    if ($method === 'POST' && $path === '/api/stock/movements/archive') {
        $manager = require_manager();
        $branchId = null;
        if (isset($data['branch_id']) && $data['branch_id'] !== null && $data['branch_id'] !== '') {
            $branchId = filter_var($data['branch_id'], FILTER_VALIDATE_INT);
            if (!$branchId || $branchId < 1) {
                respond(['error' => 'The selected branch is invalid.'], 422);
            }
        }
        $sql = 'UPDATE stock_movements SET archived_at = NOW() WHERE archived_at IS NULL';
        $params = [];
        if ($branchId !== null) {
            $sql .= ' AND branch_id = ?';
            $params[] = $branchId;
        }
        $pdo->beginTransaction();
        try {
            $stmt = $pdo->prepare($sql);
            $stmt->execute($params);
            $archivedCount = $stmt->rowCount();
            audit($pdo, $manager, 'stock_history_archived', 'stock_movements', null, [
                'branch_id' => $branchId,
                'archived_count' => $archivedCount,
            ]);
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
        respond(['ok' => true, 'archived_count' => $archivedCount]);
    }

    if ($method === 'POST' && $path === '/api/stock/movements/restore') {
        $manager = require_manager();
        $branchId = null;
        if (isset($data['branch_id']) && $data['branch_id'] !== null && $data['branch_id'] !== '') {
            $branchId = filter_var($data['branch_id'], FILTER_VALIDATE_INT);
            if (!$branchId || $branchId < 1) {
                respond(['error' => 'The selected branch is invalid.'], 422);
            }
        }
        $sql = 'UPDATE stock_movements SET archived_at = NULL WHERE archived_at IS NOT NULL';
        $params = [];
        if ($branchId !== null) {
            $sql .= ' AND branch_id = ?';
            $params[] = $branchId;
        }
        $pdo->beginTransaction();
        try {
            $stmt = $pdo->prepare($sql);
            $stmt->execute($params);
            $restoredCount = $stmt->rowCount();
            audit($pdo, $manager, 'stock_history_restored', 'stock_movements', null, [
                'branch_id' => $branchId,
                'restored_count' => $restoredCount,
            ]);
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
        respond(['ok' => true, 'restored_count' => $restoredCount]);
    }

    respond(['error' => 'API route not found.'], 404);
}
