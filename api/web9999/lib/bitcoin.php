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

/** Bitcoin's target block interval, in seconds, for the hashrate estimate. */
const WEB9999_BITCOIN_BLOCK_SECONDS = 600.0;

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

    $body = false;
    $status = 0;
    if (function_exists('curl_init')) {
        $handle = curl_init($url);
        if ($handle === false) {
            throw new RuntimeException('the Bitcoin RPC request could not start');
        }
        curl_setopt_array($handle, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => WEB9999_FETCH_TIMEOUT,
            CURLOPT_TIMEOUT => WEB9999_FETCH_TIMEOUT,
            CURLOPT_USERAGENT => 'lovewebconnection/1.0 (+php web9999 coins)',
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $payload,
        ]);
        $body = curl_exec($handle);
        $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        curl_close($handle);
    } else {
        $context = stream_context_create([
            'http' => [
                'method' => 'POST',
                'header' => implode("\r\n", $headers) . "\r\nUser-Agent: lovewebconnection/1.0\r\n",
                'content' => $payload,
                'timeout' => WEB9999_FETCH_TIMEOUT,
                'ignore_errors' => true,
                'follow_location' => 0,
            ],
        ]);
        $body = @file_get_contents($url, false, $context);
        foreach ($http_response_header ?? [] as $line) {
            if (preg_match('#^HTTP/\S+\s+(\d{3})#', $line, $match) === 1) {
                $status = (int) $match[1];
            }
        }
    }
    if (!is_string($body) || $body === '') {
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
    $url = 'https://api.coingecko.com/api/v3/simple/price?ids=bitcoin&vs_currencies=usd&include_market_cap=true';
    $data = web9999_json($url);
    $row = is_array($data) ? ($data['bitcoin'] ?? null) : null;
    if (!is_array($row)) {
        return ['price_usd' => null, 'market_cap_usd' => null];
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
