# The web9999 coin feed and Loveriver

This page explains how the host coin feed at `/api/web9999/coins` gets Loveriver
data, how to set the node URL on the host, and how to refresh the feed.

The feed keeps 18 chains. Most come from Blockchair, four use their own public
providers, Bitcoin comes from Tatum's Bitcoin mainnet JSON-RPC gateway, and
`loveriver-entangle` comes from the Loveriver Entangle node's `GET /api/status`.
Its symbol is `NIGHTOWL`.

## Host settings

The PHP files read these settings on the host. They are not read from a local
`.env` file by `lwc`.

| Setting | Where it lives | Purpose |
| --- | --- | --- |
| `NIGHTOWL_NODE_URL` | PHP environment variable or server variable | Base URL of the Loveriver node |
| `WEB9999_LOVERIVER_NODE_URL` | Constant in `api/web9999/lib/coins.php` | Fallback when the host cannot set environment variables. It is empty in the repository. |
| `WEB9999_REFRESH_TOKEN` | Host environment variable, at least 16 characters | Token required for an HTTP `POST` refresh |
| `WEB9999_DB_CONFIG` | Optional host environment variable | Path to a database config file. Default: `scan/config.php` beside the account's `public_html`. |
| `TATUM_API_KEY` | Optional host environment variable | Sent as `x-api-key` to the Bitcoin RPC to raise its rate limit. |

### Bitcoin reader

Bitcoin's chain stats come from Tatum's Bitcoin mainnet JSON-RPC gateway at
`https://bitcoin-mainnet.gateway.tatum.io`:

- `getblockchaininfo` gives `blocks` (height) and `difficulty`.
- `getmempoolinfo` gives `mempool` (`size`, the pending transaction count).
- The reader estimates hashrate as `difficulty * 2^32 / 600`, using Bitcoin's
  ten-minute target block interval.
- Price and market cap still come from CoinGecko. Total transaction count stays
  `null` because the RPC does not publish it.

`TATUM_API_KEY` is optional. When set, the reader sends it as `x-api-key`.
Without a key the gateway answers a small number of anonymous calls per minute,
which is enough for one refresh every six hours.

### `NIGHTOWL_NODE_URL`

Set `NIGHTOWL_NODE_URL` to the node's base URL, **without** `/api/status`. The
reader appends `/api/status` itself.

```text
NIGHTOWL_NODE_URL=https://loveriver-node.example.org
```

A port and a path prefix are allowed, for example
`https://example.org:8443/loveriver`. The final request goes to
`https://example.org:8443/loveriver/api/status`.

The URL must follow these rules:

- Use `http` or `https`. Use `https` when the node is not on the same machine.
- Do not put a user name, password, query string, or fragment in the URL. The
  reader rejects a URL that has them.
- The node must answer with a 2xx response within 4 seconds. The reader does not
  follow redirects.
- The node must be reachable from the host that runs PHP. A node that listens
  only on `127.0.0.1` needs a reverse proxy, a tunnel, or a node on the same host.
- The status response must contain `"chainId": "loveriver-entangle-1"`.

PHP looks for the setting in this order:

1. `getenv('NIGHTOWL_NODE_URL')`
2. `$_SERVER['NIGHTOWL_NODE_URL']`
3. `WEB9999_LOVERIVER_NODE_URL` in `api/web9999/lib/coins.php`

On cPanel/Apache, a common way to set a server variable for one directory is a
`SetEnv` line in the `.htaccess` file that covers `/api/web9999`:

```apache
SetEnv NIGHTOWL_NODE_URL https://loveriver-node.example.org
```

If PHP does not see the variable on that host, set the fallback constant in the
**deployed** copy of `api/web9999/lib/coins.php`:

```php
const WEB9999_LOVERIVER_NODE_URL = 'https://loveriver-node.example.org';
```

The constant is host-specific. Keep it out of commits unless the whole
deployment should share the same URL. A missing or invalid URL returns this
stored error on the Loveriver row:

```text
NIGHTOWL_NODE_URL is not configured on this host
```

### What the reader expects and calculates

The node status JSON must include:

| Field | Requirement | Stored as |
| --- | --- | --- |
| `chainId` | Exactly `loveriver-entangle-1` | Not stored |
| `height` | Number, 0 or more | `blocks` |
| `difficulty` | Number, 0 or more | `difficulty` |
| `mempool` | Optional number, 0 or more. A negative value becomes `null`. | `mempool` |
| `blockTimeMs` | Optional number, greater than 0. Defaults to `15000`. | Used for hashrate only |

The node does not report hashrate. The reader calculates it:

```text
hashrate = difficulty / (blockTimeMs / 1000)
```

With `difficulty` 4000000 and `blockTimeMs` 15000, hashrate is about 266666.67
hashes per second (H/s). If `difficulty` is 0, hashrate is `null`.

Loveriver has no price, market cap, or transaction count in this feed. Those
fields stay `null`. A successful read stores `error = null`. A failed read
clears the numbers for that row and stores the error text instead.

## Refresh steps

A refresh updates all chains or one chain. Only the write path creates the
tables and seeds the 18 chain rows. `GET` never creates tables or inserts rows.

### 1. Deploy the feed files

Deploy these files if they are not already on the host:

- `api/web9999/coins.php`
- `api/web9999/lib/coins.php`
- `api/web9999/lib/bitcoin.php`

