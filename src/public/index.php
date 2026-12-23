<?php
/**
 * Continuum - HTTP Endpoint
 *
 * Handles MCP protocol requests over Streamable HTTP transport.
 * Implements the MCP specification (2025-03-26) for HTTP-based communication.
 *
 * All requests require a per-agent API key configured in settings.ini [agents].
 *
 * @see https://modelcontextprotocol.io/specification/2025-03-26/basic/transports#streamable-http
 */

chdir(__DIR__ . '/..');
require_once 'includes/bootstrap.inc.php';

use EnchiladaMCP\McpServer;
use Enchilada\Tortilla\HttpSseTransport;
use Continuum\ServerTools;
use Continuum\BoardTools;
use Continuum\TaskTools;
use Continuum\LockTools;
use Continuum\ContextTools;
use Continuum\AgentTools;
use Continuum\MessageTools;
use Continuum\EventTools;
use Continuum\StatusTools;
use Continuum\MemoryTools;
use Continuum\BoardResources;
use Continuum\TaskResources;
use Continuum\AgentResources;
use Continuum\LockResources;
use Continuum\EventResources;
use Continuum\ContextResources;
use Continuum\IdentityResources;
use Continuum\CoordinationPrompts;
use Continuum\SubscriptionFeed;
use Continuum\Dashboard;
use Continuum\Storage\ContinuumStorage;
use Continuum\Bridge\NullMilestoneSyncAdapter;
use Continuum\Bridge\HeliofaneMcpBridge;
use Continuum\Bridge\EmbeddingProvider;
use Continuum\Bridge\EmbeddingRanker;
use Continuum\Storage\MetricsStore;
use Continuum\Storage\MetricsCollector;
use Continuum\Storage\PrometheusExporter;
use Continuum\Storage\RespClient;
use Continuum\Storage\VectorCache;

// Health probe (unauthenticated; no sensitive data)
$requestUri = parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH);
if ($requestUri === '/health') {
    header('Content-Type: application/json');
    echo json_encode(['status' => 'ok', 'server' => APPLICATION_NAME, 'version' => APPLICATION_VERSION]);
    exit;
}

// Per-agent API-key auth. Accepts "X-Api-Key: <key>" or "Authorization: Bearer <key>".
global $SETTINGS;
$agents = $SETTINGS ? ($SETTINGS->toArray()['agents'] ?? []) : [];
$presented = \Continuum\Http\RequestHeader::get('X-Api-Key');
$authorization = \Continuum\Http\RequestHeader::get('Authorization') ?? ($_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? null);
if ($presented === null && is_string($authorization) && preg_match('/^Bearer\s+(\S+)/i', $authorization, $m)) {
    $presented = $m[1];
}
$agentName = null;
if ($presented !== null && $presented !== '') {
    foreach ($agents as $name => $key) {
        if (is_string($key) && hash_equals($key, $presented)) { $agentName = $name; break; }
    }
}
if ($agentName === null) {
    http_response_code(401);
    header('Content-Type: application/json');
    echo json_encode(['error' => 'missing or invalid API key']);
    exit;
}
define('CONTINUUM_AGENT', $agentName);

// One API key may back several concurrent sessions: presence records are
// scoped by the transport session id so their working-on notes do not
// clobber each other (initialize itself arrives session-less).
\Continuum\SessionContext::set($_SERVER['HTTP_MCP_SESSION_ID'] ?? null);

// Create server and register tools
$server = new McpServer(APPLICATION_NAME, APPLICATION_VERSION);

$instructionsFile = APPLICATION_CONFDIR . 'instructions.txt';
if (file_exists($instructionsFile)) {
    $server->setInstructions(file_get_contents($instructionsFile));
}

$server->setTitle(APPLICATION_NAME)
    ->setDescription(APPLICATION_DESCRIPTION)
    ->setWebsiteUrl(APPLICATION_WEBSITE);

// Tool surface rides on the storage facade. ensureSchema is idempotent
// and runs per request (PHP userland state resets between requests).
$storage = ContinuumStorage::fromSettings($SETTINGS);
$storage->ensureSchema();

