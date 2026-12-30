<?php
declare(strict_types=1);

/**
 * Bitcoin mainnet coin stats from Tatum's Bitcoin JSON-RPC gateway.
 *
 * Loaded by api/web9999/coins.php beside lib/coins.php. The shared helpers
 * (web9999_json, web9999_decimal, web9999_integer) and WEB9999_FETCH_TIMEOUT
 * come from lib/coins.php.
 */

/** Tatum's Bitcoin mainnet JSON-RPC gateway. */
const WEB9999_BITCOIN_RPC = 'https://bitcoin-mainnet.gateway.tatum.io';

/** CoinGecko's simple price route for Bitcoin. */
const WEB9999_BITCOIN_QUOTE = 'https://api.coingecko.com/api/v3/simple/price?ids=bitcoin&vs_currencies=usd&include_market_cap=true';

/** Bitcoin's target block interval, in seconds, for the hashrate estimate. */
const WEB9999_BITCOIN_BLOCK_SECONDS = 600.0;

/**
 * Replace the HTTP transport for tests, or pass null to clear it.
 *
 * @param null|callable(string, string, ?string, array<int, string>): array{status: int, body: string} $transport
 * @return null|callable(string, string, ?string, array<int, string>): array{status: int, body: string}
 */
function web9999_bitcoin_transport(?callable $transport = null): ?callable
{
    static $current = null;
    if (func_num_args() > 0) {
        $current = $transport;
    }
    return $current;
}

/**
 * Send one HTTP request to Tatum or CoinGecko.
 *
 * Tests replace this through web9999_bitcoin_transport() so no network call is made.
 *
 * @param list<string> $headers
 * @return array{status: int, body: string}
 */
function web9999_bitcoin_http(string $method, string $url, ?string $payload, array $headers): array
{
    $override = web9999_bitcoin_transport();
    if ($override !== null) {
        $answer = $override($method, $url, $payload, $headers);
        if (!is_array($answer) || !isset($answer['status'], $answer['body']) || !is_string($answer['body'])) {
            throw new RuntimeException('the Bitcoin HTTP transport returned an invalid answer');
        }
        return ['status' => (int) $answer['status'], 'body' => $answer['body']];
    }

    $body = false;
    $status = 0;
    if (function_exists('curl_init')) {
        $handle = curl_init($url);
        if ($handle === false) {
            throw new RuntimeException('the Bitcoin request could not start');
        }
        $options = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => $method === 'GET',
            CURLOPT_CONNECTTIMEOUT => WEB9999_FETCH_TIMEOUT,
            CURLOPT_TIMEOUT => WEB9999_FETCH_TIMEOUT,
            CURLOPT_USERAGENT => 'lovewebconnection/1.0 (+php web9999 coins)',
            CURLOPT_HTTPHEADER => $headers,
        ];
        if ($method === 'GET') {
            $options[CURLOPT_ENCODING] = '';
        }
        if ($payload !== null) {
            $options[CURLOPT_POST] = true;
            $options[CURLOPT_POSTFIELDS] = $payload;
        }
        curl_setopt_array($handle, $options);
        $body = curl_exec($handle);
        $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        curl_close($handle);
    } else {
        $options = [
            'method' => $method,
            'header' => implode("\r\n", $headers) . "\r\nUser-Agent: lovewebconnection/1.0\r\n",
            'timeout' => WEB9999_FETCH_TIMEOUT,
            'ignore_errors' => true,
            'follow_location' => 0,
        ];
        if ($payload !== null) {
            $options['content'] = $payload;
        }
        $context = stream_context_create(['http' => $options]);
        $body = @file_get_contents($url, false, $context);
        foreach ($http_response_header ?? [] as $line) {
            if (preg_match('#^HTTP/\S+\s+(\d{3})#', $line, $match) === 1) {
                $status = (int) $match[1];
            }
        }
    }
    return ['status' => $status, 'body' => is_string($body) ? $body : ''];
}

/**
 * One JSON-RPC call to the Tatum Bitcoin mainnet gateway.
 *
 * Only read-only chain methods are used: getblockchaininfo and getmempoolinfo.
 * TATUM_API_KEY is sent as x-api-key when set; the gateway also answers a small
 * number of anonymous calls per minute.
 *
 * @param list<mixed> $params
 * @return array<string, mixed>
 */
