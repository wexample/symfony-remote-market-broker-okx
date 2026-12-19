<?php

namespace Wexample\SymfonyRemoteMarketBrokerOkx\Service;

use DateTimeImmutable;
use DateTimeInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;
use Wexample\PhpApi\Common\ClientOptions;
use Wexample\PhpRemote\Class\RemoteStatus;
use Wexample\SymfonyRemoteMarketBroker\Class\AbstractHttpBroker;
use Wexample\SymfonyRemoteMarketBroker\Class\AccountBalance;
use Wexample\SymfonyRemoteMarketBroker\Class\AccountFill;
use Wexample\SymfonyRemoteMarketBroker\Class\AccountPosition;
use Wexample\SymfonyRemoteMarketBroker\Class\AccountTransfer;
use Wexample\SymfonyRemoteMarketBroker\Class\BrokerCapabilities;
use Wexample\SymfonyRemoteMarketBroker\Class\BrokerFees;
use Wexample\SymfonyRemoteMarketBroker\Class\ListedMarket;
use Wexample\SymfonyRemoteMarketBroker\Class\MarketCandle;
use Wexample\SymfonyRemoteMarketBroker\Enum\FillSide;
use Wexample\SymfonyRemoteMarketBroker\Enum\MarginMode;
use Wexample\SymfonyRemoteMarketBroker\Enum\MarketKind;
use Wexample\SymfonyRemoteMarketBroker\Enum\OrderType;
use Wexample\SymfonyRemoteMarketBroker\Enum\PositionMode;
use Wexample\SymfonyRemoteMarketBroker\Enum\PositionSide;
use Wexample\SymfonyRemoteMarketBroker\Enum\TransferDirection;
use Wexample\SymfonyRemoteMarketBroker\Exception\BrokerException;
use Wexample\SymfonyRemoteMarketBroker\Exception\BrokerNotConfiguredException;
use Wexample\SymfonyRemoteMarketBroker\Helper\DecimalHelper;
use Wexample\SymfonyRemoteMarketBroker\Interface\AccountBalanceReaderInterface;
use Wexample\SymfonyRemoteMarketBroker\Interface\CandleReaderInterface;
use Wexample\SymfonyRemoteMarketBroker\Interface\CapabilityReaderInterface;
use Wexample\SymfonyRemoteMarketBroker\Interface\FeeReaderInterface;
use Wexample\SymfonyRemoteMarketBroker\Interface\FillReaderInterface;
use Wexample\SymfonyRemoteMarketBroker\Interface\MarketListReaderInterface;
use Wexample\SymfonyRemoteMarketBroker\Interface\PositionModeReaderInterface;
use Wexample\SymfonyRemoteMarketBroker\Interface\PositionReaderInterface;
use Wexample\SymfonyRemoteMarketBroker\Interface\PriceReaderInterface;
use Wexample\SymfonyRemoteMarketBroker\Interface\TransferReaderInterface;

/**
 * An OKX account, read with a read-only API key (`/api/v5/account`, `/trade`).
 *
 * Its worth is OKX's own `totalEq`, in US dollars: every currency it holds,
 * spot and margin, at OKX's prices. Its positions are its derivatives' —
 * swaps, futures, options, margin —: what it holds on spot is in its balance.
 * Its fills are read back three months at most, OKX's own limit, one kind of
 * instrument after another. Its transfers are its funding account's deposits
 * and withdrawals (`/api/v5/asset`).
 *
 * Its fees are the account's own tier (`/account/trade-fee`) — a European
 * account's are not the international site's. A price is the market's last
 * trade, public. Its markets, its spot pairs and perpetual swaps live now,
 * public too (`/public/instruments`), and their past bars
 * (`/market/candles`, `/market/history-candles`).
 *
 * A request is signed with the key's secret and carries its passphrase. An
 * account opened in the European Economic Area answers on `eea.okx.com` only.
 */
