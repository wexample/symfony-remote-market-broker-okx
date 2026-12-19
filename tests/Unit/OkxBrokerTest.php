<?php

namespace Wexample\SymfonyRemoteMarketBrokerOkx\Tests\Unit;

use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Wexample\PhpApi\Common\ClientOptions;
use Wexample\PhpRemote\Enum\RemoteState;
use Wexample\SymfonyRemote\Tests\Traits\TestCase\RemoteTestCaseTrait;
use Wexample\SymfonyRemoteMarketBroker\Enum\FillSide;
use Wexample\SymfonyRemoteMarketBroker\Enum\MarketKind;
use Wexample\SymfonyRemoteMarketBroker\Enum\PositionMode;
use Wexample\SymfonyRemoteMarketBroker\Enum\PositionSide;
use Wexample\SymfonyRemoteMarketBroker\Enum\TransferDirection;
use Wexample\SymfonyRemoteMarketBroker\Exception\BrokerException;
use Wexample\SymfonyRemoteMarketBroker\Exception\BrokerNotConfiguredException;
use Wexample\SymfonyRemoteMarketBrokerOkx\Service\OkxBroker;

class OkxBrokerTest extends TestCase
{
    use RemoteTestCaseTrait;

    public function testItFollowsTheNormOfTheRemotes(): void
    {
        $build = static fn (HttpClientInterface $client): OkxBroker => new OkxBroker($client, 'https://eea.okx.com', 'key', 'secret', 'pass', new ClientOptions(retries: 3, retryDelay: 30));

        $this->assertRemoteIsNamed($build(new MockHttpClient([])));
        $this->assertRemoteChecksOnce($build);
        $this->assertRemoteReadsUnconfigured(static fn (HttpClientInterface $client): OkxBroker => new OkxBroker($client));
    }

    public function testAServerOutOfReachIsABrokerException(): void
    {
        $client = new MockHttpClient(new MockResponse('', ['error' => 'Could not resolve host']));

        try {
            (new OkxBroker($client, 'https://eea.okx.com', 'key', 'secret', 'pass', new ClientOptions()))->readBalance();
            $this->fail('No exception.');
        } catch (BrokerException $exception) {
            $this->assertNotInstanceOf(BrokerNotConfiguredException::class, $exception);
            $this->assertSame('OKX is out of reach: Could not resolve host', $exception->getMessage());
        }
    }

    /** @var list<array{method: string, url: string, headers: array<int, string>}> */
    private array $requests = [];

    public function testTheBalanceIsOkxsTotalEquityInDollars(): void
    {
        $balance = $this->broker([
            ['code' => '0', 'data' => [['totalEq' => '213.87', 'uTime' => '1764950400123', 'details' => []]]],
        ])->readBalance();

        $this->assertSame('213.87', $balance->equity);
        $this->assertSame('USD', $balance->currencyCode);
        $this->assertSame('2025-12-05 16:00:00.123', $balance->readAt->format('Y-m-d H:i:s.v'));
        $this->assertSame('https://eea.okx.com/api/v5/account/balance', $this->requests[0]['url']);
    }

    public function testEachRequestIsSignedWithTheSecretAndCarriesThePassphrase(): void
    {
        $this->broker([['code' => '0', 'data' => [['totalEq' => '1']]]])->readBalance();

        $headers = $this->headersOf(0);
        $expected = base64_encode(hash_hmac('sha256', $headers['ok-access-timestamp'].'GET/api/v5/account/balance', 'secret', true));
        $this->assertSame('key', $headers['ok-access-key']);
        $this->assertSame('pass', $headers['ok-access-passphrase']);
        $this->assertSame($expected, $headers['ok-access-sign']);
    }

    public function testPositionsTakeTheirSideFromTheModeTheyAreHeldIn(): void
    {
        $positions = [...$this->broker([['code' => '0', 'data' => [
            ['instId' => 'BTC-USDT-SWAP', 'pos' => '-0.02', 'posSide' => 'net', 'avgPx' => '90000', 'markPx' => '89000', 'upl' => '20', 'lever' => '3', 'ccy' => 'USDT'],
            ['instId' => 'ETH-USDT-SWAP', 'pos' => '1', 'posSide' => 'short', 'avgPx' => '3000', 'markPx' => '', 'upl' => '', 'lever' => '', 'ccy' => 'USDT'],
            ['instId' => 'SOL-USDT-SWAP', 'pos' => '0', 'posSide' => 'net'],
        ]]])->readPositions()];

        $this->assertCount(2, $positions);
        $this->assertSame([PositionSide::Short, '0.02', 3.0], [$positions[0]->side, $positions[0]->quantity, $positions[0]->leverage]);
        $this->assertSame([PositionSide::Short, null, null], [$positions[1]->side, $positions[1]->markPrice, $positions[1]->leverage]);
    }

