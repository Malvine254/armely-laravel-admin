<?php
declare(strict_types=1);

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Route;

require __DIR__ . '/../vendor/autoload.php';

$app = require_once __DIR__ . '/../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

/**
 * Lets an admin of the *other* Armely app (main site <-> store) use the same
 * login here. Reads that app's database settings from its .env and checks the
 * email/password against its admin accounts. Read-only; any error = denied.
 */
function maintenanceOtherAppAdminOk(string $envPath, string $sql, callable $isAllowed, string $email, string $password): bool
{
    try {
        if ($email === '' || $password === '' || !is_readable($envPath)) {
            return false;
        }
        $env = \Dotenv\Dotenv::parse((string) file_get_contents($envPath));
        if (strtolower((string) ($env['DB_CONNECTION'] ?? 'mysql')) !== 'mysql') {
            return false;
        }
        $dsn = sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4',
            $env['DB_HOST'] ?? '127.0.0.1', $env['DB_PORT'] ?? '3306', $env['DB_DATABASE'] ?? '');
        $pdo = new PDO($dsn, (string) ($env['DB_USERNAME'] ?? ''), (string) ($env['DB_PASSWORD'] ?? ''), [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_TIMEOUT => 5,
        ]);
        $statement = $pdo->prepare($sql);
        $statement->execute([$email]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);

        return is_array($row) && $isAllowed($row) && password_verify($password, (string) ($row['password'] ?? ''));
    } catch (\Throwable $error) {
        \Illuminate\Support\Facades\Log::warning('Maintenance page cross-app admin check failed', ['error' => $error->getMessage()]);
        return false;
    }
}

/**
 * Verifies the reCAPTCHA token with Google. Fails closed on any error.
 */
function maintenanceCaptchaOk(string $response, string $ip): bool
{
    $secret = (string) config('services.recaptcha.secret_key');
    if ($secret === '' || $response === '') {
        return false;
    }
    try {
        $request = \Illuminate\Support\Facades\Http::asForm()->timeout(10);
        $caBundle = (string) (config('services.recaptcha.ca_bundle') ?: env('RECAPTCHA_CA_BUNDLE', ''));
        if ($caBundle !== '' && is_file($caBundle)) {
            $request = $request->withOptions(['verify' => $caBundle]);
        }
        $result = $request->post('https://www.google.com/recaptcha/api/siteverify', [
            'secret' => $secret,
            'response' => $response,
            'remoteip' => $ip,
        ])->json();

        return is_array($result) && ($result['success'] ?? false) === true;
    } catch (\Throwable $error) {
        \Illuminate\Support\Facades\Log::warning('Maintenance page reCAPTCHA check failed', ['error' => $error->getMessage()]);
        return false;
    }
}

function maintenanceCodeHash(string $code, string $challenge): string
{
    return hash_hmac('sha256', $challenge . ':' . $code, (string) config('app.key'));
}

/**
 * Emails a fresh 6-digit code and returns the pending challenge to keep in the session,
 * or ['error' => ...] when the code could not be sent. Only the HMAC of the code is stored.
 */
function maintenanceDeliverCode(string $email, int $adminId, string $siteName): array
{
    $sendKey = 'maint_code_sends:' . sha1($email);
    $sends = (int) \Illuminate\Support\Facades\Cache::get($sendKey, 0);
    if ($sends >= 5) {
        return ['error' => 'Too many codes were requested for this account. Try again later.'];
    }
    $challenge = bin2hex(random_bytes(16));
    $code = (string) random_int(100000, 999999);
    try {
        $text = "Your {$siteName} maintenance sign-in code is {$code}. It expires in 10 minutes.\n\nIf you did not try to sign in, ignore this email and change your admin password.";
        $sent = app(\App\Services\AzureMailService::class)->sendEmail(
            (string) (env('NO_REPLY_EMAIL') ?: env('FROM_EMAIL', env('MAIL_FROM_ADDRESS', ''))),
            $email,
            $siteName . ' maintenance sign-in code',
            '<p>' . e($text) . '</p>'
        );
    } catch (\Throwable $error) {
        \Illuminate\Support\Facades\Log::error('Maintenance sign-in code email failed', ['error' => $error->getMessage()]);
        $sent = false;
    }
    if (!$sent) {
        return ['error' => 'We could not send the sign-in code. Check the mail configuration and try again.'];
    }
    \Illuminate\Support\Facades\Cache::put($sendKey, $sends + 1, now()->addHour());

    return [
        'challenge' => $challenge,
        'admin_id' => $adminId,
        'email' => $email,
        'hash' => maintenanceCodeHash($code, $challenge),
        'expires' => time() + 600,
        'sent_at' => time(),
        'attempts' => 0,
    ];
}

// ---------------------------------------------------------------------------
// Access guard: this page runs migrations, git pulls and cache rebuilds, so it
// must never be reachable anonymously. Sign in with an active admin-panel
// account (same login as /admin) — no terminal or .env change needed. Each sign-in also needs a one-time code emailed to the admin.
// ---------------------------------------------------------------------------
header('X-Robots-Tag: noindex, nofollow');
header('Cache-Control: no-store');
header('X-Frame-Options: DENY');

session_name('armely_maint_site');
session_set_cookie_params([
    'lifetime' => 0,
    'path' => '/',
    'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
    'httponly' => true,
    'samesite' => 'Strict',
]);
session_start(['use_strict_mode' => true]);

