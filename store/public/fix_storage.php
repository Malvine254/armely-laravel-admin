<?php
declare(strict_types=1);

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;

http_response_code(410);
header('Cache-Control: no-store');
exit('Web maintenance is disabled. Use the approved administrative deployment process.');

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

// ---------------------------------------------------------------------------
// Access guard: this page runs migrations, git pulls and cache rebuilds, so it
// must never be reachable anonymously. Sign in with a store admin account
// (admin or super_admin) — no terminal or .env change needed. A long
// MAINTENANCE_TOOL_TOKEN in .env (?token=...) also works as a fallback.
// ---------------------------------------------------------------------------
header('X-Robots-Tag: noindex, nofollow');
header('Cache-Control: no-store');
header('X-Frame-Options: DENY');

session_name('armely_maint_store');
session_set_cookie_params([
    'lifetime' => 0,
    'path' => '/',
    'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
    'httponly' => true,
    'samesite' => 'Strict',
]);
session_start();

$maintenanceToken = (string) (config('app.maintenance_token') ?: getenv('MAINTENANCE_TOOL_TOKEN') ?: '');
$suppliedToken = (string) ($_POST['maintenance_token'] ?? $_GET['token'] ?? '');
$tokenValid = strlen($maintenanceToken) >= 32 && $suppliedToken !== '' && hash_equals($maintenanceToken, $suppliedToken);
$clientIp = (string) ($_SERVER['REMOTE_ADDR'] ?? 'unknown');
$loginError = '';

if (isset($_GET['logout'])) {
    $_SESSION = [];
    session_destroy();
    header('Location: ' . strtok((string) ($_SERVER['REQUEST_URI'] ?? ''), '?'));
    exit;
}

if (($_POST['maint_login'] ?? '') === '1') {
    $attemptKey = 'maint_login_attempts:' . sha1($clientIp);
    $attempts = (int) \Illuminate\Support\Facades\Cache::get($attemptKey, 0);
    if ($attempts >= 5) {
        $loginError = 'Too many failed sign-in attempts. Try again in 15 minutes.';
    } else {
        $email = strtolower(trim((string) ($_POST['email'] ?? '')));
        $admin = $email !== '' ? \App\Models\User::query()->whereRaw('LOWER(email) = ?', [$email])->first() : null;
        $ok = $admin
            && in_array((string) $admin->role, ['admin', 'super_admin'], true)
            && strtolower((string) ($admin->status ?? 'active')) === 'active'
            && \Illuminate\Support\Facades\Hash::check((string) ($_POST['password'] ?? ''), (string) $admin->password);
        // Main-site /admin accounts can use the same login.
        $ok = $ok || maintenanceOtherAppAdminOk(dirname(__DIR__, 2) . '/.env',
            'SELECT id, password, status FROM admin WHERE LOWER(email) = ? LIMIT 1',
            fn (array $row): bool => strtolower((string) ($row['status'] ?? '')) === 'active',
            $email, (string) ($_POST['password'] ?? ''));
        if ($ok) {
            \Illuminate\Support\Facades\Cache::forget($attemptKey);
            session_regenerate_id(true);
            $_SESSION['maint_admin_id'] = $admin ? (int) $admin->id : -1;
            $_SESSION['maint_csrf'] = bin2hex(random_bytes(32));
            $_SESSION['maint_expires'] = time() + 3600;
            \Illuminate\Support\Facades\Log::warning('Maintenance page sign-in', ['email' => $email, 'ip' => $clientIp]);
            header('Location: ' . strtok((string) ($_SERVER['REQUEST_URI'] ?? ''), '?'));
            exit;
        }
        \Illuminate\Support\Facades\Cache::put($attemptKey, $attempts + 1, now()->addMinutes(15));
        $loginError = 'Invalid credentials or not an admin account.';
    }
}

$sessionValid = !empty($_SESSION['maint_admin_id']) && (int) ($_SESSION['maint_expires'] ?? 0) > time();
if ($sessionValid) {
    $_SESSION['maint_expires'] = time() + 3600;
}