    public function testTheAccountSaysWhichWayItHoldsPositions(): void
    {
        $this->assertSame(PositionMode::Hedge, $this->broker([['code' => '0', 'data' => [['posMode' => 'long_short_mode']]]])->readPositionMode());
        $this->assertSame('https://eea.okx.com/api/v5/account/config', $this->requests[0]['url']);
        $this->assertSame(PositionMode::Net, $this->broker([['code' => '0', 'data' => [['posMode' => 'net_mode']]]])->readPositionMode());
    }

    public function testFillsAreReadEveryKindPageAfterPageOldestFirstTheFeeTurnedOver(): void
    {
        $fill = static fn (string $id, string $ts, string $fee): array => [
            'instId' => 'BTC-USDT', 'tradeId' => $id, 'billId' => 'b'.$id, 'side' => 'buy', 'fillSz' => '0.001',
            'fillPx' => '90000', 'fee' => $fee, 'feeCcy' => 'BTC', 'ts' => $ts, 'ordId' => 'o'.$id, 'fillPnl' => '0',
        ];
        $fullPage = array_map(static fn (int $index): array => $fill((string) (200 - $index), (string) (1764950400000 - $index), '-0.000001'), range(0, 99));
        $answers = [
            ['code' => '0', 'data' => $fullPage],
            ['code' => '0', 'data' => [$fill('1', '1764800000000', '0.0000005')]],
            ['code' => '0', 'data' => []],
            ['code' => '0', 'data' => []],
            ['code' => '0', 'data' => []],
            ['code' => '0', 'data' => []],
        ];

        $fills = [...$this->broker($answers)->readFills(new DateTimeImmutable('2025-12-01'), new DateTimeImmutable('2025-12-06'))];

        $this->assertCount(101, $fills);
        $this->assertSame('SPOT:BTC-USDT:1', $fills[0]->externalId);
        $this->assertSame('-0.0000005', $fills[0]->fee);
        $this->assertSame('0.000001', $fills[1]->fee);
        $this->assertSame(FillSide::Buy, $fills[0]->side);
        // The second page asked for what is older than the first one's last bill.
        $this->assertStringContainsString('after=b101', $this->requests[1]['url']);
        $this->assertStringContainsString('instType=MARGIN', $this->requests[2]['url']);
        $this->assertStringContainsString('begin=1764547200000', $this->requests[0]['url']);
    }

    public function testTransfersAreTheDoneDepositsAndWithdrawalsOldestFirst(): void
    {
        $transfers = [...$this->broker([
            ['code' => '0', 'data' => [
                ['depId' => '7', 'ccy' => 'USDC', 'amt' => '50', 'state' => '0', 'ts' => '1764950400000', 'to' => '0xdep', 'from' => '', 'txId' => '0xwaiting'],
                ['depId' => '6', 'ccy' => 'USDT', 'amt' => '10', 'state' => '2', 'ts' => '1764900000000', 'to' => '', 'from' => 'a***@mail.com', 'txId' => ''],
                ['depId' => '5', 'ccy' => 'USDC', 'amt' => '100', 'state' => '1', 'ts' => '1764800000000', 'to' => '0xdep', 'from' => '', 'txId' => '0xin'],
            ]],
            ['code' => '0', 'data' => [
                ['wdId' => '9', 'ccy' => 'USDC', 'amt' => '40', 'fee' => '1', 'feeCcy' => 'USDC', 'state' => '-1', 'ts' => '1764940000000', 'to' => '0xelsewhere', 'txId' => ''],
                ['wdId' => '8', 'ccy' => 'TON', 'amt' => '3', 'fee' => '0.01', 'feeCcy' => 'ETH', 'state' => '2', 'ts' => '1764920000000', 'to' => 'UQton', 'txId' => 'tonhash'],
                ['wdId' => '5', 'ccy' => 'USDC', 'amt' => '30', 'fee' => '0.5', 'feeCcy' => 'USDC', 'state' => '2', 'ts' => '1764850000000', 'to' => '0xelsewhere', 'txId' => '0xout'],
            ]],
        ])->readTransfers(new DateTimeImmutable('2025-12-01'), new DateTimeImmutable('2025-12-06'))];

        $this->assertSame(['deposit:5', 'withdrawal:5', 'deposit:6', 'withdrawal:8'], array_map(static fn ($transfer): string => $transfer->externalId, $transfers));
        $this->assertSame([TransferDirection::In, '100', 'USDC', '0', '0xdep', '0xin'], [$transfers[0]->direction, $transfers[0]->amount, $transfers[0]->currencyCode, $transfers[0]->fee, $transfers[0]->address, $transfers[0]->txId]);
        $this->assertSame([TransferDirection::Out, '30', '0.5', '0xelsewhere', '0xout'], [$transfers[1]->direction, $transfers[1]->amount, $transfers[1]->fee, $transfers[1]->address, $transfers[1]->txId]);
        // From another OKX account: no chain, the sender as address.
        $this->assertSame(['a***@mail.com', null], [$transfers[2]->address, $transfers[2]->txId]);
        // A fee paid in another currency is left in the data.
        $this->assertSame('0', $transfers[3]->fee);
        $this->assertSame('2025-12-05 07:33:20.000', $transfers[3]->occurredAt->format('Y-m-d H:i:s.v'));
        $this->assertStringContainsString('/api/v5/asset/deposit-history?before=1764547199999&after=1764979200001&limit=100', $this->requests[0]['url']);
        $this->assertStringContainsString('/api/v5/asset/withdrawal-history?', $this->requests[1]['url']);
        $this->assertArrayHasKey('ok-access-sign', $this->headersOf(1));
    }

