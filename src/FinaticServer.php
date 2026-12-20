<?php
// Hand-written (not generated).
declare(strict_types=1);

namespace Finatic\Server;

use Finatic\Server\Api\AccountGrantsApi;
use Finatic\Server\Api\AccountsApi;
use Finatic\Server\Api\IntegrationsApi;
use Finatic\Server\Api\RealtimeApi;
use Finatic\Server\Api\SessionApi;
use Finatic\Server\Api\SessionsApi;
use Finatic\Server\Api\UserLifecycleApi;
use Finatic\Server\Api\WebhooksApi;
use Finatic\Server\Model\AccountOrderCommandRequest;
use Finatic\Server\Model\FDXBrokerOrderCommandResultEnvelope;
use Finatic\Server\Model\FinaticAPIErrorResponse;
use Finatic\Server\Model\SessionStartRequest;
use Finatic\Server\Realtime\RealtimeClient;
use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use Psr\Http\Message\RequestInterface;

/**
 * Hand-written entry point. Keep it on your backend: it holds the company API key.
 *
 * Generated operations are on accounts(), session(), accountGrants(), webhooks(),
 * integrations(), sessions() and userLifecycle(); they share this client's
 * configuration, so they authenticate with the current session.
 */
final class FinaticServer
{
    public const DEFAULT_BASE_URL = 'https://api.finatic.dev';
    public const ENVIRONMENT_LIVE = 'live';
    public const ENVIRONMENT_SANDBOX = 'sandbox';

    private readonly Configuration $config;
    private readonly ClientInterface $http;
    private readonly string $environment;
    private ?string $sessionId = null;
    private ?string $companyId = null;
    private ?string $userId = null;
    /** @var array<class-string,object> */
    private array $apis = [];

    /**
     * Options:
     *  - base_url (string, default https://api.finatic.dev)
     *  - environment ('live' | 'sandbox'): sent as X-Finatic-Environment on every request.
     *    Default: FINATIC_API_ENVIRONMENT, else inferred from the key (fntc_sandbox_ => sandbox), else live.
     *  - max_retries (int, default 3 or FINATIC_MAX_RETRIES; 0 disables)
     *  - handler (callable): Guzzle handler (tests / custom transports)
     *  - guzzle (array): extra Guzzle client options
     *
     * @param array<string,mixed> $options
     */
    public function __construct(private readonly string $apiKey, array $options = [])
    {
        $retries = $options['max_retries'] ?? null;
        if ($retries === null) {
            $env = getenv('FINATIC_MAX_RETRIES');
            $retries = ($env !== false && is_numeric($env)) ? (int) $env : RetryMiddleware::DEFAULT_MAX_RETRIES;
        }
        $stack = HandlerStack::create($options['handler'] ?? null);
        $stack->unshift(new RetryMiddleware(max(0, (int) $retries)), 'finatic_retry');
        $environment = $this->environment = self::resolveEnvironment($apiKey, $options['environment'] ?? null);
        $stack->push(Middleware::mapRequest(
            static fn (RequestInterface $r): RequestInterface => $r->hasHeader('X-Finatic-Environment')
                ? $r : $r->withHeader('X-Finatic-Environment', $environment)
        ), 'finatic_environment');
        $stack->push(Middleware::mapRequest(static fn (RequestInterface $r): RequestInterface => self::unquoteDecimals($r)), 'finatic_decimals');
        $this->http = new Client(['handler' => $stack] + ($options['guzzle'] ?? []));
        $this->config = (new Configuration())
            ->setHost(rtrim((string) ($options['base_url'] ?? self::DEFAULT_BASE_URL), '/'))
            ->setUserAgent(Version::HEADER_VALUE)
            ->setApiKey('x-api-key', $apiKey);
    }

    /**
     * Environment to use: explicit option, then FINATIC_API_ENVIRONMENT, then the
     * API key prefix (fntc_sandbox_ means sandbox), otherwise live.
     */
    public static function resolveEnvironment(string $apiKey, ?string $explicit = null): string
    {
        if ($explicit !== null && $explicit !== '') {
            return $explicit;
        }
        $fromEnv = getenv('FINATIC_API_ENVIRONMENT');
        if ($fromEnv === self::ENVIRONMENT_SANDBOX || $fromEnv === self::ENVIRONMENT_LIVE) {
            return $fromEnv;
        }
        return str_starts_with($apiKey, 'fntc_sandbox_') ? self::ENVIRONMENT_SANDBOX : self::ENVIRONMENT_LIVE;
    }

