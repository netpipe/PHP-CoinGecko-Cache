<?php
declare(strict_types=1);

date_default_timezone_set('UTC');

/*
|--------------------------------------------------------------------------
| Configuration
|--------------------------------------------------------------------------
*/

define('DB_DIR', __DIR__ . '/data');
define('DB_FILE', DB_DIR . '/gecko-cache.sqlite');
define('LOCK_DIR', DB_DIR . '/locks');

define('COINGECKO_BASE_URL', 'https://api.coingecko.com/api/v3');
define('COINGECKO_API_KEY', getenv('COINGECKO_API_KEY') ?: '');

define('FRONT_PAGE_COINS', ['bitcoin', 'litecoin', 'dogecoin']);
define('FRONT_PAGE_CURRENCIES', ['usd', 'cad']);

// 12 hours = max 2 refreshes per day for front-page data.
define('TTL_TWICE_DAILY', 12 * 60 * 60);

// If you want absolutely everything limited to 2x/day, use TTL_TWICE_DAILY everywhere.
define('TTL_SHORT', 5 * 60);

// Set false if you do not want charts on the front page.
define('ENABLE_SPARKLINES', true);

/*
|--------------------------------------------------------------------------
| Create protected storage directories
|--------------------------------------------------------------------------
*/

if (!is_dir(DB_DIR)) {
    if (!mkdir(DB_DIR, 0775, true)) {
        http_response_code(500);
        exit('Unable to create data directory.');
    }
}

if (!is_dir(LOCK_DIR)) {
    if (!mkdir(LOCK_DIR, 0775, true)) {
        http_response_code(500);
        exit('Unable to create lock directory.');
    }
}

$htaccess = DB_DIR . '/.htaccess';

if (!file_exists($htaccess)) {
    $htaccessContent = <<<HTACCESS
<IfModule mod_authz_core.c>
    Require all denied
</IfModule>

<IfModule !mod_authz_core.c>
    Order allow,deny
    Deny from all
</IfModule>
HTACCESS;

    @file_put_contents($htaccess, $htaccessContent);
}

/*
|--------------------------------------------------------------------------
| Routing
|--------------------------------------------------------------------------
|
| Normal visit:
|   index.php
|
| Cached JSON API:
|   index.php?api=1&endpoint=simple_price&ids=bitcoin&vs_currencies=usd,cad
|
*/

if (array_key_exists('api', $_GET)) {
    handle_api();
    exit;
}

render_front_page();

/*
|--------------------------------------------------------------------------
| API handler
|--------------------------------------------------------------------------
*/

function handle_api(): void
{
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');

    try {
        $endpoint = $_GET['endpoint'] ?? '';

        if (!is_string($endpoint) || $endpoint === '') {
            throw new InvalidArgumentException('endpoint is required');
        }

        $params = $_GET;

        unset(
            $params['api'],
            $params['endpoint'],
            $params['chart_currency']
        );

        [$data, $meta] = gecko_get_cached_endpoint($endpoint, $params);

        header('X-Cache-Status: ' . $meta['cache_status']);
        header('X-Cache-Fetched-At: ' . gmdate('Y-m-d H:i:s', $meta['fetched_at']) . ' UTC');

        echo json_encode(
            $data,
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
        );
    } catch (InvalidArgumentException $e) {
        http_response_code(400);
        echo json_encode([
            'error' => $e->getMessage(),
        ]);
    } catch (Throwable $e) {
        http_response_code(500);
        echo json_encode([
            'error' => $e->getMessage(),
        ]);
    }
}

/*
|--------------------------------------------------------------------------
| Front page
|--------------------------------------------------------------------------
*/