    public function testTransfersAreReadPageAfterPageTheLastMillisecondAskedAgain(): void
    {
        $deposit = static fn (int $id, int $ts): array => ['depId' => (string) $id, 'ccy' => 'USDC', 'amt' => '1', 'state' => '2', 'ts' => (string) $ts, 'to' => '0xdep', 'txId' => '0x'.$id];
        $fullPage = array_map(static fn (int $index): array => $deposit(200 - $index, 1764950400000 - $index), range(0, 99));
        $transfers = [...$this->broker([
            ['code' => '0', 'data' => $fullPage],
            // The oldest of the first page again, one older, one before `from` OKX would not send.
            ['code' => '0', 'data' => [$deposit(101, 1764950399901), $deposit(100, 1764900000000), $deposit(99, 1764547100000)]],
            ['code' => '0', 'data' => []],
        ])->readTransfers(new DateTimeImmutable('2025-12-01'))];

        $this->assertCount(101, $transfers);
        $this->assertSame('deposit:100', $transfers[0]->externalId);
        $this->assertSame('deposit:200', end($transfers)->externalId);
        // Without `to`, the first page is the newest; the second asks for what is older than the first one's last, that millisecond included.
        $this->assertStringNotContainsString('after=', $this->requests[0]['url']);
        $this->assertStringContainsString('after=1764950399902', $this->requests[1]['url']);
        $this->assertStringContainsString('withdrawal-history', $this->requests[2]['url']);
    }

    public function testAnErrorFromOkxIsABrokerException(): void
    {
        $this->expectException(BrokerException::class);
        $this->expectExceptionMessage('50119');
        $this->broker([['code' => '50119', 'msg' => "API key doesn't exist", 'data' => []]])->readBalance();
    }

    public function testWithoutItsKeyItReadsUnconfiguredAndReadsNothing(): void
    {
        $broker = new OkxBroker(new MockHttpClient([]), 'https://eea.okx.com', '', 'secret', 'pass');

        $this->assertSame(RemoteState::Unconfigured, $broker->checkStatus()->state);
        $this->expectException(BrokerException::class);
        $broker->readBalance();
    }

    public function testAKeyThatMayDoMoreThanReadIsUpButSaidSo(): void
    {
        $status = $this->broker([['code' => '0', 'data' => [['perm' => 'read_only,trade']]]])->checkStatus();

        $this->assertSame(RemoteState::Up, $status->state);
        $this->assertStringContainsString('read_only,trade', (string) $status->message);
    }