class OkxBroker extends AbstractHttpBroker implements CapabilityReaderInterface, PositionModeReaderInterface, AccountBalanceReaderInterface, PositionReaderInterface, FillReaderInterface, FeeReaderInterface, TransferReaderInterface, PriceReaderInterface, MarketListReaderInterface, CandleReaderInterface
{
    public const string NAME = 'okx';

    public const string KEY = 'market_broker_okx';

    public const string DEFAULT_URL = 'https://www.okx.com';

    /** Every kind of instrument a fill can be on: OKX reads the history of one at a time. */
    private const array INSTRUMENT_TYPES = ['SPOT', 'MARGIN', 'SWAP', 'FUTURES', 'OPTION'];

    /** The kinds of instrument its markets are listed in: what an account buys outright, and its perpetuals. */
    private const array LISTED_TYPES = ['SPOT' => MarketKind::Spot, 'SWAP' => MarketKind::Perpetual];

    /** The fills a page of the history holds at most. */
    private const int FILLS_PAGE = 100;

    /** The deposits or withdrawals a page of their history holds at most. */
    private const int TRANSFERS_PAGE = 100;

    /** A deposit's states once it is in the account: credited (`1`), withdrawable (`2`). */
    private const array DEPOSITED = ['1', '2'];

    /** A withdrawal's state once it is done: success (`2`). */
    private const array WITHDRAWN = ['2'];

    /**
     * OKX's bar for each width: the day and the week opened at 00:00 UTC
     * (`1Dutc`, `1Wutc`, a week from Monday), as every other broker's — its
     * own `1D` and `1W` open at 00:00 in Hong Kong, 16:00 UTC.
     */
    private const array BARS = [60 => '1m', 300 => '5m', 900 => '15m', 3600 => '1H', 14400 => '4H', 86400 => '1Dutc', 604800 => '1Wutc'];

    /** What a bar is, in the order OKX sends it. */
    private const array CANDLE_FIELDS = ['ts', 'o', 'h', 'l', 'c', 'vol', 'volCcy', 'volCcyQuote', 'confirm'];

    /** The bars a page of either history holds at most. */
    private const int CANDLES_PAGE = 300;

    /** Its latest bars, the one still open with them: 1,440 of each width. */
    private const string RECENT_CANDLES = '/api/v5/market/candles';

    /** Its bars from the years before. */
    private const string OLDER_CANDLES = '/api/v5/market/history-candles';

    public function __construct(
        HttpClientInterface $httpClient,
        private readonly string $url = self::DEFAULT_URL,
        private readonly ?string $apiKey = null,
        private readonly ?string $apiSecret = null,
        private readonly ?string $apiPassphrase = null,
        ClientOptions $options = new ClientOptions(),
    ) {
        parent::__construct($httpClient, $options);
    }

    public function getName(): string
    {
        return self::NAME;
    }

    public function getKey(): string
    {
        return self::KEY;
    }

    public function getLabel(): string
    {
        return 'OKX account';
    }

    /**
     * Its swaps sold short as bought, up to 100×; an account in long/short
     * mode holds both sides of a market at once (net mode its default).
     */
    public function readCapabilities(): BrokerCapabilities
    {
        return new BrokerCapabilities(
            canShort: true,
            positionModes: [PositionMode::Net, PositionMode::Hedge],
            maxLeverage: 100,
            marginModes: [MarginMode::Cross, MarginMode::Isolated, MarginMode::Cash],
            orderTypes: [OrderType::Market, OrderType::Limit, OrderType::StopMarket, OrderType::StopLimit],
        );
    }

    /** As the account is set at OKX (`posMode`): long/short mode, a long and a short side by side; else net. */
    public function readPositionMode(): PositionMode
    {
        $account = $this->get('/api/v5/account/config')[0] ?? throw new BrokerException('OKX answered no account.');

        return 'long_short_mode' === ($account['posMode'] ?? null) ? PositionMode::Hedge : PositionMode::Net;
    }

    protected function getUnconfiguredReason(): ?string
    {
        return '' === (string) $this->apiKey || '' === (string) $this->apiSecret || '' === (string) $this->apiPassphrase
            ? 'No OKX API key, secret or passphrase.'
            : null;
    }

