<?php

namespace Wexample\SymfonyRemoteMarketBrokerMexc\Tests\Unit;

use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Wexample\PhpApi\Common\ClientOptions;
use Wexample\PhpRemote\Enum\RemoteState;
use Wexample\SymfonyRemote\Tests\Traits\TestCase\RemoteTestCaseTrait;
use Wexample\SymfonyRemoteMarketBroker\Enum\FillSide;
use Wexample\SymfonyRemoteMarketBroker\Enum\MarketKind;
use Wexample\SymfonyRemoteMarketBroker\Exception\BrokerException;
use Wexample\SymfonyRemoteMarketBroker\Exception\BrokerNotConfiguredException;
use Wexample\SymfonyRemoteMarketBrokerMexc\DependencyInjection\WexampleSymfonyRemoteMarketBrokerMexcExtension;
use Wexample\SymfonyRemoteMarketBrokerMexc\Service\MexcBroker;

class MexcBrokerTest extends TestCase
{
    use RemoteTestCaseTrait;

    public function testItFollowsTheNormOfTheRemotes(): void
    {
        $build = static fn (HttpClientInterface $client): MexcBroker => new MexcBroker($client, MexcBroker::DEFAULT_URL, 'key', 'secret', new ClientOptions(retries: 3, retryDelay: 30));

        $this->assertRemoteIsNamed($build(new MockHttpClient([])));
        $this->assertRemoteChecksOnce($build);
        $this->assertRemoteReadsUnconfigured(static fn (HttpClientInterface $client): MexcBroker => new MexcBroker($client));
    }

    public function testAServerOutOfReachIsABrokerException(): void
    {
        $client = new MockHttpClient(new MockResponse('', ['error' => 'Could not resolve host']));

        try {
            (new MexcBroker($client, MexcBroker::DEFAULT_URL, 'key', 'secret', new ClientOptions()))->readBalance();
            $this->fail('No exception.');
        } catch (BrokerException $exception) {
            $this->assertNotInstanceOf(BrokerNotConfiguredException::class, $exception);
            $this->assertSame('MEXC is out of reach: Could not resolve host', $exception->getMessage());
        }
    }

    public function testTheExtensionBuildsItFromTheBundlesConfiguration(): void
    {
        $broker = $this->buildRemoteService(new WexampleSymfonyRemoteMarketBrokerMexcExtension(), MexcBroker::class, ['options' => ['timeout' => 20]]);

        $this->assertEquals(new ClientOptions(timeout: 20), (new ReflectionProperty($broker, 'options'))->getValue($broker));
        $this->assertSame(MexcBroker::DEFAULT_URL, (new ReflectionProperty($broker, 'url'))->getValue($broker));
    }

    /** @var list<array{url: string, headers: list<string>}> */
    private array $requests = [];

    public function testTheBalanceIsEachAssetHeldAtItsPriceInUsdt(): void
    {
        $balance = $this->broker([
            ['canTrade' => false, 'balances' => [
                ['asset' => 'USDT', 'free' => '100', 'locked' => '0'],
                ['asset' => 'BTC', 'free' => '0.001', 'locked' => '0.001'],
                ['asset' => 'ODD', 'free' => '5', 'locked' => '0'],
                ['asset' => 'ETH', 'free' => '0', 'locked' => '0'],
            ]],
            [['symbol' => 'BTCUSDT', 'price' => '50000'], ['symbol' => 'ETHUSDT', 'price' => '3000']],
        ])->readBalance();

        // 100 USDT and 0.002 BTC at 50 000; ODD has no USDT market.
        $this->assertSame(['200', 'USDT', '100'], [$balance->equity, $balance->currencyCode, $balance->available]);
        $this->assertSame(['ODD'], $balance->data['unpriced']);
    }

    public function testAnAccountRequestIsSignedWithItsQuery(): void
    {
        $this->broker([['balances' => []], []])->readBalance();

        parse_str(parse_url($this->requests[0]['url'], PHP_URL_QUERY), $query);
        $this->assertSame(hash_hmac('sha256', 'timestamp='.$query['timestamp'], 'secret'), $query['signature']);
        $this->assertContains('X-MEXC-APIKEY: key', $this->requests[0]['headers']);
    }

    public function testFillsAreAskedForEachAssetHeldAgainstUsdt(): void
    {
        $fills = [...$this->broker([
            ['balances' => [['asset' => 'USDT', 'free' => '1', 'locked' => '0'], ['asset' => 'BTC', 'free' => '0.001', 'locked' => '0']]],
            [
                ['id' => '9', 'symbol' => 'BTCUSDT', 'price' => '50000', 'qty' => '0.001', 'commission' => '0.025', 'commissionAsset' => 'USDT', 'time' => 1764950400123, 'isBuyer' => true, 'orderId' => 'o1'],
                ['id' => '8', 'symbol' => 'BTCUSDT', 'price' => '49000', 'qty' => '0.002', 'commission' => '0', 'commissionAsset' => 'USDT', 'time' => 1764900000000, 'isBuyer' => false],
            ],
        ])->readFills(new DateTimeImmutable('2025-12-01'))];

        $this->assertSame(['BTCUSDT:8', 'BTCUSDT:9'], [$fills[0]->externalId, $fills[1]->externalId]);
        $this->assertSame([FillSide::Sell, FillSide::Buy], [$fills[0]->side, $fills[1]->side]);
        $this->assertSame('0.025', $fills[1]->fee);
        $this->assertStringContainsString('symbol=BTCUSDT', $this->requests[1]['url']);
    }