    public function testFeesAreTheAccountsTierTheirSignTurnedOver(): void
    {
        $spot = $this->broker([['code' => '0', 'data' => [['maker' => '-0.002', 'taker' => '-0.0035', 'makerU' => '', 'takerU' => '']]]])->readFees(MarketKind::Spot);
        $swap = $this->broker([['code' => '0', 'data' => [['maker' => '-0.0003', 'taker' => '-0.0006', 'makerU' => '-0.0002', 'takerU' => '-0.0005']]]])->readFees(MarketKind::Perpetual);

        $this->assertSame([0.002, 0.0035], [$spot->makerRate, $spot->takerRate]);
        // A contract margined in USDT: its own rates.
        $this->assertSame([0.0002, 0.0005], [$swap->makerRate, $swap->takerRate]);
        $this->assertStringContainsString('instType=SWAP', end($this->requests)['url']);
    }

    public function testAPriceIsThePublicLastTradeAskedWithoutSigning(): void
    {
        $price = $this->broker([['code' => '0', 'data' => [['instId' => 'BTC-USDT', 'last' => '46016.9']]]])->readPrice('BTC-USDT');

        $this->assertSame('46016.9', $price);
        $this->assertArrayNotHasKey('ok-access-key', $this->headersOf(0));
        $this->assertArrayNotHasKey('ok-access-sign', $this->headersOf(0));
    }

    public function testItsMarketsAreItsLiveSpotPairsAndSwapsTheContractsBroughtToTheAsset(): void
    {
        $markets = $this->broker([
            ['code' => '0', 'data' => [
                ['instId' => 'BTC-USDT', 'baseCcy' => 'BTC', 'quoteCcy' => 'USDT', 'minSz' => '0.00001', 'lotSz' => '0.00000001', 'tickSz' => '0.1', 'state' => 'live'],
                ['instId' => 'OLD-USDT', 'baseCcy' => 'OLD', 'quoteCcy' => 'USDT', 'state' => 'suspend'],
            ]],
            ['code' => '0', 'data' => [
                ['instId' => 'BTC-USDT-SWAP', 'uly' => 'BTC-USDT', 'ctVal' => '0.01', 'minSz' => '0.01', 'lotSz' => '0.01', 'tickSz' => '0.1', 'lever' => '100', 'state' => 'live'],
            ]],
        ])->readMarkets();

        $this->assertCount(2, $markets);
        $this->assertSame(['BTC-USDT', 'BTC', 'USDT', MarketKind::Spot, '0.00001'], [$markets[0]->symbol, $markets[0]->baseAsset, $markets[0]->quoteAsset, $markets[0]->kind, $markets[0]->minQuantity]);
        $this->assertSame(['BTC', MarketKind::Perpetual, '0.0001', '0.0001', 100.0], [$markets[1]->baseAsset, $markets[1]->kind, $markets[1]->minQuantity, $markets[1]->quantityStep, $markets[1]->maxLeverage]);
        // Public: asked without the key.
        $this->assertArrayNotHasKey('ok-access-key', $this->headersOf(0));
    }

    public function testCandlesArePublicUtcDaysOldestFirstTheVolumeInTheBaseAsset(): void
    {
        $candles = $this->broker([['code' => '0', 'data' => [
            ['1764979200000', '90500', '91000', '90000', '90800', '12.5', '1133750', '1133750', '0'],
            ['1764892800000', '90000', '91200', '89500', '90500', '20.25', '1832625', '1832625', '1'],
        ]]])->readCandles('BTC-USDT', 86400, new DateTimeImmutable('2025-12-05'), new DateTimeImmutable('2025-12-06'));

        $this->assertCount(2, $candles);
        $this->assertSame(['2025-12-05 00:00:00', 86400, '90000', '91200', '89500', '90500', '20.25'], [$candles[0]->openedAt->format('Y-m-d H:i:s'), $candles[0]->seconds, $candles[0]->open, $candles[0]->high, $candles[0]->low, $candles[0]->close, $candles[0]->volume]);
        $this->assertSame(['2025-12-06 00:00:00', '0'], [$candles[1]->openedAt->format('Y-m-d H:i:s'), $candles[1]->data['confirm']]);
        // The day opens at 00:00 UTC; the window's bounds both exclusive, one millisecond out.
        $this->assertSame('https://eea.okx.com/api/v5/market/candles?instId=BTC-USDT&bar=1Dutc&after=1764979200001&before=1764892799999&limit=300', $this->requests[0]['url']);
        $this->assertCount(1, $this->requests);
        $this->assertArrayNotHasKey('ok-access-key', $this->headersOf(0));
    }

