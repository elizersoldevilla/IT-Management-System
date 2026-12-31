<?php






function clean_input($data, $type = 'string')
{
    $data = trim($data);
    $data = stripslashes($data);
    
    switch ($type) {
        case 'email':
            return filter_var($data, FILTER_SANITIZE_EMAIL);
        case 'url':
            return filter_var($data, FILTER_SANITIZE_URL);
        case 'int':
            return filter_var($data, FILTER_SANITIZE_NUMBER_INT);
        case 'float':
            return filter_var($data, FILTER_SANITIZE_NUMBER_FLOAT, FILTER_FLAG_ALLOW_FRACTION);
        default:
            return htmlspecialchars($data, ENT_QUOTES, 'UTF-8');
    }
}


function esc($data)
{
    return htmlspecialchars((string) ($data ?? ''), ENT_QUOTES, 'UTF-8');
}

/** Send baseline security headers (safe to call once per request). */
function send_security_headers()
{
    if (headers_sent()) {
        return;
    }
    header('X-Frame-Options: DENY');
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: strict-origin-when-cross-origin');
    header('Permissions-Policy: camera=(), microphone=(), geolocation=()');
    if (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') {
        header('Strict-Transport-Security: max-age=31536000; includeSubDomains');
    }
}


function validate_in($value, array $allowed, $default = null)
{
    if (in_array($value, $allowed, true)) {
        return $value;
    }
    return $default !== null ? $default : $allowed[0];
}


function generate_base32_secret($length = 20)
{
    $chars = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
    $secret = '';
    for ($i = 0; $i < $length; $i++) {
        $secret .= $chars[random_int(0, 31)];
    }
    return $secret;
}


function base32_decode($b32)
{
    $b32 = strtoupper($b32);
    $chars = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
    $bits = '';
    for ($i = 0; $i < strlen($b32); $i++) {
        $val = strpos($chars, $b32[$i]);
        if ($val === false) continue;
        $bits .= str_pad(decbin($val), 5, '0', STR_PAD_LEFT);
    }
    $bytes = '';
    for ($i = 0; $i < strlen($bits); $i += 8) {
        $byte = substr($bits, $i, 8);
        if (strlen($byte) == 8) {
            $bytes .= chr(bindec($byte));
        }
    }
    return $bytes;
}


function generate_totp($secret, $timeSlice = null)
{
    if ($timeSlice === null) {
        $timeSlice = floor(time() / 30);
    }
    $binSecret = base32_decode($secret);
    $timeBytes = pack('J', $timeSlice);
    $hash = hash_hmac('sha1', $timeBytes, $binSecret, true);
    $offset = ord($hash[19]) & 0x0F;
    $code = (ord($hash[$offset]) & 0x7F) << 24 |
            (ord($hash[$offset + 1]) & 0xFF) << 16 |
            (ord($hash[$offset + 2]) & 0xFF) << 8 |
            (ord($hash[$offset + 3]) & 0xFF);
    return str_pad($code % 1000000, 6, '0', STR_PAD_LEFT);
}


function verify_totp($secret, $code)
{
    if (strlen($code) != 6 || !ctype_digit($code)) {
        return false;
    }
    $current = generate_totp($secret);
    $previous = generate_totp($secret, floor(time() / 30) - 1);
    $next = generate_totp($secret, floor(time() / 30) + 1);
    return hash_equals($current, $code) || hash_equals($previous, $code) || hash_equals($next, $code);
}


function get_mfa_requirements($role = null)
{
    if ($role === null && isset($_SESSION['role'])) {
        $role = $_SESSION['role'];
    }
    return in_array($role, ['admin', 'supervisor']);
}


function encrypt_data($data, $key = APP_KEY)
{
    if (empty($data)) return $data;
    $iv = random_bytes(16);
    $encrypted = openssl_encrypt($data, 'aes-256-cbc', $key, 0, $iv);
    return base64_encode($iv . $encrypted);
}


