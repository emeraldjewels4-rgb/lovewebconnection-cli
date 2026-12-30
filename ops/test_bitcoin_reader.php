<?php
declare(strict_types=1);

/**
 * Offline tests for api/web9999/lib/bitcoin.php.
 *
 * Run from the repo root:
 *   php ops/test_bitcoin_reader.php
 */

require __DIR__ . '/../api/web9999/lib/coins.php';
require __DIR__ . '/../api/web9999/lib/bitcoin.php';

$passed = 0;
$failed = 0;

function check(string $name, bool $ok, string $detail = ''): void
{
    global $passed, $failed;
    if ($ok) {
        $passed++;
        echo "ok - {$name}\n";
        return;
    }
    $failed++;
    echo "not ok - {$name}" . ($detail === '' ? '' : " ({$detail})") . "\n";
}

function rpc_reply(array $result): array
{
    return ['status' => 200, 'body' => json_encode(['jsonrpc' => '2.0', 'id' => 1, 'result' => $result])];
}

function rpc_failure(array|string $error, int $status = 200): array
{
    return ['status' => $status, 'body' => json_encode(['jsonrpc' => '2.0', 'id' => 1, 'error' => $error])];
}

$mock = [];
$calls = [];
web9999_bitcoin_transport(static function (string $method, string $url, ?string $payload, array $headers) use (&$mock, &$calls): array {
    $calls[] = ['method' => $method, 'url' => $url, 'payload' => $payload, 'headers' => $headers];
    if ($url === WEB9999_BITCOIN_QUOTE) {
        return $mock['quote'] ?? ['status' => 200, 'body' => json_encode(['bitcoin' => ['usd' => 48661, 'usd_market_cap' => 979237789596.0049]])];
    }
    $request = json_decode((string) $payload, true);
    $rpcMethod = is_array($request) ? (string) ($request['method'] ?? '') : '';
    return $mock['rpc'][$rpcMethod] ?? rpc_reply([]);
});

$difficulty = 126670117964737.3;
$mock = ['rpc' => [
    'getblockchaininfo' => rpc_reply(['blocks' => 982285, 'difficulty' => $difficulty]),
    'getmempoolinfo' => rpc_reply(['size' => 176162]),
]];
$calls = [];
$result = web9999_bitcoin();
$reading = is_array($result['reading']) ? $result['reading'] : [];
$expectedHashrate = $difficulty * 4294967296.0 / 600.0;

check('success: ok and no error', $result['ok'] === true && $result['error'] === null);
check('getblockchaininfo: blocks and difficulty', ($reading['blocks'] ?? null) === 982285 && abs((float) ($reading['difficulty'] ?? 0) - $difficulty) < 1e-6);
check('getmempoolinfo: size', ($reading['mempool'] ?? null) === 176162);
check('transactions stays null', array_key_exists('transactions', $reading) && $reading['transactions'] === null);
check('hashrate math', isset($reading['hashrate']) && abs((float) $reading['hashrate'] - $expectedHashrate) <= max(1.0, abs($expectedHashrate) * 1e-12), 'got ' . var_export($reading['hashrate'] ?? null, true));
check('CoinGecko price and market cap', abs((float) ($reading['price_usd'] ?? 0) - 48661.0) < 1e-9 && abs((float) ($reading['market_cap_usd'] ?? 0) - 979237789596.0049) < 1e-3);
check('API version', ($result['api_version'] ?? null) === 'bitcoin-rpc');

$rpcCalls = array_values(array_filter($calls, static fn (array $call): bool => $call['url'] === WEB9999_BITCOIN_RPC));
$quoteCalls = array_values(array_filter($calls, static fn (array $call): bool => $call['url'] === WEB9999_BITCOIN_QUOTE));
$methods = array_map(static function (array $call): string {
    $request = json_decode((string) $call['payload'], true);
    return is_array($request) ? (string) ($request['method'] ?? '') : '';
}, $rpcCalls);
$envelope = json_decode((string) ($rpcCalls[0]['payload'] ?? ''), true);
check('RPC calls getblockchaininfo then getmempoolinfo', $methods === ['getblockchaininfo', 'getmempoolinfo']);
check('JSON-RPC request envelope and header', is_array($envelope) && ($envelope['jsonrpc'] ?? null) === '2.0' && ($envelope['params'] ?? null) === [] && in_array('Content-Type: application/json', $rpcCalls[0]['headers'] ?? [], true));
check('CoinGecko request is GET without a body', count($quoteCalls) === 1 && $quoteCalls[0]['method'] === 'GET' && $quoteCalls[0]['payload'] === null);

$mock = ['rpc' => ['getblockchaininfo' => rpc_failure(['code' => -32601, 'message' => 'Method not found'])]];
$result = web9999_bitcoin();
check('JSON-RPC error becomes ok:false', $result['ok'] === false && $result['reading'] === [] && str_contains((string) $result['error'], 'Method not found'));

$mock = ['rpc' => ['getblockchaininfo' => rpc_failure('bad gateway', 502)]];
$result = web9999_bitcoin();
check('HTTP error becomes ok:false', $result['ok'] === false && str_contains((string) $result['error'], 'HTTP 502'));

$mock = ['rpc' => ['getblockchaininfo' => rpc_reply(['blocks' => 982285])]];
$result = web9999_bitcoin();
check('missing difficulty is rejected', $result['ok'] === false && str_contains((string) $result['error'], 'difficulty'));

$mock = [
    'rpc' => [
        'getblockchaininfo' => rpc_reply(['blocks' => 982285, 'difficulty' => $difficulty]),
        'getmempoolinfo' => rpc_failure('mempool unavailable', 500),
    ],
    'quote' => ['status' => 503, 'body' => 'busy'],
];
$result = web9999_bitcoin();
$reading = is_array($result['reading']) ? $result['reading'] : [];
check('mempool and CoinGecko errors keep the reading', $result['ok'] === true && array_key_exists('mempool', $reading) && $reading['mempool'] === null && array_key_exists('price_usd', $reading) && $reading['price_usd'] === null && array_key_exists('market_cap_usd', $reading) && $reading['market_cap_usd'] === null);

$mock = ['rpc' => [
    'getblockchaininfo' => rpc_reply(['blocks' => 982285, 'difficulty' => 0]),
    'getmempoolinfo' => rpc_reply(['size' => 1]),
]];
$result = web9999_bitcoin();
check('zero difficulty gives null hashrate', $result['ok'] === true && array_key_exists('hashrate', $result['reading']) && $result['reading']['hashrate'] === null);

echo "\n{$passed} passed, {$failed} failed\n";
exit($failed === 0 ? 0 : 1);
