<?php

namespace Wexample\SymfonyRemoteMarketBrokerMexc\Tests\Unit;

use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Wexample\PhpRemote\Enum\RemoteState;
use Wexample\SymfonyRemoteMarketBroker\Enum\FillSide;
use Wexample\SymfonyRemoteMarketBroker\Enum\MarketKind;
use Wexample\SymfonyRemoteMarketBroker\Exception\BrokerException;
use Wexample\SymfonyRemoteMarketBrokerMexc\Service\MexcBroker;

class MexcBrokerTest extends TestCase
{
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