if (!$tokenValid && !$sessionValid) {
    http_response_code(401);
    $safeError = htmlspecialchars($loginError, ENT_QUOTES, 'UTF-8');
    echo '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex"><title>Maintenance sign-in</title>'
        . '<style>body{font-family:Segoe UI,Arial,sans-serif;background:#f4f7fb;display:flex;min-height:100vh;align-items:center;justify-content:center;margin:0}'
        . 'form{background:#fff;padding:28px;border-radius:12px;border:1px solid #dbe5f3;width:320px}h1{font-size:19px;margin:0 0 16px;color:#1e3a6e}'
        . 'input{width:100%;box-sizing:border-box;padding:10px;margin:0 0 12px;border:1px solid #cbd5e1;border-radius:8px}button{width:100%;padding:11px;background:#2F5597;color:#fff;border:0;border-radius:8px;font-weight:600;cursor:pointer}'
        . '.err{color:#b91c1c;font-size:13px;margin:0 0 12px}</style></head><body>'
        . '<form method="post"><h1>Store maintenance sign-in</h1>'
        . ($safeError !== '' ? '<p class="err">' . $safeError . '</p>' : '')
        . '<input type="hidden" name="maint_login" value="1">'
        . '<input type="email" name="email" placeholder="Admin email" required autocomplete="username">'
        . '<input type="password" name="password" placeholder="Password" required autocomplete="current-password">'
        . '<button type="submit">Sign in</button></form></body></html>';
    exit;
}

// Signed-in sessions must echo the per-session CSRF token on every action.
if ($sessionValid && !$tokenValid && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST'
    && !hash_equals((string) ($_SESSION['maint_csrf'] ?? ''), (string) ($_POST['maint_csrf'] ?? ''))) {
    http_response_code(419);
    echo 'Session expired. Reload the page and try again.';
    exit;
}
$maintCsrf = (string) ($_SESSION['maint_csrf'] ?? '');