    /**
     * Sent as headers only; named for an answer that would quote them.
     */
    protected function getSecrets(): array
    {
        return [$this->apiKey, $this->apiSecret, $this->apiPassphrase];
    }

    protected function getTitle(): string
    {
        return 'OKX';
    }

    protected function probe(): RemoteStatus
    {
        $account = $this->get('/api/v5/account/config')[0] ?? [];

        // A key that may trade or withdraw works as well, but holds more than this needs.
        return 'read_only' === ($account['perm'] ?? null)
            ? RemoteStatus::up()
            : RemoteStatus::up(sprintf('The key may do more than read: %s.', $account['perm'] ?? 'unknown'));
    }

    public function readBalance(): AccountBalance
    {
        $account = $this->get('/api/v5/account/balance')[0] ?? throw new BrokerException('OKX answered no account.');

        return new AccountBalance(
            self::decimal($account['totalEq'] ?? null) ?? '0',
            'USD',
            null,
            self::dateOf($account['uTime'] ?? null),
            $account,
        );
    }

    public function readPositions(): iterable
    {
        $positions = [];
        foreach ($this->get('/api/v5/account/positions') as $position) {
            $quantity = self::decimal($position['pos'] ?? null);
            if (null === $quantity || 0 === preg_match('/[1-9]/', $quantity)) {
                continue;
            }
            // In net mode a short is a negative size; in long/short mode the side says it.
            $short = 'short' === ($position['posSide'] ?? null) || str_starts_with($quantity, '-');
            $positions[] = new AccountPosition(
                $position['instId'],
                $short ? PositionSide::Short : PositionSide::Long,
                ltrim($quantity, '-'),
                $position['ccy'] ?? 'USD',
                self::decimal($position['avgPx'] ?? null),
                self::decimal($position['markPx'] ?? null),
                self::decimal($position['upl'] ?? null),
                null === self::decimal($position['lever'] ?? null) ? null : (float) $position['lever'],
                $position,
            );
        }

        return $positions;
    }

    public function readFees(MarketKind $kind): BrokerFees
    {
        $type = match ($kind) {
            MarketKind::Spot => 'SPOT',
            MarketKind::Perpetual => 'SWAP',
            MarketKind::Future => 'FUTURES',
            default => throw new BrokerException(sprintf('OKX trades spot, perpetuals and futures, not %s markets.', $kind->value)),
        };
        $fees = $this->get('/api/v5/account/trade-fee', ['instType' => $type])[0] ?? throw new BrokerException('OKX answered no fee.');
        // A contract margined in USDT says its own rates; OKX writes a charge negative.
        $maker = self::decimal($fees['makerU'] ?? null) ?? $fees['maker'];
        $taker = self::decimal($fees['takerU'] ?? null) ?? $fees['taker'];

        return new BrokerFees(-(float) $maker, -(float) $taker, 'USD');
    }

    public function readPrice(string $symbol): string
    {
        $ticker = $this->get('/api/v5/market/ticker', ['instId' => $symbol], false)[0] ?? [];

        return self::decimal($ticker['last'] ?? null) ?? throw new BrokerException(sprintf('OKX has no price for %s.', $symbol));
    }

    public function readMarkets(): array
    {
        $markets = [];
        foreach (self::LISTED_TYPES as $type => $kind) {
            foreach ($this->get('/api/v5/public/instruments', ['instType' => $type], false) as $instrument) {
                if ('live' !== ($instrument['state'] ?? '')) {
                    continue;
                }
                $markets[] = self::listedOf($kind, $instrument);
            }
        }

        return $markets;
    }

