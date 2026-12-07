<?php

namespace Wexample\SymfonyRemoteMarketBrokerOkx\Tests\Unit;

use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Wexample\PhpRemote\Enum\RemoteState;
use Wexample\SymfonyRemoteMarketBroker\Enum\FillSide;
use Wexample\SymfonyRemoteMarketBroker\Enum\MarketKind;
use Wexample\SymfonyRemoteMarketBroker\Enum\PositionSide;
use Wexample\SymfonyRemoteMarketBroker\Exception\BrokerException;
use Wexample\SymfonyRemoteMarketBrokerOkx\Service\OkxBroker;

class OkxBrokerTest extends TestCase
{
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