$actions = [
    'status' => [
        'label' => 'Status',
        'help' => 'Show app, runtime, and frontend build status information.',
        'commands' => [],
    ],
    'git_pull_deploy' => [
        'label' => 'Git Pull & Deploy',
        'help' => 'Pull latest code from GitHub (origin main), then clear all caches and run migrations.',
        'commands' => [],
    ],
    'clear_all' => [
        'label' => 'Clear All Caches',
        'help' => 'Run all cache clear commands before rebuild.',
        'commands' => [
            ['name' => 'optimize:clear', 'params' => []],
            ['name' => 'cache:clear', 'params' => []],
            ['name' => 'config:clear', 'params' => []],
            ['name' => 'route:clear', 'params' => []],
            ['name' => 'view:clear', 'params' => []],
            ['name' => 'event:clear', 'params' => []],
        ],
    ],
    'product_images_report' => [
        'label' => 'Product Images File Report',
        'help' => 'Count files in public/images/products and how many are orphaned image-proxy cache files (no changes made).',
        'commands' => [
            ['name' => 'products:prune-images', 'params' => []],
        ],
    ],
    'product_images_prune' => [
        'label' => 'Prune Orphaned Proxy Images (Free Files)',
        'help' => 'Delete md5-named image-proxy cache files that no product references. Product-named images are kept.',
        'commands' => [
            ['name' => 'products:prune-images', 'params' => ['--delete' => true]],
        ],
    ],
    'hide_imageless_products' => [
        'label' => 'Hide Products Without Photos (recommended)',
        'help' => 'Storefront shows only products with a usable photo: listings, counts, menu and search. Removes the Has/No Images filter. Clears the cache so it applies immediately.',
        'commands' => [],
    ],
    'show_imageless_products' => [
        'label' => 'Show Products Without Photos',
        'help' => 'Also list products that have no photo (shown with a placeholder) and bring back the Has/No Images filter. Clears the cache.',
        'commands' => [],
    ],
    'lifecycle_doctor' => [
        'label' => 'Marketing Email Health Check',
        'help' => 'Read-only: is mail configured, are reminder and price-drop runs happening, how many were sent or failed, and how many customers are opted out.',
        'commands' => [
            ['name' => 'lifecycle:doctor', 'params' => []],
        ],
    ],
    'lifecycle_test' => [
        'label' => 'Send Test Marketing Emails',
        'help' => 'Sends one sample of each reminder (viewed digest, saved item, price drop, cart, search) to the store account email entered below. Nothing is recorded against that customer.',
        'commands' => [],
    ],
    'verify_images' => [
        'label' => 'Check Product Image Links',
        'help' => 'Checks supplier photo links for up to 300 in-stock products (continues where the last check stopped) and hides products whose photos are broken. Also runs nightly.',
        'commands' => [
            ['name' => 'products:verify-images', 'params' => ['--limit' => 300, '--seconds' => 100]],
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
    'storage_link' => [
        'label' => 'Recreate Storage Link',
        'help' => 'Run storage:link.',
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
    'seed_menu_categories' => [
        'label' => 'Seed Menu Categories',
        'help' => 'Run CategorySeeder to populate categories menu data.',
        'commands' => [
            ['name' => 'db:seed', 'params' => ['--class' => 'CategorySeeder', '--force' => true]],
        ],
    ],
    'reindex_products' => [
        'label' => 'Re-index Products',
        'help' => 'Backfill category_segment and is_hardware for all rows, then clear all browse caches.',
        'commands' => [],
    ],
    'price_sync' => [
        'label' => 'Price & Catalog Sync',
        'help' => 'Run TD SYNNEX PriceAvailability catalog sync (updates product list from TD SYNNEX).',
        'commands' => [
            ['name' => 'tdsynnex:sync-priceavailability-products', 'params' => []],
        ],
    ],
    'run_live_price_refresh' => [
        'label' => 'Run Live Price Refresh Now',
        'help' => 'Immediately poll TD SYNNEX for latest prices and availability, and send status email. Same job the scheduler runs at your configured sync time.',
        'commands' => [
            ['name' => 'tdsynnex:refresh-live-prices', 'params' => []],
        ],
    ],
    'build_frontend' => [
        'label' => 'Build Frontend Assets',
        'help' => 'Run npm run build inside the store app to regenerate public/build assets.',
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
    try {
        Artisan::call($command, $params);

        return [
            'command' => $command . (empty($params) ? '' : ' ' . json_encode($params)),
            'status' => 'OK',
            'output' => trim(Artisan::output()),
        ];
    } catch (Throwable $e) {
        $message = $e->getMessage();

        if ($command === 'storage:link' && stripos($message, 'already exists') !== false) {
            return [
                'command' => $command . (empty($params) ? '' : ' ' . json_encode($params)),
                'status' => 'OK',
                'output' => $message,
            ];
        }

        return [
            'command' => $command . (empty($params) ? '' : ' ' . json_encode($params)),
            'status' => 'ERROR',
            'output' => $message,
        ];
    }
}

function isWindowsHost(): bool
{
    return DIRECTORY_SEPARATOR === '\\';
}

function findAvailableBinary(array $candidates): ?string
{
    $pathEnv = (string) getenv('PATH');
    $pathDirs = array_filter(array_map('trim', explode(PATH_SEPARATOR, $pathEnv)));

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

function buildFrontendAssets(): array
{
    $appRoot = realpath(__DIR__ . '/..');
    if (!is_string($appRoot) || $appRoot === '') {
        return [
            'command' => 'npm run build',
            'status' => 'ERROR',
            'output' => 'Unable to resolve the store application root.',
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
            'output' => 'node_modules is missing in the store root. Install dependencies first, or build locally and upload public/build.',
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

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if ($selectedAction === 'status') {
        $build = getFrontendBuildStatus();

        $buildLines = [
            'FRONTEND_MANIFEST_FOUND=' . (($build['manifest_found'] ?? false) ? 'true' : 'false'),
            'NODE_BINARY=' . (!empty($build['node_binary']) ? (string) $build['node_binary'] : 'NOT_FOUND'),
            'NPM_BINARY=' . (!empty($build['npm_binary']) ? (string) $build['npm_binary'] : 'NOT_FOUND'),
            'NODE_MODULES_FOUND=' . (($build['node_modules_found'] ?? false) ? 'true' : 'false'),
        ];

        if (!empty($build['message'])) {
            $buildLines[] = 'FRONTEND_STATUS=' . (string) $build['message'];
        }

        if (!empty($build['manifest_mtime'])) {
            $buildLines[] = 'FRONTEND_MANIFEST_MTIME=' . (string) $build['manifest_mtime'];
        }

        if (!empty($build['app_asset'])) {
            $buildLines[] = 'FRONTEND_APP_ASSET=' . (string) $build['app_asset'];
        }

        if (array_key_exists('asset_exists', $build)) {
            $buildLines[] = 'FRONTEND_APP_ASSET_EXISTS=' . (($build['asset_exists'] ?? false) ? 'true' : 'false');
        }

        if (!empty($build['asset_mtime'])) {
            $buildLines[] = 'FRONTEND_APP_ASSET_MTIME=' . (string) $build['asset_mtime'];
        }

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
                ...$buildLines,
            ]),
        ];
    } elseif ($selectedAction === 'git_pull_deploy') {
        // Resolve the git repo root (two levels up from store/public)
        $repoRoot = realpath(__DIR__ . '/../..');
        if (!is_string($repoRoot) || $repoRoot === '') {
            $results[] = ['command' => 'git pull', 'status' => 'ERROR', 'output' => 'Cannot resolve repo root path.'];
        } else {
            $gitCandidates = ['git'];
            $gitBinary = findAvailableBinary($gitCandidates) ?? 'git';

            $pullResult = runProcessCommand('"' . $gitBinary . '" pull origin main', $repoRoot);
            $results[] = [
                'command' => 'git pull origin main (in ' . $repoRoot . ')',
                'status'  => $pullResult['ok'] ? 'OK' : 'ERROR',
                'output'  => trim(($pullResult['stdout'] ?: '') . "\n" . ($pullResult['stderr'] ?: '')),
            ];

            if ($pullResult['ok']) {
                // After a successful pull, clear caches and run migrations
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
    } elseif ($selectedAction === 'build_frontend') {
        $results[] = buildFrontendAssets();

        $build = getFrontendBuildStatus();
        $results[] = [
            'command' => 'frontend_status_after_build',
            'status' => 'OK',
            'output' => implode("\n", [
                'FRONTEND_MANIFEST_FOUND=' . (($build['manifest_found'] ?? false) ? 'true' : 'false'),
                'NODE_BINARY=' . (!empty($build['node_binary']) ? (string) $build['node_binary'] : 'NOT_FOUND'),
                'NPM_BINARY=' . (!empty($build['npm_binary']) ? (string) $build['npm_binary'] : 'NOT_FOUND'),
                'NODE_MODULES_FOUND=' . (($build['node_modules_found'] ?? false) ? 'true' : 'false'),
                'FRONTEND_MANIFEST_MTIME=' . (!empty($build['manifest_mtime']) ? (string) $build['manifest_mtime'] : 'N/A'),
                'FRONTEND_APP_ASSET=' . (!empty($build['app_asset']) ? (string) $build['app_asset'] : 'N/A'),
                'FRONTEND_APP_ASSET_EXISTS=' . (($build['asset_exists'] ?? false) ? 'true' : 'false'),
                'FRONTEND_APP_ASSET_MTIME=' . (!empty($build['asset_mtime']) ? (string) $build['asset_mtime'] : 'N/A'),
            ]),
        ];
    } elseif ($selectedAction === 'reindex_products') {
        try {
            $job = new \App\Jobs\ReindexProductsJob(true);
            $job->handle(app(\App\Services\CatalogOperationStateService::class));
            $results[] = [
                'command' => 'reindex_products',
                'status' => 'OK',
                'output' => 'Re-index complete. category_segment and is_hardware backfilled, all browse caches cleared.',
            ];
        } catch (\Throwable $e) {
            $results[] = [
                'command' => 'reindex_products',
                'status' => 'ERROR',
                'output' => $e->getMessage(),
            ];
        }
    } elseif ($selectedAction === 'hide_imageless_products' || $selectedAction === 'show_imageless_products') {
        $show = $selectedAction === 'show_imageless_products';
        try {
            \App\Models\AppSetting::setValue('catalog.show_products_without_images', $show ? '1' : '0');
            $results[] = [
                'command' => 'catalog.show_products_without_images = ' . ($show ? 'on' : 'off'),
                'status' => 'OK',
                'output' => $show
                    ? 'Products without photos are now listed. (Saved setting; the old .env flag is no longer used.)'
                    : 'Products without photos are now hidden everywhere on the storefront. (Saved setting; the old .env flag is no longer used.)',
            ];
        } catch (\Throwable $e) {
            $results[] = ['command' => 'catalog.show_products_without_images', 'status' => 'ERROR', 'output' => $e->getMessage()];
        }
        $results[] = runArtisanCommand('cache:clear');
    } elseif ($selectedAction === 'lifecycle_test') {
        $to = strtolower(trim((string) ($_POST['test_email_to'] ?? '')));
        if (!filter_var($to, FILTER_VALIDATE_EMAIL)) {
            $results[] = ['command' => 'lifecycle:send-test', 'status' => 'ERROR', 'output' => 'Enter the email of an existing store account in the field below the actions.'];
        } else {
            @set_time_limit(180);
            $results[] = runArtisanCommand('lifecycle:send-test', ['email' => $to]);
        }
    } else {
        foreach ((array) ($actions[$selectedAction]['commands'] ?? []) as $commandDef) {
            $commandName = (string) ($commandDef['name'] ?? '');
            $commandParams = (array) ($commandDef['params'] ?? []);
            if ($commandName === '') {
                continue;
            }

            $results[] = runArtisanCommand($commandName, $commandParams);
        }
    }
}

?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Armely Production Rebuild Tool</title>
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
    .ok { color: #0f766e; font-weight: 700; }
    .err { color: #b91c1c; font-weight: 700; }
    pre { white-space: pre-wrap; word-break: break-word; margin: 0; }
    .notice { background: #eff6ff; border: 1px solid #bfdbfe; color: #1e3a8a; border-radius: 10px; padding: 10px 12px; }
  </style>
</head>
<body>
  <div class="wrap">
    <div class="card">
      <h1>Armely Production Rebuild Tool</h1>
      <p>This page includes production-safe Laravel rebuild utilities plus a frontend asset build trigger.</p>
      <p class="notice">Frontend build works only if this server has Node.js, npm, and installed node_modules for the store app. If not, build locally and upload public/build.</p>

      <form method="post">
        <input type="hidden" name="maintenance_token" value="<?= htmlspecialchars($suppliedToken, ENT_QUOTES, 'UTF-8') ?>">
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
        <p id="test-email-field" style="margin-top:12px;">
          <label>Send test marketing emails to (store account email):<br>
            <input type="email" name="test_email_to" placeholder="you@armely.com" style="width:100%;max-width:360px;padding:8px;border:1px solid #cbd5e1;border-radius:8px;margin-top:4px">
          </label>
        </p>
        <p style="margin-top:12px;"><button class="btn" type="submit">Run Selected Action</button></p>
      </form>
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
                <td class="<?= (($row['status'] ?? '') === 'OK') ? 'ok' : 'err' ?>"><?= htmlspecialchars((string) ($row['status'] ?? ''), ENT_QUOTES, 'UTF-8') ?></td>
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
