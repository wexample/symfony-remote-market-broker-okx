## Configuration

```yaml
wexample_symfony_remote_market_broker_okx:
    url: 'https://eea.okx.com'   # default https://www.okx.com
    api_key: '%env(OKX_API_KEY)%'
    api_secret: '%env(OKX_API_SECRET)%'
    api_passphrase: '%env(OKX_API_PASSPHRASE)%'
```

Without configuration, every value comes from the environment: `url` from `OKX_API_URL` too, else its default.

The three credentials default to the `OKX_API_KEY`, `OKX_API_SECRET` and `OKX_API_PASSPHRASE` environment variables. One missing, the broker's status reads Unconfigured and every reading of the account throws `BrokerNotConfiguredException`, a `BrokerException`.

`options` takes php-api's `ClientOptions`, as every remote of symfony-remote does (`timeout`, in seconds). A signed request is signed once: keep `retries` at zero, or its delay short.

An account opened in the European Economic Area answers on `https://eea.okx.com` only: `www.okx.com` answers `50119 API key doesn't exist` for its key.

## What it reads

`OkxBroker` (named `okx`) is a balance, position and fill reader:

- `readBalance()`: OKX's `totalEq`, in US dollars — every currency the account holds, at OKX's prices.
- `readPositions()`: its derivatives' positions — swaps, futures, options, margin —, the side from the mode they are held in; what it holds on spot is in its balance.
- `readFills($from, $to)`: every kind of instrument, page after page, oldest first; three months back at most, OKX's limit. The fee is turned to `AccountFill`'s sign: OKX says a charge negative.

`checkStatus()` reads the account's configuration: up, and said so when the key may trade or withdraw.

## Fees, prices, paper

- `readFees($kind)`: the account's own tier (`/account/trade-fee`) on spot, perpetuals and futures, its sign turned over; a contract margined in USDT gives its own rates. A European account's fees are not the international site's (spot 0.20 % maker, 0.35 % taker at the first level, read in December 2026).
- `readPrice($symbol)`: the market's last trade (`/market/ticker`), public, asked without signing.

Both readable, the account has its paper twin `okx_paper` (`PaperBrokerFactory`). A perpetual's quantity is counted there in units of what its price quotes, not in OKX's contracts.