function render_front_page(): void
{
    $error = null;
    $prices = [];
    $priceMeta = null;

    /*
     * One batch request for all front-page prices:
     * bitcoin,litecoin,dogecoin in usd,cad
     */
    try {
        [$prices, $priceMeta] = gecko_get_cached_endpoint('simple_price', [
            'ids' => implode(',', FRONT_PAGE_COINS),
            'vs_currencies' => implode(',', FRONT_PAGE_CURRENCIES),
        ]);
    } catch (Throwable $e) {
        $error = $e->getMessage();
    }

    /*
     * Optional sparkline charts.
     *
     * CoinGecko /coins/markets can return sparklines for multiple coins
     * in one request, but only for one vs_currency at a time.
     *
     * So this is still batched, but one batch per chart currency.
     */
    $chartCurrency = strtolower((string)($_GET['chart_currency'] ?? 'usd'));

    if (!in_array($chartCurrency, ['usd', 'cad'], true)) {
        $chartCurrency = 'usd';
    }

    $sparklines = [];
    $chartMeta = null;
    $chartError = null;

    if (ENABLE_SPARKLINES) {
        try {
            [$markets, $chartMeta] = gecko_get_cached_endpoint('coins_markets', [
                'vs_currency' => $chartCurrency,
                'ids' => implode(',', FRONT_PAGE_COINS),
                'sparkline' => 'true',
                'order' => 'market_cap_desc',
                'per_page' => (string)count(FRONT_PAGE_COINS),
                'page' => '1',
            ]);

            if (is_array($markets)) {
                foreach ($markets as $market) {
                    if (isset($market['id'], $market['sparkline_in_7d']['price'])) {
                        $sparklines[$market['id']] = $market['sparkline_in_7d']['price'];
                    }
                }
            }
        } catch (Throwable $e) {
            $chartError = $e->getMessage();
        }
    }

    $coinNames = [
        'bitcoin' => 'Bitcoin',
        'litecoin' => 'Litecoin',
        'dogecoin' => 'Dogecoin',
    ];

    ?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Crypto Prices</title>

    <style>
        body {
            font-family: Arial, Helvetica, sans-serif;
            margin: 2rem;
            background: #f7f7f7;
            color: #111;
        }

        .card {
            max-width: 1000px;
            margin: 0 auto;
            background: #fff;
            border: 1px solid #ddd;
            border-radius: 8px;
            padding: 1.5rem;
        }

        h1 {
            margin-top: 0;
            font-size: 1.6rem;
        }

        table {
            width: 100%;
            border-collapse: collapse;
            margin-top: 1rem;
        }

        th,
        td {
            padding: 0.75rem;
            border-bottom: 1px solid #ddd;
            text-align: left;
            vertical-align: middle;
        }

        th {
            background: #fafafa;
        }

        .meta {
            margin-top: 1rem;
            color: #555;
            font-size: 0.95rem;
        }

        .error {
            background: #fee;
            border: 1px solid #c00;
            color: #900;
            padding: 1rem;
            border-radius: 6px;
            margin-bottom: 1rem;
        }

        code {
            background: #f2f2f2;
            padding: 0.15rem 0.35rem;
            border-radius: 4px;
            font-size: 0.9rem;
        }

        ul {
            line-height: 1.7;
        }

        svg {
            vertical-align: middle;
        }

        .chart-toggle a {
            margin-right: 0.75rem;
        }
    </style>
</head>
<body>
    <div class="card">
        <h1>Bitcoin, Litecoin &amp; Dogecoin Prices</h1>

        <?php if ($error): ?>
            <div class="error">
                <?= htmlspecialchars($error) ?>
            </div>
        <?php endif; ?>

        <?php if (!$error && empty($prices)): ?>
            <div class="error">
                No price data is available yet.
            </div>
        <?php endif; ?>

        <?php if (ENABLE_SPARKLINES): ?>
            <p class="chart-toggle">
                Chart currency:

                <?php if ($chartCurrency === 'usd'): ?>
                    <strong>USD</strong>
                <?php else: ?>
                    <a href="?chart_currency=usd">USD</a>
                <?php endif; ?>

                <?php if ($chartCurrency === 'cad'): ?>
                    <strong>CAD</strong>
                <?php else: ?>
                    <a href="?chart_currency=cad">CAD</a>
                <?php endif; ?>
            </p>
        <?php endif; ?>

        <table>
            <thead>
                <tr>
                    <th>Coin</th>

                    <?php foreach (FRONT_PAGE_CURRENCIES as $currency): ?>
                        <th><?= htmlspecialchars(strtoupper($currency)) ?></th>
                    <?php endforeach; ?>

                    <?php if (ENABLE_SPARKLINES): ?>
                        <th>
                            7d Chart
                            (<?= htmlspecialchars(strtoupper($chartCurrency)) ?>)
                        </th>
                    <?php endif; ?>
                </tr>
            </thead>

            <tbody>
                <?php foreach (FRONT_PAGE_COINS as $coinId): ?>
                    <tr>
                        <td>
                            <?= htmlspecialchars($coinNames[$coinId] ?? $coinId) ?>
                        </td>

                        <?php foreach (FRONT_PAGE_CURRENCIES as $currency): ?>
                            <td>
                                <?= htmlspecialchars(display_price($prices, $coinId, $currency)) ?>
                            </td>
                        <?php endforeach; ?>

                        <?php if (ENABLE_SPARKLINES): ?>
                            <td>
                                <?= render_sparkline($sparklines[$coinId] ?? []) ?>
                            </td>
                        <?php endif; ?>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>

        <?php if (ENABLE_SPARKLINES && $chartError): ?>
            <div class="error">
                Chart data error: <?= htmlspecialchars($chartError) ?>
            </div>
        <?php endif; ?>

        <?php if ($priceMeta): ?>
            <p class="meta">
                Price cache status:
                <strong><?= htmlspecialchars($priceMeta['cache_status']) ?></strong>
                <br>

                Last fetched:
                <?= htmlspecialchars(gmdate('Y-m-d H:i:s', $priceMeta['fetched_at'])) ?> UTC
            </p>
        <?php endif; ?>

        <?php if (ENABLE_SPARKLINES && $chartMeta): ?>
            <p class="meta">
                Chart cache status:
                <strong><?= htmlspecialchars($chartMeta['cache_status']) ?></strong>
                <br>

                Last fetched:
                <?= htmlspecialchars(gmdate('Y-m-d H:i:s', $chartMeta['fetched_at'])) ?> UTC
            </p>
        <?php endif; ?>

        <h2>Cached JSON API examples</h2>

        <ul>
            <li>
                <a href="?api=1&amp;endpoint=simple_price&amp;ids=bitcoin,litecoin,dogecoin&amp;vs_currencies=usd,cad">
                    ?api=1&amp;endpoint=simple_price&amp;ids=bitcoin,litecoin,dogecoin&amp;vs_currencies=usd,cad
                </a>
            </li>

            <li>
                <a href="?api=1&amp;endpoint=coins_markets&amp;vs_currency=usd&amp;ids=bitcoin,litecoin,dogecoin&amp;sparkline=true">
                    ?api=1&amp;endpoint=coins_markets&amp;vs_currency=usd&amp;ids=bitcoin,litecoin,dogecoin&amp;sparkline=true
                </a>
            </li>

            <li>
                <a href="?api=1&amp;endpoint=coin_by_id&amp;id=bitcoin&amp;market_data=true&amp;tickers=false&amp;community_data=false&amp;developer_data=false">
                    ?api=1&amp;endpoint=coin_by_id&amp;id=bitcoin&amp;market_data=true
                </a>
            </li>

            <li>
                <a href="?api=1&amp;endpoint=coin_market_chart&amp;id=bitcoin&amp;vs_currency=cad&amp;days=7">
                    ?api=1&amp;endpoint=coin_market_chart&amp;id=bitcoin&amp;vs_currency=cad&amp;days=7
                </a>
            </li>

            <li>
                <a href="?api=1&amp;endpoint=global">
                    ?api=1&amp;endpoint=global
                </a>
            </li>

            <li>
                <a href="?api=1&amp;endpoint=trending">
                    ?api=1&amp;endpoint=trending
                </a>
            </li>
        </ul>

        <p class="meta">
            The front page uses batched CoinGecko requests and stores the responses in SQLite.
            Values refresh only when someone requests them and the cached data is stale.
        </p>
    </div>
    <?php
}