    /**
     * A spot pair in its base asset; a swap in contracts, each worth `ctVal` of its asset: its
     * smallest order and its step brought to the asset.
     *
     * @param array<string, mixed> $instrument
     */
    private static function listedOf(
        MarketKind $kind,
        array $instrument
    ): ListedMarket {
        if (MarketKind::Spot === $kind) {
            return new ListedMarket($instrument['instId'], $instrument['baseCcy'], $instrument['quoteCcy'], $kind, null, self::decimal($instrument['minSz'] ?? null), self::decimal($instrument['lotSz'] ?? null), self::decimal($instrument['tickSz'] ?? null), data: $instrument);
        }
        [$base, $quote] = array_pad(explode('-', (string) ($instrument['uly'] ?? $instrument['instFamily'] ?? '')), 2, '');
        $contract = (float) ($instrument['ctVal'] ?? 1);

        return new ListedMarket(
            $instrument['instId'],
            $base,
            $quote,
            $kind,
            null,
            DecimalHelper::fromFloat((float) ($instrument['minSz'] ?? 0) * $contract),
            DecimalHelper::fromFloat((float) ($instrument['lotSz'] ?? 0) * $contract),
            self::decimal($instrument['tickSz'] ?? null),
            null === self::decimal($instrument['lever'] ?? null) ? null : (float) $instrument['lever'],
            $instrument,
        );
    }

    /**
     * Public. Newest first, `CANDLES_PAGE` a page: `after` asks for the older
     * ones, `before` for the newer, both exclusive — the window's bounds the
     * first time, then each page's oldest. Its latest 1,440 bars are read,
     * then its history beyond, until a bar older than `from` would come.
     *
     * The volume is in the base asset: a spot pair's `vol`; a derivative's
     * `volCcy` — its `vol` is in contracts.
     */
    public function readCandles(
        string $symbol,
        int $seconds,
        DateTimeInterface $from,
        ?DateTimeInterface $to = null
    ): array {
        $bar = self::BARS[$seconds] ?? throw new BrokerException(sprintf('OKX has no bars %d seconds wide.', $seconds));
        $first = (int) self::msOf($from);
        $last = null === $to ? null : (int) self::msOf($to);
        $query = ['instId' => $symbol, 'bar' => $bar, 'after' => null === $last ? null : (string) ($last + 1), 'before' => (string) max($first - 1, 0), 'limit' => self::CANDLES_PAGE];
        $path = self::RECENT_CANDLES;
        $rows = [];
        while (true) {
            $page = $this->get($path, $query, false);
            foreach ($page as $row) {
                $rows[(int) $row[0]] = $row;
            }
            $oldest = self::decimal(end($page)[0] ?? null);
            if (null !== $oldest) {
                $query['after'] = $oldest;
                if ((int) $oldest - $seconds * 1000 < $first) {
                    break;
                }
            }
            if (self::CANDLES_PAGE === count($page)) {
                continue;
            }
            // The latest bars run out: the rest, if any, is in the history.
            if (self::RECENT_CANDLES !== $path) {
                break;
            }
            $path = self::OLDER_CANDLES;
        }
        ksort($rows);
        // A derivative's instrument says more than its pair: `BTC-USDT-SWAP`, `BTC-USD-251226`.
        $inContracts = count(explode('-', $symbol)) > 2;

        $candles = [];
        foreach ($rows as $openedAt => $row) {
            if ($openedAt < $first || (null !== $last && $openedAt > $last)) {
                continue;
            }
            $candle = array_combine(self::CANDLE_FIELDS, array_slice(array_pad($row, count(self::CANDLE_FIELDS), null), 0, count(self::CANDLE_FIELDS)));
            $candles[] = new MarketCandle(
                self::dateOf($openedAt),
                $seconds,
                $candle['o'],
                $candle['h'],
                $candle['l'],
                $candle['c'],
                self::decimal($inContracts ? $candle['volCcy'] : $candle['vol']),
                $candle,
            );
        }

        return $candles;
    }

    public function readFills(
        DateTimeInterface $from,
        ?DateTimeInterface $to = null
    ): iterable {
        $fills = [];
        foreach (self::INSTRUMENT_TYPES as $type) {
            $query = ['instType' => $type, 'begin' => self::msOf($from), 'limit' => self::FILLS_PAGE];
            if (null !== $to) {
                $query['end'] = self::msOf($to);
            }
            // Newest first, a page after another: `after` asks for the older ones.
            do {
                $page = $this->get('/api/v5/trade/fills-history', $query);
                foreach ($page as $fill) {
                    $fills[] = self::fillOf($type, $fill);
                }
                $query['after'] = end($page)['billId'] ?? null;
            } while (self::FILLS_PAGE === count($page) && null !== $query['after']);
        }
        usort($fills, static fn (AccountFill $first, AccountFill $second): int => $first->dateExecuted <=> $second->dateExecuted);

        return $fills;
    }