    /** The environment this client sends as X-Finatic-Environment ('live' or 'sandbox'). */
    public function environment(): string
    {
        return $this->environment;
    }

    public function config(): Configuration
    {
        return $this->config;
    }

    public function httpClient(): ClientInterface
    {
        return $this->http;
    }

    /**
     * @template T of object
     * @param class-string<T> $class
     * @return T
     */
    private function api(string $class): object
    {
        return $this->apis[$class] ??= new $class($this->http, $this->config);
    }

    public function accounts(): AccountsApi { return $this->api(AccountsApi::class); }
    public function accountGrants(): AccountGrantsApi { return $this->api(AccountGrantsApi::class); }
    /** The generated realtime ticket operation (RealtimeClient uses it). */
    public function realtimeApi(): RealtimeApi { return $this->api(RealtimeApi::class); }

    /**
     * Beta. Live event stream over WebSocket for the started session; call run()
     * on the returned client to process events. Needs startSession() first and
     * the optional textalk/websocket package (or your own socket factory).
     *
     * @param array<string,mixed> $options see RealtimeClient::__construct()
     */
    public function realtime(array $options = []): RealtimeClient
    {
        if ($this->sessionId === null) {
            throw new \LogicException('Session not started; call startSession() first.');
        }
        $client = new RealtimeClient(function (): array {
            $data = self::call(fn () => $this->realtimeApi()->createRealtimeTicket())->getSuccess()?->getData();
            if ($data === null) {
                throw new FinaticApiException('realtime ticket response had no data');
            }
            return ['ticket' => $data->getTicket(), 'url' => $data->getUrl()];
        }, $options);
        // realtime() used to return the generated RealtimeApi: calls such as
        // createRealtimeTicket() are forwarded to it, so existing code keeps working.
        $client->forwardTo($this->realtimeApi());
        return $client;
    }
    public function session(): SessionApi { return $this->api(SessionApi::class); }
    public function sessions(): SessionsApi { return $this->api(SessionsApi::class); }
    public function integrations(): IntegrationsApi { return $this->api(IntegrationsApi::class); }
    public function userLifecycle(): UserLifecycleApi { return $this->api(UserLifecycleApi::class); }
    public function webhooks(): WebhooksApi { return $this->api(WebhooksApi::class); }

    public function sessionId(): ?string { return $this->sessionId; }
    public function companyId(): ?string { return $this->companyId; }
    public function userId(): ?string { return $this->userId; }

    /** Reuse a session started elsewhere. */
    public function setSession(string $sessionId): void
    {
        $this->sessionId = $sessionId;
        $this->config->setApiKey('x-session-id', $sessionId);
    }

    /**
     * Run a generated call; turn error envelopes and HTTP failures into FinaticApiException.
     *
     * @template R
     * @param callable():R $call
     * @return R
     */
    public static function call(callable $call): mixed
    {
        try {
            $result = $call();
        } catch (ApiException $e) {
            throw FinaticApiException::fromApiException($e);
        }
        if ($result instanceof FinaticAPIErrorResponse) {
            throw FinaticApiException::fromEnvelope($result->getError(), $result->getTraceId());
        }
        if (is_object($result) && method_exists($result, 'getError') && $result->getError() !== null) {
            $trace = method_exists($result, 'getTraceId') ? $result->getTraceId() : null;
            throw FinaticApiException::fromEnvelope($result->getError(), $trace);
        }
        return $result;
    }

    /**
     * Mint a one-time token (90-second TTL) with the company API key. Hand it to
     * a Client SDK (browser or mobile); never send the API key to a device.
     */
    public function getToken(): string
    {
        $resp = self::call(fn () => $this->session()->initSession());
        $token = $resp->getSuccess()?->getData()?->getOneTimeToken();
        if ($token === null || $token === '') {
            throw new FinaticApiException('init session returned no one_time_token');
        }
        return $token;
    }