$clientIp = (string) ($_SERVER['REMOTE_ADDR'] ?? 'unknown');
$loginError = '';

if (isset($_GET['logout'])) {
    $_SESSION = [];
    session_destroy();
    header('Location: ' . strtok((string) ($_SERVER['REQUEST_URI'] ?? ''), '?'));
    exit;
}

if (isset($_GET['cancel'])) {
    unset($_SESSION['maint_pending']);
    header('Location: ' . strtok((string) ($_SERVER['REQUEST_URI'] ?? ''), '?'));
    exit;
}

// Every form POST (sign-in, code, resend, actions) must echo the session CSRF token.
$isPost = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';
$csrfToken = (string) ($_SESSION['maint_csrf'] ?? '');
if ($isPost && ($csrfToken === '' || !hash_equals($csrfToken, (string) ($_POST['maint_csrf'] ?? '')))) {
    http_response_code(419);
    echo 'Session expired. Reload the page and try again.';
    exit;
}

$ipKey = 'maint_login_attempts:' . sha1($clientIp);
$attempts = (int) \Illuminate\Support\Facades\Cache::get($ipKey, 0);
$lockedOut = $attempts >= 5;
$pending = $_SESSION['maint_pending'] ?? null;
if (!is_array($pending) || (int) ($pending['expires'] ?? 0) <= time()) {
    unset($_SESSION['maint_pending']);
    $pending = null;
}
$loginNotice = '';
$countFailure = true;

if ($isPost && $lockedOut) {
    $loginError = 'Too many failed attempts. Try again in 15 minutes.';
} elseif ($isPost && $pending === null && ($_POST['maint_step'] ?? '') === 'login') {
    // Step 1: reCAPTCHA, then password. A valid password only starts the email-code step.
    $email = strtolower(trim((string) ($_POST['email'] ?? '')));
    $password = (string) ($_POST['password'] ?? '');
    if (!maintenanceCaptchaOk((string) ($_POST['g-recaptcha-response'] ?? ''), $clientIp)) {
        $loginError = 'Complete the reCAPTCHA check and try again.';
    } else {
        $localAdmin = $email !== '' ? \App\Models\Admin::query()->whereRaw('LOWER(email) = ?', [$email])->first() : null;
        $localOk = $localAdmin
            && $localAdmin->isActive()
            && \Illuminate\Support\Facades\Hash::check($password, (string) $localAdmin->password);
        // Store admin accounts can use the same login.
        $ok = $localOk || maintenanceOtherAppAdminOk(dirname(__DIR__) . '/store/.env',
            'SELECT id, password, role, status FROM users WHERE LOWER(email) = ? LIMIT 1',
            fn (array $row): bool => in_array((string) $row['role'], ['admin', 'super_admin'], true) && strtolower((string) ($row['status'] ?? 'active')) === 'active',
            $email, $password);
        if (!$ok) {
            $loginError = 'Invalid credentials or not an admin account.';
        } else {
            $result = maintenanceDeliverCode($email, $localOk ? (int) $localAdmin->id : -1, 'Armely Admin');
            if (isset($result['error'])) {
                $loginError = $result['error'];
            } else {
                $_SESSION['maint_pending'] = $result;
                $loginNotice = 'For your security, a 6-digit code was emailed to you.';
            }
        }
    }
} elseif ($isPost && $pending !== null && ($_POST['maint_step'] ?? '') === 'verify') {
    // Step 2: the emailed code. Only an HMAC of the code is kept in the session.
    $typed = (string) preg_replace('/\D/', '', (string) ($_POST['code'] ?? ''));
    if (strlen($typed) === 6 && hash_equals((string) $pending['hash'], maintenanceCodeHash($typed, (string) $pending['challenge']))) {
        unset($_SESSION['maint_pending']);
        \Illuminate\Support\Facades\Cache::forget($ipKey);
        session_regenerate_id(true);
        $_SESSION['maint_admin_id'] = (int) $pending['admin_id'];
        $_SESSION['maint_csrf'] = bin2hex(random_bytes(32));
        $_SESSION['maint_expires'] = time() + 1800;
        \Illuminate\Support\Facades\Log::warning('Maintenance page sign-in', ['email' => $pending['email'], 'ip' => $clientIp]);
        header('Location: ' . strtok((string) ($_SERVER['REQUEST_URI'] ?? ''), '?'));
        exit;
    }
    $pending['attempts'] = (int) $pending['attempts'] + 1;
    \Illuminate\Support\Facades\Log::warning('Maintenance page wrong sign-in code', ['email' => $pending['email'], 'ip' => $clientIp]);
    if ($pending['attempts'] >= 5) {
        unset($_SESSION['maint_pending']);
        $loginError = 'Too many incorrect codes. Sign in again.';
    } else {
        $_SESSION['maint_pending'] = $pending;
        $loginError = 'The code is incorrect.';
    }
} elseif ($isPost && $pending !== null && ($_POST['maint_step'] ?? '') === 'resend') {
    if (time() - (int) $pending['sent_at'] < 60) {
        $loginError = 'Wait a minute before requesting another code.';
        $countFailure = false;
    } else {
        $result = maintenanceDeliverCode((string) $pending['email'], (int) $pending['admin_id'], 'Armely Admin');
        if (isset($result['error'])) {
            $loginError = $result['error'];
        } else {
            $_SESSION['maint_pending'] = $result;
            $loginNotice = 'A new 6-digit code was emailed to you.';
        }
    }
}