The database schema did not change. No SQL migration is needed.

### 2. Set the host settings

Set `NIGHTOWL_NODE_URL` as described above. Set `WEB9999_REFRESH_TOKEN` to a
random value of at least 16 characters. Do not commit the token.

If PHP cannot see `WEB9999_REFRESH_TOKEN`, an HTTP `POST` refresh returns:

```text
refresh is not configured on this host
```

A wrong or missing `X-Web9999-Token` header returns `token rejected`.

### 3. Refresh only Loveriver first

Use the token header through an environment variable, not in the command text:

```bash
curl -sS -X POST \
  'https://fiatgod.x10.mx/api/web9999/coins?chain=loveriver-entangle' \
  -H "X-Web9999-Token: $WEB9999_REFRESH_TOKEN"
```

The live path is `/api/web9999/coins`. The direct file path
`/api/web9999/coins.php` also works when the rewrite is not present.

A good answer has `ok: true`, `refreshed: 1`, `refused: 0`, and a result for
`loveriver-entangle` with `ok: true` and `error: null`:

```json
{
  "ok": true,
  "refreshed": 1,
  "refused": 0,
  "results": [
    { "chain": "loveriver-entangle", "ok": true, "error": null }
  ],
  "count": 18
}
```

If the answer has `ok: false`, read the `error` value in the result. The
common errors are listed below.

### 4. Run the full refresh, or use cron

For a full refresh over HTTP, omit `?chain=...`:

```bash
curl -sS --max-time 60 -X POST \
  'https://fiatgod.x10.mx/api/web9999/coins' \
  -H "X-Web9999-Token: $WEB9999_REFRESH_TOKEN"
```

A full refresh visits 18 chains and pauses 2 seconds between chains. The pauses
alone take 34 seconds, before network time. If the web server timeout is short,
use the CLI path or cron for a full refresh.

The CLI path needs no token and is better for cron:

```bash
php /home/<cpanel-user>/public_html/api/web9999/coins.php
php /home/<cpanel-user>/public_html/api/web9999/coins.php --chain=loveriver-entangle
```

In cPanel **Cron Jobs**, a Loveriver-only refresh every 10 minutes looks like
this:

```cron
*/10 * * * * /usr/local/bin/php /home/fiatgodx/public_html/api/web9999/coins.php --chain=loveriver-entangle >/dev/null 2>&1
```

Check the PHP path on the host before you save the cron entry.

### 5. Check the feed

Read the feed and select the Loveriver row:

```bash
curl -sS 'https://fiatgod.x10.mx/api/web9999/coins' |
  jq '{count, stale, loveriver: (.coins[] | select(.chain == "loveriver-entangle"))}'
```

Expect:

- `count` is `18`.
- `symbol` is `NIGHTOWL`.
- `blocks`, `difficulty`, and `hashrate` are numbers.
- `hashrate` is greater than 0 when difficulty is greater than 0.
- `error` is `null`.
- `read_at` is recent and `age_seconds` is small.
- `stale` is `false` when every row is fresh. A row older than 15 minutes makes
  the feed stale.

If `needs_schema` is `true`, no refresh has run yet. Run step 3 or step 4 once.

### 6. Check the mining page

Open the mining page in a browser. It reads `/api/web9999/coins` and shows the
NIGHTOWL lane and hashrate. Both `LVR` and `NIGHTOWL` map to the `NIGHTOWL PoW`
lane. If the row shows an error, compare the `error` field with the table below.

## Error messages

| Stored error or response | Cause | Fix |
| --- | --- | --- |
| `NIGHTOWL_NODE_URL is not configured on this host` | The setting is empty, unreadable, or the URL is invalid (credentials, query, fragment, or a non-http scheme). | Set `NIGHTOWL_NODE_URL` in the host environment or set the fallback constant. Remove `/api/status` from the value. |
| `the configured node is not the Loveriver Entangle chain` | The node answered, but `chainId` is not `loveriver-entangle-1`. | Point the URL at the Loveriver Entangle node. |
| `the Loveriver node did not answer` | Timeout, DNS failure, TLS failure, or an empty answer. | Check that the host can reach the node within 4 seconds. |
| `the Loveriver node answered HTTP 404` (or another status) | Wrong URL or wrong path prefix. | The base URL must not include `/api/status`. Check the path prefix. |
| `the Loveriver node sent something that is not JSON` | The endpoint did not return a JSON object. | Check that `GET <base>/api/status` returns JSON. |
| `the Loveriver node answer has no valid height` | `height` is missing or not a number of 0 or more. | Fix the node answer or point at the right node. |
| `the Loveriver node answer has no valid difficulty` | `difficulty` is missing or not a number of 0 or more. | Fix the node answer or point at the right node. |
| `not a chain this module keeps` | The `chain` query or `--chain` value is not in `web9999_chains()`. | Use `loveriver-entangle`. |
| `refresh is not configured on this host` | `WEB9999_REFRESH_TOKEN` is missing or shorter than 16 characters. | Set the token on the host. |
| `token rejected` | The `X-Web9999-Token` header is missing or does not match. | Send the same value as `WEB9999_REFRESH_TOKEN`. |
| `needs_schema: true` | The tables do not exist yet. | Run one refresh (POST or CLI). |
| `stale: true` | The newest reading is older than 15 minutes. | Run a refresh or check the cron job. |