    public function testFeesAndPricesArePublicSpotOrPerpetualByTheSymbol(): void
    {
        $withoutKey = fn (array $answers): MexcBroker => $this->broker($answers, '', '');

        $spot = $withoutKey([['symbols' => [['symbol' => 'BTCUSDT', 'makerCommission' => '0', 'takerCommission' => '0.0005']]]])->readFees(MarketKind::Spot);
        $perpetual = $withoutKey([['success' => true, 'data' => ['makerFeeRate' => 0, 'takerFeeRate' => 0.0001]]])->readFees(MarketKind::Perpetual);
        $this->assertSame([0.0, 0.0005, 0.0, 0.0001], [$spot->makerRate, $spot->takerRate, $perpetual->makerRate, $perpetual->takerRate]);

        $this->assertSame('45998.18', $withoutKey([['symbol' => 'BTCUSDT', 'price' => '45998.18']])->readPrice('BTCUSDT'));
        $this->assertStringStartsWith('https://api.mexc.com/api/v3/ticker/price', end($this->requests)['url']);
        $this->assertSame('46082.2', $withoutKey([['success' => true, 'data' => ['lastPrice' => 46082.2]]])->readPrice('BTC_USDT'));
        $this->assertStringStartsWith('https://contract.mexc.com/api/v1/contract/ticker', end($this->requests)['url']);
    }

    public function testWithoutAKeyTheAccountIsUnconfiguredAndNotRead(): void
    {
        $broker = $this->broker([], '', '');

        $this->assertSame(RemoteState::Unconfigured, $broker->checkStatus()->state);
        $this->expectException(BrokerException::class);
        $broker->readBalance();
    }

    public function testAnUnknownMarketIsABrokerException(): void
    {
        $this->expectException(BrokerException::class);
        $this->expectExceptionMessage('HTTP 400');
        $this->broker([new MockResponse('{"code":-1121,"msg":"Invalid symbol."}', ['http_code' => 400])])->readPrice('NOPEUSDT');
    }

    public function testItsMarketsAreItsSpotPairsOpenAndItsPerpetualsInTheirAsset(): void
    {
        $markets = $this->broker([
            ['symbols' => [
                ['symbol' => 'BTCUSDT', 'status' => '1', 'isSpotTradingAllowed' => true, 'baseAsset' => 'BTC', 'quoteAsset' => 'USDT', 'quoteAmountPrecision' => '1', 'baseSizePrecision' => '0.000001'],
                ['symbol' => 'OLDUSDT', 'status' => '2', 'isSpotTradingAllowed' => true, 'baseAsset' => 'OLD', 'quoteAsset' => 'USDT'],
            ]],
            ['data' => [['symbol' => 'BTC_USDT', 'baseCoin' => 'BTC', 'quoteCoin' => 'USDT', 'contractSize' => 0.0001, 'minVol' => 1, 'volUnit' => 1, 'priceUnit' => 0.1, 'maxLeverage' => 500, 'state' => 0]]],
        ], '', '')->readMarkets();

        $this->assertCount(2, $markets);
        $this->assertSame(['BTCUSDT', MarketKind::Spot, '1', '0.000001'], [$markets[0]->symbol, $markets[0]->kind, $markets[0]->minNotional, $markets[0]->quantityStep]);
        $this->assertSame(['BTC_USDT', MarketKind::Perpetual, '0.0001', '0.1', 500.0], [$markets[1]->symbol, $markets[1]->kind, $markets[1]->minQuantity, $markets[1]->priceStep, $markets[1]->maxLeverage]);
    }

    public function testARefusalTheContractApiSaysInItsBodyIsABrokerException(): void
    {
        // As its page words an error: `success` false, a code and a message, here asked too often.
        $refusal = ['success' => false, 'code' => 510, 'message' => 'Excessive frequency of requests'];
        $spot = ['symbols' => [['symbol' => 'BTCUSDT', 'status' => '1', 'isSpotTradingAllowed' => true, 'baseAsset' => 'BTC', 'quoteAsset' => 'USDT']]];

        foreach ([
            // Not its spot pairs alone, as if it listed no perpetual any more.
            fn () => $this->broker([$spot, $refusal], '', '')->readMarkets(),
            // Not "no contract BTC_USDT".
            fn () => $this->broker([$refusal], '', '')->readPrice('BTC_USDT'),
            fn () => $this->broker([$refusal], '', '')->readFees(MarketKind::Perpetual),
        ] as $read) {
            try {
                $read();
                $this->fail('No exception.');
            } catch (BrokerException $exception) {
                $this->assertStringContainsString('510 Excessive frequency of requests', $exception->getMessage());
            }
        }
    }


    /**
     * @param list<mixed> $answers each a body to send as JSON, or a MockResponse
     */
    private function broker(array $answers, string $key = 'key', string $secret = 'secret'): MexcBroker
    {
        $client = new MockHttpClient(function (string $method, string $url, array $options) use (&$answers): MockResponse {
            $this->requests[] = ['url' => $url, 'headers' => $options['headers'] ?? []];
            $answer = array_shift($answers);

            return $answer instanceof MockResponse ? $answer : new MockResponse(json_encode($answer));
        });

        return new MexcBroker($client, MexcBroker::DEFAULT_URL, $key, $secret);
    }
}