function web9999_bitcoin_rpc(string $method, array $params = []): array
{
    $url = WEB9999_BITCOIN_RPC;
    $payload = json_encode(
        ['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => $params],
        JSON_UNESCAPED_SLASHES,
    );
    if (!is_string($payload)) {
        throw new RuntimeException('could not encode the Bitcoin RPC request');
    }
    $headers = [
        'Accept: application/json',
        'Content-Type: application/json',
        'Content-Length: ' . strlen($payload),
    ];
    $key = getenv('TATUM_API_KEY');
    if (is_string($key) && trim($key) !== '') {
        $headers[] = 'x-api-key: ' . trim($key);
    }

    $response = web9999_bitcoin_http('POST', $url, $payload, $headers);
    $body = $response['body'];
    $status = $response['status'];
    if ($body === '') {
        throw new RuntimeException('the Bitcoin RPC did not answer');
    }
    if ($status < 200 || $status >= 300) {
        throw new RuntimeException('the Bitcoin RPC answered HTTP ' . $status);
    }
    $decoded = json_decode($body, true);
    if (!is_array($decoded)) {
        throw new RuntimeException('the Bitcoin RPC sent something that is not JSON');
    }
    if (isset($decoded['error']) && $decoded['error'] !== null) {
        $error = $decoded['error'];
        $message = is_array($error) ? ($error['message'] ?? 'request failed') : $error;
        throw new RuntimeException('the Bitcoin RPC returned an error: ' . (string) $message);
    }
    if (!isset($decoded['result']) || !is_array($decoded['result'])) {
        throw new RuntimeException('the Bitcoin RPC answer has no result for ' . $method);
    }
    return $decoded['result'];
}

/**
 * Price and market cap from CoinGecko, or null fields when it does not answer.
 *
 * @return array{price_usd: ?float, market_cap_usd: ?float}
 */
function web9999_bitcoin_market_quote(): array
{
    $empty = ['price_usd' => null, 'market_cap_usd' => null];
    try {
        $response = web9999_bitcoin_http('GET', WEB9999_BITCOIN_QUOTE, null, ['Accept: application/json']);
    } catch (Throwable $ignored) {
        return $empty;
    }
    if ($response['status'] < 200 || $response['status'] >= 300) {
        return $empty;
    }
    $data = json_decode($response['body'], true);
    $row = is_array($data) ? ($data['bitcoin'] ?? null) : null;
    if (!is_array($row)) {
        return $empty;
    }
    return [
        'price_usd' => web9999_decimal($row['usd'] ?? null),
        'market_cap_usd' => web9999_decimal($row['usd_market_cap'] ?? null),
    ];
}

/**
 * Read Bitcoin chain stats from the Tatum Bitcoin mainnet JSON-RPC gateway.
 *
 * `getblockchaininfo` gives height and difficulty; `getmempoolinfo` gives the
 * pending transaction count. The gateway does not expose a hashrate method, so
 * the network hashrate is estimated as difficulty * 2^32 / 600, Bitcoin's
 * ten-minute target interval. Price and market cap come from CoinGecko.
 *
 * @return array{ok: bool, reading: array<string, float|int|null>, error: ?string, api_version: ?string}
 */
function web9999_bitcoin(): array
{
    try {
        $chain = web9999_bitcoin_rpc('getblockchaininfo');
        $blocks = web9999_integer($chain['blocks'] ?? null);
        if ($blocks === null || $blocks < 0) {
            throw new RuntimeException('the Bitcoin RPC answer has no valid block height');
        }
        $difficulty = web9999_decimal($chain['difficulty'] ?? null);
        if ($difficulty === null || $difficulty < 0) {
            throw new RuntimeException('the Bitcoin RPC answer has no valid difficulty');
        }
        $mempool = null;
        try {
            $pool = web9999_bitcoin_rpc('getmempoolinfo');
            $mempool = web9999_integer($pool['size'] ?? null);
            if ($mempool !== null && $mempool < 0) {
                $mempool = null;
            }
        } catch (Throwable $ignored) {
            $mempool = null;
        }
        $hashrate = $difficulty > 0
            ? $difficulty * 4294967296.0 / WEB9999_BITCOIN_BLOCK_SECONDS
            : null;
        $quote = web9999_bitcoin_market_quote();

        return [
            'ok' => true,
            'reading' => [
                'price_usd' => $quote['price_usd'] ?? null,
                'market_cap_usd' => $quote['market_cap_usd'] ?? null,
                'blocks' => $blocks,
                'transactions' => null,
                'mempool' => $mempool,
                'difficulty' => $difficulty,
                'hashrate' => $hashrate,
            ],
            'error' => null,
            'api_version' => 'bitcoin-rpc',
        ];
    } catch (Throwable $error) {
        return [
            'ok' => false,
            'reading' => [],
            'error' => substr($error->getMessage(), 0, 200),
            'api_version' => 'bitcoin-rpc',
        ];
    }
}