if ($loginError !== '' && $countFailure && !$lockedOut) {
    \Illuminate\Support\Facades\Cache::put($ipKey, $attempts + 1, now()->addMinutes(15));
}

$sessionValid = !empty($_SESSION['maint_admin_id']) && (int) ($_SESSION['maint_expires'] ?? 0) > time();
if ($sessionValid) {
    $_SESSION['maint_expires'] = time() + 1800;
}

if (!$sessionValid) {
    http_response_code(401);
    if ($lockedOut && $loginError === '') {
        $loginError = 'Too many failed attempts. Try again in 15 minutes.';
    }
    $siteKey = (string) config('services.recaptcha.site_key');
    if ($siteKey === '' && $loginError === '') {
        $loginError = 'reCAPTCHA is not configured, so sign-in is disabled.';
    }
    if (($_SESSION['maint_csrf'] ?? '') === '') {
        $_SESSION['maint_csrf'] = bin2hex(random_bytes(32));
    }
    $e = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
    $csrf = $e((string) $_SESSION['maint_csrf']);
    $errorHtml = $loginError !== '' ? '<p class="err">' . $e($loginError) . '</p>' : '';
    $noticeHtml = $loginNotice !== '' ? '<p class="notice">' . $e($loginNotice) . '</p>' : '';

    if ($pending !== null && !$lockedOut) {
        $masked = $e((string) preg_replace('/(^.).*(@.*$)/', '$1***$2', (string) $pending['email']));
        $body = '<h1>Enter your code</h1>'
            . '<p class="hint">We emailed a 6-digit code to ' . $masked . '. It expires in 10 minutes.</p>'
            . $noticeHtml . $errorHtml
            . '<form method="post">'
            . '<input type="hidden" name="maint_csrf" value="' . $csrf . '">'
            . '<input type="hidden" name="maint_step" value="verify">'
            . '<input name="code" inputmode="numeric" autocomplete="one-time-code" pattern="[0-9]{6}" maxlength="6" placeholder="6-digit code" required autofocus>'
            . '<button type="submit">Verify and sign in</button></form>'
            . '<form method="post">'
            . '<input type="hidden" name="maint_csrf" value="' . $csrf . '">'
            . '<input type="hidden" name="maint_step" value="resend">'
            . '<button type="submit" class="secondary">Resend code</button></form>'
            . '<p class="links"><a href="?cancel=1">Use a different account</a></p>';
    } elseif ($lockedOut || $siteKey === '') {
        $body = '<h1>Sign-in unavailable</h1>' . $errorHtml;
    } else {
        $body = '<h1>Site maintenance sign-in</h1>'
            . '<p class="hint">A one-time code is emailed to the admin account on every sign-in.</p>'
            . $errorHtml
            . '<form method="post">'
            . '<input type="hidden" name="maint_csrf" value="' . $csrf . '">'
            . '<input type="hidden" name="maint_step" value="login">'
            . '<input type="email" name="email" placeholder="Admin email" required autocomplete="username">'
            . '<input type="password" name="password" placeholder="Password" required autocomplete="current-password">'
            . '<div class="g-recaptcha" data-sitekey="' . $e($siteKey) . '"></div>'
            . '<button type="submit">Continue</button></form>';
    }

    echo '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex"><title>Site maintenance sign-in</title>'
        . '<script src="https://www.google.com/recaptcha/api.js" async defer></script>'
        . '<style>body{font-family:Segoe UI,Arial,sans-serif;background:#f4f7fb;display:flex;min-height:100vh;align-items:center;justify-content:center;margin:0}'
        . '.card{background:#fff;padding:28px;border-radius:12px;border:1px solid #dbe5f3;width:340px}h1{font-size:19px;margin:0 0 12px;color:#1e3a6e}'
        . 'input{width:100%;box-sizing:border-box;padding:10px;margin:0 0 12px;border:1px solid #cbd5e1;border-radius:8px}'
        . 'button{width:100%;padding:11px;background:#2F5597;color:#fff;border:0;border-radius:8px;font-weight:600;cursor:pointer;margin-bottom:8px}'
        . 'button.secondary{background:#e2e8f0;color:#1e3a6e}form{margin:0}.g-recaptcha{margin-bottom:12px}'
        . '.err{color:#b91c1c;font-size:13px;margin:0 0 12px}.notice{color:#166534;font-size:13px;margin:0 0 12px}'
        . '.hint{color:#475569;font-size:13px;margin:0 0 14px}.links{font-size:13px;text-align:center;margin:12px 0 0}</style></head>'
        . '<body><div class="card">' . $body . '</div></body></html>';
    exit;
}
$maintCsrf = (string) ($_SESSION['maint_csrf'] ?? '');