    /**
     * Mint a one-time token and start a session with it. Pass the portal user id
     * (from Connect onSuccess or account.grant.created) for an authenticated
     * session; pass null for a portal-only session (then call getPortalUrl()).
     */
    public function startSession(?string $userId = null): Session
    {
        $token = $this->getToken();
        $body = ($userId !== null && $userId !== '') ? new SessionStartRequest(['user_id' => $userId]) : null;
        $resp = self::call(fn () => $this->session()->startSession($token, null, $body));
        $data = $resp->getSuccess()?->getData();
        if ($data === null || $data->getSessionId() === '') {
            throw new FinaticApiException('start session returned no session_id');
        }
        $status = $data->getStatus()->value;
        $responseUser = $data->getUserId();
        $authenticated = $status === 'active' && $responseUser !== null && $responseUser !== '';
        $session = new Session(
            $data->getSessionId(),
            $data->getCompanyId(),
            $authenticated ? $responseUser : null,
            $status,
            $authenticated,
            (bool) $data->getProvidedUserIdRejected(),
            (bool) $data->getPortalConnectionManagementPending(),
            $data,
        );
        $this->setSession($session->sessionId);
        $this->companyId = $session->companyId;
        $this->userId = $session->userId;
        return $session;
    }

    /**
     * Hosted Connect URL for the current session. Redirect the user to it;
     * treat the full URL as a secret. See PortalUrl::build() for $options.
     *
     * @param array<string,mixed> $options
     */
    public function getPortalUrl(array $options = []): string
    {
        if ($this->sessionId === null) {
            throw new \LogicException('Session not started; call startSession() first.');
        }
        $sessionId = $this->sessionId;
        $resp = self::call(fn () => $this->session()->getPortalUrl($sessionId));
        $url = $resp->getSuccess()?->getData()?->getPortalUrl();
        if ($url === null || $url === '') {
            throw new FinaticApiException('Invalid portal URL response: missing portal_url');
        }
        return PortalUrl::build($url, $options);
    }

    // ---- Orders -----------------------------------------------------------

    /**
     * Place an order. $order is the broker order payload as an associative array
     * using the wire field names (symbol, assetType, orderType, action, orderQty,
     * price, stopPrice, timeInForce, ... plus any provider-specific field; fetch
     * the shape with accounts()->getOrderSchemas()). It is sent as
     * {"order": ...} with every key preserved. $idempotencyKey is required and
     * makes the call safe to retry.
     *
     * @param array<string,mixed> $order
     */
    public function placeOrder(string $accountId, array $order, string $idempotencyKey, ?string $broker = null): FDXBrokerOrderCommandResultEnvelope
    {
        $body = self::orderCommand($order, $idempotencyKey, $broker);
        return self::call(fn () => $this->accounts()->placeOrder($accountId, $idempotencyKey, $body));
    }

    /**
     * Modify an order (same payload rules as placeOrder()). Send only the fields
     * that change, by their wire names, e.g. ['orderQty' => 2, 'price' => '190.25'].
     *
     * @param array<string,mixed> $order
     */
    public function modifyOrder(string $accountId, string $orderId, array $order, string $idempotencyKey, ?string $broker = null): FDXBrokerOrderCommandResultEnvelope
    {
        $body = self::orderCommand($order, $idempotencyKey, $broker);
        return self::call(fn () => $this->accounts()->modifyOrder($accountId, $orderId, $idempotencyKey, $body));
    }

    /** Cancel an order. $idempotencyKey is required and makes the call safe to retry. */
    public function cancelOrder(string $accountId, string $orderId, string $idempotencyKey, ?string $broker = null): FDXBrokerOrderCommandResultEnvelope
    {
        self::requireIdempotencyKey($idempotencyKey);
        return self::call(fn () => $this->accounts()->cancelOrder($accountId, $orderId, $idempotencyKey, $broker));
    }