/*
|--------------------------------------------------------------------------
| Front-page display helpers
|--------------------------------------------------------------------------
*/

function display_price(array $data, string $coin, string $currency): string
{
    $value = $data[$coin][$currency] ?? null;

    if (!is_numeric($value)) {
        return '—';
    }

    $value = (float)$value;

    $decimals = $value < 1.0 ? 6 : 2;

    return number_format($value, $decimals);
}

function render_sparkline(array $prices, int $width = 180, int $height = 48): string
{
    $values = [];

    foreach ($prices as $price) {
        if (is_numeric($price)) {
            $values[] = (float)$price;
        }
    }

    if (count($values) < 2) {
        return '';
    }

    /*
     * CoinGecko sparklines can contain many points.
     * Reduce them to keep the inline SVG small.
     */
    if (count($values) > 120) {
        $sampled = [];
        $step = count($values) / 120;

        for ($i = 0; $i < 120; $i++) {
            $index = (int)floor($i * $step);
            $sampled[] = $values[$index];
        }

        $values = $sampled;
    }

    $min = min($values);
    $max = max($values);
    $range = ($max - $min) ?: 1.0;
    $count = count($values);
    $points = [];

    foreach ($values as $i => $value) {
        $x = ($count > 1) ? ($i / ($count - 1)) * $width : 0;
        $y = $height - ((($value - $min) / $range) * ($height - 8)) - 4;

        $points[] = round($x, 2) . ',' . round($y, 2);
    }

    $first = reset($values);
    $last = end($values);

    $color = $last >= $first ? '#16a34a' : '#dc2626';

    return '<svg width="' . $width . '" height="' . $height . '" viewBox="0 0 ' . $width . ' ' . $height . '" role="img" aria-label="7 day price trend">'
        . '<polyline fill="none" stroke="' . $color . '" stroke-width="2" points="' . implode(' ', $points) . '" />'
        . '</svg>';
}