$actions = [
    'status' => [
        'label' => 'Status',
        'help' => 'Show app, runtime, cache, storage, and frontend build status information.',
        'commands' => [],
    ],
    'clear_all' => [
        'label' => 'Clear All Caches',
        'help' => 'Run all Laravel cache clear commands.',
        'commands' => [
            ['name' => 'optimize:clear', 'params' => []],
            ['name' => 'cache:clear', 'params' => []],
            ['name' => 'config:clear', 'params' => []],
            ['name' => 'route:clear', 'params' => []],
            ['name' => 'view:clear', 'params' => []],
            ['name' => 'event:clear', 'params' => []],
        ],
    ],
    'rebuild_caches' => [
        'label' => 'Rebuild Laravel Caches',
        'help' => 'Warm config, route, view, event caches and optimize.',
        'commands' => [
            ['name' => 'config:cache', 'params' => []],
            ['name' => 'route:cache', 'params' => []],
            ['name' => 'view:cache', 'params' => []],
            ['name' => 'event:cache', 'params' => []],
            ['name' => 'optimize', 'params' => []],
        ],
    ],
    'storage_cleanup' => [
        'label' => 'Storage Cleanup (Free Files)',
        'help' => 'Delete old logs, expired sessions and expired cache entries for the main site and store to stay under the hosting file-count quota.',
        'commands' => [
            ['name' => 'storage:cleanup', 'params' => []],
        ],
    ],
    'storage_link' => [
        'label' => 'Recreate Storage Link',
        'help' => 'Run storage:link for the main website.',
        'commands' => [
            ['name' => 'storage:link', 'params' => []],
        ],
    ],
    'migrate_force' => [
        'label' => 'Run Migrations (Force)',
        'help' => 'Run php artisan migrate --force in production.',
        'commands' => [
            ['name' => 'migrate', 'params' => ['--force' => true]],
        ],
    ],
    'build_frontend' => [
        'label' => 'Build Frontend Assets',
        'help' => 'Run npm run build inside the main website app.',
        'commands' => [],
    ],
    'git_pull_deploy' => [
        'label' => 'Git Pull & Deploy',
        'help' => 'Pull latest code from GitHub (origin main), then clear caches and run migrations.',
        'commands' => [],
    ],
    'test_email' => [
        'label'    => 'Send Test Email',
        'help'     => 'Send a test email via AzureMailService to verify mail is working on this server.',
        'commands' => [],
    ],
    'test_resources_api' => [
        'label' => 'Test Resources API',
        'help' => 'Call the new /api/resources endpoints and show sample JSON request and response data for admin use.',
        'commands' => [],
    ],
    'full_rebuild' => [
        'label' => 'Full Production Rebuild',
        'help' => 'Clear caches, relink storage, run migrations, then rebuild caches.',
        'commands' => [
            ['name' => 'optimize:clear', 'params' => []],
            ['name' => 'cache:clear', 'params' => []],
            ['name' => 'config:clear', 'params' => []],
            ['name' => 'route:clear', 'params' => []],
            ['name' => 'view:clear', 'params' => []],
            ['name' => 'event:clear', 'params' => []],
            ['name' => 'storage:link', 'params' => []],
            ['name' => 'migrate', 'params' => ['--force' => true]],
            ['name' => 'config:cache', 'params' => []],
            ['name' => 'route:cache', 'params' => []],
            ['name' => 'view:cache', 'params' => []],
            ['name' => 'event:cache', 'params' => []],
            ['name' => 'optimize', 'params' => []],
        ],
    ],
];

$selectedAction = isset($_POST['action']) ? (string) $_POST['action'] : 'status';
if (!array_key_exists($selectedAction, $actions)) {
    $selectedAction = 'status';
}

$results = [];

function runArtisanCommand(string $command, array $params = []): array
{
    $label = $command . (empty($params) ? '' : ' ' . json_encode($params));

    try {
        Artisan::call($command, $params);

        return [
            'command' => $label,
            'status'  => 'OK',
            'output'  => trim(Artisan::output()),
        ];
    } catch (Throwable $e) {
        $message = $e->getMessage();

        // storage:link complains if the symlink already exists — that is fine.
        if ($command === 'storage:link' && stripos($message, 'already exists') !== false) {
            return ['command' => $label, 'status' => 'OK', 'output' => $message];
        }

        // Migrations fail with "table already exists" when a table was created
        // outside of artisan. Treat as a warning, not a hard error.
        if ($command === 'migrate' && stripos($message, 'already exists') !== false) {
            return [
                'command' => $label,
                'status'  => 'WARNING',
                'output'  => 'One or more tables already existed and were skipped. ' . $message,
            ];
        }

        return ['command' => $label, 'status' => 'ERROR', 'output' => $message];
    }
}

function isWindowsHost(): bool
{
    return DIRECTORY_SEPARATOR === '\\';
}

function findAvailableBinary(array $candidates): ?string
{
    $pathDirs = array_filter(array_map('trim', explode(PATH_SEPARATOR, (string) getenv('PATH'))));

    foreach ($candidates as $candidate) {
        if ($candidate === '') {
            continue;
        }

        if (strpbrk($candidate, '\\/') !== false && is_file($candidate)) {
            return $candidate;
        }

        foreach ($pathDirs as $dir) {
            $fullPath = rtrim($dir, '\\/') . DIRECTORY_SEPARATOR . $candidate;
            if (is_file($fullPath)) {
                return $fullPath;
            }
        }
    }

    return null;
}

function runProcessCommand(string $command, string $workingDirectory): array
{
    if (!function_exists('proc_open')) {
        return [
            'ok' => false,
            'exit_code' => null,
            'stdout' => '',
            'stderr' => 'proc_open is disabled on this PHP host.',
        ];
    }

    $descriptors = [
        0 => ['pipe', 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ];

    $process = @proc_open($command, $descriptors, $pipes, $workingDirectory);
    if (!is_resource($process)) {
        return [
            'ok' => false,
            'exit_code' => null,
            'stdout' => '',
            'stderr' => 'Failed to start process: ' . $command,
        ];
    }

    fwrite($pipes[0], '');
    fclose($pipes[0]);

    $stdout = stream_get_contents($pipes[1]);
    fclose($pipes[1]);

    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[2]);

    $exitCode = proc_close($process);

    return [
        'ok' => $exitCode === 0,
        'exit_code' => $exitCode,
        'stdout' => trim((string) $stdout),
        'stderr' => trim((string) $stderr),
    ];
}