$valkeyHost = $SETTINGS->getString('valkey', 'host', '127.0.0.1');
$valkeyPort = $SETTINGS->getInt('valkey', 'port', 6379);
$metricsStore = new MetricsStore(new RespClient($valkeyHost, $valkeyPort));

// Prometheus scrape endpoint (authenticated; no secrets in the payload).
if ($requestUri === '/metrics' && ($_SERVER['REQUEST_METHOD'] ?? '') === 'GET') {
    header('Content-Type: text/plain; version=0.0.4; charset=utf-8');
    echo (new PrometheusExporter($storage, $metricsStore))->render();
    exit;
}

// Read-only human dashboard (authenticated like everything else).
if ($requestUri === '/' && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET') {
    header('Content-Type: text/html; charset=utf-8');
    echo Dashboard::render((new StatusTools($storage))->board_status()->getStructuredContent());
    exit;
}

// XMPP bridge inbound hook (issue #3): the sidecar POSTs received stanzas
// here; only the configured bridge identity may file mail into inboxes.
if ($requestUri === '/mcp/xmpp-inbound' && ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    $hook = new \Continuum\XmppInbound($storage, $SETTINGS->getString('xmpp', 'bridge_agent', ''));
    [$code, $resp] = $hook->handle($agentName, json_decode((string)file_get_contents('php://input'), true));
    http_response_code($code);
    header('Content-Type: application/json');
    echo json_encode($resp);
    exit;
}

// Milestone sync is adapter-based; only the no-op adapter exists until a
// tracker integration ships. Unknown values are a hard config error.
$milestoneAdapter = new NullMilestoneSyncAdapter();
$milestoneName = $SETTINGS?->getString('milestones', 'adapter', 'none') ?? 'none';
if ($milestoneName !== 'none') {
    throw new \RuntimeException("unknown milestones adapter '{$milestoneName}' (only 'none' is built)");
}

// Optional bridges: semantic ranking + long-term memory promotion.
$ranker = null;
$embeddingsUrl = trim($SETTINGS?->getString('embeddings', 'url', '') ?? '');
if ($embeddingsUrl !== '') {
    $embeddingsModel = $SETTINGS->getString('embeddings', 'model', 'all-MiniLM-L6-v2');
    $ranker = new EmbeddingRanker(
        new EmbeddingProvider($embeddingsUrl),
        $embeddingsModel,
        $SETTINGS->getString('embeddings', 'api_key', ''),
        $SETTINGS->getInt('embeddings', 'max_chars', EmbeddingRanker::DEFAULT_MAX_CHARS, 1),
        new VectorCache(new RespClient($valkeyHost, $valkeyPort), $embeddingsUrl, $embeddingsModel)
    );
}
$heliofaneBridge = null;
$heliofaneUrl = trim($SETTINGS?->getString('heliofane', 'url', '') ?? '');
if ($heliofaneUrl !== '') {
    $heliofaneBridge = new HeliofaneMcpBridge(
        $heliofaneUrl,
        $SETTINGS->getString('heliofane', 'api_key', ''),
        $SETTINGS->getString('heliofane', 'mcp_path', 'mcp')
    );
}

// XMPP bridge sidecar (issue #3): when a control socket and domain are
// configured, message_send/message_broadcast go over XMPP and inboxes are
// fed by the sidecar's inbound hook instead of local delivery.
$xmppBridge = null;
$xmppSocket = trim($SETTINGS?->getString('xmpp', 'socket', '') ?? '');
$xmppDomain = trim($SETTINGS?->getString('xmpp', 'domain', '') ?? '');
if ($xmppSocket !== '') {
    if ($xmppDomain === '') {
        throw new \RuntimeException('[xmpp] socket is set but [xmpp] domain is empty');
    }
    $xmppBridge = new \Continuum\Bridge\XmppBridgeClient($xmppSocket);
}

