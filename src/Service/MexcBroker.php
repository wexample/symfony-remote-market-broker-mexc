<?php

namespace Wexample\SymfonyRemoteMarketBrokerMexc\Service;

use DateTimeImmutable;
use DateTimeInterface;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Wexample\PhpRemote\Class\RemoteStatus;
use Wexample\PhpRemote\Interface\RemoteInterface;
use Wexample\SymfonyRemoteMarketBroker\Class\AccountBalance;
use Wexample\SymfonyRemoteMarketBroker\Class\AccountFill;
use Wexample\SymfonyRemoteMarketBroker\Class\BrokerFees;
use Wexample\SymfonyRemoteMarketBroker\Class\ListedMarket;
use Wexample\SymfonyRemoteMarketBroker\Enum\FillSide;
use Wexample\SymfonyRemoteMarketBroker\Enum\MarketKind;
use Wexample\SymfonyRemoteMarketBroker\Exception\BrokerException;
use Wexample\SymfonyRemoteMarketBroker\Exception\BrokerNotConfiguredException;
use Wexample\SymfonyRemoteMarketBroker\Helper\DecimalHelper;
use Wexample\SymfonyRemoteMarketBroker\Interface\AccountBalanceReaderInterface;
use Wexample\SymfonyRemoteMarketBroker\Interface\FeeReaderInterface;
use Wexample\SymfonyRemoteMarketBroker\Interface\FillReaderInterface;
use Wexample\SymfonyRemoteMarketBroker\Interface\MarketListReaderInterface;
use Wexample\SymfonyRemoteMarketBroker\Interface\PriceReaderInterface;

/**
 * A MEXC account. Its markets' fees and prices are public and read without a
 * key: spot ones on `api.mexc.com` (`BTCUSDT`), perpetuals on
 * `contract.mexc.com` (`BTC_USDT`, the underscore telling them apart).
 *
 * With a read-only key, its spot account is read: MEXC gives no total, so its
 * worth is each asset held — free and locked — at its price in USDT, summed;
 * an asset without a USDT market counts for nothing and is named in the
 * balance's data. Its fills are asked a market at a time, MEXC's API asking
 * for the symbol: those of the assets it still holds, against USDT. Its
 * futures account is not read.
 *
 * Its markets are public too: its spot pairs open to trading (`exchangeInfo`),
 * their smallest order in the quote, and its perpetuals open, in contracts
 * brought to their asset.
 */
class MexcBroker implements AccountBalanceReaderInterface, FillReaderInterface, FeeReaderInterface, PriceReaderInterface, MarketListReaderInterface, RemoteInterface
{
    public const string DEFAULT_URL = 'https://api.mexc.com';

    public const string CONTRACT_URL = 'https://contract.mexc.com';

    /** What its worth is counted in, and what counts for one of it. */
    private const string QUOTE = 'USDT';

    private const array DOLLARS = ['USDT', 'USDC'];

    /** The markets its fees are read on: every market of a kind is charged alike, a promotion aside. */
    private const string SPOT_REFERENCE = 'BTCUSDT';

    private const string PERPETUAL_REFERENCE = 'BTC_USDT';

    public function __construct(
        private readonly ?HttpClientInterface $httpClient = null,
        private readonly string $url = self::DEFAULT_URL,
        private readonly ?string $apiKey = null,
        private readonly ?string $apiSecret = null,
    ) {
    }

    public function getName(): string
    {
        return 'mexc';
    }

    public function getKey(): string
    {
        return 'market_broker_mexc';
    }

    public function getLabel(): string
    {
        return 'MEXC account';
    }

    public function checkStatus(): RemoteStatus
    {
        if (! $this->isConfigured()) {
            return RemoteStatus::unconfigured('No MEXC API key or secret: fees and prices only.');
        }
        $account = $this->signed('/api/v3/account');

        // A key that may trade or withdraw works as well, but holds more than this needs.
        return ($account['canTrade'] ?? false) || ($account['canWithdraw'] ?? false)
            ? RemoteStatus::up('The key may do more than read.')
            : RemoteStatus::up();
    }