/*
|--------------------------------------------------------------------------
| SQLite cache database
|--------------------------------------------------------------------------
*/

function gecko_db(): PDO
{
    static $pdo = null;

    if ($pdo === null) {
        $pdo = new PDO('sqlite:' . DB_FILE);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

        $pdo->query('PRAGMA journal_mode=WAL;');

        $pdo->exec('
            CREATE TABLE IF NOT EXISTS api_cache (
                key TEXT PRIMARY KEY,
                endpoint TEXT NOT NULL,
                path TEXT NOT NULL,
                query TEXT NOT NULL,
                body TEXT NOT NULL,
                fetched_at INTEGER NOT NULL,
                ttl INTEGER NOT NULL
            )
        ');

        $pdo->exec('
            CREATE INDEX IF NOT EXISTS idx_api_cache_fetched_at
            ON api_cache (fetched_at)
        ');
    }

    return $pdo;
}

/*
|--------------------------------------------------------------------------
| Allowed CoinGecko endpoints
|--------------------------------------------------------------------------
|
| This is intentionally not an open proxy.
| Add only the endpoints you actually need.
|
*/

function gecko_endpoints(): array
{
    return [
        'simple_price' => [
            'path' => '/simple/price',
            'ttl' => TTL_TWICE_DAILY,
            'allowed_params' => [
                'ids',
                'vs_currencies',
                'include_market_cap',
                'include_24hr_vol',
                'include_24hr_change',
                'include_last_updated_at',
                'precision',
            ],
        ],

        'coins_markets' => [
            'path' => '/coins/markets',
            'ttl' => TTL_TWICE_DAILY,
            'allowed_params' => [
                'vs_currency',
                'ids',
                'category',
                'order',
                'per_page',
                'page',
                'sparkline',
                'price_change_percentage',
            ],
        ],

        'coin_by_id' => [
            'path' => '/coins/{id}',
            'ttl' => TTL_SHORT,
            'path_params' => ['id'],
            'allowed_params' => [
                'localization',
                'tickers',
                'market_data',
                'community_data',
                'developer_data',
                'sparkline',
            ],
        ],

        'coin_market_chart' => [
            'path' => '/coins/{id}/market_chart',
            'ttl' => TTL_TWICE_DAILY,
            'path_params' => ['id'],
            'allowed_params' => [
                'vs_currency',
                'days',
                'interval',
                'precision',
            ],
        ],

        'global' => [
            'path' => '/global',
            'ttl' => TTL_SHORT,
            'allowed_params' => [],
        ],

        'trending' => [
            'path' => '/search/trending',
            'ttl' => TTL_SHORT,
            'allowed_params' => [],
        ],
    ];
}

/*
|--------------------------------------------------------------------------
| Endpoint path / parameter safety
|--------------------------------------------------------------------------
*/

function gecko_build_path_and_params(array $config, array $input): array
{
    $path = $config['path'];
    $queryParams = $input;

    foreach ($config['path_params'] ?? [] as $param) {
        if (
            !isset($queryParams[$param]) ||
            !is_scalar($queryParams[$param]) ||
            trim((string)$queryParams[$param]) === ''
        ) {
            throw new InvalidArgumentException("Missing required parameter: {$param}");
        }

        $value = strtolower(trim((string)$queryParams[$param]));

        if (!preg_match('/^[a-z0-9-]+$/', $value)) {
            throw new InvalidArgumentException("Invalid parameter value: {$param}");
        }

        $path = str_replace('{' . $param . '}', $value, $path);
        unset($queryParams[$param]);
    }

    return [$path, $queryParams];
}

function gecko_normalize_params(array $config, array $input): array
{
    $allowed = $config['allowed_params'] ?? [];
    $out = [];

    $listParams = [
        'ids',
        'vs_currencies',
        'category',
        'price_change_percentage',
    ];

    $stringParams = [
        'vs_currency',
        'order',
        'interval',
        'precision',
    ];

    $boolParams = [
        'include_market_cap',
        'include_24hr_vol',
        'include_24hr_change',
        'include_last_updated_at',
        'localization',
        'tickers',
        'market_data',
        'community_data',
        'developer_data',
        'sparkline',
    ];

    $intParams = [
        'per_page',
        'page',
        'days',
    ];

    foreach ($allowed as $param) {
        if (!array_key_exists($param, $input)) {
            continue;
        }

        if (!is_scalar($input[$param])) {
            throw new InvalidArgumentException("Invalid parameter value: {$param}");
        }

        $value = trim((string)$input[$param]);

        if ($value === '') {
            continue;
        }

        if (in_array($param, $listParams, true)) {
            if (strlen($value) > 500 || !preg_match('/^[a-z0-9_,.-]+$/i', $value)) {
                throw new InvalidArgumentException("Invalid parameter value: {$param}");
            }

            if ($param === 'vs_currencies') {
                $value = strtolower($value);
            }
        } elseif (in_array($param, $stringParams, true)) {
            if (strlen($value) > 50 || !preg_match('/^[a-zA-Z0-9_-]+$/', $value)) {
                throw new InvalidArgumentException("Invalid parameter value: {$param}");
            }

            if ($param === 'vs_currency') {
                $value = strtolower($value);
            }
        } elseif (in_array($param, $boolParams, true)) {
            $value = filter_var($value, FILTER_VALIDATE_BOOLEAN) ? 'true' : 'false';
        } elseif (in_array($param, $intParams, true)) {
            if ($param === 'days' && strtolower($value) === 'max') {
                $out[$param] = 'max';
                continue;
            }

            if (!ctype_digit($value)) {
                throw new InvalidArgumentException("Invalid parameter value: {$param}");
            }

            $int = (int)$value;

            if ($param === 'per_page') {
                $int = max(1, min(250, $int));
            }

            if ($param === 'page') {
                $int = max(1, min(100, $int));
            }

            if ($param === 'days') {
                $int = max(1, min(365, $int));
            }

            $value = (string)$int;
        } else {
            if (strlen($value) > 100 || !preg_match('/^[a-zA-Z0-9_,.-]+$/', $value)) {
                throw new InvalidArgumentException("Invalid parameter value: {$param}");
            }
        }

        $out[$param] = $value;
    }

    ksort($out);

    return $out;
}

/*
|--------------------------------------------------------------------------
| Cache storage
|--------------------------------------------------------------------------
*/

function gecko_cache_key(string $endpoint, string $path, array $params): string
{
    ksort($params);

    return hash('sha256', $endpoint . '|' . $path . '|' . http_build_query($params));
}

function gecko_cache_get(string $key): ?array
{
    $stmt = gecko_db()->prepare('
        SELECT key, endpoint, path, query, body, fetched_at, ttl
        FROM api_cache
        WHERE key = :key
        LIMIT 1
    ');

    $stmt->execute([':key' => $key]);

    $row = $stmt->fetch(PDO::FETCH_ASSOC);

    return $row === false ? null : $row;
}

function gecko_cache_set(
    string $key,
    string $endpoint,
    string $path,
    array $params,
    string $body,
    int $ttl
): void {
    $stmt = gecko_db()->prepare('
        INSERT OR REPLACE INTO api_cache (
            key,
            endpoint,
            path,
            query,
            body,
            fetched_at,
            ttl
        ) VALUES (
            :key,
            :endpoint,
            :path,
            :query,
            :body,
            :fetched_at,
            :ttl
        )
    ');

    $stmt->execute([
        ':key' => $key,
        ':endpoint' => $endpoint,
        ':path' => $path,
        ':query' => http_build_query($params),
        ':body' => $body,
        ':fetched_at' => time(),
        ':ttl' => $ttl,
    ]);
}

/*
|--------------------------------------------------------------------------
| CoinGecko HTTP fetch
|--------------------------------------------------------------------------
*/

function gecko_http_get(string $path, array $query): array
{
    $url = COINGECKO_BASE_URL . $path;

    if (!empty($query)) {
        $url .= '?' . http_build_query($query);
    }

    $headers = [
        'Accept: application/json',
    ];

    if (COINGECKO_API_KEY !== '') {
        $headers[] = 'x-cg-demo-api-key: ' . COINGECKO_API_KEY;
    }

    $ch = curl_init($url);

    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 15,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_USERAGENT => 'php-gecko-cache/1.0',
    ]);

    $response = curl_exec($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $error = curl_error($ch);

    curl_close($ch);

    if ($response === false) {
        return [
            'status' => 0,
            'body' => '',
            'error' => $error,
        ];
    }

    return [
        'status' => $status,
        'body' => (string)$response,
        'error' => null,
    ];
}

/*
|--------------------------------------------------------------------------
| Locking
|--------------------------------------------------------------------------
*/

function gecko_acquire_lock(string $key, bool $nonBlocking)
{
    $file = LOCK_DIR . '/' . $key . '.lock';

    $fp = fopen($file, 'c');

    if (!$fp) {
        return null;
    }

    $lockType = LOCK_EX;

    if ($nonBlocking) {
        $lockType |= LOCK_NB;
    }

    if (!flock($fp, $lockType)) {
        fclose($fp);
        return null;
    }

    return $fp;
}

function gecko_release_lock($lock): void
{
    if (is_resource($lock)) {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}

/*
|--------------------------------------------------------------------------
| Refresh cached endpoint
|--------------------------------------------------------------------------
*/

function gecko_refresh(
    string $endpointName,
    array $config,
    string $path,
    array $params,
    string $key,
    bool $nonBlocking
): bool {
    $lock = gecko_acquire_lock($key, $nonBlocking);

    if (!$lock) {
        return false;
    }

    try {
        $row = gecko_cache_get($key);

        if ($row && (time() - (int)$row['fetched_at']) < (int)$config['ttl']) {
            return true;
        }

        $response = gecko_http_get($path, $params);

        if ($response['status'] === 200) {
            $decoded = json_decode($response['body'], true);

            if (is_array($decoded)) {
                gecko_cache_set(
                    $key,
                    $endpointName,
                    $path,
                    $params,
                    $response['body'],
                    (int)$config['ttl']
                );

                return true;
            }
        }

        error_log(sprintf(
            'CoinGecko cache refresh failed for %s. HTTP %d. Error: %s',
            $path,
            $response['status'],
            $response['error'] ?? substr($response['body'], 0, 200)
        ));

        return false;
    } finally {
        gecko_release_lock($lock);
    }
}

/*
|--------------------------------------------------------------------------
| Main cached endpoint getter
|--------------------------------------------------------------------------
*/

function gecko_get_cached_endpoint(string $endpointName, array $params): array
{
    $endpoints = gecko_endpoints();

    if (!isset($endpoints[$endpointName])) {
        throw new InvalidArgumentException('Unknown endpoint.');
    }

    $config = $endpoints[$endpointName];

    [$path, $queryParams] = gecko_build_path_and_params($config, $params);
    $queryParams = gecko_normalize_params($config, $queryParams);

    $key = gecko_cache_key($endpointName, $path, $queryParams);
    $row = gecko_cache_get($key);
    $now = time();

    // Fresh cache.
    if ($row && ($now - (int)$row['fetched_at']) < (int)$row['ttl']) {
        return [
            json_decode($row['body'], true),
            [
                'cache_status' => 'HIT',
                'fetched_at' => (int)$row['fetched_at'],
                'ttl' => (int)$row['ttl'],
            ],
        ];
    }

    // Stale cache exists.
    if ($row) {
        $refreshed = gecko_refresh(
            $endpointName,
            $config,
            $path,
            $queryParams,
            $key,
            true
        );

        if ($refreshed) {
            $row = gecko_cache_get($key);

            return [
                json_decode($row['body'], true),
                [
                    'cache_status' => 'REFRESHED',
                    'fetched_at' => (int)$row['fetched_at'],
                    'ttl' => (int)$row['ttl'],
                ],
            ];
        }

        return [
            json_decode($row['body'], true),
            [
                'cache_status' => 'STALE',
                'fetched_at' => (int)$row['fetched_at'],
                'ttl' => (int)$row['ttl'],
            ],
        ];
    }

    // No cache exists yet.
    $refreshed = gecko_refresh(
        $endpointName,
        $config,
        $path,
        $queryParams,
        $key,
        false
    );

    if (!$refreshed) {
        throw new RuntimeException('Unable to fetch data from CoinGecko.');
    }

    $row = gecko_cache_get($key);

    return [
        json_decode($row['body'], true),
        [
            'cache_status' => 'MISS',
            'fetched_at' => (int)$row['fetched_at'],
            'ttl' => (int)$row['ttl'],
        ],
    ];
}