    /**
     * @param array<string, mixed> $fill
     */
    private static function fillOf(
        string $type,
        array $fill
    ): AccountFill {
        $fee = self::decimal($fill['fee'] ?? null) ?? '0';

        return new AccountFill(
            $type.':'.$fill['instId'].':'.$fill['tradeId'],
            $fill['instId'],
            'sell' === $fill['side'] ? FillSide::Sell : FillSide::Buy,
            $fill['fillSz'],
            $fill['fillPx'],
            // OKX says a fee charged negative and a rebate positive: the other way round from AccountFill.
            match (true) {
                0 === preg_match('/[1-9]/', $fee) => '0',
                str_starts_with($fee, '-') => substr($fee, 1),
                default => '-'.$fee,
            },
            $fill['feeCcy'] ?? '',
            self::dateOf($fill['ts'] ?? null),
            ($fill['ordId'] ?? '') ?: null,
            self::decimal($fill['fillPnl'] ?? null),
            $fill,
        );
    }

    /**
     * The funding account's deposits and withdrawals: what reaches or leaves
     * OKX — on a chain, or to and from another OKX account (`type` 3, an
     * internal transfer, no chain's transaction). A move between its funding
     * and its trading account is in neither history: it stays in the account.
     *
     * A deposit counts once credited (`state` 1, not withdrawable yet, or 2):
     * it is in the account. A withdrawal once it succeeded (`state` 2): one
     * waiting, under review, on its way to the chain, canceled or failed is
     * not. A withdrawal's `amt` is what was sent, its `fee` taken apart from
     * it — counted when in the currency sent, left in the data otherwise. Its
     * `ts` is when it was asked for, a deposit's when OKX recorded it.
     *
     * `address`: where a withdrawal went (`to`: a chain address, or an
     * account's email, phone or UID); for a deposit, the account's own deposit
     * address it reached (`to`) — what a withdrawal elsewhere was sent to —,
     * else the OKX account it came from (`from`, masked).
     */
    public function readTransfers(
        DateTimeInterface $from,
        ?DateTimeInterface $to = null
    ): iterable {
        $transfers = [];
        foreach ($this->history('/api/v5/asset/deposit-history', 'depId', $from, $to) as $deposit) {
            if (in_array($deposit['state'] ?? null, self::DEPOSITED, true)) {
                $transfers[] = self::transferOf(TransferDirection::In, 'deposit:'.$deposit['depId'], '0', self::decimal($deposit['to'] ?? null) ?? self::decimal($deposit['from'] ?? null), $deposit);
            }
        }
        foreach ($this->history('/api/v5/asset/withdrawal-history', 'wdId', $from, $to) as $withdrawal) {
            if (in_array($withdrawal['state'] ?? null, self::WITHDRAWN, true)) {
                $fee = in_array($withdrawal['feeCcy'] ?? '', ['', $withdrawal['ccy']], true) ? self::decimal($withdrawal['fee'] ?? null) : null;
                $transfers[] = self::transferOf(TransferDirection::Out, 'withdrawal:'.$withdrawal['wdId'], $fee ?? '0', self::decimal($withdrawal['to'] ?? null), $withdrawal);
            }
        }
        $transfers = array_values(array_filter($transfers));
        usort($transfers, static fn (AccountTransfer $first, AccountTransfer $second): int => $first->occurredAt <=> $second->occurredAt);

        return $transfers;
    }