    public function testASwapsCandleVolumeIsInItsAssetNotInContracts(): void
    {
        $candles = $this->broker([['code' => '0', 'data' => [
            ['1797206400000', '47570.2', '48000', '46621.8', '46971.9', '7024926.98', '70249.2698', '3317839366.77097', '0'],
        ]]])->readCandles('BTC-USDT-SWAP', 604800, new DateTimeImmutable('2026-12-14'));

        $this->assertSame('70249.2698', $candles[0]->volume);
        $this->assertStringContainsString('bar=1Wutc', $this->requests[0]['url']);
        // Up to the present: no older bound.
        $this->assertStringNotContainsString('after=', $this->requests[0]['url']);
    }

    public function testEveryWidthHasItsBarAndNoOtherIsAsked(): void
    {
        $bars = [];
        foreach ([60, 300, 900, 3600, 14400, 86400, 604800] as $seconds) {
            $this->broker([['code' => '0', 'data' => []], ['code' => '0', 'data' => []]])->readCandles('BTC-USDT', $seconds, new DateTimeImmutable('2025-12-05'));
            preg_match('/bar=([^&]+)/', end($this->requests)['url'], $match);
            $bars[] = $match[1];
        }

        $this->assertSame(['1m', '5m', '15m', '1H', '4H', '1Dutc', '1Wutc'], $bars);
        $this->expectException(BrokerException::class);
        $this->broker([])->readCandles('BTC-USDT', 120, new DateTimeImmutable('2025-12-05'));
    }

    public function testCandlesArePagedBackThroughTheLatestThenTheHistory(): void
    {
        $bar = static fn (int $ts): array => [(string) $ts, '1', '2', '0.5', '1.5', '3', '4.5', '4.5', '1'];
        // From 2025-12-05 00:00 UTC to 06:00, one bar a minute: 361 in all.
        $first = 1764892800000;
        $last = $first + 360 * 60000;
        $candles = $this->broker([
            ['code' => '0', 'data' => array_map(static fn (int $index): array => $bar($last - $index * 60000), range(0, 299))],
            // The latest run out at 05:00 minus one minute...
            ['code' => '0', 'data' => [$bar($last - 300 * 60000)]],
            // ...the history has the rest, and one OKX would not send before `from`.
            ['code' => '0', 'data' => array_map(static fn (int $index): array => $bar($last - $index * 60000), range(301, 361))],
        ])->readCandles('BTC-USDT', 60, new DateTimeImmutable('2025-12-05 00:00:00'), new DateTimeImmutable('2025-12-05 06:00:00'));

        $this->assertCount(361, $candles);
        $this->assertSame('2025-12-05 00:00:00', $candles[0]->openedAt->format('Y-m-d H:i:s'));
        $this->assertSame('2025-12-05 06:00:00', end($candles)->openedAt->format('Y-m-d H:i:s'));
        $this->assertCount(3, $this->requests);
        // Each page asks for what is older than the last one's oldest.
        $this->assertStringContainsString('/api/v5/market/candles?', $this->requests[1]['url']);
        $this->assertStringContainsString('after='.($last - 299 * 60000).'&', $this->requests[1]['url']);
        $this->assertStringContainsString('/api/v5/market/history-candles?', $this->requests[2]['url']);
        $this->assertStringContainsString('after='.($last - 300 * 60000).'&', $this->requests[2]['url']);
    }

    public function testAMarketOkxDoesNotHaveIsABrokerException(): void
    {
        $this->expectException(BrokerException::class);
        $this->expectExceptionMessage('51001');
        $this->broker([['code' => '51001', 'msg' => "Instrument ID doesn't exist.", 'data' => []]])->readCandles('NOPE-USDT', 60, new DateTimeImmutable('2025-12-05'));
    }

    /**
     * @param list<array<string, mixed>> $answers
     */
    private function broker(array $answers): OkxBroker
    {
        $responses = array_map(static fn (array $answer): MockResponse => new MockResponse(json_encode($answer)), $answers);
        $client = new MockHttpClient(function (string $method, string $url, array $options) use (&$responses): MockResponse {
            $this->requests[] = ['method' => $method, 'url' => $url, 'headers' => $options['headers'] ?? []];

            return array_shift($responses);
        });

        return new OkxBroker($client, 'https://eea.okx.com', 'key', 'secret', 'pass');
    }

    /**
     * @return array<string, string> by lowercase name
     */
    private function headersOf(int $request): array
    {
        $headers = [];
        foreach ($this->requests[$request]['headers'] as $line) {
            [$name, $value] = explode(': ', $line, 2);
            $headers[strtolower($name)] = $value;
        }

        return $headers;
    }
}