function getFrontendToolingStatus(): array
{
    $nodeCandidates = isWindowsHost() ? ['node.exe', 'node'] : ['node'];
    $npmCandidates = isWindowsHost() ? ['npm.cmd', 'npm.exe', 'npm'] : ['npm'];

    return [
        'node_binary' => findAvailableBinary($nodeCandidates),
        'npm_binary' => findAvailableBinary($npmCandidates),
        'node_modules_found' => is_dir(__DIR__ . '/../node_modules'),
    ];
}

function getFrontendBuildStatus(): array
{
    $manifestPath = __DIR__ . '/build/manifest.json';
    $tooling = getFrontendToolingStatus();

    if (!file_exists($manifestPath)) {
        return [
            'manifest_found' => false,
            'message' => 'public/build/manifest.json not found',
            ...$tooling,
        ];
    }

    $raw = @file_get_contents($manifestPath);
    if ($raw === false) {
        return [
            'manifest_found' => true,
            'message' => 'manifest.json exists but could not be read',
            ...$tooling,
        ];
    }

    $manifest = json_decode($raw, true);
    if (!is_array($manifest)) {
        return [
            'manifest_found' => true,
            'message' => 'manifest.json is invalid JSON',
            ...$tooling,
        ];
    }

    $entry = $manifest['resources/js/app.js'] ?? null;
    $assetFile = is_array($entry) ? ($entry['file'] ?? null) : null;
    $assetPath = is_string($assetFile) ? (__DIR__ . '/build/' . $assetFile) : null;

    return [
        'manifest_found' => true,
        'manifest_mtime' => date('Y-m-d H:i:s', (int) @filemtime($manifestPath)),
        'app_asset' => $assetFile,
        'asset_exists' => $assetPath ? file_exists($assetPath) : false,
        'asset_mtime' => ($assetPath && file_exists($assetPath)) ? date('Y-m-d H:i:s', (int) @filemtime($assetPath)) : null,
        ...$tooling,
    ];
}

function buildFrontendAssets(): array
{
    $appRoot = realpath(__DIR__ . '/..');
    if (!is_string($appRoot) || $appRoot === '') {
        return [
            'command' => 'npm run build',
            'status' => 'ERROR',
            'output' => 'Unable to resolve the main application root.',
        ];
    }

    $tooling = getFrontendToolingStatus();
    $npmBinary = $tooling['npm_binary'] ?? null;

    if (!is_string($npmBinary) || $npmBinary === '') {
        return [
            'command' => 'npm run build',
            'status' => 'ERROR',
            'output' => 'npm is not available on this host. Build locally and upload public/build, or install Node.js and npm on the server.',
        ];
    }

    if (empty($tooling['node_modules_found'])) {
        return [
            'command' => 'npm run build',
            'status' => 'ERROR',
            'output' => 'node_modules is missing in the main app root. Install dependencies first, or build locally and upload public/build.',
        ];
    }

    $versionResult = runProcessCommand('"' . $npmBinary . '" --version', $appRoot);
    if (!$versionResult['ok']) {
        return [
            'command' => 'npm --version',
            'status' => 'ERROR',
            'output' => trim(($versionResult['stderr'] ?? '') . "\n" . ($versionResult['stdout'] ?? '')),
        ];
    }

    $buildResult = runProcessCommand('"' . $npmBinary . '" run build', $appRoot);

    return [
        'command' => 'npm run build',
        'status' => $buildResult['ok'] ? 'OK' : 'ERROR',
        'output' => trim(implode("\n\n", array_filter([
            'NPM_VERSION=' . trim((string) ($versionResult['stdout'] ?? '')),
            $buildResult['stdout'] ?? '',
            $buildResult['stderr'] ?? '',
        ]))) ?: 'No output returned.',
    ];
}

function getStorageStatus(): array
{
    $storageLink = __DIR__ . '/storage';

    return [
        'storage_link_exists' => file_exists($storageLink),
        'storage_link_is_link' => is_link($storageLink),
        'storage_app_public_exists' => is_dir(__DIR__ . '/../storage/app/public'),
        'bootstrap_cache_writable' => is_writable(__DIR__ . '/../bootstrap/cache'),
        'storage_writable' => is_writable(__DIR__ . '/../storage'),
    ];
}

function runInternalJsonRequest(string $path, string $method = 'GET', array $payload = []): array
{
    $server = [
        'HTTP_ACCEPT' => 'application/json',
        'CONTENT_TYPE' => 'application/json',
    ];

    $request = \Illuminate\Http\Request::create(
        $path,
        strtoupper($method),
        [],
        [],
        [],
        $server,
        empty($payload) ? null : json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)
    );

    $response = app()->handle($request);
    $content = (string) $response->getContent();
    $decoded = json_decode($content, true);

    return [
        'status_code' => $response->getStatusCode(),
        'content' => $content,
        'json' => is_array($decoded) ? $decoded : null,
    ];
}