    public function readBalance(): AccountBalance
    {
        $held = $this->held();
        $prices = array_column($this->request($this->url, '/api/v3/ticker/price'), 'price', 'symbol');
        $equity = 0.0;
        $unpriced = [];
        foreach ($held as $asset => $amount) {
            $price = in_array($asset, self::DOLLARS, true) ? 1.0 : (isset($prices[$asset.self::QUOTE]) ? (float) $prices[$asset.self::QUOTE] : null);
            if (null === $price) {
                $unpriced[] = $asset;

                continue;
            }
            $equity += ($amount['free'] + $amount['locked']) * $price;
        }

        return new AccountBalance(
            DecimalHelper::fromFloat($equity),
            self::QUOTE,
            DecimalHelper::fromFloat($held[self::QUOTE]['free'] ?? 0.0),
            new DateTimeImmutable(),
            ['assets' => array_keys($held), 'unpriced' => $unpriced],
        );
    }

    public function readFills(
        DateTimeInterface $from,
        ?DateTimeInterface $to = null
    ): iterable {
        $fills = [];
        foreach (array_keys($this->held()) as $asset) {
            if (in_array($asset, self::DOLLARS, true)) {
                continue;
            }
            $trades = $this->signed('/api/v3/myTrades', array_filter([
                'symbol' => $asset.self::QUOTE,
                'startTime' => (int) $from->format('Uv'),
                'endTime' => null === $to ? null : (int) $to->format('Uv'),
                'limit' => 1000,
            ]));
            foreach ($trades as $trade) {
                $milliseconds = (int) $trade['time'];
                $fills[] = new AccountFill(
                    $trade['symbol'].':'.$trade['id'],
                    $trade['symbol'],
                    ($trade['isBuyer'] ?? false) ? FillSide::Buy : FillSide::Sell,
                    (string) $trade['qty'],
                    (string) $trade['price'],
                    (string) ($trade['commission'] ?? '0'),
                    $trade['commissionAsset'] ?? self::QUOTE,
                    DateTimeImmutable::createFromFormat('U.v', sprintf('%d.%03d', intdiv($milliseconds, 1000), $milliseconds % 1000)),
                    isset($trade['orderId']) ? (string) $trade['orderId'] : null,
                    null,
                    $trade,
                );
            }
        }
        usort($fills, static fn (AccountFill $first, AccountFill $second): int => $first->dateExecuted <=> $second->dateExecuted);

        return $fills;
    }

    public function readMarkets(): array
    {
        $markets = [];
        foreach ($this->request($this->url, '/api/v3/exchangeInfo')['symbols'] ?? [] as $pair) {
            if ('1' !== (string) ($pair['status'] ?? '') || ! ($pair['isSpotTradingAllowed'] ?? false)) {
                continue;
            }
            // MEXC names the smallest order's value, in the quote, its quote amount's precision.
            $markets[] = new ListedMarket($pair['symbol'], $pair['baseAsset'], $pair['quoteAsset'], MarketKind::Spot, self::decimal($pair['quoteAmountPrecision'] ?? null), null, self::decimal($pair['baseSizePrecision'] ?? null), data: $pair);
        }
        foreach ($this->request(self::CONTRACT_URL, '/api/v1/contract/detail')['data'] ?? [] as $contract) {
            if (0 !== (int) ($contract['state'] ?? -1)) {
                continue;
            }
            $size = (float) ($contract['contractSize'] ?? 1);
            $markets[] = new ListedMarket(
                $contract['symbol'],
                $contract['baseCoin'],
                $contract['quoteCoin'],
                MarketKind::Perpetual,
                null,
                DecimalHelper::fromFloat((float) ($contract['minVol'] ?? 0) * $size),
                DecimalHelper::fromFloat((float) ($contract['volUnit'] ?? 0) * $size),
                isset($contract['priceUnit']) ? DecimalHelper::fromFloat((float) $contract['priceUnit']) : null,
                isset($contract['maxLeverage']) ? (float) $contract['maxLeverage'] : null,
                $contract,
            );
        }

        return $markets;
    }

    /** A decimal MEXC sends, or null for the empty text it sends for a value it has not. */
    private static function decimal(mixed $value): ?string
    {
        return null === $value || '' === $value ? null : (string) $value;
    }

