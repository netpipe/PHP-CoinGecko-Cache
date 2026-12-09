<?php
declare(strict_types=1);

date_default_timezone_set('UTC');

/*
|--------------------------------------------------------------------------
| Configuration
|--------------------------------------------------------------------------
*/

define('DB_DIR', __DIR__ . '/data');
define('DB_FILE', DB_DIR . '/prices.sqlite');
define('LOCK_FILE', DB_DIR . '/update.lock');

// 12 hours = 2 updates per day maximum
define('CACHE_SECONDS', 12 * 60 * 60);

// If CoinGecko fails, wait 15 minutes before trying again
define('FAIL_RETRY_SECONDS', 15 * 60);

// Optional CoinGecko API key.
// If you have a demo API key, set it here or via environment variable.
define('COINGECKO_API_KEY', getenv('COINGECKO_API_KEY') ?: '');

// Coins and currencies to fetch
define('COINS', ['bitcoin', 'litecoin', 'dogecoin']);
define('CURRENCIES', ['usd', 'cad']);

/*
|--------------------------------------------------------------------------
| Prepare data directory
|--------------------------------------------------------------------------
*/

if (!is_dir(DB_DIR)) {
    if (!mkdir(DB_DIR, 0775, true)) {
        http_response_code(500);
        exit('Unable to create data directory.');
    }
}

/*
|--------------------------------------------------------------------------
| Database functions
|--------------------------------------------------------------------------
*/

function db(): PDO
{
    static $pdo = null;

    if ($pdo === null) {
        $pdo = new PDO('sqlite:' . DB_FILE);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

        // Better concurrency for SQLite
        $pdo->query('PRAGMA journal_mode=WAL;');

        $pdo->exec('
            CREATE TABLE IF NOT EXISTS prices (
                coin TEXT NOT NULL,
                currency TEXT NOT NULL,
                price REAL NOT NULL,
                updated_at INTEGER NOT NULL,
                PRIMARY KEY (coin, currency)
            )
        ');

        $pdo->exec('
            CREATE TABLE IF NOT EXISTS meta (
                key TEXT PRIMARY KEY,
                value TEXT NOT NULL
            )
        ');
    }

    return $pdo;
}

function get_meta(PDO $pdo, string $key): ?string
{
    $stmt = $pdo->prepare('SELECT value FROM meta WHERE key = :key LIMIT 1');
    $stmt->execute([':key' => $key]);

    $value = $stmt->fetchColumn();

    return $value === false ? null : (string)$value;
}

function set_meta(PDO $pdo, string $key, string $value): void
{
    $stmt = $pdo->prepare('INSERT OR REPLACE INTO meta (key, value) VALUES (:key, :value)');
    $stmt->execute([
        ':key' => $key,
        ':value' => $value,
    ]);
}

function get_prices(PDO $pdo): array
{
    $stmt = $pdo->query('SELECT coin, currency, price, updated_at FROM prices');

    $prices = [];

    while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
        $prices[$row['coin']][$row['currency']] = $row;
    }

    return $prices;
}

function save_prices(PDO $pdo, array $freshPrices): void
{
    $now = time();

    $pdo->beginTransaction();

    try {
        $stmt = $pdo->prepare('
            INSERT OR REPLACE INTO prices (coin, currency, price, updated_at)
            VALUES (:coin, :currency, :price, :updated_at)
        ');

        foreach ($freshPrices as $coin => $currencies) {
            foreach ($currencies as $currency => $price) {
                $stmt->execute([
                    ':coin' => $coin,
                    ':currency' => $currency,
                    ':price' => $price,
                    ':updated_at' => $now,
                ]);
            }
        }

        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        throw $e;
    }
}

/*
|--------------------------------------------------------------------------
| CoinGecko API functions
|--------------------------------------------------------------------------
*/

function fetch_remote_prices(array $coins, array $currencies): ?array
{
    $url = 'https://api.coingecko.com/api/v3/simple/price?' . http_build_query([
        'ids' => implode(',', $coins),
        'vs_currencies' => implode(',', $currencies),
    ]);

    $headers = [
        'Accept: application/json',
    ];

    if (COINGECKO_API_KEY !== '') {
        $headers[] = 'x-cg-demo-api-key: ' . COINGECKO_API_KEY;
    }

    $ch = curl_init($url);

    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 10,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_USERAGENT => 'php-coingecko-price-site/1.0',
    ]);

    $response = curl_exec($ch);
    $statusCode = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $curlError = curl_error($ch);

    curl_close($ch);

    if ($response === false || $statusCode !== 200) {
        error_log(sprintf(
            'CoinGecko fetch failed. HTTP %d. cURL error: %s',
            $statusCode,
            $curlError
        ));

        return null;
    }

    $data = json_decode((string)$response, true);

    if (!is_array($data)) {
        error_log('CoinGecko returned invalid JSON.');
        return null;
    }

    $clean = [];
    $found = 0;
    $expected = count($coins) * count($currencies);

    foreach ($coins as $coin) {
        foreach ($currencies as $currency) {
            if (isset($data[$coin][$currency]) && is_numeric($data[$coin][$currency])) {
                $clean[$coin][$currency] = (float)$data[$coin][$currency];
                $found++;
            }
        }
    }

    if ($found !== $expected) {
        error_log('CoinGecko response was missing expected coin/currency prices.');
        return null;
    }

    return $clean;
}

