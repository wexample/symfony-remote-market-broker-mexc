## Configuration

```yaml
wexample_symfony_remote_market_broker_mexc:
    api_key: '%env(MEXC_API_KEY)%'
    api_secret: '%env(MEXC_API_SECRET)%'
```

The key defaults to the `MEXC_API_KEY` and `MEXC_API_SECRET` environment variables. Without it the account reads Unconfigured and is not read; fees and prices are, all the same.

`options` takes php-api's `ClientOptions`, as every remote of symfony-remote does (`timeout`, in seconds). A signed request is signed once: keep `retries` at zero, or its delay short.

## What it reads

`MexcBroker` (named `mexc`):

- `readFees($kind)`: public — a spot market's commissions (`exchangeInfo`, read on `BTCUSDT`), a perpetual's (`contract/detail`, on `BTC_USDT`), in USDT. A promotion on one market is not read.
- `readPrice($symbol)`: public — `BTCUSDT` on the spot API, `BTC_USDT`, the underscore telling it apart, on the contracts'.
- `readBalance()`: with the key. MEXC gives no total: each asset the spot account holds, free and locked, at its price in USDT, summed; USDT free as what is available. An asset without a USDT market counts for nothing and is named in `data['unpriced']`.
- `readFills($from, $to)`: with the key, a market at a time — MEXC asks for the symbol —: those of the assets still held, against USDT. A market left since is not read.

The futures account is not read. Fees and prices readable, the account has its paper twin `mexc_paper` (`PaperBrokerFactory`), with no key at all.