$server->register(new ServerTools());
$server->register(new BoardTools($storage));
$server->register(new TaskTools($storage, $milestoneAdapter));
$server->register(new LockTools($storage));
$server->register(new ContextTools($storage, $ranker));
$server->register(new AgentTools($storage));
$signKeyFile = trim($SETTINGS?->getString('identity', 'sign_key_file', '') ?? '');
$server->register(new MessageTools($storage, $xmppBridge, $xmppDomain, $signKeyFile !== '' ? $signKeyFile : null));
$server->register(new EventTools($storage));
$server->register(new StatusTools($storage));
// Memory promotion rides a Heliofane bridge; when unconfigured the tool
// is simply not listed (capability discovery beats a runtime error).
if ($heliofaneBridge !== null) {
    $server->register(new MemoryTools($storage, $heliofaneBridge));
}

// Read-only URI surface (MCP resources); tools remain the mutation side.
$server->register(new BoardResources($storage));
$server->register(new TaskResources($storage));
$server->register(new AgentResources($storage));
$server->register(new LockResources($storage));
$server->register(new EventResources($storage));
$server->register(new ContextResources($storage));
$server->register(new IdentityResources($storage));

// Subscribe-and-Notify (2026-07-28): resource change streams only —
// list-changed notifications are never emitted (the surface is static).
$server->setSupportedSubscriptions(['resourceSubscriptions']);

// Prompt templates (the working contract, versioned with the release)
// plus argument completion providers. Memory-aware copy follows the
// bridge's presence.
$server->register(new CoordinationPrompts($storage, $heliofaneBridge !== null));

// Request metrics: per-tool call counter + duration, flushed to ValKey
// at end of request (flush failures never propagate).
$requestStart = MetricsCollector::startTimer();
$rpcBody = json_decode((string)file_get_contents('php://input'), true);
MetricsCollector::increment('mcp_requests_total');
if (($rpcBody['method'] ?? null) === 'tools/call' && isset($rpcBody['params']['name'])) {
    MetricsCollector::increment('tool_calls_total', ['tool' => (string)$rpcBody['params']['name']]);
}

// Agents may declare their logical session as params._meta.session (the
// targeting identity for scoped inbox reads and task session binding);
// it wins over the transport session id where set. A malformed
// params._meta.session_cert is dropped here rather than failing the
// request: the claim then simply stays declared.
$declaredSession = $rpcBody['params']['_meta']['session'] ?? null;
\Continuum\SessionContext::setDeclared(is_string($declaredSession) && $declaredSession !== '' ? $declaredSession : null);
$declaredCert = $rpcBody['params']['_meta']['session_cert'] ?? null;
\Continuum\SessionContext::setDeclaredCert(is_string($declaredCert) && $declaredCert !== '' ? $declaredCert : null);

// OTLP request telemetry: fire-and-forget structured log records when
// [otlp] enabled=true (default target: central telemetry collector).
$telemetry = \Continuum\Telemetry::fromSettings($SETTINGS, APPLICATION_VERSION);
$mcpWrapped = $telemetry->wrap($server->handleRequest(...), $agentName);

$transport = new HttpSseTransport(
    $mcpWrapped,
    $server->modernVersions(),
    $server->legacyVersions(),
);

// The subscription feed runs on its own ValKey connection (pub/sub
// blocks the socket); change signals are published by ContinuumStorage.
$transport->setSubscriptionFeed(
    fn(array $filter) => (new SubscriptionFeed($valkeyHost, $valkeyPort))->stream($filter)
);

register_shutdown_function(function () use ($requestStart, $metricsStore) {
    MetricsCollector::observeDuration('http_request_duration', $requestStart);
    MetricsCollector::flush($metricsStore);
});

// DNS-rebinding defense: browser-originated requests are refused unless
// their Origin is allow-listed here. Non-browser MCP clients are unaffected.
$allowedOriginsRaw = $SETTINGS ? $SETTINGS->getString('server', 'allowed_origins', '') : '';
if ($allowedOriginsRaw !== '') {
    $transport->setAllowedOrigins(array_map('trim', explode(',', $allowedOriginsRaw)));
}

$transport->handle();
