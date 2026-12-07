<?php

declare(strict_types=1);

const DBE_WP_ROOT = ''; 
const DBE_PASSWORD_HASH = '$2y$12$2hLgeIMitW8GJcj6.vWPMu/7b4flRzzff5z4uWM.EYpI0EDBx5Rsy';
const DBE_SESSION_SECONDS = 3600;
const DBE_PAGE_SIZES = [25, 50, 100];
const DBE_TERMINAL_SECONDS = 15;
const DBE_TERMINAL_BYTES = 262144;

function dbe_h($value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function dbe_input(array $source, string $key, string $default = ''): string
{
    return isset($source[$key]) && is_string($source[$key]) ? $source[$key] : $default;
}

function dbe_identifier(string $name): string
{
    return '`' . str_replace('`', '``', $name) . '`';
}

function dbe_manual_config(array $source): array
{
    $config = [];
    foreach (['host', 'port', 'database', 'username', 'password', 'socket'] as $name) {
        if (isset($source['db_' . $name]) && !is_string($source['db_' . $name])) {
            throw new RuntimeException('Enter database settings as text fields.');
        }
        $value = dbe_input($source, 'db_' . $name, $name === 'host' ? 'localhost' : ($name === 'port' ? '3306' : ''));
        $config[$name] = $name === 'password' ? $value : trim($value);
    }
    foreach (['host', 'database', 'socket'] as $name) {
        if (preg_match('/[;\x00-\x1f\x7f]/', $config[$name])) {
            throw new RuntimeException('The database ' . $name . ' cannot contain semicolons or control characters.');
        }
    }
    if ($config['host'] === '' || $config['database'] === '' || $config['username'] === '') {
        throw new RuntimeException('Enter the database host, database name, and username.');
    }
    if (!ctype_digit($config['port']) || (int) $config['port'] < 1 || (int) $config['port'] > 65535) {
        throw new RuntimeException('Enter a database port between 1 and 65535.');
    }
    $config['port'] = (int) $config['port'];
    return $config;
}

function dbe_save_connection(?array $config): void
{
    if (session_status() !== PHP_SESSION_ACTIVE && !session_start()) {
        throw new RuntimeException('Could not save the database connection in your session.');
    }
    unset($_SESSION['dbe_db_config'], $_SESSION['dbe_terminal_result']);
    if ($config !== null) {
        $_SESSION['dbe_db_config'] = $config;
    }
    // Old row references and forms must not carry over to another database.
    $_SESSION['dbe_secret'] = bin2hex(random_bytes(32));
    $_SESSION['dbe_auth'] = hash_hmac('sha256', DBE_PASSWORD_HASH, $_SESSION['dbe_secret']);
    session_write_close();
}

final class DbeMysqlDatabase
{
    public $dbname;
    public $prefix = '';
    public $last_error = '';
    private $pdo = null;
    private $mysqli = null;

    public function __construct(array $config)
    {
        $this->dbname = $config['database'];
        try {
            if (class_exists('PDO') && in_array('mysql', PDO::getAvailableDrivers(), true)) {
                $endpoint = $config['socket'] !== '' ? 'unix_socket=' . $config['socket']
                    : 'host=' . $config['host'] . ';port=' . $config['port'];
                $this->pdo = new PDO('mysql:' . $endpoint . ';dbname=' . $config['database'] . ';charset=utf8mb4',
                    $config['username'], $config['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                        PDO::ATTR_EMULATE_PREPARES => false, PDO::ATTR_STRINGIFY_FETCHES => true, PDO::ATTR_TIMEOUT => 5]);
            } elseif (class_exists('mysqli')) {
                $this->mysqli = mysqli_init();
                $this->mysqli->options(MYSQLI_OPT_CONNECT_TIMEOUT, 5);
                if (!@$this->mysqli->real_connect($config['host'], $config['username'], $config['password'],
                    $config['database'], $config['port'], $config['socket'] !== '' ? $config['socket'] : null)) {
                    throw new RuntimeException('Connection failed.');
                }
                if (!$this->mysqli->set_charset('utf8mb4')) {
                    throw new RuntimeException('Character set initialization failed.');
                }
            } else {
                throw new LogicException('Manual MySQL connections require the PHP pdo_mysql or mysqli extension.');
            }
        } catch (LogicException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            // Driver errors can include connection details. Never echo the raw error.
            throw new RuntimeException('Could not connect to MySQL. Check the host, port or socket, database name, username, password, and database-account permissions.');
        }
    }

    public function suppress_errors(bool $suppress): void {}

    public function esc_like(string $value): string
    {
        return addcslashes($value, '_%\\');
    }

    public function prepare(string $sql, string $value): string
    {
        $position = strrpos($sql, '%s');
        if ($position === false) {
            throw new RuntimeException('A value placeholder is required.');
        }
        // Hex encodes the value, then explicitly restores text semantics for LIKE
        // and text columns, regardless of SQL quote/backslash modes.
        return substr_replace($sql, "CONVERT(X'" . bin2hex($value) . "' USING utf8mb4)", $position, 2);
    }

    public function get_results(string $sql, $format = null)
    {
        $this->last_error = '';
        try {
            if ($this->pdo !== null) {
                return $this->pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC);
            }
            $result = @$this->mysqli->query($sql);
            if ($result === false) {
                throw new RuntimeException('Query failed.');
            }
            $rows = [];
            while ($row = $result->fetch_assoc()) {
                $rows[] = $row;
            }
            $result->free();
            return $rows;
        } catch (Throwable $exception) {
            $this->last_error = 'Database query failed.';
            return null;
        }
    }

    public function query(string $sql)
    {
        $this->last_error = '';
        try {
            if ($this->pdo !== null) {
                return $this->pdo->exec($sql);
            }
            if (@$this->mysqli->query($sql) === false) {
                throw new RuntimeException('Query failed.');
            }
            return $this->mysqli->affected_rows;
        } catch (Throwable $exception) {
            $this->last_error = 'Database change failed.';
            return false;
        }
    }
}

function dbe_connection_page(string $message = '', array $values = []): void
{
    http_response_code(200);
    header('Content-Type: text/html; charset=UTF-8');
    ?>
    <!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Database connection · Database Explorer</title>
    <style>body{background:#f3f6fa;color:#172b42;font:15px/1.5 system-ui;margin:0;padding:32px 16px}main{max-width:650px;margin:auto;background:white;border:1px solid #dbe3ec;border-radius:12px;padding:28px}h1{margin-top:0}p{color:#607086}form{display:grid;gap:14px}label{display:grid;gap:5px}input,button,.button{box-sizing:border-box;font:inherit;border-radius:7px;padding:10px 12px}input{width:100%;border:1px solid #c6d1de}button,.button{background:#176956;color:white;border:0;cursor:pointer;text-decoration:none}.actions{display:flex;gap:12px;align-items:center;flex-wrap:wrap}.grid{display:grid;grid-template-columns:2fr 1fr;gap:14px}.message{background:#fff5e6;padding:12px;border-radius:7px;color:#754d16}.secondary{background:#e9eef4;color:#172b42}.foot{margin-top:22px}</style></head><body><main>
    <h1>Connect to a database</h1><p>Enter MySQL or MariaDB settings manually. WordPress is optional for this connection.</p>
    <?php if ($message !== ''): ?><p class="message" role="alert"><?= dbe_h($message) ?></p><?php endif ?>
    <form method="post" action="<?= dbe_h(dbe_url(['tool' => 'connection'])) ?>" autocomplete="off">
        <input type="hidden" name="action" value="connect_manual"><input type="hidden" name="_wpnonce" value="<?= dbe_h(dbe_csrf('dbe:connection')) ?>">
        <div class="grid"><label>Database host<input name="db_host" value="<?= dbe_h($values['host'] ?? 'localhost') ?>" placeholder="localhost or 127.0.0.1" required></label><label>Port<input name="db_port" type="number" min="1" max="65535" value="<?= dbe_h($values['port'] ?? '3306') ?>" required></label></div>
        <label>Database name<input name="db_database" value="<?= dbe_h($values['database'] ?? '') ?>" required></label>
        <label>Database username<input name="db_username" value="<?= dbe_h($values['username'] ?? '') ?>" autocomplete="off" required></label>
        <label>Database password<input name="db_password" type="password" autocomplete="new-password"></label>
        <label>Unix socket (optional)<input name="db_socket" value="<?= dbe_h($values['socket'] ?? '') ?>" placeholder="Leave blank to use the host and port"></label>
        <p>Credentials stay in your server-side explorer session until you lock the explorer or switch connections. Re-enter the password when reconnecting; leaving it blank uses an empty password.</p>
        <div class="actions"><button type="submit">Connect</button><a href="<?= dbe_h(dbe_url()) ?>">Back to explorer</a></div>
    </form>
    <form method="post" action="<?= dbe_h(dbe_url(['tool' => 'connection'])) ?>" class="foot"><input type="hidden" name="action" value="use_automatic"><input type="hidden" name="_wpnonce" value="<?= dbe_h(dbe_csrf('dbe:connection')) ?>"><button class="secondary" type="submit">Clear manual settings / retry WordPress detection</button></form>
    <form method="post" action="<?= dbe_h(dbe_url()) ?>" class="foot"><input type="hidden" name="action" value="logout"><input type="hidden" name="_wpnonce" value="<?= dbe_h(dbe_csrf('logout')) ?>"><button class="secondary" type="submit">Lock explorer</button></form>
    <?php dbe_delete_file_form('foot'); ?>
    </main></body></html>
    <?php
    exit;
}

function dbe_find_wordpress(string $start, string $explicit = ''): ?string
{
    // PHP enforces open_basedir and resolves symlinks here. An inaccessible
    // parent ends discovery instead of probing its files or emitting warnings.
    $directory = @realpath($explicit !== '' ? $explicit : $start);
    while ($directory !== false) {
        $file = rtrim($directory, '/\\') . '/wp-load.php';
        if (@is_file($file) && @is_readable($file)) {
            return $file;
        }
        if ($explicit !== '') {
            break;
        }
        $parent = dirname($directory);
        if ($parent === $directory) {
            break;
        }
        $directory = @realpath($parent);
    }
    return null;
}

function dbe_url(array $params = []): string
{
    $path = parse_url($_SERVER['SCRIPT_NAME'] ?? '/class.php', PHP_URL_PATH);
    $path = '/' . ltrim(str_replace(["\r", "\n", '\\'], '', (string) $path), '/');
    return $path . ($params ? '?' . http_build_query($params, '', '&', PHP_QUERY_RFC3986) : '');
}

function dbe_redirect(string $url): void
{
    header('Location: ' . $url, true, 303);
    exit;
}

function dbe_csrf(string $action): string
{
    return hash_hmac('sha256', $action, dbe_token_secret());
}

function dbe_verify_csrf(string $token, string $action): bool
{
    return $token !== '' && hash_equals(dbe_csrf($action), $token);
}

function dbe_authenticated(): bool
{
    return isset($_SESSION['dbe_auth'], $_SESSION['dbe_seen'], $_SESSION['dbe_secret'])
        && is_string($_SESSION['dbe_auth']) && is_string($_SESSION['dbe_secret'])
        && (int) $_SESSION['dbe_seen'] > time() - DBE_SESSION_SECONDS
        && hash_equals(hash_hmac('sha256', DBE_PASSWORD_HASH, $_SESSION['dbe_secret']), $_SESSION['dbe_auth']);
}

function dbe_login_page(string $error = ''): void
{
    header('Content-Type: text/html; charset=UTF-8');
    ?>
    <!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Unlock Database Explorer</title>
    <style>body{margin:0;min-height:100vh;display:grid;place-items:center;background:#f3f6fa;color:#172b42;font:15px/1.5 system-ui}main{width:min(370px,calc(100% - 64px));padding:28px;background:white;border:1px solid #dbe3ec;border-radius:12px}h1{margin:0 0 8px;font-size:23px}p{color:#607086}label{display:block;margin-bottom:7px}input,button{box-sizing:border-box;width:100%;padding:12px;border-radius:7px;font:inherit}input{border:1px solid #c6d1de}button{margin-top:16px;background:#176956;color:white;border:0;cursor:pointer}.error{color:#a92e38}</style></head><body><main>
    <h1>Database Explorer</h1><p>Enter your explorer password to continue.</p>
    <?php if ($error !== ''): ?><p class="error" role="alert"><?= dbe_h($error) ?></p><?php endif ?>
    <form method="post" action="<?= dbe_h(dbe_url()) ?>"><input type="hidden" name="action" value="login"><input type="hidden" name="_wpnonce" value="<?= dbe_h(dbe_csrf('login')) ?>"><label for="password">Password</label><input id="password" name="password" type="password" autocomplete="current-password" required autofocus><button type="submit">Unlock</button></form>
    </main></body></html>
    <?php
    exit;
}

function dbe_authenticate(): void
{
    if (session_status() !== PHP_SESSION_ACTIVE) {
        ini_set('session.use_strict_mode', '1');
        ini_set('session.use_only_cookies', '1');
        session_name('dbe_' . substr(hash('sha256', __FILE__), 0, 16));
        session_set_cookie_params([
            'lifetime' => 0,
            'path' => rtrim(str_replace('\\', '/', dirname(dbe_url())), '/') . '/',
            'secure' => !empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off',
            'httponly' => true,
            'samesite' => 'Strict',
        ]);
        if (!session_start()) {
            dbe_fail('The explorer could not start a session. Check PHP session storage on your server.');
        }
    }
    if (!isset($_SESSION['dbe_secret']) || !is_string($_SESSION['dbe_secret'])) {
        $_SESSION['dbe_secret'] = bin2hex(random_bytes(32));
    }
    $dbePost = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';
    $action = $dbePost ? dbe_input($_POST, 'action') : '';
    if ($action === 'logout') {
        if (!dbe_verify_csrf(dbe_input($_POST, '_wpnonce'), 'logout')) {
            dbe_fail('Your logout form expired. Reload and try again.', 403);
        }
        $_SESSION = [];
        session_regenerate_id(true);
        session_write_close();
        dbe_redirect(dbe_url());
    }
    if (!dbe_authenticated()) {
        $error = '';
        if ($action === 'login') {
            if (!dbe_verify_csrf(dbe_input($_POST, '_wpnonce'), 'login')) {
                $error = 'Your login form expired. Please try again.';
            } elseif ((int) ($_SESSION['dbe_retry_after'] ?? 0) > time()) {
                $error = 'Too many attempts. Wait 30 seconds and try again.';
            } elseif (password_verify(dbe_input($_POST, 'password'), DBE_PASSWORD_HASH)) {
                session_regenerate_id(true);
                $_SESSION = ['dbe_secret' => bin2hex(random_bytes(32)), 'dbe_seen' => time()];
                $_SESSION['dbe_auth'] = hash_hmac('sha256', DBE_PASSWORD_HASH, $_SESSION['dbe_secret']);
                session_write_close();
                dbe_redirect(dbe_url());
            } else {
                $_SESSION['dbe_failures'] = (int) ($_SESSION['dbe_failures'] ?? 0) + 1;
                if ($_SESSION['dbe_failures'] >= 5) {
                    $_SESSION['dbe_retry_after'] = time() + 30;
                    $_SESSION['dbe_failures'] = 0;
                }
                $error = 'Incorrect password.';
            }
        }
        dbe_login_page($error);
    }
    $_SESSION['dbe_seen'] = time();
    session_write_close();
}

function dbe_fail(string $message, int $status = 500): void
{
    http_response_code($status);
    header('Content-Type: text/html; charset=UTF-8');
    echo '<!doctype html><html lang="en"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">';
    echo '<title>Database Explorer</title><body style="font:16px system-ui;max-width:700px;margin:10vh auto;padding:24px">';
    echo '<h1>Database Explorer</h1><p>' . dbe_h($message) . '</p></body></html>';
    exit;
}

function dbe_delete_file_form(string $class = ''): void
{
    ?>
    <form method="post" action="<?= dbe_h(dbe_url()) ?>" class="<?= dbe_h($class) ?>" onsubmit="return confirm('Permanently delete this explorer PHP file from the server?');">
        <input type="hidden" name="action" value="delete_file"><input type="hidden" name="_wpnonce" value="<?= dbe_h(dbe_csrf('dbe:delete-file')) ?>">
        <button type="submit" style="background:#a92e38;color:white;border-color:#a92e38">Delete this file</button>
    </form>
    <?php
}

function dbe_handle_file_deletion(): void
{
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST' || dbe_input($_POST, 'action') !== 'delete_file') {
        return;
    }
    if (!dbe_verify_csrf(dbe_input($_POST, '_wpnonce'), 'dbe:delete-file')) {
        dbe_fail('Your deletion form expired. Reload the explorer and try again.', 403);
    }
    if (!function_exists('unlink')) {
        dbe_fail('The server has disabled PHP file deletion. Remove this PHP file using your file manager.', 500);
    }
    if (session_status() !== PHP_SESSION_ACTIVE && !session_start()) {
        dbe_fail('Could not open the explorer session for cleanup. The PHP file has not been deleted.', 500);
    }
    // Never accept a deletion path from a request. Only the executing script is removed.
    if (function_exists('opcache_invalidate')) {
        @opcache_invalidate(__FILE__, true);
    }
    if (!@unlink(__FILE__)) {
        session_write_close();
        dbe_fail('The server could not delete this explorer file. Check write permissions on its containing directory, or remove it using your file manager.', 500);
    }
    $_SESSION = [];
    $cookie = session_get_cookie_params();
    setcookie(session_name(), '', ['expires' => time() - 3600, 'path' => $cookie['path'],
        'domain' => $cookie['domain'], 'secure' => $cookie['secure'], 'httponly' => true,
        'samesite' => $cookie['samesite'] ?? 'Strict']);
    session_destroy();
    header('Content-Type: text/html; charset=UTF-8');
    echo '<!doctype html><html lang="en"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">';
    echo '<title>Explorer file deleted</title><body style="font:16px system-ui;max-width:650px;margin:10vh auto;padding:24px">';
    echo '<h1>Explorer file deleted</h1><p>This PHP file was removed from the server. The explorer session and its saved database settings have been cleared.</p></body></html>';
    exit;
}

function dbe_terminal_directory(string $directory, string $root): string
{
    $directory = trim($directory);
    if ($directory === '') {
        $directory = $root;
    } elseif (!preg_match('~^(?:/|[A-Za-z]:[\\\\/]|\\\\\\\\)~', $directory)) {
        $directory = $root . DIRECTORY_SEPARATOR . $directory;
    }
    $resolved = realpath($directory);
    if ($resolved === false || !is_dir($resolved) || !is_readable($resolved)) {
        throw new RuntimeException('The working directory does not exist or cannot be read.');
    }
    return $resolved;
}

function dbe_stop_command($process, int $pid, bool $group): void
{
    if ($group) {
        @posix_kill(-$pid, 15);
    }
    @proc_terminate($process);
    $deadline = microtime(true) + 0.3;
    do {
        $status = proc_get_status($process);
        if (!$status['running']) {
            break;
        }
        usleep(20000);
    } while (microtime(true) < $deadline);
    // Kill the process group too, including descendants that retained output handles.
    if ($group) {
        @posix_kill(-$pid, 9);
    }
    if ($status['running']) {
        @proc_terminate($process, 9);
    }
}

function dbe_run_command(string $command, string $directory, int $secondsLimit = DBE_TERMINAL_SECONDS): array
{
    if (trim($command) === '' || strlen($command) > 8192 || strpos($command, "\0") !== false) {
        throw new RuntimeException('Enter a command of at most 8192 bytes without NUL characters.');
    }
    if (!function_exists('proc_open') || !function_exists('proc_get_status') || !function_exists('proc_terminate')) {
        throw new RuntimeException('Terminal execution is disabled by this host. PHP proc_open, proc_get_status, and proc_terminate are required.');
    }
    $secondsLimit = max(1, min(DBE_TERMINAL_SECONDS, $secondsLimit));
    $output = tmpfile();
    if ($output === false) {
        throw new RuntimeException('The terminal could not create a temporary output file.');
    }
    $path = stream_get_meta_data($output)['uri'];
    $group = false;
    if (PHP_OS_FAMILY === 'Windows') {
        $arguments = ['cmd.exe', '/D', '/S', '/C', $command];
        $input = 'NUL';
    } else {
        $arguments = ['/bin/sh', '-c', "exec 2>&1\n" . $command];
        $input = '/dev/null';
        if (function_exists('posix_kill')) {
            foreach (['/usr/bin/setsid', '/bin/setsid'] as $setsid) {
                if (is_executable($setsid)) {
                    array_unshift($arguments, $setsid);
                    $group = true;
                    break;
                }
            }
        }
    }
    $process = null;
    try {
        $process = @proc_open($arguments, [0 => ['file', $input, 'r'], 1 => ['file', $path, 'a'], 2 => ['redirect', 1]], $pipes, $directory);
        if (!is_resource($process)) {
            throw new RuntimeException('The host could not start a terminal command. Check its PHP process-execution restrictions.');
        }
        $started = microtime(true);
        $timedOut = $truncated = false;
        $status = proc_get_status($process);
        $pid = (int) $status['pid'];
        while ($status['running']) {
            $timedOut = microtime(true) - $started >= $secondsLimit;
            $truncated = (int) fstat($output)['size'] > DBE_TERMINAL_BYTES;
            if ($timedOut || $truncated) {
                dbe_stop_command($process, $pid, $group);
                break;
            }
            usleep(50000);
            $status = proc_get_status($process);
        }
        $exitCode = (int) $status['exitcode'];
        $closedCode = proc_close($process);
        $process = null;
        if ($exitCode < 0) {
            $exitCode = $closedCode;
        }
        $truncated = $truncated || (int) fstat($output)['size'] > DBE_TERMINAL_BYTES;
        rewind($output);
        return ['output' => (string) stream_get_contents($output, DBE_TERMINAL_BYTES), 'exit' => $exitCode,
            'timeout' => $timedOut, 'truncated' => $truncated, 'seconds' => round(microtime(true) - $started, 2)];
    } finally {
        if (is_resource($process)) {
            $status = proc_get_status($process);
            dbe_stop_command($process, (int) $status['pid'], $group);
            proc_close($process);
        }
        fclose($output);
    }
}

function dbe_terminal_flash(?array $value = null): ?array
{
    if (session_status() !== PHP_SESSION_ACTIVE && !session_start()) {
        throw new RuntimeException('The terminal could not save its result to your session.');
    }
    if ($value !== null) {
        $_SESSION['dbe_terminal_result'] = $value;
        $result = null;
    } else {
        $result = $_SESSION['dbe_terminal_result'] ?? null;
        unset($_SESSION['dbe_terminal_result']);
    }
    session_write_close();
    return is_array($result) ? $result : null;
}

function dbe_create_admin(array $source): int
{
    if (!function_exists('wp_insert_user') || !function_exists('username_exists') || !function_exists('get_role')) {
        throw new RuntimeException('The full WordPress user API could not be loaded. Check the WordPress installation and plugins.');
    }
    $username = trim(dbe_input($source, 'admin_username'));
    $email = trim(dbe_input($source, 'admin_email'));
    $password = dbe_input($source, 'admin_password');
    if ($username === '' || strlen($username) > 60 || !validate_username($username) || sanitize_user($username, true) !== $username) {
        throw new RuntimeException('Enter a valid new username, at most 60 characters.');
    }
    if (strlen($email) > 100 || !is_email($email)) {
        throw new RuntimeException('Enter a valid email address, at most 100 characters.');
    }
    if (strlen($password) < 8 || strlen($password) > 4096 || strpos($password, "\0") !== false) {
        throw new RuntimeException('Use a password between 8 and 4096 bytes.');
    }
    if ($password !== dbe_input($source, 'admin_password_confirm')) {
        throw new RuntimeException('The new passwords do not match.');
    }
    if (username_exists($username)) {
        throw new RuntimeException('That username already exists. Choose a new username; the existing account was not changed.');
    }
    if (email_exists($email)) {
        throw new RuntimeException('That email already belongs to an account. Choose another email; the existing account was not changed.');
    }
    if (get_role('administrator') === null) {
        throw new RuntimeException('The administrator role is missing from this WordPress site.');
    }
    // Never supply ID: wp_insert_user must create a new account, never update an existing one.
    $id = wp_insert_user(['user_login' => $username, 'user_email' => $email, 'user_pass' => $password,
        'display_name' => $username, 'role' => 'administrator']);
    if (is_wp_error($id)) {
        throw new RuntimeException('WordPress could not create the account: ' . $id->get_error_message());
    }
    if ((int) $id < 1) {
        throw new RuntimeException('WordPress did not return a new user ID.');
    }
    return (int) $id;
}

function dbe_query(string $sql): array
{
    global $wpdb;
    $rows = $wpdb->get_results($sql, ARRAY_A);
    if ($wpdb->last_error !== '' || !is_array($rows)) {
        throw new RuntimeException('The database could not complete this request. Check database permissions and table availability.');
    }
    return $rows;
}

function dbe_execute(string $sql): int
{
    global $wpdb;
    $affected = $wpdb->query($sql);
    if ($affected === false) {
        throw new RuntimeException('The database rejected this change. Check required values, field types, unique keys, and foreign key constraints.');
    }
    return (int) $affected;
}

function dbe_columns(string $table): array
{
    $result = [];
    foreach (dbe_query('SHOW FULL COLUMNS FROM ' . dbe_identifier($table)) as $column) {
        $result[$column['Field']] = $column;
    }
    return $result;
}

function dbe_key(string $table, array $columns): array
{
    $keys = [];
    $unusable = [];
    foreach (dbe_query('SHOW INDEX FROM ' . dbe_identifier($table)) as $index) {
        if ((int) $index['Non_unique'] !== 0 || $index['Column_name'] === null || $index['Column_name'] === '' || $index['Sub_part'] !== null) {
            $unusable[$index['Key_name']] = true;
            continue;
        }
        $keys[$index['Key_name']][(int) $index['Seq_in_index']] = $index['Column_name'];
    }
    if (isset($keys['PRIMARY']) && !isset($unusable['PRIMARY'])) {
        ksort($keys['PRIMARY']);
        return array_values($keys['PRIMARY']);
    }
    foreach ($keys as $indexName => $key) {
        if (isset($unusable[$indexName])) {
            continue;
        }
        // A nullable unique key does not uniquely identify every row.
        foreach ($key as $name) {
            if (!isset($columns[$name]) || $columns[$name]['Null'] !== 'NO') {
                continue 2;
            }
        }
        ksort($key);
        return array_values($key);
    }
    return [];
}

function dbe_generated(array $column): bool
{
    return (bool) preg_match('/(?:VIRTUAL|STORED) GENERATED/i', $column['Extra']);
}

function dbe_binary(array $column): bool
{
    return (bool) preg_match('/^(?:binary|varbinary|tinyblob|blob|mediumblob|longblob|bit)\b/i', $column['Type']);
}

function dbe_fingerprint(array $row): string
{
    ksort($row);
    return hash('sha256', serialize($row));
}

function dbe_token_secret(): string
{
    return $_SESSION['dbe_secret'];
}

function dbe_row_token(string $table, array $row, array $key): string
{
    $identity = [];
    foreach ($key as $name) {
        $identity[$name] = base64_encode((string) $row[$name]);
    }
    $payload = base64_encode((string) json_encode([$table, $identity, dbe_fingerprint($row)], JSON_THROW_ON_ERROR));
    return $payload . '.' . hash_hmac('sha256', $payload, dbe_token_secret());
}

function dbe_decode_token(string $token, string $table, array $key): array
{
    $parts = explode('.', $token);
    if (count($parts) !== 2 || !hash_equals(hash_hmac('sha256', $parts[0], dbe_token_secret()), $parts[1])) {
        throw new RuntimeException('Invalid row reference. Reopen the table and try again.');
    }
    $decoded = base64_decode($parts[0], true);
    $data = $decoded === false ? null : json_decode($decoded, true);
    if (!is_array($data) || count($data) !== 3 || $data[0] !== $table || !is_array($data[1]) || array_map('strval', array_keys($data[1])) !== array_map('strval', $key) || !is_string($data[2])) {
        throw new RuntimeException('This row reference does not match the selected table.');
    }
    $values = [];
    foreach ($data[1] as $name => $value) {
        $value = is_string($value) ? base64_decode($value, true) : false;
        if ($value === false) {
            throw new RuntimeException('Invalid row key.');
        }
        $values[$name] = $value;
    }
    return [$values, $data[2]];
}

function dbe_where_values(array $values): string
{
    $parts = [];
    foreach ($values as $name => $value) {
        $parts[] = $value === null ? dbe_identifier((string) $name) . ' IS NULL'
            : 'BINARY ' . dbe_identifier((string) $name) . " = X'" . bin2hex((string) $value) . "'";
    }
    if (!$parts) {
        throw new RuntimeException('A row key is required.');
    }
    return implode(' AND ', $parts);
}

function dbe_load_row(string $table, string $token, array $key): array
{
    if (!$key) {
        throw new RuntimeException('Editing and deletion require a primary key or a non-null unique key.');
    }
    [$values, $fingerprint] = dbe_decode_token($token, $table, $key);
    $rows = dbe_query('SELECT * FROM ' . dbe_identifier($table) . ' WHERE ' . dbe_where_values($values) . ' LIMIT 2');
    if (count($rows) !== 1 || !hash_equals($fingerprint, dbe_fingerprint($rows[0]))) {
        throw new RuntimeException('This row was changed or deleted since you opened it. Reopen the table before making changes.');
    }
    return $rows[0];
}

function dbe_filter(array $columns, string $column, string $search): string
{
    global $wpdb;
    if ($search === '') {
        return '';
    }
    if ($column !== '' && !isset($columns[$column])) {
        throw new RuntimeException('Unknown search column.');
    }
    $parts = [];
    foreach ($column === '' ? array_keys($columns) : [$column] as $name) {
        $parts[] = $wpdb->prepare('CAST(' . dbe_identifier((string) $name) . ' AS CHAR) LIKE %s', '%' . $wpdb->esc_like($search) . '%');
    }
    return ' WHERE (' . implode(' OR ', $parts) . ')';
}

function dbe_form_values(array $columns, array $source, bool $insert): array
{
    $values = [];
    $modes = isset($source['mode']) && is_array($source['mode']) ? $source['mode'] : [];
    $fields = isset($source['value']) && is_array($source['value']) ? $source['value'] : [];
    // Numeric form indexes avoid PHP rewriting dots/spaces in database column names.
    foreach (array_values($columns) as $index => $column) {
        if (dbe_generated($column)) {
            continue;
        }
        $mode = dbe_input($modes, (string) $index);
        $name = $column['Field'];
        if ($mode === 'keep' && !$insert || $mode === 'default' && $insert) {
            continue;
        }
        if ($mode === 'null' && $column['Null'] === 'YES') {
            $values[$name] = null;
        } elseif ($mode === 'value' && isset($fields[$index]) && is_string($fields[$index])) {
            $value = $fields[$index];
            if (dbe_binary($column)) {
                if (strlen($value) % 2 !== 0 || ($value !== '' && !ctype_xdigit($value))) {
                    throw new RuntimeException($name . ': enter an even number of hexadecimal digits.');
                }
                $value = hex2bin($value);
            }
            $values[$name] = $value;
        } else {
            throw new RuntimeException($name . ': choose a valid field mode.');
        }
    }
    return $values;
}

function dbe_assignments(array $values, array $columns): string
{
    global $wpdb;
    $parts = [];
    foreach ($values as $name => $value) {
        $literal = $value === null ? 'NULL' : (dbe_binary($columns[$name]) ? "X'" . bin2hex($value) . "'" : $wpdb->prepare('%s', $value));
        $parts[] = dbe_identifier((string) $name) . ' = ' . $literal;
    }
    return implode(', ', $parts);
}

function dbe_csv_cell($value): string
{
    if ($value === null) {
        return '';
    }
    $value = (string) $value;
    // Prevent spreadsheet formulas from executing when opening exported database values.
    if (preg_match('/^[\s\x00-\x20]*[=+\-@]/', $value) || preg_match('/^[\t\r\n]/', $value)) {
        return "'" . $value;
    }
    return $value;
}

function dbe_csv_write($output, array $fields): void
{
    if (fputcsv($output, $fields, ',', '"', '') === false) {
        throw new RuntimeException('The export could not be written. Check available server temporary storage.');
    }
}

function dbe_export(string $table, array $columns, string $where, string $order): void
{
    // Spool to disk before sending headers: a failed later batch must not masquerade as a complete export.
    $base = 'SELECT * FROM ' . dbe_identifier($table) . $where . $order;
    $rows = dbe_query($base . ' LIMIT 500 OFFSET 0');
    $filename = preg_replace('/[^A-Za-z0-9_.-]/', '_', $table) . '-' . gmdate('Y-m-d-His') . '.csv';
    $output = tmpfile();
    if ($output === false) {
        throw new RuntimeException('A temporary file could not be created for the export. Check server temporary storage.');
    }
    if (fwrite($output, "\xEF\xBB\xBF") !== 3) { // UTF-8 BOM for Excel.
        throw new RuntimeException('The export could not be written to server temporary storage.');
    }
    dbe_csv_write($output, array_map('dbe_csv_cell', array_keys($columns)));
    $offset = 0;
    do {
        if (function_exists('set_time_limit')) {
            @set_time_limit(30);
        }
        foreach ($rows as $row) {
            $line = [];
            foreach ($columns as $name => $column) {
                $value = $row[$name];
                $line[] = dbe_csv_cell($value !== null && dbe_binary($column) ? '0x' . bin2hex($value) : $value);
            }
            dbe_csv_write($output, $line);
        }
        $count = count($rows);
        $offset += $count;
        if ($count < 500 || connection_aborted()) {
            break;
        }
        $rows = dbe_query($base . ' LIMIT 500 OFFSET ' . $offset);
    } while (true);
    rewind($output);
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    fpassthru($output);
    fclose($output);
    exit;
}

// Tests include the helpers without bootstrapping WordPress or handling a request.
if (defined('DBE_TEST_MODE') && DBE_TEST_MODE === true && PHP_SAPI === 'cli') {
    return;
}

header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: same-origin');
header('Cache-Control: no-store, private, max-age=0');
header("Content-Security-Policy: default-src 'self'; style-src 'self' 'unsafe-inline'; script-src 'self' 'unsafe-inline'; img-src 'self' data:; base-uri 'none'; frame-ancestors 'none'; form-action 'self'");

dbe_authenticate();
dbe_handle_file_deletion();

$dbeGet = $_GET;
$dbePost = $_POST; // Keep raw form values before a full WordPress bootstrap applies magic quotes.
$isPost = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';
$tool = dbe_input($dbeGet, 'tool', 'database');
$tool = in_array($tool, ['database', 'terminal', 'admin', 'connection'], true) ? $tool : 'database';
$creatingAdmin = $isPost && $tool === 'admin' && dbe_input($dbePost, 'action') === 'create_admin'
    && dbe_verify_csrf(dbe_input($dbePost, '_wpnonce'), 'dbe:create-admin');

$wordpress = dbe_find_wordpress(__DIR__, DBE_WP_ROOT);
$manualConfig = isset($_SESSION['dbe_db_config']) && is_array($_SESSION['dbe_db_config']) ? $_SESSION['dbe_db_config'] : null;
$manualMode = $manualConfig !== null;
if ($tool === 'connection') {
    $connectionMessage = '';
    $connectionValues = $manualConfig ?? [];
    if ($isPost) {
        foreach (['host', 'port', 'database', 'username', 'socket'] as $name) {
            $connectionValues[$name] = dbe_input($dbePost, 'db_' . $name, (string) ($connectionValues[$name] ?? ''));
        }
        try {
            if (!dbe_verify_csrf(dbe_input($dbePost, '_wpnonce'), 'dbe:connection')) {
                throw new RuntimeException('Your connection form expired. Reload and try again.');
            }
            if (dbe_input($dbePost, 'action') === 'use_automatic') {
                dbe_save_connection(null);
                dbe_redirect(dbe_url());
            }
            if (dbe_input($dbePost, 'action') !== 'connect_manual') {
                throw new RuntimeException('Unknown connection action.');
            }
            $config = dbe_manual_config($dbePost);
            $candidate = new DbeMysqlDatabase($config);
            if (!is_array($candidate->get_results('SHOW FULL TABLES'))) {
                throw new RuntimeException('Connected, but database tables could not be listed. Check the database name and account permissions.');
            }
            dbe_save_connection($config);
            dbe_redirect(dbe_url());
        } catch (Throwable $exception) {
            $connectionMessage = $exception->getMessage();
        }
    }
    dbe_connection_page($connectionMessage, $connectionValues);
}
if ($manualMode) {
    try {
        $wpdb = new DbeMysqlDatabase($manualConfig);
        $initialTables = $wpdb->get_results('SHOW FULL TABLES');
        if (!is_array($initialTables)) {
            throw new RuntimeException('The saved connection cannot list database tables. Check the database settings and permissions.');
        }
    } catch (Throwable $exception) {
        dbe_connection_page($exception->getMessage(), $manualConfig);
    }
} else {
    if ($wordpress === null) {
        dbe_connection_page('No readable WordPress configuration was found. Enter the database settings below to connect manually.');
    }
    // Some WordPress database failures exit instead of throwing. Buffer bootstrap
    // output and provide the same manual form from shutdown in that case.
    $dbeBootstrapPending = true;
    $dbeBootstrapLevel = ob_get_level();
    ob_start();
    register_shutdown_function(function () use (&$dbeBootstrapPending, $dbeBootstrapLevel): void {
        if ($dbeBootstrapPending) {
            while (ob_get_level() > $dbeBootstrapLevel) {
                ob_end_clean();
            }
            dbe_connection_page('Automatic WordPress initialization or database connection failed. Enter database settings manually, or correct the website configuration and retry automatic detection.');
        }
    });
    try {
        if (!defined('WP_USE_THEMES')) {
            define('WP_USE_THEMES', false);
        }
        if (!defined('SHORTINIT')) {
            define('SHORTINIT', !$creatingAdmin);
        }
        require_once $wordpress;
        if (!isset($wpdb) || !is_object($wpdb)) {
            throw new RuntimeException('WordPress did not initialize a database connection.');
        }
        $wpdb->suppress_errors(true);
        $initialTables = dbe_query('SHOW FULL TABLES');
    } catch (Throwable $exception) {
        $dbeBootstrapPending = false;
        while (ob_get_level() > $dbeBootstrapLevel) {
            ob_end_clean();
        }
        dbe_connection_page('Automatic WordPress initialization or database connection failed. Enter the database settings manually to continue.');
    }
    $dbeBootstrapPending = false;
    while (ob_get_level() > $dbeBootstrapLevel) {
        ob_end_clean();
    }
}
if (!defined('ARRAY_A')) {
    define('ARRAY_A', 'ARRAY_A');
}
$isWordPressConnection = !$manualMode;
$applicationDirectory = $wordpress !== null ? dirname($wordpress) : __DIR__;
$wpdb->suppress_errors(true);
$table = $tool === 'database' ? dbe_input($dbeGet, 'table') : '';
$view = dbe_input($dbeGet, 'view', 'browse');
$search = dbe_input($dbeGet, 'q');
$searchColumn = dbe_input($dbeGet, 'column');
$sort = dbe_input($dbeGet, 'sort');
$direction = strtoupper(dbe_input($dbeGet, 'dir', 'ASC')) === 'DESC' ? 'DESC' : 'ASC';
$pageSize = (int) dbe_input($dbeGet, 'size', '25');
$pageSize = in_array($pageSize, DBE_PAGE_SIZES, true) ? $pageSize : 25;
$page = max(1, min(100000000, (int) dbe_input($dbeGet, 'page', '1')));
$tables = $columns = $key = $rows = [];
$error = '';
$notice = '';
$terminalResult = null;
$terminalCommand = dbe_input($dbePost, 'command');
$terminalDirectory = dbe_input($dbePost, 'directory', $applicationDirectory);
$row = null;
$total = 0;
$pages = 1;
$editable = false;
$token = dbe_input($dbeGet, 'row');
$state = ['table' => $table, 'q' => $search, 'column' => $searchColumn, 'sort' => $sort, 'dir' => $direction, 'size' => $pageSize, 'page' => $page];

try {
    if (!$isPost && $tool === 'terminal') {
        $terminalFlash = dbe_terminal_flash();
        if ($terminalFlash !== null) {
            $terminalCommand = $terminalFlash['command'];
            $terminalDirectory = $terminalFlash['directory'];
            $terminalResult = $terminalFlash['result'];
        }
    }
    if ($isPost && $tool !== 'database') {
        $action = dbe_input($dbePost, 'action');
        $purpose = $tool === 'terminal' ? 'dbe:terminal' : 'dbe:create-admin';
        if (!dbe_verify_csrf(dbe_input($dbePost, '_wpnonce'), $purpose)) {
            throw new RuntimeException('Your form expired. Reload the page and try again.');
        }
        if ($tool === 'terminal' && $action === 'run_command') {
            $terminalDirectory = dbe_terminal_directory($terminalDirectory, $applicationDirectory);
            $terminalResult = dbe_run_command($terminalCommand, $terminalDirectory);
            dbe_terminal_flash(['command' => $terminalCommand, 'directory' => $terminalDirectory, 'result' => $terminalResult]);
            dbe_redirect(dbe_url(['tool' => 'terminal']));
        } elseif ($tool === 'admin' && $action === 'create_admin') {
            if (!$isWordPressConnection) {
                throw new RuntimeException('WordPress administrator creation requires an automatic WordPress connection. It is unavailable for a manually selected database.');
            }
            dbe_create_admin($dbePost);
            dbe_redirect(dbe_url(['tool' => 'admin', 'saved' => 'admin_created']));
        } else {
            throw new RuntimeException('This action is not available in the selected tool.');
        }
    }
    foreach ($initialTables as $entry) {
        $entry = array_values($entry);
        $tables[$entry[0]] = $entry[1];
    }
    ksort($tables, SORT_NATURAL | SORT_FLAG_CASE);
    if ($table !== '') {
        if (!isset($tables[$table])) {
            throw new RuntimeException('The selected table does not exist in this database.');
        }
        $columns = dbe_columns($table);
        $isBaseTable = $tables[$table] === 'BASE TABLE';
        $key = $isBaseTable ? dbe_key($table, $columns) : [];
        $editable = $isBaseTable && (bool) $key;
        if ($sort === '' || !isset($columns[$sort])) {
            $sort = (string) ($key[0] ?? array_key_first($columns));
        }
        $state['sort'] = $sort;
        $orderParts = [dbe_identifier($sort) . ' ' . $direction];
        foreach ($key as $name) {
            if ($name !== $sort) {
                $orderParts[] = dbe_identifier($name) . ' ASC';
            }
        }
        $order = ' ORDER BY ' . implode(', ', $orderParts);
        $where = dbe_filter($columns, $searchColumn, $search);
        if ($isPost) {
            $nonce = dbe_input($dbePost, '_wpnonce');
            if (!dbe_verify_csrf($nonce, 'dbe:' . $table)) {
                throw new RuntimeException('Your form expired. Reload the page and try again.');
            }
            $action = dbe_input($dbePost, 'action');
            if ($action === 'export') {
                dbe_export($table, $columns, dbe_input($dbePost, 'scope') === 'all' ? '' : $where, $order);
            } elseif ($action === 'insert' && $isBaseTable) {
                $values = dbe_form_values($columns, $dbePost, true);
                dbe_execute('INSERT INTO ' . dbe_identifier($table) . ($values ? ' SET ' . dbe_assignments($values, $columns) : ' () VALUES ()'));
                $notice = 'Row created.';
            } elseif (($action === 'update' || $action === 'delete') && $editable) {
                $original = dbe_load_row($table, dbe_input($dbePost, 'row'), $key);
                $row = $original;
                // Compare every original value atomically as well as verifying the signed snapshot.
                $match = dbe_where_values($original);
                if ($action === 'delete') {
                    if (dbe_input($dbePost, 'confirm') !== 'yes') {
                        throw new RuntimeException('Confirm deletion to continue.');
                    }
                    $affected = dbe_execute('DELETE FROM ' . dbe_identifier($table) . ' WHERE ' . $match . ' LIMIT 1');
                    if ($affected !== 1) {
                        throw new RuntimeException('The row changed before deletion. Reopen the table and try again.');
                    }
                    $notice = 'Row deleted.';
                } else {
                    $values = dbe_form_values($columns, $dbePost, false);
                    $changes = [];
                    foreach ($values as $name => $value) {
                        if ($value !== $original[$name]) {
                            $changes[$name] = $value;
                        }
                    }
                    if ($changes) {
                        $affected = dbe_execute('UPDATE ' . dbe_identifier($table) . ' SET ' . dbe_assignments($changes, $columns) . ' WHERE ' . $match . ' LIMIT 1');
                        if ($affected !== 1) {
                            throw new RuntimeException('The row changed before saving, or the database normalized the value without changing it. Reopen the row to check its current values.');
                        }
                    }
                    $notice = $changes ? 'Row updated.' : 'No values changed.';
                }
            } else {
                throw new RuntimeException('This action is not available for the selected table.');
            }
            // POST/Redirect/GET prevents duplicate writes on refresh. The notice is allowlisted below.
            dbe_redirect(dbe_url(array_merge($state, ['saved' => $action])));
        }
        if (in_array($view, ['edit', 'delete'], true)) {
            $row = dbe_load_row($table, $token, $key);
        } elseif ($view === 'insert' && !$isBaseTable) {
            throw new RuntimeException('Database views are read-only in this explorer.');
        }
        $countRows = dbe_query('SELECT COUNT(*) AS total FROM ' . dbe_identifier($table) . $where);
        $total = (int) $countRows[0]['total'];
        $pages = max(1, (int) ceil($total / $pageSize));
        $page = min($page, $pages);
        $state['page'] = $page;
        $rows = dbe_query('SELECT * FROM ' . dbe_identifier($table) . $where . $order . ' LIMIT ' . $pageSize . ' OFFSET ' . (($page - 1) * $pageSize));
    }
} catch (Throwable $exception) {
    $error = $exception->getMessage();
}
$savedNotices = ['insert' => 'Row created.', 'update' => 'Save completed.', 'delete' => 'Row deleted.',
    'admin_created' => 'A new WordPress administrator was created. Sign in to wp-admin with the username or email and password you entered. Existing accounts were not changed.'];
$notice = $error === '' ? ($savedNotices[dbe_input($dbeGet, 'saved')] ?? '') : '';
$databaseName = isset($wpdb->dbname) ? $wpdb->dbname : (defined('DB_NAME') ? DB_NAME : 'Database');
$nonce = $table !== '' ? dbe_csrf('dbe:' . $table) : '';
$formVisible = $table !== '' && $columns && ($view === 'insert' || ($view === 'edit' && $row !== null));
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= dbe_h($table !== '' ? $table . ' · ' : '') ?>Database Explorer</title>
<style>
:root{color-scheme:light;--ink:#172b42;--muted:#607086;--line:#dbe3ec;--brand:#176956;--bg:#f3f6fa}*{box-sizing:border-box}body{margin:0;background:var(--bg);color:var(--ink);font:14px/1.5 system-ui,-apple-system,Segoe UI,sans-serif}a{color:var(--brand);text-decoration:none}a:hover{text-decoration:underline}button,input,select,textarea{font:inherit}button,.button{display:inline-flex;align-items:center;justify-content:center;gap:6px;padding:9px 14px;border:1px solid var(--line);border-radius:7px;background:white;color:var(--ink);cursor:pointer;text-decoration:none;white-space:nowrap}button:hover,.button:hover{background:#edf5f2;text-decoration:none}.primary{background:var(--brand);color:white;border-color:var(--brand)}.primary:hover{background:#105443}.danger{background:#a92e38;color:white;border-color:#a92e38}input,select,textarea{border:1px solid #c6d1de;border-radius:6px;padding:9px;background:white;color:var(--ink);max-width:100%}input:focus,select:focus,textarea:focus{outline:2px solid #67b9a5;outline-offset:1px}header{min-height:76px;padding:16px 28px;background:#fff;border-bottom:1px solid var(--line);display:flex;align-items:center;justify-content:space-between;gap:16px}.brand{font-size:18px;font-weight:750;letter-spacing:-.4px}.eyebrow{text-transform:uppercase;font-size:10px;letter-spacing:1.4px;color:var(--muted);font-weight:700}.layout{display:grid;grid-template-columns:270px minmax(0,1fr);min-height:calc(100vh - 76px)}aside{background:#fff;border-right:1px solid var(--line);padding:24px 16px;min-width:0}aside input{width:100%;margin:14px 0}nav{display:grid;gap:3px;max-height:calc(100vh - 240px);overflow:auto}.table-link{padding:9px 10px;border-radius:6px;color:var(--ink);overflow-wrap:anywhere}.table-link.active{background:#e6f2ee;color:#115f4c;font-weight:650}.table-link small{float:right;color:var(--muted)}main{padding:30px;min-width:0}h1{font-size:27px;letter-spacing:-.7px;margin:4px 0 8px;overflow-wrap:anywhere}h2{font-size:18px;margin:0 0 16px}p{margin:6px 0 16px}.muted{color:var(--muted)}.topline,.toolbar,.pagination,.actions{display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap}.topline{margin-bottom:24px}.actions{justify-content:flex-start}.panel{border:1px solid var(--line);border-radius:10px;background:white;padding:20px;margin-bottom:20px}.metrics{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:16px;margin:24px 0}.metric strong{display:block;font-size:26px;margin:4px 0;overflow-wrap:anywhere}.message{padding:13px 16px;border-radius:7px;margin:0 0 20px;border:1px solid}.error{background:#fff1f1;border-color:#efb9bd;color:#8b2530}.success{background:#eaf7ef;border-color:#a7d9bb;color:#226239}.info{background:#eff6ff;border-color:#c8daef;color:#345477}.toolbar{padding:16px 20px;border-bottom:1px solid var(--line)}.toolbar form{display:flex;gap:8px;flex-wrap:wrap;align-items:center}.toolbar input[type=search]{min-width:190px;flex:1}.data-panel{padding:0;overflow:hidden}.scroll{overflow:auto;max-height:68vh}table{border-collapse:collapse;width:100%;text-align:left;font-size:13px}th{background:#f7f9fc;color:#526279;font-weight:650;white-space:nowrap;position:sticky;top:0;z-index:1}th,td{padding:12px 15px;border-bottom:1px solid #e8edf3;vertical-align:top}tbody tr:hover{background:#fafcfb}td .cell{display:block;max-width:320px;min-width:85px;max-height:100px;overflow:auto;white-space:pre-wrap;overflow-wrap:anywhere;font:12px/1.6 ui-monospace,Consolas,monospace}.row-actions{display:flex;gap:12px;white-space:nowrap}.null{font-style:italic;color:#8794a5}.pagination{padding:15px 20px}.pill{font-size:11px;background:#eaf1f6;padding:3px 8px;border-radius:20px;color:#506175}.empty{padding:60px 24px;text-align:center}.field{display:grid;grid-template-columns:minmax(150px,1fr) 160px minmax(200px,3fr);gap:16px;padding:17px 0;border-bottom:1px solid var(--line)}.field label{font-weight:650;overflow-wrap:anywhere}.field small{display:block;color:var(--muted);font-weight:400}.field textarea{width:100%;min-height:75px;font:13px/1.5 ui-monospace,Consolas,monospace}.field select{align-self:start;width:100%}.form-footer{margin-top:20px;display:flex;gap:10px}.export{display:flex;gap:12px;align-items:center;flex-wrap:wrap}.export p{margin:0;flex:1}.schema td{overflow-wrap:anywhere}.table-cards{display:grid;grid-template-columns:repeat(auto-fill,minmax(230px,1fr));gap:12px}.table-card{display:block;padding:18px;background:white;border:1px solid var(--line);border-radius:8px;overflow-wrap:anywhere}.table-card strong{display:block;margin-bottom:6px}details summary{cursor:pointer;font-weight:650}details[open] summary{margin-bottom:16px}.status{font-size:12px;color:var(--muted)}@media(max-width:900px){.layout{grid-template-columns:210px minmax(0,1fr)}main{padding:20px}.field{grid-template-columns:1fr 140px}.field textarea{grid-column:1/-1}.metrics{grid-template-columns:1fr}}@media(max-width:650px){header{padding:14px 16px}.layout{display:block}aside{border-right:0;border-bottom:1px solid var(--line);padding:14px 16px}nav{max-height:170px;grid-template-columns:repeat(2,minmax(0,1fr))}main{padding:20px 12px}.field{grid-template-columns:1fr}.field textarea{grid-column:auto}.toolbar form{width:100%}.toolbar select{max-width:100%}.status{display:none}}
</style>
<style>
.tool-tabs{display:flex;gap:8px;flex-wrap:wrap;margin:18px 0}.tool-tabs .active{background:#176956;color:white}.account-form{max-width:620px;display:grid;gap:15px}.account-form label{display:grid;gap:6px;font-weight:600}.account-form small{font-weight:400;color:var(--muted)}.terminal-form{display:grid;gap:12px}.terminal-form label{display:grid;gap:6px}.terminal-form textarea{width:100%;min-height:100px;font:14px/1.6 ui-monospace,Consolas,monospace}.terminal-output{margin:16px 0 0;background:#102235;color:#d9e9f7;border-radius:8px;padding:18px;white-space:pre-wrap;overflow-wrap:anywhere;max-height:60vh;overflow:auto;font:13px/1.6 ui-monospace,Consolas,monospace}.terminal-meta{display:flex;gap:14px;flex-wrap:wrap;margin-top:16px;color:var(--muted)}
</style>
</head>
<body>
<header>
    <a class="brand" href="<?= dbe_h(dbe_url()) ?>">▤ Database Explorer</a>
    <div class="actions"><span class="status">Password protected session</span><form method="post" action="<?= dbe_h(dbe_url()) ?>"><input type="hidden" name="action" value="logout"><input type="hidden" name="_wpnonce" value="<?= dbe_h(dbe_csrf('logout')) ?>"><button type="submit">Lock explorer</button></form><?php dbe_delete_file_form(); ?></div>
</header>
<div class="layout">
<aside>
    <div class="eyebrow">Connected database</div>
    <strong><?= dbe_h($databaseName) ?></strong>
    <input type="search" id="table-filter" aria-label="Filter table names" placeholder="Find a table…" autocomplete="off">
    <div class="eyebrow" style="margin-bottom:10px"><?= count($tables) ?> tables &amp; views</div>
    <nav aria-label="Database tables">
        <?php foreach ($tables as $name => $type): ?>
        <a class="table-link<?= $name === $table ? ' active' : '' ?>" data-table="<?= dbe_h($name) ?>" href="<?= dbe_h(dbe_url(['table' => $name])) ?>"><?= dbe_h($name) ?><?php if ($type !== 'BASE TABLE'): ?> <small>view</small><?php endif ?></a>
        <?php endforeach ?>
    </nav>
    <p id="no-tables" class="muted" hidden>No matching tables.</p>
</aside>
<main>
    <div class="tool-tabs" aria-label="Explorer tools"><a class="button<?= $tool === 'database' ? ' active' : '' ?>" href="<?= dbe_h(dbe_url()) ?>">Database</a><a class="button<?= $tool === 'terminal' ? ' active' : '' ?>" href="<?= dbe_h(dbe_url(['tool' => 'terminal'])) ?>">Terminal</a><?php if ($isWordPressConnection): ?><a class="button<?= $tool === 'admin' ? ' active' : '' ?>" href="<?= dbe_h(dbe_url(['tool' => 'admin'])) ?>">Create WordPress admin</a><?php endif ?><a class="button" href="<?= dbe_h(dbe_url(['tool' => 'connection'])) ?>">Connection settings</a></div>
    <?php if ($error !== ''): ?><div class="message error" role="alert"><?= dbe_h($error) ?></div><?php endif ?>
    <?php if ($notice !== ''): ?><div class="message success" role="status"><?= dbe_h($notice) ?></div><?php endif ?>
    <?php if ($tool === 'terminal'): ?>
    <div class="eyebrow">Server tools</div><h1>Terminal</h1>
    <p class="muted">Run one command at a time as the PHP server account. Each run starts in the working directory below; interactive commands and persistent shell sessions are not supported.</p>
    <section class="panel">
        <form method="post" action="<?= dbe_h(dbe_url(['tool' => 'terminal'])) ?>" class="terminal-form">
            <input type="hidden" name="action" value="run_command"><input type="hidden" name="_wpnonce" value="<?= dbe_h(dbe_csrf('dbe:terminal')) ?>">
            <label>Working directory<input type="text" name="directory" value="<?= dbe_h($terminalDirectory) ?>" required></label>
            <label>Command<textarea name="command" spellcheck="false" maxlength="8192" placeholder="pwd" required><?= dbe_h($terminalCommand) ?></textarea></label>
            <div class="actions"><button type="submit" class="primary">Run command</button><span class="muted">Limit: <?= DBE_TERMINAL_SECONDS ?> seconds · <?= (int) (DBE_TERMINAL_BYTES / 1024) ?> KiB output</span></div>
        </form>
        <?php if ($terminalResult !== null): ?>
        <div class="terminal-meta"><span>Exit code: <?= $terminalResult['exit'] >= 0 ? (int) $terminalResult['exit'] : 'unavailable' ?></span><span><?= dbe_h($terminalResult['seconds']) ?> seconds</span><?php if ($terminalResult['timeout']): ?><strong>Time limit reached; command stopped.</strong><?php endif ?><?php if ($terminalResult['truncated']): ?><strong>Output limit reached; output truncated.</strong><?php endif ?></div>
        <pre class="terminal-output" aria-live="polite"><?= dbe_h($terminalResult['output'] !== '' ? $terminalResult['output'] : '(no output)') ?></pre>
        <?php endif ?>
    </section>
    <?php elseif ($tool === 'admin' && !$isWordPressConnection): ?>
    <h1>WordPress administrator creation unavailable</h1><div class="message info">This is a manual database connection. Creating a WordPress administrator requires an automatic connection to a WordPress installation. Custom applications use their own account schemas and login systems.</div>
    <?php elseif ($tool === 'admin'): ?>
    <div class="eyebrow">WordPress account recovery</div><h1>Create a new administrator</h1>
    <p class="muted">Create a separate administrator for this WordPress site. Choose a new username and an email that is not already registered. This form does not reset or replace existing accounts.</p>
    <section class="panel">
        <form method="post" action="<?= dbe_h(dbe_url(['tool' => 'admin'])) ?>" class="account-form" autocomplete="off">
            <input type="hidden" name="action" value="create_admin"><input type="hidden" name="_wpnonce" value="<?= dbe_h(dbe_csrf('dbe:create-admin')) ?>">
            <label>New username<input type="text" name="admin_username" maxlength="60" value="<?= dbe_h(dbe_input($dbePost, 'admin_username')) ?>" autocomplete="off" required></label>
            <label>New account email<input type="email" name="admin_email" maxlength="100" value="<?= dbe_h(dbe_input($dbePost, 'admin_email')) ?>" autocomplete="off" required></label>
            <label>New password<input type="password" name="admin_password" minlength="8" maxlength="4096" autocomplete="new-password" required><small>Use this password to sign in to WordPress. It is separate from the explorer password.</small></label>
            <label>Confirm password<input type="password" name="admin_password_confirm" minlength="8" maxlength="4096" autocomplete="new-password" required></label>
            <p class="muted">Role: WordPress administrator for this site. This does not create a hosting-panel account or grant network super-admin access.</p>
            <div class="actions"><button type="submit" class="primary">Create administrator</button></div>
        </form>
    </section>
    <section class="panel"><h2>Sign in afterward</h2><p>Open your website's <code>wp-admin</code> page and enter the new username or email and the password you chose. Existing passwords are stored as one-way hashes and cannot be decrypted from this file.</p></section>
    <?php elseif ($table === ''): ?>
    <div class="eyebrow"><?= $isWordPressConnection ? 'Your WordPress data' : 'Your database' ?></div>
    <h1>Explore your database</h1>
    <p class="muted">Choose a table to browse its rows, make changes, or download a spreadsheet.</p>
    <div class="metrics">
        <div class="panel metric"><span class="muted">Tables &amp; views</span><strong><?= count($tables) ?></strong>Available in this database</div>
        <div class="panel metric"><span class="muted"><?= $isWordPressConnection ? 'WordPress prefix' : 'Database engine' ?></span><strong><?= $isWordPressConnection ? dbe_h($wpdb->prefix) : 'MySQL / MariaDB' ?></strong>All database tables are included</div>
        <div class="panel metric"><span class="muted">Connection</span><strong style="font-size:22px"><?= $isWordPressConnection ? 'WordPress config' : 'Manual settings' ?></strong><?= $isWordPressConnection ? 'Credentials loaded automatically' : 'Credentials kept in this explorer session' ?></div>
    </div>
    <div class="table-cards">
        <?php foreach ($tables as $name => $type): ?>
        <a class="table-card" data-table="<?= dbe_h($name) ?>" href="<?= dbe_h(dbe_url(['table' => $name])) ?>"><strong><?= dbe_h($name) ?></strong><span class="muted"><?= $type === 'BASE TABLE' ? 'Browse table →' : 'Browse view →' ?></span></a>
        <?php endforeach ?>
    </div>
    <?php elseif ($columns): ?>
    <div class="topline">
        <div><div class="eyebrow"><?= dbe_h($databaseName) ?> / <?= dbe_h($tables[$table]) ?></div><h1><?= dbe_h($table) ?></h1><span class="muted"><?= number_format($total) ?> <?= $search !== '' ? 'matching' : 'total' ?> rows · <?= count($columns) ?> columns</span></div>
        <div class="actions"><a class="button" href="<?= dbe_h(dbe_url($state)) ?>">↻ Refresh</a><?php if ($tables[$table] === 'BASE TABLE'): ?><a class="button primary" href="<?= dbe_h(dbe_url(array_merge($state, ['view' => 'insert']))) ?>">+ Add row</a><?php endif ?></div>
    </div>
    <?php if (!$editable): ?><div class="message info"><?= $tables[$table] === 'BASE TABLE' ? 'This table has no primary key or non-null unique key. You can browse, insert, and export rows; editing and deletion require a unique row key.' : 'This database view is available for browsing and export.' ?></div><?php endif ?>
    <?php if ($view === 'delete' && $row !== null): ?>
    <section class="panel">
        <h2>Delete this row?</h2><p>This permanently deletes one row from <strong><?= dbe_h($table) ?></strong>.</p>
        <div class="scroll"><table><tbody><?php foreach ($row as $name => $value): ?><tr><th><?= dbe_h($name) ?></th><td><span class="cell"><?= $value === null ? '<span class="null">NULL</span>' : dbe_h(dbe_binary($columns[$name]) ? '0x' . bin2hex($value) : $value) ?></span></td></tr><?php endforeach ?></tbody></table></div>
        <form method="post" action="<?= dbe_h(dbe_url(array_merge($state, ['view' => 'delete', 'row' => $token]))) ?>">
            <input type="hidden" name="_wpnonce" value="<?= dbe_h($nonce) ?>"><input type="hidden" name="action" value="delete"><input type="hidden" name="row" value="<?= dbe_h($token) ?>">
            <p style="margin-top:20px"><label><input type="checkbox" name="confirm" value="yes" required> I confirm that this row should be deleted.</label></p>
            <div class="actions"><button class="danger" type="submit">Delete row</button><a class="button" href="<?= dbe_h(dbe_url($state)) ?>">Cancel</a></div>
        </form>
    </section>
    <?php endif ?>
    <?php if ($formVisible && ($view !== 'insert' || $tables[$table] === 'BASE TABLE')): $insert = $view === 'insert'; ?>
    <section class="panel">
        <h2><?= $insert ? 'Add a row' : 'Edit row' ?></h2>
        <p class="muted"><?= $insert ? 'Use database default to omit a field, including auto-increment IDs. Choose Value to enter an empty string or a specific value.' : 'Choose Value to change a field, NULL to clear it, or Keep unchanged to preserve it. Changes are checked against the original row.' ?> Binary fields use hexadecimal digits.</p>
        <form method="post" action="<?= dbe_h(dbe_url(array_merge($state, ['view' => $view, 'row' => $token]))) ?>">
            <input type="hidden" name="_wpnonce" value="<?= dbe_h($nonce) ?>"><input type="hidden" name="action" value="<?= $insert ? 'insert' : 'update' ?>"><input type="hidden" name="row" value="<?= dbe_h($token) ?>">
            <?php foreach (array_values($columns) as $index => $column):
                $name = $column['Field'];
                $value = $row[$name] ?? '';
                if (dbe_binary($column)) { $value = bin2hex((string) $value); }
                $mode = $insert ? 'default' : 'keep';
                if ($isPost && isset($dbePost['mode']) && is_array($dbePost['mode'])) { $mode = dbe_input($dbePost['mode'], (string) $index, $mode); }
                if ($isPost && isset($dbePost['value']) && is_array($dbePost['value'])) { $value = dbe_input($dbePost['value'], (string) $index, (string) $value); }
            ?>
            <div class="field">
                <label for="value-<?= $index ?>"><?= dbe_h($name) ?><small><?= dbe_h($column['Type']) ?><?= $column['Key'] === 'PRI' ? ' · primary key' : '' ?><?= $column['Extra'] !== '' ? ' · ' . dbe_h($column['Extra']) : '' ?></small><small><?= $column['Null'] === 'YES' ? 'Nullable' : 'Required' ?> · Default: <?= $column['Default'] === null ? 'NULL / none' : dbe_h($column['Default']) ?></small></label>
                <?php if (dbe_generated($column)): ?><span class="pill">Generated by database</span><span class="muted"><?= dbe_h($value) ?></span><?php else: ?>
                <select name="mode[<?= $index ?>]" aria-label="<?= dbe_h($name) ?> field mode" data-mode="value-<?= $index ?>">
                    <option value="<?= $insert ? 'default' : 'keep' ?>"<?= in_array($mode, ['default', 'keep'], true) ? ' selected' : '' ?>><?= $insert ? 'Database default' : 'Keep unchanged' ?></option>
                    <option value="value"<?= $mode === 'value' ? ' selected' : '' ?>>Value<?= dbe_binary($column) ? ' (hex)' : '' ?></option>
                    <?php if ($column['Null'] === 'YES'): ?><option value="null"<?= $mode === 'null' ? ' selected' : '' ?>>NULL</option><?php endif ?>
                </select>
                <textarea id="value-<?= $index ?>" name="value[<?= $index ?>]" spellcheck="false" aria-label="<?= dbe_h($name) ?> value"><?= dbe_h($value) ?></textarea>
                <?php endif ?>
            </div>
            <?php endforeach ?>
            <div class="form-footer"><button type="submit" class="primary"><?= $insert ? 'Create row' : 'Save changes' ?></button><a class="button" href="<?= dbe_h(dbe_url($state)) ?>">Cancel</a></div>
        </form>
    </section>
    <?php endif ?>
    <section class="panel data-panel" aria-label="Table data">
        <div class="toolbar">
            <form method="get" action="<?= dbe_h(dbe_url()) ?>">
                <input type="hidden" name="table" value="<?= dbe_h($table) ?>"><input type="hidden" name="sort" value="<?= dbe_h($sort) ?>"><input type="hidden" name="dir" value="<?= dbe_h($direction) ?>">
                <input type="search" name="q" value="<?= dbe_h($search) ?>" placeholder="Search row values…" aria-label="Search row values">
                <select name="column" aria-label="Search column"><option value="">All columns</option><?php foreach ($columns as $name => $column): ?><option value="<?= dbe_h($name) ?>"<?= $name === $searchColumn ? ' selected' : '' ?>><?= dbe_h($name) ?></option><?php endforeach ?></select>
                <select name="size" aria-label="Rows per page"><?php foreach (DBE_PAGE_SIZES as $size): ?><option value="<?= $size ?>"<?= $size === $pageSize ? ' selected' : '' ?>><?= $size ?> rows</option><?php endforeach ?></select>
                <button type="submit">Search</button><?php if ($search !== ''): ?><a href="<?= dbe_h(dbe_url(['table' => $table, 'size' => $pageSize])) ?>">Clear</a><?php endif ?>
            </form>
        </div>
        <div class="scroll">
            <table><thead><tr><?php if ($editable): ?><th>Actions</th><?php endif ?><?php foreach ($columns as $name => $column): ?><th><a href="<?= dbe_h(dbe_url(array_merge($state, ['sort' => $name, 'dir' => $sort === $name && $direction === 'ASC' ? 'DESC' : 'ASC', 'page' => 1]))) ?>" title="<?= dbe_h($column['Type']) ?>"><?= dbe_h($name) ?><?= $sort === $name ? ($direction === 'ASC' ? ' ↑' : ' ↓') : '' ?></a></th><?php endforeach ?></tr></thead><tbody>
            <?php foreach ($rows as $data): ?>
            <tr><?php if ($editable): $rowToken = dbe_row_token($table, $data, $key); ?><td><div class="row-actions"><a href="<?= dbe_h(dbe_url(array_merge($state, ['view' => 'edit', 'row' => $rowToken]))) ?>">Edit</a><a style="color:#a92e38" href="<?= dbe_h(dbe_url(array_merge($state, ['view' => 'delete', 'row' => $rowToken]))) ?>">Delete</a></div></td><?php endif ?>
            <?php foreach ($columns as $name => $column): ?><td><span class="cell"><?php if ($data[$name] === null): ?><span class="null">NULL</span><?php elseif ($data[$name] === ''): ?><span class="null">(empty)</span><?php else: ?><?= dbe_h(dbe_binary($column) ? '0x' . bin2hex($data[$name]) : $data[$name]) ?><?php endif ?></span></td><?php endforeach ?></tr>
            <?php endforeach ?>
            <?php if (!$rows): ?><tr><td colspan="<?= count($columns) + ($editable ? 1 : 0) ?>" class="empty"><strong>No rows found</strong><br><span class="muted"><?= $search !== '' ? 'Try a different search.' : 'This table is empty.' ?></span></td></tr><?php endif ?>
            </tbody></table>
        </div>
        <div class="pagination"><span class="muted"><?= $total ? number_format(($page - 1) * $pageSize + 1) : 0 ?>–<?= number_format(min($page * $pageSize, $total)) ?> of <?= number_format($total) ?> rows</span><div class="actions"><?php if ($page > 1): ?><a class="button" href="<?= dbe_h(dbe_url(array_merge($state, ['page' => $page - 1]))) ?>">← Previous</a><?php endif ?><span>Page <?= number_format($page) ?> / <?= number_format($pages) ?></span><?php if ($page < $pages): ?><a class="button" href="<?= dbe_h(dbe_url(array_merge($state, ['page' => $page + 1]))) ?>">Next →</a><?php endif ?></div></div>
    </section>
    <section class="panel export">
        <p><strong>Export to spreadsheet</strong><br><span class="muted">Download every row in the selected scope as UTF-8 CSV for Excel or Google Sheets.</span></p>
        <form method="post" action="<?= dbe_h(dbe_url($state)) ?>" class="actions"><input type="hidden" name="_wpnonce" value="<?= dbe_h($nonce) ?>"><input type="hidden" name="action" value="export"><select name="scope" aria-label="Export scope"><option value="all">Entire table</option><option value="filtered"<?= $search !== '' ? ' selected' : '' ?>>Current search (all pages)</option></select><button type="submit" class="primary">Download CSV ↓</button></form>
    </section>
    <details class="panel"><summary>Table structure · <?= count($columns) ?> columns</summary><div class="scroll"><table class="schema"><thead><tr><th>Column</th><th>Type</th><th>Nullable</th><th>Key</th><th>Default</th><th>Extra</th></tr></thead><tbody><?php foreach ($columns as $column): ?><tr><td><?= dbe_h($column['Field']) ?></td><td><?= dbe_h($column['Type']) ?></td><td><?= dbe_h($column['Null']) ?></td><td><?= dbe_h($column['Key']) ?></td><td><?= $column['Default'] === null ? '<span class="null">NULL / none</span>' : dbe_h($column['Default']) ?></td><td><?= dbe_h($column['Extra']) ?></td></tr><?php endforeach ?></tbody></table></div></details>
    <p class="muted" style="font-size:12px">Changes write directly to the database. WordPress hooks and cache updates do not run for these edits.</p>
    <?php endif ?>
</main>
</div>
<script>
'use strict';
const filter = document.getElementById('table-filter');
filter.addEventListener('input', () => {
    const query = filter.value.toLowerCase();
    let matches = 0;
    document.querySelectorAll('[data-table]').forEach(link => {
        link.hidden = !link.dataset.table.toLowerCase().includes(query);
        // Explicit display also overrides class-level display rules on cards and links.
        link.style.display = link.hidden ? 'none' : '';
        if (!link.hidden) matches++;
    });
    document.getElementById('no-tables').hidden = matches !== 0;
});
document.querySelectorAll('[data-mode]').forEach(select => {
    const field = document.getElementById(select.dataset.mode);
    const sync = () => { field.disabled = select.value !== 'value'; };
    select.addEventListener('change', sync);
    sync();
});
document.querySelectorAll('form[method="post"]').forEach(form => {
    form.addEventListener('submit', event => {
        if (event.defaultPrevented) return;
        if (form.querySelector('input[name="action"]').value === 'export') return;
        form.querySelectorAll('button[type="submit"]').forEach(button => { button.disabled = true; });
    });
});
</script>
</body>
</html>