function buildResourcesApiSamplePayload(): array
{
    return [
        'name' => 'Admin API Test',
        'email' => 'admin.api.test@example.com',
        'organization' => 'Armely Admin',
        'job_title' => 'Platform Administrator',
        'message' => 'Sample JSON payload from fix_storage admin test.',
    ];
}

function runResourcesApiTest(string $slug): array
{
    $baseUrl = rtrim((string) config('app.url'), '/');
    $slug = trim($slug) !== '' ? trim($slug) : 'modern-data-platform-brief';
    $samplePayload = buildResourcesApiSamplePayload();
    $routeCachePath = realpath(__DIR__ . '/../bootstrap/cache/routes-v7.php') ?: (__DIR__ . '/../bootstrap/cache/routes-v7.php');
    $routeNames = [
        'api.resources.index',
        'api.resources.show',
        'api.resources.access-links',
    ];
    $routeFlags = [];
    foreach ($routeNames as $routeName) {
        $routeFlags[] = $routeName . '=' . (Route::has($routeName) ? 'true' : 'false');
    }

    $listResponse = runInternalJsonRequest('/api/resources', 'GET');
    $detailResponse = runInternalJsonRequest('/api/resources/' . rawurlencode($slug), 'GET');
    $accessResponse = runInternalJsonRequest('/api/resources/' . rawurlencode($slug) . '/access-links', 'POST', $samplePayload);

    $allRoutesPresent = Route::has('api.resources.index') && Route::has('api.resources.show') && Route::has('api.resources.access-links');
    $diagnosticMessage = $allRoutesPresent
        ? 'Resource API routes are registered in this app instance.'
        : 'Resource API routes are NOT registered in this app instance. Deploy bootstrap/app.php and routes/api.php, then run route:clear and route:cache or Full Production Rebuild.';

    return [
        'command' => 'resources_api_test',
        'status' => ($listResponse['status_code'] === 200 && $detailResponse['status_code'] === 200 && $accessResponse['status_code'] === 200) ? 'OK' : 'ERROR',
        'output' => implode("\n\n", [
            'BASE_URL=' . $baseUrl,
            'APP_ENV=' . (string) config('app.env'),
            'ROUTE_CACHE_FILE=' . $routeCachePath,
            'ROUTE_CACHE_EXISTS=' . (file_exists($routeCachePath) ? 'true' : 'false'),
            'ROUTE_REGISTRATION=' . implode(', ', $routeFlags),
            'ROUTE_DIAGNOSTIC=' . $diagnosticMessage,
            'LIST_ENDPOINT=' . $baseUrl . '/api/resources',
            'DETAIL_ENDPOINT=' . $baseUrl . '/api/resources/' . $slug,
            'ACCESS_LINKS_ENDPOINT=' . $baseUrl . '/api/resources/' . $slug . '/access-links',
            'SAMPLE_REQUEST_JSON=' . json_encode($samplePayload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES),
            'LIST_STATUS=' . $listResponse['status_code'],
            'LIST_RESPONSE_JSON=' . json_encode($listResponse['json'] ?? ['raw' => $listResponse['content']], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES),
            'DETAIL_STATUS=' . $detailResponse['status_code'],
            'DETAIL_RESPONSE_JSON=' . json_encode($detailResponse['json'] ?? ['raw' => $detailResponse['content']], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES),
            'ACCESS_LINKS_STATUS=' . $accessResponse['status_code'],
            'ACCESS_LINKS_RESPONSE_JSON=' . json_encode($accessResponse['json'] ?? ['raw' => $accessResponse['content']], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES),
        ]),
    ];
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if ($selectedAction === 'status') {
        $build = getFrontendBuildStatus();
        $storage = getStorageStatus();

        $results[] = [
            'command' => 'status',
            'status' => 'OK',
            'output' => implode("\n", [
                'APP_NAME=' . (string) config('app.name'),
                'APP_ENV=' . (string) config('app.env'),
                'APP_DEBUG=' . (config('app.debug') ? 'true' : 'false'),
                'APP_URL=' . (string) config('app.url'),
                'PHP_VERSION=' . PHP_VERSION,
                'LARAVEL_VERSION=' . app()->version(),
                'BOOTSTRAP_CACHE_WRITABLE=' . ($storage['bootstrap_cache_writable'] ? 'true' : 'false'),
                'STORAGE_WRITABLE=' . ($storage['storage_writable'] ? 'true' : 'false'),
                'PUBLIC_STORAGE_EXISTS=' . ($storage['storage_link_exists'] ? 'true' : 'false'),
                'PUBLIC_STORAGE_IS_LINK=' . ($storage['storage_link_is_link'] ? 'true' : 'false'),
                'STORAGE_APP_PUBLIC_EXISTS=' . ($storage['storage_app_public_exists'] ? 'true' : 'false'),
                'FRONTEND_MANIFEST_FOUND=' . (($build['manifest_found'] ?? false) ? 'true' : 'false'),
                'NODE_BINARY=' . (!empty($build['node_binary']) ? (string) $build['node_binary'] : 'NOT_FOUND'),
                'NPM_BINARY=' . (!empty($build['npm_binary']) ? (string) $build['npm_binary'] : 'NOT_FOUND'),
                'NODE_MODULES_FOUND=' . (($build['node_modules_found'] ?? false) ? 'true' : 'false'),
                'FRONTEND_STATUS=' . (!empty($build['message']) ? (string) $build['message'] : 'OK'),
                'FRONTEND_MANIFEST_MTIME=' . (!empty($build['manifest_mtime']) ? (string) $build['manifest_mtime'] : 'N/A'),
                'FRONTEND_APP_ASSET=' . (!empty($build['app_asset']) ? (string) $build['app_asset'] : 'N/A'),
                'FRONTEND_APP_ASSET_EXISTS=' . (($build['asset_exists'] ?? false) ? 'true' : 'false'),
                'FRONTEND_APP_ASSET_MTIME=' . (!empty($build['asset_mtime']) ? (string) $build['asset_mtime'] : 'N/A'),
            ]),
        ];
    } elseif ($selectedAction === 'git_pull_deploy') {
        $repoRoot = realpath(__DIR__ . '/..');
        if (!is_string($repoRoot) || $repoRoot === '') {
            $results[] = ['command' => 'git pull', 'status' => 'ERROR', 'output' => 'Cannot resolve repo root path.'];
        } else {
            $gitBinary = findAvailableBinary(['git']) ?? 'git';
            $pullResult = runProcessCommand('"' . $gitBinary . '" pull origin main', $repoRoot);
            $results[] = [
                'command' => 'git pull origin main (in ' . $repoRoot . ')',
                'status' => $pullResult['ok'] ? 'OK' : 'ERROR',
                'output' => trim(($pullResult['stdout'] ?: '') . "\n" . ($pullResult['stderr'] ?: '')),
            ];

            if ($pullResult['ok']) {
                foreach ([
                    ['optimize:clear', []],
                    ['cache:clear', []],
                    ['config:clear', []],
                    ['route:clear', []],
                    ['view:clear', []],
                    ['migrate', ['--force' => true]],
                    ['config:cache', []],
                    ['route:cache', []],
                    ['optimize', []],
                ] as [$cmd, $params]) {
                    $results[] = runArtisanCommand($cmd, $params);
                }
            }
        }
    } elseif ($selectedAction === 'test_email') {
        $to      = isset($_POST['test_email_to']) ? trim((string) $_POST['test_email_to']) : '';
        $fromEnv = \App\Services\AzureMailService::outboundFromEmail();

        if ($to === '' || !filter_var($to, FILTER_VALIDATE_EMAIL)) {
            $results[] = ['command' => 'test_email', 'status' => 'ERROR', 'output' => 'Please enter a valid recipient email address in the field below.'];
        } else {
            try {
                $mailer  = app(\App\Services\AzureMailService::class);
                $subject = 'Armely Mail Test — ' . date('Y-m-d H:i:s');
                $body    = '<p style="font-family:Arial,sans-serif;">This is a test email sent from <strong>fix_storage.php</strong> on <strong>' . htmlspecialchars((string) config('app.url')) . '</strong> at ' . date('Y-m-d H:i:s') . '.</p>';
                $sent    = $mailer->sendEmail($fromEnv, $to, $subject, $body);

                $results[] = [
                    'command' => 'test_email → ' . $to,
                    'status'  => $sent ? 'OK' : 'ERROR',
                    'output'  => $sent
                        ? 'Email accepted by Microsoft Graph. Check inbox/spam at ' . $to . '. FROM=' . $fromEnv
                        : 'sendEmail() returned false. Check Laravel logs (storage/logs/laravel.log) for details. FROM=' . $fromEnv,
                ];
            } catch (\Throwable $e) {
                $results[] = ['command' => 'test_email', 'status' => 'ERROR', 'output' => $e->getMessage()];
            }
        }
    } elseif ($selectedAction === 'test_resources_api') {
        $slug = isset($_POST['resource_api_slug']) ? trim((string) $_POST['resource_api_slug']) : 'modern-data-platform-brief';
        $results[] = runResourcesApiTest($slug);
    } elseif ($selectedAction === 'build_frontend') {
        $results[] = buildFrontendAssets();

        $build = getFrontendBuildStatus();
        $results[] = [
            'command' => 'frontend_status_after_build',
            'status' => 'OK',
            'output' => implode("\n", [
                'FRONTEND_MANIFEST_FOUND=' . (($build['manifest_found'] ?? false) ? 'true' : 'false'),
                'FRONTEND_MANIFEST_MTIME=' . (!empty($build['manifest_mtime']) ? (string) $build['manifest_mtime'] : 'N/A'),
                'FRONTEND_APP_ASSET=' . (!empty($build['app_asset']) ? (string) $build['app_asset'] : 'N/A'),
                'FRONTEND_APP_ASSET_EXISTS=' . (($build['asset_exists'] ?? false) ? 'true' : 'false'),
                'FRONTEND_APP_ASSET_MTIME=' . (!empty($build['asset_mtime']) ? (string) $build['asset_mtime'] : 'N/A'),
            ]),
        ];
    } else {
        foreach ((array) ($actions[$selectedAction]['commands'] ?? []) as $commandDef) {
            $commandName = (string) ($commandDef['name'] ?? '');
            $commandParams = (array) ($commandDef['params'] ?? []);
            if ($commandName !== '') {
                $results[] = runArtisanCommand($commandName, $commandParams);
            }
        }
    }
}

