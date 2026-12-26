<?php

declare(strict_types=1);

namespace AndiMb\ContaoClaudeMcpBundle\Controller;

use AndiMb\ContaoClaudeMcpBundle\Mcp\Config;
use AndiMb\ContaoClaudeMcpBundle\Mcp\Throttle;
use AndiMb\ContaoClaudeMcpBundle\Mcp\TokenStore;
use AndiMb\ContaoClaudeMcpBundle\Mcp\ToolError;
use AndiMb\ContaoClaudeMcpBundle\Mcp\Tools;
use Composer\InstalledVersions;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;

/** MCP-Endpunkt (Streamable HTTP, zustandslos). Spricht 2026-07-28 und die älteren Fassungen mit initialize. */
final class ClaudeMcpController
{
    private const MODERN = ['2026-07-28'];
    private const LEGACY = ['2025-11-25', '2025-06-18', '2025-03-26'];
    private const MAX_BODY = 6 * 1024 * 1024;

    public function __construct(
        private readonly Config $config,
        private readonly TokenStore $tokens,
        private readonly Throttle $throttle,
        private readonly Tools $tools,
        private readonly LoggerInterface $logger,
    ) {
    }

    #[Route('/claude-mcp', name: 'claude_mcp', defaults: ['_token_check' => false], priority: 100)]
    public function __invoke(Request $request): Response
    {
        if (!$this->config->isEnabled() || !$this->config->isOwnHost($request)) {
            throw new NotFoundHttpException();
        }

        // Schutz vor Zugriffen aus fremden Webseiten im Browser
        $origin = $request->headers->get('Origin');

        if (null !== $origin && !\in_array($origin, [$this->config->baseUrl(), 'https://claude.ai', 'https://claude.com'], true)) {
            return $this->error(null, -32600, 'Origin nicht erlaubt', 403);
        }

        if (!$auth = $this->authenticate($request)) {
            return new JsonResponse(['error' => 'invalid_token'], 401, [
                'WWW-Authenticate' => \sprintf('Bearer resource_metadata="%s/.well-known/oauth-protected-resource%s", scope="%s %s"', $this->config->baseUrl(), Config::PATH, Config::READ, Config::WRITE),
                'Cache-Control' => 'no-store',
            ]);
        }

        $this->throttle->hit('mcp', $auth['family'], 180);

        if (!$request->isMethod('POST')) {
            return new Response('', 405, ['Allow' => 'POST']);
        }

        $body = $request->getContent();

        if (\strlen($body) > self::MAX_BODY) {
            return $this->error(null, -32600, 'Anfrage zu groß', 413);
        }

        $message = json_decode($body, true, 64);

        if (!\is_array($message)) {
            return $this->error(null, -32700, 'Ungültiges JSON', 400);
        }

        $id = $message['id'] ?? null;
        $method = $message['method'] ?? null;
        $params = $message['params'] ?? [];

        if ('2.0' !== ($message['jsonrpc'] ?? null) || !\is_string($method) || !\is_array($params) || (null !== $id && !\is_string($id) && !\is_int($id))) {
            return $this->error(null, -32600, 'Ungültige Anfrage', 400);
        }

        if (!\array_key_exists('id', $message)) {
            return new Response('', 202);
        }

        $version = $params['_meta']['io.modelcontextprotocol/protocolVersion'] ?? null;
        $modern = null !== $version;

        if ($modern && $failure = $this->checkHeaders($request, $id, $method, $params, $version)) {
            return $failure;
        }

        $cache = $modern ? ['ttlMs' => 300000, 'cacheScope' => 'private'] : [];
        $capabilities = ['tools' => (object) []];
        $info = ['name' => 'contao', 'title' => $this->config->siteName(), 'version' => InstalledVersions::getPrettyVersion('andimb/contao-claude-mcp-bundle') ?? 'dev'];

        try {
            // Auch die Hinweise des Betreibers bekommt nur, wer noch zugreifen darf
            $tools = \in_array($method, ['initialize', 'server/discover', 'tools/list'], true) ? $this->tools->available($auth, $this->tokens->locale((int) $auth['user'])) : [];
        } catch (ToolError $e) {
            return $this->error($id, -32001, $e->getMessage(), $modern ? 403 : 200);
        }

        $result = match (true) {
            'initialize' === $method && !$modern => [
                'protocolVersion' => \in_array($params['protocolVersion'] ?? '', self::LEGACY, true) ? $params['protocolVersion'] : self::LEGACY[0],
                'capabilities' => $capabilities, 'serverInfo' => $info, 'instructions' => $this->tools->instructions(),
            ],
            'server/discover' === $method => ['supportedVersions' => [...self::MODERN, ...self::LEGACY], 'capabilities' => $capabilities, 'instructions' => $this->tools->instructions()] + $cache,
            'ping' === $method => [],
            'tools/list' === $method => ['tools' => $tools] + $cache,
            'tools/call' === $method => $this->callTool($params, $auth),
            default => null,
        };

        if (null === $result) {
            return $this->error($id, -32601, 'Methode nicht vorhanden', $modern ? 404 : 200);
        }

        if ($modern) {
            $result = ['resultType' => 'complete'] + $result + ['_meta' => ['io.modelcontextprotocol/serverInfo' => $info]];
        }

        return $this->json(['jsonrpc' => '2.0', 'id' => $id, 'result' => (object) $result]);
    }

