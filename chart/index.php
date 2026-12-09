<?php
declare(strict_types=1);

date_default_timezone_set('UTC');

/*
|--------------------------------------------------------------------------
| Configuration
|--------------------------------------------------------------------------
*/

define('DATA_DIR', __DIR__ . '/data');
define('DB_FILE', DATA_DIR . '/chart-cache.sqlite');
define('LOCK_DIR', DATA_DIR . '/locks');

// 12 hours = 2 refreshes per day by default.
define('CACHE_TTL', 12 * 60 * 60);

define('COINGECKO_BASE_URL', 'https://api.coingecko.com/api/v3');
define('COINGECKO_API_KEY', getenv('COINGECKO_API_KEY') ?: '');

define('ALLOWED_COINS', ['bitcoin', 'litecoin', 'dogecoin']);
define('ALLOWED_CURRENCIES', ['usd', 'cad']);
define('ALLOWED_DAYS', ['1', '7', '30', '90', '365']);

/*
|--------------------------------------------------------------------------
| Prepare storage
|--------------------------------------------------------------------------
*/

if (!is_dir(DATA_DIR)) {
    if (!mkdir(DATA_DIR, 0775, true)) {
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

$htaccess = DATA_DIR . '/.htaccess';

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
| Normal page:
|   index.php
|
| JSON API:
|   index.php?api=1&type=line&coin=bitcoin&currency=usd&days=7
|   index.php?api=1&type=candles&coin=bitcoin&currency=usd&days=7
|
*/

if (isset($_GET['api'])) {
    handle_api();
    exit;
}

render_page();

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
        $type = isset($_GET['type']) ? (string)$_GET['type'] : '';

        $coin = allowed_param(
            $_GET['coin'] ?? 'bitcoin',
            ALLOWED_COINS,
            'bitcoin'
        );

        $currency = allowed_param(
            $_GET['currency'] ?? 'usd',
            ALLOWED_CURRENCIES,
            'usd'
        );

        $days = allowed_param(
            $_GET['days'] ?? '7',
            ALLOWED_DAYS,
            '7'
        );

        if ($type === 'line') {
            $cacheKey = sprintf(
                'market_chart:%s:%s:%s',
                $coin,
                $currency,
                $days
            );

            $raw = get_cached(
                $cacheKey,
                CACHE_TTL,
                function () use ($coin, $currency, $days) {
                    return fetch_market_chart($coin, $currency, (int)$days);
                }
            );

            $data = transform_market_chart($raw);
        } elseif ($type === 'candles') {
            $cacheKey = sprintf(
                'ohlc:%s:%s:%s',
                $coin,
                $currency,
                $days
            );

            $raw = get_cached(
                $cacheKey,
                CACHE_TTL,
                function () use ($coin, $currency, $days) {
                    return fetch_ohlc($coin, $currency, (int)$days);
                }
            );

            $data = transform_ohlc($raw);
        } else {
            throw new InvalidArgumentException('type must be line or candles');
        }

        echo json_encode([
            'ok' => true,
            'type' => $type,
            'coin' => $coin,
            'currency' => $currency,
            'days' => (int)$days,
            'count' => count($data),
            'data' => $data,
        ]);
    } catch (InvalidArgumentException $e) {
        http_response_code(400);
        echo json_encode([
            'ok' => false,
            'error' => $e->getMessage(),
        ]);
    } catch (Throwable $e) {
        http_response_code(500);
        echo json_encode([
            'ok' => false,
            'error' => $e->getMessage(),
        ]);
    }
}

/*
|--------------------------------------------------------------------------
| Input safety
|--------------------------------------------------------------------------
*/

function allowed_param($value, array $allowed, string $default): string
{
    if (!is_scalar($value)) {
        return $default;
    }

    $value = strtolower(trim((string)$value));

    return in_array($value, $allowed, true) ? $value : $default;
}

/*
|--------------------------------------------------------------------------
| Database / cache
|--------------------------------------------------------------------------
*/