?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Armely Main Website Rebuild Tool</title>
  <style>
    body { font-family: Arial, sans-serif; background: #f5f7fb; color: #1e293b; margin: 0; }
    .wrap { max-width: 980px; margin: 32px auto; padding: 0 16px; }
    .card { background: #fff; border: 1px solid #dbe2ea; border-radius: 12px; padding: 20px; margin-bottom: 16px; }
    h1 { margin: 0 0 12px; font-size: 22px; }
    p { margin: 0 0 12px; }
    .actions { display: grid; gap: 10px; }
    .action { border: 1px solid #dbe2ea; border-radius: 10px; padding: 12px; display: flex; gap: 10px; align-items: flex-start; }
    .action input { margin-top: 4px; }
    .action strong { display: block; margin-bottom: 4px; }
    .btn { background: #2f5597; color: #fff; border: 0; border-radius: 8px; padding: 10px 14px; cursor: pointer; font-weight: 600; }
    .btn:hover { background: #254780; }
    table { width: 100%; border-collapse: collapse; margin-top: 10px; }
    th, td { text-align: left; border-bottom: 1px solid #e7edf4; padding: 10px; vertical-align: top; font-size: 14px; }
    .ok  { color: #0f766e; font-weight: 700; }
    .err { color: #b91c1c; font-weight: 700; }
    .warn { color: #b45309; font-weight: 700; }
    pre { white-space: pre-wrap; word-break: break-word; margin: 0; }
    .notice { background: #eff6ff; border: 1px solid #bfdbfe; color: #1e3a8a; border-radius: 10px; padding: 10px 12px; }
  </style>
</head>
<body>
  <div class="wrap">
    <div class="card">
      <h1>Armely Main Website Rebuild Tool</h1>
      <p>This page runs production maintenance commands for the main website.</p>
      <p class="notice">Frontend build works only if this server has Node.js, npm, and installed node_modules for the main app. If not, build locally and upload public/build.</p>

      <form method="post">
        <input type="hidden" name="maint_csrf" value="<?= htmlspecialchars($maintCsrf, ENT_QUOTES, 'UTF-8') ?>">
        <div class="actions">
          <?php foreach ($actions as $key => $action): ?>
            <label class="action">
              <input type="radio" name="action" value="<?= htmlspecialchars($key, ENT_QUOTES, 'UTF-8') ?>" <?= $selectedAction === $key ? 'checked' : '' ?>>
              <span>
                <strong><?= htmlspecialchars((string) $action['label'], ENT_QUOTES, 'UTF-8') ?></strong>
                <?= htmlspecialchars((string) $action['help'], ENT_QUOTES, 'UTF-8') ?>
              </span>
            </label>
          <?php endforeach; ?>
        </div>
        <div id="test-email-field" style="display:none;margin-top:10px;">
          <label style="font-size:14px;font-weight:600;">Recipient email for test:&nbsp;
            <input type="email" name="test_email_to" placeholder="you@example.com"
              style="padding:7px 10px;border:1px solid #d1d5db;border-radius:7px;font-size:14px;width:260px;">
          </label>
        </div>
                <div id="resources-api-field" style="display:none;margin-top:10px;">
                    <label style="font-size:14px;font-weight:600;">Resource slug to test:&nbsp;
                        <input type="text" name="resource_api_slug" placeholder="modern-data-platform-brief"
                            value="<?= htmlspecialchars((string) ($_POST['resource_api_slug'] ?? 'modern-data-platform-brief'), ENT_QUOTES, 'UTF-8') ?>"
                            style="padding:7px 10px;border:1px solid #d1d5db;border-radius:7px;font-size:14px;width:320px;">
                    </label>
                    <p style="margin:8px 0 0;font-size:13px;color:#475569;">This will test <code>/api/resources</code>, <code>/api/resources/{slug}</code>, and <code>/api/resources/{slug}/access-links</code> and print sample JSON for admin reference.</p>
                </div>
        <p style="margin-top:12px;"><button class="btn" type="submit">Run Selected Action</button></p>
      </form>
      <script>
                function syncActionFields(value) {
                    document.getElementById('test-email-field').style.display = value === 'test_email' ? 'block' : 'none';
                    document.getElementById('resources-api-field').style.display = value === 'test_resources_api' ? 'block' : 'none';
                }
        document.querySelectorAll('input[name="action"]').forEach(function(r){
          r.addEventListener('change', function(){
                        syncActionFields(this.value);
          });
        });
        // Show on page load if pre-selected
        (function(){
          var sel = document.querySelector('input[name="action"]:checked');
                    if (sel) syncActionFields(sel.value);
        })();
      </script>
    </div>

    <?php if (!empty($results)): ?>
      <div class="card">
        <h1>Results</h1>
        <table>
          <thead>
            <tr>
              <th>Command</th>
              <th>Status</th>
              <th>Output</th>
            </tr>
          </thead>
          <tbody>
            <?php foreach ($results as $row): ?>
              <tr>
                <td><pre><?= htmlspecialchars((string) ($row['command'] ?? ''), ENT_QUOTES, 'UTF-8') ?></pre></td>
                <td class="<?= match($row['status'] ?? '') { 'OK' => 'ok', 'WARNING' => 'warn', default => 'err' } ?>"><?= htmlspecialchars((string) ($row['status'] ?? ''), ENT_QUOTES, 'UTF-8') ?></td>
                <td><pre><?= htmlspecialchars((string) ($row['output'] ?? ''), ENT_QUOTES, 'UTF-8') ?></pre></td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    <?php endif; ?>
  </div>
</body>
</html>
