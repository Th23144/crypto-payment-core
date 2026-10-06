# Reviewed market-data providers

**Reviewed:** 2026-10-06

The quote engine requires exact decimal pricing and a provider quorum. First-party
provider adapters are deliberately narrower than the generic `http_json` adapter:
they hard-code the reviewed public endpoint host/path contract, parse the
provider's own observation timestamp, and fail closed when that timestamp is too
old or implausibly far in the future.

## Coinbase Exchange

Official contract:
https://docs.cdp.coinbase.com/api-reference/exchange-api/rest-api/products/get-product-ticker

The public product ticker endpoint is:

`GET https://api.exchange.coinbase.com/products/{product_id}/ticker`

The documented response exposes `price` as a JSON string and `time` as a
date-time string. Crypto Payment Core therefore preserves `price` as decimal
text and uses `time` as the market observation time.

Default product IDs are generated as `{ASSET}-{FIAT}` (for example
`BTC-USD`). Use `pair_map` when an exchange product name differs.

## Bitstamp

Official contract:
https://www.bitstamp.net/api/

The public market ticker endpoint is:

`GET https://www.bitstamp.net/api/v2/ticker/{market_symbol}/`

The documented response exposes `last` and Unix-second `timestamp` as strings.
The public markets endpoint documents symbols such as `btcusd` for BTC/USD, so
the default market-symbol rule is lowercase `{asset}{fiat}`. Use `pair_map`
when the listed market symbol differs.

## Timestamp policy

Each reviewed adapter accepts:

- `max_age_seconds`: maximum allowed age of the provider observation; default 120.
- `max_future_skew_seconds`: tolerated clock skew into the future; default 30.

An older observation is rejected as `stale_observation`. A timestamp beyond the
future-skew window is rejected as `future_observation`. These are provider
rejections, not warnings: the rejected observation does not participate in
median or outlier calculations.

If timestamp rejection reduces successful sources below
`CPC_QUOTE_MIN_SOURCES`, quote creation fails closed.

## Precision and trust boundary

- Provider price fields must remain JSON strings or integers.
- Binary-float JSON price fields are rejected rather than silently rounded.
- Pair-map values are validated before entering a fixed official endpoint.
- First-party adapter base URLs are not user-configurable, preventing these
  presets from becoming arbitrary-URL/SSRF primitives.
- Source snapshots store the provider's observation timestamp, not HTTP receipt
  time.

These adapters validate published API contracts with deterministic fixtures. They
do not guarantee an exchange will list every requested asset/fiat pair; a missing
market is a provider failure and normal quorum rules apply.