    /** A fresh random Idempotency-Key (UUID v4). Reuse the same key when you retry yourself. */
    public static function newIdempotencyKey(): string
    {
        $b = random_bytes(16);
        $b[6] = chr((ord($b[6]) & 0x0f) | 0x40);
        $b[8] = chr((ord($b[8]) & 0x3f) | 0x80);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($b), 4));
    }

    private static function requireIdempotencyKey(string $idempotencyKey): void
    {
        if (trim($idempotencyKey) === '') {
            throw new \InvalidArgumentException('An Idempotency-Key is required for order commands.');
        }
    }

    /** @param array<string,mixed> $order */
    private static function orderCommand(array $order, string $idempotencyKey, ?string $broker): AccountOrderCommandRequest
    {
        self::requireIdempotencyKey($idempotencyKey);
        if ($order === [] || array_is_list($order)) {
            throw new \InvalidArgumentException('The order payload must be a non-empty associative array.');
        }
        $body = new AccountOrderCommandRequest(['order' => self::prepareOrderFields($order)]);
        if ($broker !== null) {
            $body->setBroker($broker);
        }
        return $body;
    }

    /** Canonical lowercase asset types the order API accepts (the wire contract). */
    public const ORDER_ASSET_TYPES = ['equity', 'equity_option', 'crypto', 'future', 'future_option', 'forex', 'bond', 'cfd', 'event_contract'];

    /** Deprecated uppercase read-model names mapped to the wire value; accepted on input, never sent. */
    public const ORDER_ASSET_TYPE_ALIASES = [
        'EQUITY' => 'equity', 'OPTION' => 'equity_option', 'CRYPTO' => 'crypto', 'FOREX' => 'forex',
        'FUTURE' => 'future', 'FUTURE_OPTION' => 'future_option', 'BOND' => 'bond', 'CFD' => 'cfd',
        'EVENT_CONTRACT' => 'event_contract',
    ];

    /** The canonical wire asset type for a canonical value or uppercase alias, or null when unknown. */
    public static function toOrderAssetTypeWire(mixed $value): ?string
    {
        if (!is_string($value)) {
            return null;
        }
        $trimmed = trim($value);
        $alias = self::ORDER_ASSET_TYPE_ALIASES[strtoupper($trimmed)] ?? null;
        if ($alias !== null) {
            return $alias;
        }
        $lower = strtolower($trimmed);
        return in_array($lower, self::ORDER_ASSET_TYPES, true) ? $lower : null;
    }

    /**
     * Order inputs take a decimal string, an int, or for compatibility a PHP float. Amounts go out as exact JSON
     * number literals (the order schema types them as numbers), never as quoted text. A float (already binary)
     * becomes its shortest round-trip digits in plain notation ("0.1", "187.25", "0.0000001"), never
     * json_encode's serialize_precision form and never the binary expansion; NaN and INF are rejected with an
     * InvalidArgumentException. Every float in an order body is converted (nested legs included). A string under
     * a decimal field name (the shared list in DecimalFields) that is a plain decimal keeps its digits and is
     * written as a number; pass strings for anything beyond a double ('12345678901234567.89') (COV15-04).
     *
     * json_encode cannot emit a raw number token, so the amount travels as a marker string with a secret
     * per-process token, and the request middleware writes the digits unquoted (see unquoteDecimals()).
     *
     * @param array<array-key,mixed> $order
     * @return array<array-key,mixed>
     */
    private static function exactDecimalFields(array $order, ?string $key = null): array
    {
        foreach ($order as $name => $value) {
            $field = is_string($name) ? $name : $key;
            if (is_float($value)) {
                if (!is_finite($value)) {
                    throw new \InvalidArgumentException(sprintf('order field %s is not a finite decimal amount', (string) $field));
                }
                $order[$name] = self::decimalMarker(DecimalText::fromNumber($value));
            } elseif (is_string($value) && $field !== null && self::isDecimalField($field) && preg_match(self::DECIMAL_TEXT, $value) === 1) {
                $order[$name] = self::decimalMarker(DecimalText::fromScientific(stripos($value, 'e') === false ? $value . 'e0' : $value));
            } elseif (is_int($value) && $field !== null && self::isDecimalField($field)) {
                $order[$name] = $value;
            } elseif (is_array($value)) {
                $order[$name] = self::exactDecimalFields($value, is_string($name) ? $name : $key);
            }
        }
        return $order;
    }

    private const DECIMAL_TEXT = '/^-?(?:0|[1-9]\d*)(?:\.\d+)?(?:[eE][+-]?\d+)?$/';

    private static ?string $decimalToken = null;

    private static function token(): string
    {
        return self::$decimalToken ??= bin2hex(random_bytes(12));
    }

    private static function decimalMarker(string $digits): string
    {
        return 'finatic-dec:' . self::token() . ':' . $digits;
    }

    private static function isDecimalField(string $name): bool
    {
        static $set = null;
        $set ??= array_flip(array_map(static fn (string $n): string => strtolower(str_replace('_', '', $n)), DecimalFields::NAMES));
        return isset($set[strtolower(str_replace('_', '', $name))]);
    }

    /** Rewrites the decimal markers of an outgoing JSON body into bare number tokens. */
    private static function unquoteDecimals(RequestInterface $request): RequestInterface
    {
        $body = (string) $request->getBody();
        if (self::$decimalToken === null || !str_contains($body, 'finatic-dec:' . self::$decimalToken . ':')) {
            return $request;
        }
        $out = preg_replace('/"finatic-dec:' . self::$decimalToken . ':(-?\d+(?:\.\d+)?)"/', '$1', $body);
        if ($out === null) {
            return $request;
        }
        return $request->withBody(\GuzzleHttp\Psr7\Utils::streamFor($out))->withHeader('Content-Length', (string) strlen($out));
    }

    /**
     * Known assetType / asset_type values (including uppercase aliases such as OPTION) become the
     * lowercase wire value; unknown values pass through and the API decides. An Event Contract
     * order needs positionEffect "open" or "close" and fails here, before any request.
     *
     * @param array<string,mixed> $order
     * @return array<string,mixed>
     */
    private static function prepareOrderFields(array $order): array
    {
        $order = self::exactDecimalFields($order);
        foreach (['assetType', 'asset_type'] as $key) {
            $wire = array_key_exists($key, $order) ? self::toOrderAssetTypeWire($order[$key]) : null;
            if ($wire !== null) {
                $order[$key] = $wire;
            }
        }
        $assetKey = array_key_exists('assetType', $order) ? 'assetType' : 'asset_type';
        if (($order[$assetKey] ?? null) === 'event_contract') {
            $effectKey = array_key_exists('positionEffect', $order) ? 'positionEffect' : 'position_effect';
            $effect = is_string($order[$effectKey] ?? null) ? strtolower(trim($order[$effectKey])) : '';
            if ($effect !== 'open' && $effect !== 'close') {
                throw new \InvalidArgumentException('Event Contract orders require positionEffect "open" or "close"; no request was sent.');
            }
            $order[$effectKey] = $effect;
        }
        return $order;
    }

    // ---- Pagination -------------------------------------------------------

    /**
     * Every order of an account (keyset pagination over meta.next_page_token).
     *
     * @return \Generator<int,\Finatic\Server\Model\FDXBrokerOrder>
     */
    public function iterateOrders(string $accountId, ?int $limit = null): \Generator
    {
        return Pagination::paginate(fn (?string $t) => $this->accounts()->listOrders($accountId, $limit, null, null, null, $t));
    }

    /** @return \Generator<int,\Finatic\Server\Model\FDXBrokerPosition> */
    public function iteratePositions(string $accountId, ?int $limit = null): \Generator
    {
        return Pagination::paginate(fn (?string $t) => $this->accounts()->listPositions($accountId, $limit, null, $t));
    }

    /** @return \Generator<int,array<string,mixed>> */
    public function iterateBalances(string $accountId, ?int $limit = null): \Generator
    {
        return Pagination::paginate(fn (?string $t) => $this->accounts()->listBalances($accountId, $limit, null, $t));
    }

    /** @return \Generator<int,array<string,mixed>> */
    public function iterateTransactions(string $accountId, ?int $limit = null): \Generator
    {
        return Pagination::paginate(fn (?string $t) => $this->accounts()->listTransactions($accountId, $limit, null, null, null, $t));
    }

    /**
     * Every fill of an order (offset pagination over meta.next_offset; limit <= 1000).
     *
     * @return \Generator<int,\Finatic\Server\Model\FDXBrokerOrderFill>
     */
    public function iterateOrderFills(string $accountId, string $orderId, ?int $limit = null): \Generator
    {
        return Pagination::paginate(fn (int|string|null $o) => $this->accounts()->listOrderFills($accountId, $orderId, $limit, $o), Pagination::OFFSET);
    }
}