function decrypt_data($data, $key = APP_KEY)
{
    if (empty($data)) return $data;
    $data = base64_decode($data);
    $iv = substr($data, 0, 16);
    $encrypted = substr($data, 16);
    return openssl_decrypt($encrypted, 'aes-256-cbc', $key, 0, $iv);
}







function csrf_token()
{
    if (empty($_SESSION['_csrf_token'])) {
        $_SESSION['_csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['_csrf_token'];
}


function csrf_field()
{
    echo '<input type="hidden" name="_csrf_token" value="' . csrf_token() . '">';
}


function verify_csrf()
{
    // Form field, or X-CSRF-Token header for JSON fetch() calls.
    $token = $_POST['_csrf_token'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
    if (!hash_equals(csrf_token(), $token)) {
        http_response_code(403);
        die('Security Error: Invalid request token. Please refresh the page and try again.');
    }
}


function get_password_algo()
{
    return defined('PASSWORD_ARGON2ID') ? PASSWORD_ARGON2ID : PASSWORD_DEFAULT;
}


function hash_password($password)
{
    $algo = get_password_algo();
    if ($algo === PASSWORD_ARGON2ID) {
        return password_hash($password, $algo, [
            'memory_cost' => 65536,
            'time_cost' => 4,
            'threads' => 2
        ]);
    }
    return password_hash($password, $algo);
}


function needs_password_rehash($hash)
{
    return password_needs_rehash($hash, get_password_algo());
}







function is_rate_limited($pdo, $action_key, $max_attempts = 5, $window_secs = 900)
{
    try {
        
        $pdo->exec("CREATE TABLE IF NOT EXISTS rate_limits (
            id INT AUTO_INCREMENT PRIMARY KEY,
            action_key VARCHAR(255) NOT NULL,
            attempts INT DEFAULT 1,
            first_attempt TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            last_attempt TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            INDEX idx_action_key (action_key)
        )");

        
        $pdo->prepare("DELETE FROM rate_limits WHERE last_attempt < DATE_SUB(NOW(), INTERVAL ? SECOND)")
            ->execute([$window_secs]);

        
        $stmt = $pdo->prepare("SELECT attempts, first_attempt FROM rate_limits WHERE action_key = ?");
        $stmt->execute([$action_key]);
        $record = $stmt->fetch();

        if (!$record) {
            
            $stmt = $pdo->prepare("INSERT INTO rate_limits (action_key, attempts) VALUES (?, 1)");
            $stmt->execute([$action_key]);
            return false;
        }

        if ($record['attempts'] >= $max_attempts) {
            return true; 
        }

        
        $stmt = $pdo->prepare("UPDATE rate_limits SET attempts = attempts + 1 WHERE action_key = ?");
        $stmt->execute([$action_key]);
        return false;

    } catch (Exception $e) {
        error_log("Rate Limit Error: " . $e->getMessage());
    return false;
}
}

function track_session($pdo, $user_id)
{
    $session_id = session_id();
    $ip_address = $_SERVER['REMOTE_ADDR'] ?? 'unknown';
    $user_agent = $_SERVER['HTTP_USER_AGENT'] ?? 'unknown';

    $stmt = $pdo->prepare("INSERT INTO user_sessions (user_id, session_id, ip_address, user_agent) VALUES (?, ?, ?, ?) ON DUPLICATE KEY UPDATE last_activity = CURRENT_TIMESTAMP, is_active = 1");
    $stmt->execute([$user_id, $session_id, $ip_address, $user_agent]);
}

function get_active_sessions($pdo, $user_id)
{
    $stmt = $pdo->prepare("SELECT * FROM user_sessions WHERE user_id = ? AND is_active = 1 ORDER BY last_activity DESC");
    $stmt->execute([$user_id]);
    return $stmt->fetchAll();
}

function invalidate_session($pdo, $session_id)
{
    $stmt = $pdo->prepare("UPDATE user_sessions SET is_active = 0 WHERE session_id = ?");
    $stmt->execute([$session_id]);
}

function invalidate_all_other_sessions($pdo, $user_id, $current_session_id)
{
    $stmt = $pdo->prepare("UPDATE user_sessions SET is_active = 0 WHERE user_id = ? AND session_id != ?");
    $stmt->execute([$user_id, $current_session_id]);
}

function cleanup_inactive_sessions($pdo)
{
    $stmt = $pdo->prepare("UPDATE user_sessions SET is_active = 0 WHERE last_activity < DATE_SUB(NOW(), INTERVAL 30 MINUTE)");
    $stmt->execute();
}

function clear_rate_limit($pdo, $action_key)
{
    try {
        $stmt = $pdo->prepare("DELETE FROM rate_limits WHERE action_key = ?");
        $stmt->execute([$action_key]);
    } catch (Exception $e) {
        error_log("Rate Limit Clear Error: " . $e->getMessage());
    }
}







function check_session_timeout($timeout_minutes = 30)
{
    if (isset($_SESSION['user_id'])) {
        if (isset($_SESSION['_last_activity'])) {
            $elapsed = time() - $_SESSION['_last_activity'];
            if ($elapsed > ($timeout_minutes * 60)) {
                
                $_SESSION = [];
                if (ini_get("session.use_cookies")) {
                    $params = session_get_cookie_params();
                    setcookie(session_name(), '', time() - 42000, $params["path"], $params["domain"], $params["secure"], $params["httponly"]);
                }
                session_destroy();
                session_start();
                $_SESSION['_timeout_message'] = 'Your session has expired due to inactivity. Please log in again.';
                header('Location: login.php');
                exit;
            }
        }
        $_SESSION['_last_activity'] = time();
    }
}






function redirect($url)
{
    header("Location: " . $url);
    exit;
}

function set_toast($message, $type = 'info')
{
    $_SESSION['_toast'] = ['message' => $message, 'type' => $type];
}

function render_toasts()
{
    if (empty($_SESSION['_toast'])) return '';
    $toast = $_SESSION['_toast'];
    unset($_SESSION['_toast']);
    $type = htmlspecialchars($toast['type']);
    $message = htmlspecialchars($toast['message']);
    return "<div data-flash=\"$message\" data-flash-type=\"$type\" style=\"display:none;\"></div>";
}

function is_logged_in()
{
    return isset($_SESSION['user_id']);
}

function has_role($role)
{
    return isset($_SESSION['role']) && $_SESSION['role'] === $role;
}

/** The only privilege strings the system recognises. */
function allowed_privileges()
{
    return ['manage_assets', 'manage_consumables', 'edit_consumable_logs', 'view_reports'];
}

/** Drop anything not on the allow-list (prevents stored junk / XSS via audit log). */
function sanitize_privileges($privileges)
{
    if (!is_array($privileges)) {
        return [];
    }
    return array_values(array_intersect($privileges, allowed_privileges()));
}

function has_privilege($privilege)
{
    if (has_role('admin')) {
        return true;
    }
    $privs = $_SESSION['privileges'] ?? [];
    return in_array($privilege, $privs, true);
}


function is_password_strong($password)
{
    if (strlen($password) < 10) return false;
    if (!preg_match('/[A-Z]/', $password)) return false;
    if (!preg_match('/[a-z]/', $password)) return false;
    if (!preg_match('/[0-9]/', $password)) return false;
    if (!preg_match('/[^A-Za-z0-9]/', $password)) return false;
    return true;
}


function ip_in_range($ip, $range)
{
    if (strpos($range, '/') === false) {
        $range .= '/32';
    }
    list($range, $netmask) = explode('/', $range, 2);
    $range_dec = ip2long($range);
    $ip_dec = ip2long($ip);
    if ($range_dec === false || $ip_dec === false) return false;
    $wildcard_dec = pow(2, (32 - $netmask)) - 1;
    $netmask_dec = ~$wildcard_dec;
    return (($ip_dec & $netmask_dec) == ($range_dec & $netmask_dec));
}


function ip_whitelist_entries()
{
    $entries = ['127.0.0.1', '::1'];

    if (!function_exists('env')) {
        require_once __DIR__ . '/../config/env.php';
    }

    $configured = env('IP_WHITELIST', '');
    if (trim($configured) === '') {
        // Legacy TCGH LAN default kept for compatibility so existing installs
        // are not locked out. Set IP_WHITELIST in .env, then remove this.
        $configured = '10.61.1.123,10.61.0.0/20';
    }

    foreach (explode(',', $configured) as $entry) {
        $entry = trim($entry);
        if ($entry === '') continue;
        $entries[] = $entry;
    }

    return $entries;
}


function is_ip_whitelisted()
{
    $whitelist = ip_whitelist_entries();

    
    // Forwarded headers are client-spoofable: only honour them behind a
    // trusted reverse proxy that overwrites them (TRUST_PROXY=1 in .env).
    $trust_proxy = function_exists('env') && env('TRUST_PROXY', '') === '1';
    if ($trust_proxy && isset($_SERVER['HTTP_X_FORWARDED_FOR'])) {
        $ip = trim(explode(',', $_SERVER['HTTP_X_FORWARDED_FOR'])[0]);
    } else {
        $ip = $_SERVER['REMOTE_ADDR'] ?? '';
    }

    
    if (in_array($ip, $whitelist)) return true;

    
    foreach ($whitelist as $range) {
        if (strpos($range, '.') !== false && ip_in_range($ip, $range)) {
            return true;
        }
    }

    return false;
}

function check_remember_me($pdo)
{
    if (isset($_COOKIE['remember_me'])) {
        $parts = explode(':', $_COOKIE['remember_me']);
        if (count($parts) !== 2) {
            
            setcookie('remember_me', '', time() - 3600, "/", "", false, true);
            return false;
        }

        list($id, $token) = $parts;

        $stmt = $pdo->prepare("SELECT * FROM users WHERE id = :id AND status = 'active'");
        $stmt->execute(['id' => $id]);
        $user = $stmt->fetch();

        if ($user && isset($user['remember_token']) && hash_equals($user['remember_token'], hash('sha256', $token))) {
            $current_ip = $_SERVER['REMOTE_ADDR'] ?? 'unknown';
            $current_ua = $_SERVER['HTTP_USER_AGENT'] ?? 'unknown';

            if (isset($user['last_ip']) && $user['last_ip'] !== $current_ip) {
                setcookie('remember_me', '', time() - 3600, "/", "", false, true);
                return false;
            }

            session_regenerate_id(true);
            $_SESSION['user_id'] = $user['id'];
            $_SESSION['username'] = $user['username'];
            $_SESSION['role'] = $user['role'];
            $_SESSION['full_name'] = $user['full_name'];
            $_SESSION['privileges'] = json_decode($user['privileges'] ?? '[]', true) ?: [];
            $_SESSION['_last_activity'] = time();

            
            $new_token = bin2hex(random_bytes(32));
            $token_hash = hash('sha256', $new_token);

            $stmt = $pdo->prepare("UPDATE users SET remember_token = :token WHERE id = :id");
            $stmt->execute(['token' => $token_hash, 'id' => $user['id']]);

            setcookie('remember_me', $user['id'] . ':' . $new_token, [
                'expires' => time() + (86400 * 30),
                'path' => '/',
                'httponly' => true,
                'samesite' => 'Lax'
            ]);
            return true;
        } else {
            
            setcookie('remember_me', '', time() - 3600, "/", "", false, true);
        }
    }
    return false;
}

function require_login()
{
    global $pdo;
    if (!is_logged_in()) {
        if (isset($pdo) && check_remember_me($pdo)) {
            return;
        }
        redirect('login.php');
    }
    // Revalidate against the DB so demotion / deactivation / soft-delete /
    // "log out other sessions" take effect immediately, not at next login.
    if (isset($pdo)) {
        try {
            $stmt = $pdo->prepare("SELECT role, privileges, status, deleted_at FROM users WHERE id = ?");
            $stmt->execute([$_SESSION['user_id']]);
            $fresh = $stmt->fetch();
            $revoked = !$fresh || ($fresh['status'] ?? '') !== 'active' || !empty($fresh['deleted_at']);
            if (!$revoked) {
                $stmt = $pdo->prepare("SELECT is_active FROM user_sessions WHERE session_id = ?");
                $stmt->execute([session_id()]);
                $sess = $stmt->fetch();
                $revoked = $sess && (int) $sess['is_active'] === 0;
            }
            if ($revoked) {
                $_SESSION = [];
                session_destroy();
                redirect('login.php');
            }
            $_SESSION['role'] = $fresh['role'];
            $_SESSION['privileges'] = sanitize_privileges(json_decode($fresh['privileges'] ?? '[]', true) ?: []);
        } catch (Exception $e) {
            error_log('Session revalidation failed: ' . $e->getMessage());
        }
    }
}

function require_role($role)
{
    require_login();
    if (!has_role($role) && $_SESSION['role'] !== 'admin') {
        http_response_code(403);
        die("Access Denied: You do not have permission to view this page.");
    }

    
    if (in_array($_SESSION['role'], ['admin', 'supervisor']) && !is_ip_whitelisted()) {
        http_response_code(403);
        die("Access Denied: Administrative access is restricted to authorized office networks only.");
    }
}

function format_date($date)
{
    return date('M d, Y h:i A', strtotime($date));
}

function time_ago($datetime)
{
    $time = strtotime($datetime);
    $diff = time() - $time;
    if ($diff < 60) return 'Just now';
    if ($diff < 3600) return floor($diff / 60) . ' min ago';
    if ($diff < 86400) return floor($diff / 3600) . ' hr ago';
    return floor($diff / 86400) . ' days ago';
}

function get_status_badge($status)
{
    switch ($status) {
        case 'working':
            return 'bg-success';
        case 'repair':
            return 'bg-warning';
        case 'missing':
            return 'bg-danger';
        case 'retired':
            return 'bg-secondary';
        default:
            return 'bg-secondary';
    }
}

function log_action($pdo, $user_id, $action, $details)
{
    try {
        $ip = $_SERVER['REMOTE_ADDR'] ?? 'UNKNOWN';
        $stmt = $pdo->prepare("INSERT INTO audit_logs (user_id, action, details, ip_address) VALUES (?, ?, ?, ?)");
        $stmt->execute([$user_id, $action, $details, $ip]);
    } catch (Exception $e) {
        error_log("Audit Log Error: " . $e->getMessage());
    }
}

function create_notification($pdo, $user_id, $type, $title, $message, $link = null)
{
    try {
        $pdo->prepare("INSERT INTO notifications (user_id, type, title, message, link) VALUES (?, ?, ?, ?, ?)")
            ->execute([$user_id, $type, $title, $message, $link]);
    } catch (Exception $e) {
        error_log("Notification Error: " . $e->getMessage());
    }
}

function log_asset_history($pdo, $asset_id, $user_id, $action, $notes)
{
    try {
        $stmt = $pdo->prepare("INSERT INTO asset_history (asset_id, user_id, action, notes) VALUES (?, ?, ?, ?)");
        $stmt->execute([$asset_id, $user_id, $action, $notes]);
    } catch (Exception $e) {
        error_log("Asset History Error: " . $e->getMessage());
    }
}

function send_email($to, $subject, $body)
{
    if (empty($to) || empty($subject) || empty($body)) {
        return false;
    }

    $to = filter_var($to, FILTER_SANITIZE_EMAIL);
    if (!filter_var($to, FILTER_VALIDATE_EMAIL)) {
        return false;
    }

    $autoload = __DIR__ . '/../vendor/autoload.php';
    if (!file_exists($autoload)) {
        error_log("send_email: vendor/autoload.php not found at $autoload - run composer install");
        return false;
    }
    require_once $autoload;

    if (MAIL_HOST === '' || MAIL_USER === '' || MAIL_PASS === '') {
        error_log("send_email: SMTP is not configured. Set MAIL_HOST, MAIL_USER and MAIL_PASS in .env before sending mail.");
        return false;
    }

    try {
        $mail = new PHPMailer\PHPMailer\PHPMailer(true);

        $mail->isSMTP();
        $mail->Host       = MAIL_HOST;
        $mail->Port       = (int) MAIL_PORT;
        $mail->SMTPAuth   = true;
        $mail->Username   = MAIL_USER;
        $mail->Password   = MAIL_PASS;
        $mail->SMTPSecure = MAIL_ENCRYPTION === 'ssl'
            ? PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_SMTPS
            : PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_STARTTLS;
        $mail->CharSet    = 'UTF-8';

        $mail->setFrom(MAIL_FROM_ADDRESS, MAIL_FROM_NAME);
        $mail->addAddress($to);

        $mail->isHTML(false);
        $mail->Subject = $subject;
        $mail->Body    = $body;

        $sent   = $mail->send();
        $status = $sent ? 'SENT' : 'FAILED';
    } catch (PHPMailer\PHPMailer\Exception $e) {
        error_log("send_email failed to {$to}: " . $e->getMessage());
        $sent   = false;
        $status = 'FAILED: ' . $e->getMessage();
    }

    // Never log the body: password-reset / verification mail contains codes.
    $log_entry = "[" . date('Y-m-d H:i:s') . "] To: $to | Subject: $subject | Result: $status" . PHP_EOL;
    $log_file = __DIR__ . '/../logs/email.log';
    if (!is_dir(dirname($log_file))) {
        @mkdir(dirname($log_file), 0750, true);
    }
    @file_put_contents($log_file, $log_entry, FILE_APPEND);

    return (bool) $sent;
}

function asset_url($path)
{
    $base_path = '/IT Management System/public/';
    $full_path = $_SERVER['DOCUMENT_ROOT'] . $base_path . ltrim($path, '/');
    $version = file_exists($full_path) ? filemtime($full_path) : time();
    return $base_path . ltrim($path, '/') . '?v=' . $version;
}


function export_csv($filename, $headers, $rows)
{
    header('Content-Type: text/csv');
    header('Content-Disposition: attachment; filename="' . $filename . '_' . date('Y-m-d') . '.csv"');
    $output = fopen('php://output', 'w');
    fputcsv($output, $headers);
    foreach ($rows as $row) {
        // Neutralise spreadsheet formula injection (=, +, -, @, tab, CR).
        $row = array_map(function ($cell) {
            $cell = (string) ($cell ?? '');
            return preg_match('/^[=+\-@\t\r]/', $cell) ? "'" . $cell : $cell;
        }, $row);
        fputcsv($output, $row);
    }
    fclose($output);
    exit;
}


function get_dashboard_stats($pdo)
{
    $cache_file = __DIR__ . '/../cache/dashboard_stats.json';
    $cache_ttl = 300;

    if (file_exists($cache_file) && (time() - filemtime($cache_file) < $cache_ttl)) {
        $stats = json_decode(file_get_contents($cache_file), true);
        // Ignore a stale cache written by an older version of this function.
        if (is_array($stats) && isset($stats['assets_total'], $stats['low_stock_count'])) {
            return $stats;
        }
    }

    $assets_total = (int)$pdo->query("SELECT COUNT(*) FROM assets WHERE deleted_at IS NULL")->fetchColumn();
    $by_status = $pdo->query("SELECT status, COUNT(*) AS c FROM assets WHERE deleted_at IS NULL GROUP BY status")
        ->fetchAll(PDO::FETCH_KEY_PAIR);
    $consumables_where = '';
    try {
        if ($pdo->query("SHOW COLUMNS FROM consumables LIKE 'deleted_at'")->rowCount() > 0) {
            $consumables_where = ' WHERE deleted_at IS NULL';
        }
    } catch (Exception $e) {
        $consumables_where = '';
    }
    $consumables_total = (int)$pdo->query("SELECT COUNT(*) FROM consumables" . $consumables_where)->fetchColumn();
    $low_stock_count = (int)$pdo->query(
        "SELECT COUNT(*) FROM consumables WHERE quantity <= min_quantity"
        . ($consumables_where !== '' ? ' AND deleted_at IS NULL' : '')
    )->fetchColumn();
    $staff_active = (int)$pdo->query("SELECT COUNT(*) FROM users WHERE role != 'admin' AND status = 'active'")->fetchColumn();

    // Accountability columns are added by update_db.php; guard like
    // get_low_stock_consumables() does for consumables.deleted_at.
    $accountability_pending = 0;
    try {
        $has_due = $pdo->query("SHOW COLUMNS FROM assets LIKE 'accountability_due_date'")->rowCount() > 0;
        $has_signed = $pdo->query("SHOW COLUMNS FROM assets LIKE 'accountability_signed_by'")->rowCount() > 0;
        if ($has_due || $has_signed) {
            $conds = [];
            if ($has_due) {
                $conds[] = "(accountability_due_date IS NOT NULL AND accountability_due_date < CURDATE())";
            }
            if ($has_signed) {
                $conds[] = "accountability_signed_by IS NULL";
            }
            $accountability_pending = (int)$pdo->query(
                "SELECT COUNT(*) FROM assets WHERE deleted_at IS NULL AND assigned_to IS NOT NULL AND ("
                . implode(' OR ', $conds) . ")"
            )->fetchColumn();
        }
    } catch (Exception $e) {
        error_log("Dashboard accountability stat failed: " . $e->getMessage());
    }

    $stats = [
        'assets_total' => $assets_total,
        'assets_working' => (int)($by_status['working'] ?? 0),
        'assets_repair' => (int)($by_status['repair'] ?? 0),
        'assets_missing' => (int)($by_status['missing'] ?? 0),
        'assets_retired' => (int)($by_status['retired'] ?? 0),
        'consumables_total' => $consumables_total,
        'low_stock_count' => $low_stock_count,
        'accountability_pending' => $accountability_pending,
        'staff_active' => $staff_active,
    ];

    @file_put_contents($cache_file, json_encode($stats));

    return $stats;
}

function invalidate_dashboard_cache()
{
    $cache_file = __DIR__ . '/../cache/dashboard_stats.json';
    @unlink($cache_file);
}

function get_low_stock_consumables($pdo)
{
    $deleted_at_exists = false;
    try {
        $col_check = $pdo->query("SHOW COLUMNS FROM consumables LIKE 'deleted_at'");
        $deleted_at_exists = $col_check->rowCount() > 0;
    } catch (Exception $e) {
        $deleted_at_exists = false;
    }

    $sql = "SELECT id, item_name, category, brand, quantity, min_quantity, unit FROM consumables WHERE quantity <= min_quantity";
    if ($deleted_at_exists) {
        $sql .= " AND deleted_at IS NULL";
    }
    $sql .= " ORDER BY quantity ASC LIMIT 10";

    return $pdo->query($sql)->fetchAll();
}

function get_recent_activity($pdo, $limit = 8)
{
    $stmt = $pdo->prepare("
        SELECT a.action, a.details, a.created_at, u.full_name 
        FROM audit_logs a 
        LEFT JOIN users u ON a.user_id = u.id 
        ORDER BY a.created_at DESC 
        LIMIT :limit
    ");
    $stmt->bindValue(':limit', (int)$limit, PDO::PARAM_INT);
    $stmt->execute();
    return $stmt->fetchAll();
}



function get_asset_categories($pdo)
{
    if (!defined('CATEGORIES_INITIALIZED')) {
        $pdo->exec("CREATE TABLE IF NOT EXISTS asset_categories (id INT AUTO_INCREMENT PRIMARY KEY, name VARCHAR(100) NOT NULL UNIQUE, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP)");
        $count = $pdo->query("SELECT COUNT(*) FROM asset_categories")->fetchColumn();
        if ($count == 0) {
            $defaults = ["Laptop", "Desktop", "Monitor", "Printer", "Networking", "Peripheral", "Other"];
            foreach ($defaults as $d) {
                $stmt = $pdo->prepare("INSERT IGNORE INTO asset_categories (name) VALUES (?)");
                $stmt->execute([$d]);
            }
        }
        define('CATEGORIES_INITIALIZED', true);
    }
    return $pdo->query("SELECT name FROM asset_categories ORDER BY name")->fetchAll();
}







function secure_upload($file, $target_dir, $max_size = 5242880)
{
    if (!isset($file['error']) || $file['error'] !== UPLOAD_ERR_OK) {
        return false;
    }
    if (!isset($file['size']) || $file['size'] <= 0 || $file['size'] > $max_size) {
        return false;
    }
    if (!is_uploaded_file($file['tmp_name'])) {
        return false;
    }

    // Extension + MIME whitelist. Executables/scripts are never accepted,
    // regardless of what the client claims the file is.
    $allowed = [
        'jpg'  => ['image/jpeg'],
        'jpeg' => ['image/jpeg'],
        'png'  => ['image/png'],
        'gif'  => ['image/gif'],
        'webp' => ['image/webp'],
        'pdf'  => ['application/pdf'],
        'txt'  => ['text/plain'],
        'csv'  => ['text/csv', 'text/plain', 'application/csv'],
        'doc'  => ['application/msword'],
        'docx' => ['application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'application/zip'],
        'xls'  => ['application/vnd.ms-excel'],
        'xlsx' => ['application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'application/zip'],
        'zip'  => ['application/zip', 'application/x-zip-compressed'],
    ];
    $ext = strtolower(pathinfo($file['name'] ?? '', PATHINFO_EXTENSION));
    if (!isset($allowed[$ext])) {
        return false;
    }
    $mime = function_exists('mime_content_type') ? mime_content_type($file['tmp_name']) : null;
    if ($mime !== false && $mime !== null && !in_array($mime, $allowed[$ext], true)) {
        return false;
    }

    // Always store under uploads/ (outside public/), whatever the caller asked.
    $base = realpath(__DIR__ . '/..') . DIRECTORY_SEPARATOR . 'uploads';
    $target_dir = $base . DIRECTORY_SEPARATOR;
    if (!is_dir($target_dir)) {
        mkdir($target_dir, 0750, true);
    }
    // Block script execution if uploads/ is ever web-accessible.
    $guard = $target_dir . '.htaccess';
    if (!file_exists($guard)) {
        @file_put_contents($guard, "Require all denied\nphp_admin_flag engine off\n");
    }

    $safe_name = bin2hex(random_bytes(16)) . '.' . $ext;
    if (move_uploaded_file($file['tmp_name'], $target_dir . $safe_name)) {
        return $safe_name;
    }
    return false;
}


function mint_password_reset_token($pdo, $user_id)
{
    $raw_token = bin2hex(random_bytes(32));

    $stmt = $pdo->prepare("UPDATE users SET password_reset_token = ?, password_reset_expires = DATE_ADD(NOW(), INTERVAL 1 HOUR) WHERE id = ?");
    $stmt->execute([hash('sha256', $raw_token), $user_id]);

    return $raw_token;
}


function invalidate_all_sessions_for_user($pdo, $user_id)
{
    $stmt = $pdo->prepare("UPDATE user_sessions SET is_active = 0 WHERE user_id = ?");
    $stmt->execute([$user_id]);
}


function password_reset_request_active($pdo, $user_id)
{
    try {
        $stmt = $pdo->prepare("SELECT COUNT(*) FROM password_reset_requests WHERE user_id = ? AND status IN ('pending','approved')");
        $stmt->execute([$user_id]);
        return (int) $stmt->fetchColumn() > 0;
    } catch (Exception $e) {
        error_log("Password Reset Request Check Error: " . $e->getMessage());
        return false;
    }
}