    public function readFees(MarketKind $kind): BrokerFees
    {
        if (MarketKind::Spot === $kind) {
            $market = $this->request($this->url, '/api/v3/exchangeInfo', ['symbol' => self::SPOT_REFERENCE])['symbols'][0]
                ?? throw new BrokerException('MEXC answered no spot market.');

            return new BrokerFees((float) $market['makerCommission'], (float) $market['takerCommission'], self::QUOTE);
        }
        if (MarketKind::Perpetual === $kind) {
            $contract = $this->request(self::CONTRACT_URL, '/api/v1/contract/detail', ['symbol' => self::PERPETUAL_REFERENCE])['data']
                ?? throw new BrokerException('MEXC answered no contract.');

            return new BrokerFees((float) $contract['makerFeeRate'], (float) $contract['takerFeeRate'], self::QUOTE);
        }

        throw new BrokerException(sprintf('MEXC trades spot and perpetuals, not %s markets.', $kind->value));
    }

    public function readPrice(string $symbol): string
    {
        // A perpetual is `BTC_USDT`; a spot market `BTCUSDT`.
        if (str_contains($symbol, '_')) {
            $price = $this->request(self::CONTRACT_URL, '/api/v1/contract/ticker', ['symbol' => $symbol])['data']['lastPrice'] ?? null;

            return null === $price ? throw new BrokerException(sprintf('MEXC has no contract %s.', $symbol)) : DecimalHelper::fromFloat((float) $price);
        }

        return (string) ($this->request($this->url, '/api/v3/ticker/price', ['symbol' => $symbol])['price']
            ?? throw new BrokerException(sprintf('MEXC has no market %s.', $symbol)));
    }

    /**
     * @return array<string, array{free: float, locked: float}> what the spot account holds, by asset, nothing left out but what is zero
     */
    private function held(): array
    {
        $held = [];
        foreach ($this->signed('/api/v3/account')['balances'] ?? [] as $balance) {
            $free = (float) $balance['free'];
            $locked = (float) $balance['locked'];
            if ($free + $locked > 0) {
                $held[$balance['asset']] = ['free' => $free, 'locked' => $locked];
            }
        }

        return $held;
    }

    /**
     * A GET signed with the key's secret: its query, a timestamp included, hashed.
     *
     * @param array<string, scalar> $query
     *
     * @return array<mixed>
     *
     * @throws BrokerException unconfigured, out of reach, or refused
     */
    private function signed(
        string $path,
        array $query = []
    ): array {
        if (! $this->isConfigured()) {
            throw new BrokerNotConfiguredException('MEXC is not configured: an API key and its secret are needed to read the account.');
        }
        $query['timestamp'] = (int) (microtime(true) * 1000);
        $text = http_build_query($query);

        return $this->request($this->url, $path.'?'.$text.'&signature='.hash_hmac('sha256', $text, (string) $this->apiSecret), [], ['X-MEXC-APIKEY' => $this->apiKey]);
    }

    /**
     * @param array<string, scalar> $query
     * @param array<string, string> $headers
     *
     * @return array<mixed>
     *
     * @throws BrokerException out of reach, or refused
     */
    private function request(
        string $url,
        string $path,
        array $query = [],
        array $headers = []
    ): array {
        if (null === $this->httpClient) {
            throw new BrokerException('MEXC cannot be asked: no HTTP client.');
        }

        try {
            $response = $this->httpClient->request('GET', rtrim($url, '/').$path, ['query' => $query, 'headers' => $headers]);
            if (200 !== $response->getStatusCode()) {
                throw new BrokerException(sprintf('MEXC refused %s: HTTP %d %s', strstr($path.'?', '?', true), $response->getStatusCode(), $response->getContent(false)));
            }

            return $response->toArray();
        } catch (ExceptionInterface $exception) {
            throw new BrokerException('MEXC is out of reach: '.$exception->getMessage(), 0, $exception);
        }
    }

    private function isConfigured(): bool
    {
        return null !== $this->httpClient && '' !== (string) $this->apiKey && '' !== (string) $this->apiSecret;
    }
}