    /**
     * A history's records in [from, to], whatever their state, by id. Newest
     * first, `TRANSFERS_PAGE` a page: `after` asks for the older ones, `before`
     * for the newer, both exclusive. A full page asks for the next up to its
     * last millisecond, that one included — what it gives again is known by
     * its id.
     *
     * @return array<string, array<string, mixed>>
     */
    private function history(
        string $path,
        string $idField,
        DateTimeInterface $from,
        ?DateTimeInterface $to
    ): array {
        $first = (int) self::msOf($from);
        $last = null === $to ? null : (int) self::msOf($to);
        $query = ['before' => (string) max($first - 1, 0), 'after' => null === $last ? null : (string) ($last + 1), 'limit' => self::TRANSFERS_PAGE];
        $records = [];
        do {
            $page = $this->get($path, $query);
            $known = count($records);
            foreach ($page as $record) {
                $records[(string) $record[$idField]] = $record;
            }
            $oldest = self::decimal(end($page)['ts'] ?? null);
            $query['after'] = null === $oldest ? null : (string) ((int) $oldest + 1);
            // A full page of one millisecond would be asked for again and again.
        } while (self::TRANSFERS_PAGE === count($page) && count($records) > $known && null !== $oldest);

        return array_filter($records, static fn (array $record): bool => (int) $record['ts'] >= $first && (null === $last || (int) $record['ts'] <= $last));
    }

    /**
     * @param array<string, mixed> $record
     *
     * @return AccountTransfer|null none for nothing moved
     */
    private static function transferOf(
        TransferDirection $direction,
        string $id,
        string $fee,
        ?string $address,
        array $record
    ): ?AccountTransfer {
        $amount = self::decimal($record['amt'] ?? null);
        if (null === $amount || 0 === preg_match('/[1-9]/', $amount)) {
            return null;
        }

        return new AccountTransfer(
            $id,
            $direction,
            $amount,
            $record['ccy'],
            self::dateOf($record['ts'] ?? null),
            $fee,
            $address,
            self::decimal($record['txId'] ?? null),
            $record,
        );
    }

    /**
     * The `data` of a GET, signed unless it reads what is public.
     *
     * @param array<string, scalar|null> $query
     *
     * @return list<array<string, mixed>>
     *
     * @throws BrokerException unconfigured, out of reach, or an error from OKX
     */
    private function get(
        string $path,
        array $query = [],
        bool $signed = true
    ): array {
        if ($signed && ! $this->isConfigured()) {
            throw new BrokerNotConfiguredException('OKX is not configured: an API key, its secret and passphrase are needed.');
        }
        $requestPath = $path.($query ? '?'.http_build_query(array_filter($query, static fn (mixed $value): bool => null !== $value)) : '');
        $timestamp = (new DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('Y-m-d\TH:i:s.v\Z');

        return $this->request('GET', rtrim($this->url, '/').$requestPath, [
            'headers' => $signed ? [
                'OK-ACCESS-KEY' => $this->apiKey,
                'OK-ACCESS-SIGN' => base64_encode(hash_hmac('sha256', $timestamp.'GET'.$requestPath, (string) $this->apiSecret, true)),
                'OK-ACCESS-TIMESTAMP' => $timestamp,
                'OK-ACCESS-PASSPHRASE' => $this->apiPassphrase,
            ] : [],
        ], static function (ResponseInterface $response) use ($path): array {
            $answer = $response->toArray(false);

            if ('0' !== (string) ($answer['code'] ?? '')) {
                throw new BrokerException(sprintf('OKX refused %s: %s %s', $path, $answer['code'] ?? '?', $answer['msg'] ?? ''));
            }

            return $answer['data'] ?? [];
        });
    }

    /** A decimal OKX sends, or null for the empty text it sends for a value it has not. */
    private static function decimal(mixed $value): ?string
    {
        return null === $value || '' === $value ? null : (string) $value;
    }

    private static function dateOf(mixed $milliseconds): DateTimeImmutable
    {
        return null === self::decimal($milliseconds)
            ? new DateTimeImmutable()
            : DateTimeImmutable::createFromFormat('U.v', sprintf('%d.%03d', intdiv((int) $milliseconds, 1000), (int) $milliseconds % 1000));
    }

    private static function msOf(DateTimeInterface $date): string
    {
        return $date->format('Uv');
    }
}