function db(): PDO
{
    static $pdo = null;

    if ($pdo === null) {
        $pdo = new PDO('sqlite:' . DB_FILE);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

        $pdo->query('PRAGMA journal_mode=WAL;');

        $pdo->exec('
            CREATE TABLE IF NOT EXISTS cache (
                key TEXT PRIMARY KEY,
                body TEXT NOT NULL,
                fetched_at INTEGER NOT NULL,
                ttl INTEGER NOT NULL
            )
        ');
    }

    return $pdo;
}

function cache_get(PDO $pdo, string $key): ?array
{
    $stmt = $pdo->prepare('
        SELECT key, body, fetched_at, ttl
        FROM cache
        WHERE key = :key
        LIMIT 1
    ');

    $stmt->execute([':key' => $key]);

    $row = $stmt->fetch(PDO::FETCH_ASSOC);

    return $row === false ? null : $row;
}

function cache_set(PDO $pdo, string $key, array $data, int $ttl): void
{
    $stmt = $pdo->prepare('
        INSERT OR REPLACE INTO cache (
            key,
            body,
            fetched_at,
            ttl
        ) VALUES (
            :key,
            :body,
            :fetched_at,
            :ttl
        )
    ');

    $stmt->execute([
        ':key' => $key,
        ':body' => json_encode($data),
        ':fetched_at' => time(),
        ':ttl' => $ttl,
    ]);
}

function get_cached(string $key, int $ttl, callable $fetch): array
{
    $pdo = db();

    $row = cache_get($pdo, $key);
    $now = time();

    // Fresh cache.
    if ($row && ($now - (int)$row['fetched_at']) < $ttl) {
        $decoded = json_decode($row['body'], true);

        if (is_array($decoded)) {
            return $decoded;
        }
    }

    // Stale cache exists: try non-blocking refresh.
    if ($row) {
        $lock = acquire_lock($key, true);

        if (!$lock) {
            $decoded = json_decode($row['body'], true);
            return is_array($decoded) ? $decoded : [];
        }

        try {
            $fresh = $fetch();

            if ($fresh !== null) {
                cache_set($pdo, $key, $fresh, $ttl);
                return $fresh;
            }

            $decoded = json_decode($row['body'], true);
            return is_array($decoded) ? $decoded : [];
        } finally {
            release_lock($lock);
        }
    }

    // No cache exists yet.
    $lock = acquire_lock($key, false);

    if (!$lock) {
        $fresh = $fetch();

        if ($fresh === null) {
            throw new RuntimeException('Unable to fetch upstream data.');
        }

        cache_set($pdo, $key, $fresh, $ttl);

        return $fresh;
    }

    try {
        // Re-check after acquiring lock.
        $row = cache_get($pdo, $key);

        if ($row && (time() - (int)$row['fetched_at']) < $ttl) {
            $decoded = json_decode($row['body'], true);

            if (is_array($decoded)) {
                return $decoded;
            }
        }

        $fresh = $fetch();

        if ($fresh === null) {
            throw new RuntimeException('Unable to fetch upstream data.');
        }

        cache_set($pdo, $key, $fresh, $ttl);

        return $fresh;
    } finally {
        release_lock($lock);
    }
}

function acquire_lock(string $key, bool $nonBlocking)
{
    $file = LOCK_DIR . '/' . md5($key) . '.lock';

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

function release_lock($lock): void
{
    if (is_resource($lock)) {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}

/*
|--------------------------------------------------------------------------
| CoinGecko fetching
|--------------------------------------------------------------------------
*/

function fetch_market_chart(string $coin, string $currency, int $days): ?array
{
    $query = [
        'vs_currency' => $currency,
        'days' => $days,
    ];

    if ($days === 1) {
        $query['interval'] = 'hourly';
    }

    return fetch_json('/coins/' . rawurlencode($coin) . '/market_chart', $query);
}

function fetch_ohlc(string $coin, string $currency, int $days): ?array
{
    $query = [
        'vs_currency' => $currency,
        'days' => $days,
    ];

    return fetch_json('/coins/' . rawurlencode($coin) . '/ohlc', $query);
}

function fetch_json(string $path, array $query): ?array
{
    $url = COINGECKO_BASE_URL . $path . '?' . http_build_query($query);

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
        CURLOPT_USERAGENT => 'php-gecko-chart/1.0',
    ]);

    $response = curl_exec($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $error = curl_error($ch);

    curl_close($ch);

    if ($response === false || $status !== 200) {
        error_log(sprintf(
            'CoinGecko chart fetch failed for %s. HTTP %d. Error: %s',
            $path,
            $status,
            $error
        ));

        return null;
    }

    $decoded = json_decode((string)$response, true);

    if (!is_array($decoded)) {
        error_log('CoinGecko returned invalid JSON.');
        return null;
    }

    return $decoded;
}

/*
|--------------------------------------------------------------------------
| Transform CoinGecko responses for lightweight-charts
|--------------------------------------------------------------------------
*/

function transform_market_chart(array $raw): array
{
    $prices = $raw['prices'] ?? [];

    if (!is_array($prices)) {
        return [];
    }

    $map = [];

    foreach ($prices as $point) {
        if (!is_array($point) || count($point) < 2) {
            continue;
        }

        $time = (int)floor(((float)$point[0]) / 1000);
        $value = (float)$point[1];

        $map[$time] = [
            'time' => $time,
            'value' => $value,
        ];
    }

    $out = array_values($map);

    usort($out, function (array $a, array $b): int {
        return $a['time'] <=> $b['time'];
    });

    return sample_points($out, 5000);
}

function transform_ohlc(array $raw): array
{
    if (!is_array($raw)) {
        return [];
    }

    $map = [];

    foreach ($raw as $candle) {
        if (!is_array($candle) || count($candle) < 5) {
            continue;
        }

        $time = (int)floor(((float)$candle[0]) / 1000);

        $map[$time] = [
            'time' => $time,
            'open' => (float)$candle[1],
            'high' => (float)$candle[2],
            'low' => (float)$candle[3],
            'close' => (float)$candle[4],
        ];
    }

    $out = array_values($map);

    usort($out, function (array $a, array $b): int {
        return $a['time'] <=> $b['time'];
    });

    return sample_points($out, 5000);
}

function sample_points(array $points, int $max): array
{
    $count = count($points);

    if ($count <= $max) {
        return $points;
    }

    $sampled = [];
    $step = $count / $max;

    for ($i = 0; $i < $max; $i++) {
        $index = (int)floor($i * $step);
        $index = max(0, min($count - 1, $index));

        $sampled[] = $points[$index];
    }

    return $sampled;
}

/*
|--------------------------------------------------------------------------
| Front page
|--------------------------------------------------------------------------
*/

function render_page(): void
{
    ?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Crypto Chart</title>

    <style>
        :root {
            color-scheme: dark;
        }

        body {
            margin: 0;
            background: #0f172a;
            color: #e5e7eb;
            font-family: Arial, Helvetica, sans-serif;
        }

        .wrap {
            padding: 1rem;
        }

        .toolbar {
            display: flex;
            flex-wrap: wrap;
            gap: 0.75rem;
            align-items: center;
            margin-bottom: 1rem;
        }

        select,
        button,
        label {
            background: #111827;
            color: #e5e7eb;
            border: 1px solid #334155;
            border-radius: 6px;
            padding: 0.45rem 0.6rem;
            font-size: 0.95rem;
        }

        button {
            cursor: pointer;
        }

        button:hover {
            background: #1f2937;
        }

        #chart {
            width: 100%;
            height: 650px;
            position: relative;
            border: 1px solid #1e293b;
            border-radius: 8px;
            overflow: hidden;
        }

        #tooltip {
            position: absolute;
            display: none;
            pointer-events: none;
            z-index: 20;
            min-width: 190px;
            background: rgba(15, 23, 42, 0.95);
            border: 1px solid #334155;
            border-radius: 6px;
            padding: 0.55rem 0.65rem;
            font-size: 0.88rem;
            line-height: 1.35;
            box-shadow: 0 8px 24px rgba(0, 0, 0, 0.35);
        }

        #status {
            margin-top: 0.75rem;
            color: #94a3b8;
            font-size: 0.95rem;
        }

        .checkbox {
            display: inline-flex;
            align-items: center;
            gap: 0.45rem;
        }

        .muted {
            color: #94a3b8;
        }
    </style>
</head>
<body>
    <div class="wrap">
        <h1>CoinGecko Chart</h1>

        <div class="toolbar">
            <label>
                Coin
                <select id="coin">
                    <option value="bitcoin">Bitcoin</option>
                    <option value="litecoin">Litecoin</option>
                    <option value="dogecoin">Dogecoin</option>
                </select>
            </label>

            <label>
                Currency
                <select id="currency">
                    <option value="usd">USD</option>
                    <option value="cad">CAD</option>
                </select>
            </label>

            <label>
                Range
                <select id="days">
                    <option value="1">1 day</option>
                    <option value="7" selected>7 days</option>
                    <option value="30">30 days</option>
                    <option value="90">90 days</option>
                    <option value="365">365 days</option>
                </select>
            </label>

            <label>
                Mode
                <select id="mode">
                    <option value="candles" selected>Candlestick</option>
                    <option value="line">Line</option>
                    <option value="both">Candles + Line</option>
                </select>
            </label>

            <label class="checkbox">
                <input type="checkbox" id="wicks" checked>
                Wicks / double-ended sticks
            </label>

            <button id="load">Load</button>
        </div>

        <div class="muted">
            Wheel zoom and drag pan are enabled. Hover for price / OHLC details.
        </div>

        <div id="chart">
            <div id="tooltip"></div>
        </div>

        <div id="status">Ready.</div>
    </div>

    <script src="https://unpkg.com/lightweight-charts@3.8.0/dist/lightweight-charts.standalone.production.js"></script>

    <script>
        (function () {
            const chartContainer = document.getElementById('chart');
            const tooltip = document.getElementById('tooltip');
            const statusEl = document.getElementById('status');

            let chart = null;
            let lineSeries = null;
            let candleSeries = null;

            function el(id) {
                return document.getElementById(id);
            }

            function setStatus(text) {
                statusEl.textContent = text;
            }

            function apiUrl(type) {
                return '?api=1&type=' + encodeURIComponent(type) +
                    '&coin=' + encodeURIComponent(el('coin').value) +
                    '&currency=' + encodeURIComponent(el('currency').value) +
                    '&days=' + encodeURIComponent(el('days').value);
            }

            async function fetchJson(url) {
                const response = await fetch(url, {
                    cache: 'no-store'
                });

                const json = await response.json();

                if (!json.ok) {
                    throw new Error(json.error || ('HTTP ' + response.status));
                }

                return json;
            }

            function formatPrice(value) {
                const num = Number(value);

                if (!isFinite(num)) {
                    return '';
                }

                let decimals = 2;

                if (num < 0.001) {
                    decimals = 8;
                } else if (num < 1) {
                    decimals = 6;
                }

                return num.toFixed(decimals);
            }

            function formatTime(time) {
                const date = new Date(time * 1000);
                return date.toLocaleString();
            }

            async function loadData() {
                if (typeof LightweightCharts === 'undefined') {
                    setStatus('Chart library failed to load. Check your internet connection or host lightweight-charts locally.');
                    return;
                }

                const mode = el('mode').value;

                el('wicks').disabled = (mode === 'line');

                setStatus('Loading...');

                try {
                    let lineData = [];
                    let candleData = [];

                    if (mode === 'line') {
                        const json = await fetchJson(apiUrl('line'));
                        lineData = json.data;
                    } else if (mode === 'candles') {
                        const json = await fetchJson(apiUrl('candles'));
                        candleData = json.data;
                    } else if (mode === 'both') {
                        const [lineJson, candleJson] = await Promise.all([
                            fetchJson(apiUrl('line')),
                            fetchJson(apiUrl('candles'))
                        ]);

                        lineData = lineJson.data;
                        candleData = candleJson.data;
                    }

                    renderChart(mode, lineData, candleData);

                    setStatus('Loaded ' + mode + ' data.');
                } catch (error) {
                    console.error(error);
                    setStatus('Error: ' + error.message);
                }
            }

            function renderChart(mode, lineData, candleData) {
                if (chart) {
                    chart.remove();
                    chart = null;
                    lineSeries = null;
                    candleSeries = null;
                }

                tooltip.style.display = 'none';

                chart = LightweightCharts.createChart(chartContainer, {
                    width: chartContainer.clientWidth,
                    height: chartContainer.clientHeight,
                    layout: {
                        backgroundColor: '#0f172a',
                        textColor: '#e5e7eb'
                    },
                    grid: {
                        vertLines: {
                            color: '#1e293b'
                        },
                        horzLines: {
                            color: '#1e293b'
                        }
                    },
                    crosshair: {
                        mode: LightweightCharts.CrosshairMode.Normal
                    },
                    timeScale: {
                        timeVisible: true,
                        secondsVisible: false,
                        borderColor: '#334155'
                    },
                    rightPriceScale: {
                        borderColor: '#334155'
                    }
                });

                if (mode === 'candles' || mode === 'both') {
                    candleSeries = chart.addCandlestickSeries({
                        upColor: '#22c55e',
                        downColor: '#ef4444',
                        borderVisible: false,
                        wickUpColor: '#22c55e',
                        wickDownColor: '#ef4444'
                    });

                    candleSeries.setData(candleData);
                    applyWickSetting();
                }

                if (mode === 'line' || mode === 'both') {
                    lineSeries = chart.addLineSeries({
                        color: '#38bdf8',
                        lineWidth: 2,
                        crosshairMarkerVisible: true
                    });

                    lineSeries.setData(lineData);
                }

                chart.timeScale().fitContent();

                setupTooltip();
            }

            function applyWickSetting() {
                if (!candleSeries) {
                    return;
                }

                const visible = el('wicks').checked;

                const options = {
                    wickVisible: visible
                };

                if (visible) {
                    options.wickUpColor = '#22c55e';
                    options.wickDownColor = '#ef4444';
                } else {
                    options.wickUpColor = 'rgba(0,0,0,0)';
                    options.wickDownColor = 'rgba(0,0,0,0)';
                }

                candleSeries.applyOptions(options);
            }

            function setupTooltip() {
                if (!chart) {
                    return;
                }

                chart.subscribeCrosshairMove(function (param) {
                    if (
                        !param ||
                        !param.time ||
                        !param.point ||
                        param.point.x < 0 ||
                        param.point.y < 0
                    ) {
                        tooltip.style.display = 'none';
                        return;
                    }

                    let html = '';

                    const timeText = formatTime(param.time);

                    if (candleSeries) {
                        const candle = param.seriesData.get(candleSeries);

                        if (candle && candle.open !== undefined) {
                            html =
                                '<div><strong>' + timeText + '</strong></div>' +
                                '<div>Open: ' + formatPrice(candle.open) + '</div>' +
                                '<div>High: ' + formatPrice(candle.high) + '</div>' +
                                '<div>Low: ' + formatPrice(candle.low) + '</div>' +
                                '<div>Close: ' + formatPrice(candle.close) + '</div>';
                        }
                    }

                    if (!html && lineSeries) {
                        const line = param.seriesData.get(lineSeries);

                        if (line && line.value !== undefined) {
                            html =
                                '<div><strong>' + timeText + '</strong></div>' +
                                '<div>Price: ' + formatPrice(line.value) + '</div>';
                        }
                    }

                    if (!html) {
                        tooltip.style.display = 'none';
                        return;
                    }

                    tooltip.innerHTML = html;
                    tooltip.style.display = 'block';

                    const width = chartContainer.clientWidth;
                    const height = chartContainer.clientHeight;

                    let left = param.point.x + 25;
                    let top = param.point.y + 25;

                    if (left > width - 240) {
                        left = param.point.x - 240;
                    }

                    if (top > height - 140) {
                        top = param.point.y - 140;
                    }

                    tooltip.style.left = Math.max(8, left) + 'px';
                    tooltip.style.top = Math.max(8, top) + 'px';
                });
            }

            function setupEvents() {
                ['coin', 'currency', 'days', 'mode'].forEach(function (id) {
                    el(id).addEventListener('change', loadData);
                });

                el('load').addEventListener('click', loadData);

                el('wicks').addEventListener('change', applyWickSetting);

                window.addEventListener('resize', function () {
                    if (chart) {
                        chart.applyOptions({
                            width: chartContainer.clientWidth
                        });
                    }
                });
            }

            setupEvents();
            loadData();
        })();
    </script>
</body>
</html>
    <?php
}