/*
|--------------------------------------------------------------------------
| Update logic
|--------------------------------------------------------------------------
*/

function should_update(PDO $pdo): bool
{
    $now = time();

    $lastSuccess = (int)(get_meta($pdo, 'last_success') ?? 0);
    $lastAttempt = (int)(get_meta($pdo, 'last_attempt') ?? 0);

    // If a recent attempt failed, do not hammer the API.
    if ($lastAttempt > 0 && ($now - $lastAttempt) < FAIL_RETRY_SECONDS) {
        return false;
    }

    // Never fetched successfully.
    if ($lastSuccess === 0) {
        return true;
    }

    // Fetch only once every 12 hours.
    return ($now - $lastSuccess) >= CACHE_SECONDS;
}

function update_if_needed(PDO $pdo, array $coins, array $currencies): void
{
    if (!should_update($pdo)) {
        return;
    }

    $lock = fopen(LOCK_FILE, 'c');

    if (!$lock) {
        return;
    }

    /*
     * Non-blocking lock.
     *
     * Only one visitor will perform the API fetch.
     * Other visitors during the same moment will use existing cached data.
     */
    if (!flock($lock, LOCK_EX | LOCK_NB)) {
        fclose($lock);
        return;
    }

    try {
        // Re-check after acquiring the lock.
        if (!should_update($pdo)) {
            return;
        }

        set_meta($pdo, 'last_attempt', (string)time());

        $freshPrices = fetch_remote_prices($coins, $currencies);

        if ($freshPrices !== null) {
            save_prices($pdo, $freshPrices);
            set_meta($pdo, 'last_success', (string)time());
            set_meta($pdo, 'last_error', '');
        } else {
            set_meta(
                $pdo,
                'last_error',
                'CoinGecko fetch failed or returned incomplete data.'
            );
        }
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}

/*
|--------------------------------------------------------------------------
| Display helpers
|--------------------------------------------------------------------------
*/

function format_price(?array $row): string
{
    if ($row === null || !isset($row['price'])) {
        return '—';
    }

    $price = (float)$row['price'];

    // More decimals for small prices like DOGE.
    $decimals = $price < 1.0 ? 6 : 2;

    return number_format($price, $decimals);
}

/*
|--------------------------------------------------------------------------
| Load data
|--------------------------------------------------------------------------
*/

try {
    $pdo = db();

    update_if_needed($pdo, COINS, CURRENCIES);

    $prices = get_prices($pdo);
    $lastSuccess = get_meta($pdo, 'last_success');
    $lastError = get_meta($pdo, 'last_error');

    if ($lastError === '') {
        $lastError = null;
    }

    $error = null;
} catch (Throwable $e) {
    $prices = [];
    $lastSuccess = null;
    $lastError = null;
    $error = 'Unable to load prices: ' . $e->getMessage();
}

$coinNames = [
    'bitcoin' => 'Bitcoin',
    'litecoin' => 'Litecoin',
    'dogecoin' => 'Dogecoin',
];

$currencyLabels = [
    'usd' => 'USD',
    'cad' => 'CAD',
];

$firstCurrency = CURRENCIES[0];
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
            max-width: 850px;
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

        <?php if (!$error && $lastError && empty($prices)): ?>
            <div class="error">
                <?= htmlspecialchars($lastError) ?>
                <br><br>
                The first CoinGecko fetch has not succeeded yet. Check the PHP error log,
                API key, and server internet access.
            </div>
        <?php endif; ?>

        <table>
            <thead>
                <tr>
                    <th>Coin</th>

                    <?php foreach (CURRENCIES as $currency): ?>
                        <th>
                            <?= htmlspecialchars($currencyLabels[$currency] ?? strtoupper($currency)) ?>
                        </th>
                    <?php endforeach; ?>

                    <th>Updated</th>
                </tr>
            </thead>

            <tbody>
                <?php foreach (COINS as $coin): ?>
                    <tr>
                        <td>
                            <?= htmlspecialchars($coinNames[$coin] ?? $coin) ?>
                        </td>

                        <?php foreach (CURRENCIES as $currency): ?>
                            <td>
                                <?= htmlspecialchars(format_price($prices[$coin][$currency] ?? null)) ?>
                            </td>
                        <?php endforeach; ?>

                        <td>
                            <?php
                            $updatedAt = $prices[$coin][$firstCurrency]['updated_at'] ?? null;

                            echo $updatedAt
                                ? htmlspecialchars(date('Y-m-d H:i:s T', (int)$updatedAt))
                                : '—';
                            ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>

        <p class="meta">
            Last successful CoinGecko fetch:
            <?= $lastSuccess ? htmlspecialchars(date('Y-m-d H:i:s T', (int)$lastSuccess)) : 'Never' ?>.
        </p>

        <p class="meta">
            Prices are refreshed at most once every 12 hours when a visitor loads the page.
        </p>
    </div>
</body>
</html>