    private function callTool(array $params, array $auth): array
    {
        $name = $params['name'] ?? '';
        $args = $params['arguments'] ?? [];

        if (!\is_string($name) || !\is_array($args)) {
            return $this->toolResult('Ungültiger Aufruf.', true);
        }

        try {
            return $this->toolResult(json_encode($this->tools->call($name, $args, $auth), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE));
        } catch (ToolError $e) {
            return $this->toolResult($e->getMessage(), true);
        } catch (\Throwable $e) {
            // Einzelheiten nur ins Server-Log, nicht nach außen
            $reference = bin2hex(random_bytes(4));
            $this->logger->error('Claude-Zugang ['.$reference.'] '.$name.': '.$e->getMessage(), ['exception' => $e]);

            return $this->toolResult('Unerwarteter Fehler, es wurde nichts gespeichert. Kennung im Server-Protokoll: '.$reference, true);
        }
    }

    private function toolResult(string $text, bool $error = false): array
    {
        return ['content' => [['type' => 'text', 'text' => $text]], 'isError' => $error];
    }

    private function authenticate(Request $request): array|null
    {
        if (1 !== preg_match('/^Bearer ([A-Za-z0-9_-]+)$/Di', (string) $request->headers->get('Authorization'), $m)) {
            return null;
        }

        $row = $this->tokens->find('at', $m[1]);

        if (!$row || !isset(Config::CLIENTS[$row['client']]) && !($this->config->testKeys && Config::TEST_CLIENT === $row['client'])) {
            return null;
        }

        $this->tokens->touch((int) $row['id']);

        return $row;
    }

    private function checkHeaders(Request $request, int|string $id, string $method, array $params, mixed $version): Response|null
    {
        if ($request->headers->get('MCP-Protocol-Version') !== $version) {
            return $this->error($id, -32020, 'MCP-Protocol-Version passt nicht zur Anfrage', 400);
        }

        if (!\in_array($version, self::MODERN, true)) {
            return $this->error($id, -32022, 'Unsupported protocol version', 400, ['supported' => [...self::MODERN, ...self::LEGACY], 'requested' => $version]);
        }

        $expected = ['Mcp-Method' => $method] + ('tools/call' === $method ? ['Mcp-Name' => $params['name'] ?? null] : []);

        foreach ($expected as $header => $value) {
            $given = $request->headers->get($header);

            if (null !== $given && preg_match('/^=\?base64\?(.*)\?=$/D', $given, $m)) {
                $given = base64_decode($m[1], true);
            }

            if ($given !== $value) {
                return $this->error($id, -32020, $header.' fehlt oder passt nicht zur Anfrage', 400);
            }
        }

        return null;
    }

    private function error(int|string|null $id, int $code, string $message, int $status, array|null $data = null): JsonResponse
    {
        return $this->json(['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => $code, 'message' => $message] + ($data ? ['data' => $data] : [])], $status);
    }

    private function json(array $data, int $status = 200): JsonResponse
    {
        $response = new JsonResponse(null, $status, ['Cache-Control' => 'no-store']);
        $response->setEncodingOptions(JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $response->setData($data);

        return $response;
    }
}
