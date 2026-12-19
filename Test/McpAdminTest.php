<?php

require_once 'tests/units/Base.php';
if (file_exists(dirname(__DIR__) . '/vendor/autoload.php')) {
    require_once dirname(__DIR__) . '/vendor/autoload.php';
}

defined('AICONNECTOR_TESTING') || define('AICONNECTOR_TESTING', true);

use CarmeloSantana\PHPAgents\Provider\AnthropicProvider;
use CarmeloSantana\PHPAgents\Provider\OpenAICompatibleProvider;
use JsonRPC\Exception\AccessDeniedException;
use Kanboard\Plugin\AiConnector\Model\AiQuota;
use Kanboard\Plugin\AiConnector\Model\McpAdmin;
use Kanboard\Plugin\AiConnector\Model\ModelCatalog;
use Kanboard\Plugin\AiConnector\Model\ModelRouting;
use Kanboard\Plugin\AiConnector\Model\ProviderRegistry;
use Kanboard\Plugin\AiConnector\Model\UrlGuard;
use KanboardTests\units\Base;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * The MCP handlers: app admins only, no key or private address in any answer, and only
 * changes the settings page would accept. No network: every provider has a mock client.
 */
class McpAdminTest extends Base
{
    private const STORED = 'canary-stored-5f1d7c';
    private const ENVIRONMENT = 'canary-environment-91be04';
    private const ENV_VARS = ['ANTHROPIC_API_KEY', 'OPENAI_API_KEY', 'XAI_API_KEY', 'GEMINI_API_KEY', 'MISTRAL_API_KEY', 'OLLAMA_HOST'];

    /** @var list<string> every line the plugin logged */
    public array $logged = [];
    /** @var list<array{method:string,url:string,options:array}> every request a mock client saw */
    private array $requests = [];

    protected function setUp(): void
    {
        parent::setUp();
        foreach (self::ENV_VARS as $v) {
            putenv($v);
        }
        $driver = ['sqlite' => 'Sqlite', 'mysql' => 'Mysql', 'postgres' => 'Postgres'][DB_DRIVER];
        require_once __DIR__ . "/../Schema/$driver.php";
        ("\\Kanboard\\Plugin\\AiConnector\\Schema\\version_1")($this->container['db']->getConnection());
        ("\\Kanboard\\Plugin\\AiConnector\\Schema\\version_2")($this->container['db']->getConnection());
        UrlGuard::setResolverForTesting(fn (string $host): array => match ($host) {
            'api.openai.com', 'proxy.example.com' => ['93.184.216.34'],
            'localhost', 'ollama.lan' => ['127.0.0.1'],
            'evil.example' => ['169.254.169.254'],
            default => [],
        });
        $this->container['hook']->on(ProviderRegistry::FEATURES_HOOK, fn () => [
            ['id' => 'kensho.clarify', 'label' => 'Clarify', 'plugin' => 'Kensho'],
            ['id' => 'pulse.digest', 'label' => 'Digest', 'plugin' => 'Pulse'],
        ]);
        $test = $this;
        $this->container['logger'] = new class($test) extends \Psr\Log\AbstractLogger {
            public function __construct(private $test) {}
            public function log($level, $message, array $context = []): void
            {
                $this->test->logged[] = $message . json_encode($context);
            }
        };
        $this->seed('application_url', 'https://board.example.com/');
        $this->signIn('app-admin');
    }

    protected function tearDown(): void
    {
        UrlGuard::setResolverForTesting(null);
        foreach (self::ENV_VARS as $v) {
            putenv($v);
        }
        parent::tearDown();
    }

    private function signIn(?string $role): void
    {
        $_SESSION = $role === null ? [] : ['user' => ['id' => 1, 'username' => 'admin', 'role' => $role]];
    }

    private function seed(string $option, string $value): void
    {
        $db = $this->container['db'];
        $db->table('settings')->eq('option', $option)->remove();
        $db->table('settings')->insert(['option' => $option, 'value' => $value]);
        $this->container['memoryCache']->flush();
    }

    private static function profile(string $id, string $provider, string $baseUrl = '', bool $available = false): array
    {
        return ['id' => $id, 'label' => "Label $id", 'provider' => $provider, 'model' => "model-$id", 'base_url' => $baseUrl, 'available' => $available];
    }

    private function seedProfiles(array $profiles, string $default = ''): void
    {
        $this->seed(ProviderRegistry::PROFILES_KEY, json_encode($profiles));
        $this->seed(ProviderRegistry::DEFAULT_KEY, $default);
    }

    private function key(string $id, string $key = self::STORED): void
    {
        $this->seed(ProviderRegistry::KEY_PREFIX . $id, $key);
    }

    private function settings(): array
    {
        return $this->container['db']->table('settings')->asc('option')->findAll();
    }

    private function registry(): ProviderRegistry
    {
        return new ProviderRegistry($this->container);
    }

    private function admin(?ProviderRegistry $registry = null, ?ModelCatalog $catalog = null): McpAdmin
    {
        return new McpAdmin($this->container, $registry, $catalog);
    }

    /** A mock HTTP client that records each request and answers with $answers in turn (the last one repeats). */
    private function client(MockResponse|\Throwable ...$answers): MockHttpClient
    {
        return new MockHttpClient(function (string $method, string $url, array $options) use (&$answers) {
            $this->requests[] = compact('method', 'url', 'options');
            $answer = count($answers) > 1 ? array_shift($answers) : $answers[0];
            if ($answer instanceof \Throwable) {
                throw $answer;
            }
            return clone $answer;
        });
    }

    private static function reply(array $body, int $status = 200): MockResponse
    {
        return new MockResponse((string) json_encode($body), ['http_code' => $status, 'response_headers' => ['content-type' => 'application/json']]);
    }

    /** McpAdmin whose provider is an OpenAI-compatible one on $client. */
    private function withClient(MockHttpClient $client, ?string $key = self::STORED): McpAdmin
    {
        $registry = $this->registry();
        $registry->setProviderForTesting(new OpenAICompatibleProvider(model: 'm', apiKey: (string) $key, httpClient: $client));
        return $this->admin($registry);
    }

    /** McpAdmin whose Ollama requests go to $client, after the real URL guard passes. */
    private function withOllama(MockHttpClient $client): McpAdmin
    {
        $catalog = new class($this->container) extends ModelCatalog {
            public ?MockHttpClient $mock = null;
            protected function httpClient(string $baseUrl): \Symfony\Contracts\HttpClient\HttpClientInterface
            {
                parent::httpClient($baseUrl);
                return $this->mock;
            }
        };
        $catalog->mock = $client;
        return $this->admin(null, $catalog);
    }

    private function refusal(callable $call): string
    {
        try {
            $call();
        } catch (\InvalidArgumentException $e) {
            return $e->getMessage();
        }
        $this->fail('expected a refusal');
    }

    // ── who may call ─────────────────────────────────────────────────────────

    public static function actions(): array
    {
        return [
            'list' => ['listProfiles', []],
            'routing' => ['showRouting', []],
            'models' => ['listModels', ['profile_id' => 'a']],
            'test' => ['testProfile', ['profile_id' => 'a']],
            'create' => ['createProfile', ['provider' => 'anthropic', 'label' => 'New']],
            'update' => ['updateProfile', ['profile_id' => 'a', 'label' => 'Changed']],
            'set_default' => ['setDefaultProfile', ['profile_id' => 'b']],
            'assign_model' => ['assignModel', ['level' => 'plugin', 'target' => 'Kensho', 'profile_id' => 'b']],
        ];
    }

    /**
     * Catches: the admin check missing from any one handler, or replaced by "signed in".
     *
     * @dataProvider actions
     */
    #[DataProvider('actions')]
    public function testEveryoneBelowAppAdminIsRefusedAndNothingChanges(string $handler, array $args): void
    {
        $this->seedProfiles([self::profile('a', 'openai'), self::profile('b', 'openai')], 'a');
        $this->key('a');
        $this->key('b');
        $before = $this->settings();
        $admin = $this->withClient($this->client(self::reply(['data' => []])));

        foreach (['app-manager', 'app-user', null] as $role) {
            $this->signIn($role);
            try {
                $admin->$handler($args);
                $this->fail("$handler ran for " . ($role ?? 'nobody'));
            } catch (AccessDeniedException) {
            }
        }
        $this->assertSame($before, $this->settings());
        $this->assertSame([], $this->requests);
        $this->assertSame(0, $this->container['db']->table(AiQuota::TABLE)->count());

        $this->signIn('app-admin');
        $this->assertNotEmpty($admin->$handler($args));
    }

    // ── secrets ──────────────────────────────────────────────────────────────

    /** Catches: a key, key hint, base URL path or OLLAMA_HOST added to any answer, refusal or log line. */
    public function testNoAnswerRefusalOrLogLineCarriesAKeyOrPrivateAddress(): void
    {
        putenv('OPENAI_API_KEY=' . self::ENVIRONMENT);
        putenv('OLLAMA_HOST=http://secret-ollama-host.lan:11434');
        $this->seedProfiles([
            self::profile('a', 'openai', 'https://proxy.example.com/url-token-77/v1?token=url-token-88'),
            self::profile('b', 'openai'),
            self::profile('o', 'ollama'),
            self::profile('h', 'anthropic'),
        ], 'a');
        $this->key('a');
        $this->key('h');

        // Both actions get an error body, and a transport error, that echo the key and its header.
        $leak = 'Authorization: Bearer ' . self::STORED . ' and ' . self::ENVIRONMENT;
        $clients = [
            $this->client(self::reply(['error' => ['message' => $leak]], 401)),
            $this->client(new TransportException($leak)),
            $this->client(self::reply(['data' => [['id' => "model\x07 " . self::STORED, 'name' => str_repeat('n', 185) . self::ENVIRONMENT]]])),
        ];
        $out = [];
        $try = function (callable $call) use (&$out): void {
            try {
                $out[] = json_encode($call(), JSON_THROW_ON_ERROR);
            } catch (\InvalidArgumentException $e) {
                $out[] = $e->getMessage();
            }
        };
        foreach ($clients as $i => $client) {
            $admin = $this->withClient($client);
            // b never sends a's stored key, so only a's provider could put it in a model name.
            foreach ($i === 2 ? ['a'] : ['a', 'b'] as $id) {
                $try(fn () => $admin->listModels(['profile_id' => $id]));
                $try(fn () => $admin->testProfile(['profile_id' => $id]));
            }
        }
        $real = $this->admin();
        $try(fn () => $real->listModels(['profile_id' => 'o']));
        $try(fn () => $real->testProfile(['profile_id' => 'o']));
        $try(fn () => $real->listProfiles([]));
        $try(fn () => $real->showRouting([]));
        $try(fn () => $real->updateProfile(['profile_id' => 'a', 'label' => 'Renamed']));
        $try(fn () => $real->updateProfile(['profile_id' => 'o', 'label' => 'Renamed']));
        $try(fn () => $real->createProfile(['provider' => 'openai', 'label' => 'Copy', 'server_from' => 'a']));
        $try(fn () => $real->createProfile(['provider' => 'openai', 'label' => 'New']));
        $try(fn () => $real->createProfile(['provider' => 'ollama', 'label' => 'New']));
        $try(fn () => $real->setDefaultProfile(['profile_id' => 'b']));
        $try(fn () => $real->assignModel(['level' => 'feature', 'target' => 'kensho.clarify', 'profile_id' => 'b']));

        $all = implode("\n", [...$out, ...$this->logged]);
        $this->assertCount(21, $out);
        foreach (['canary', self::STORED, self::ENVIRONMENT, 'Bearer', 'secret-ollama-host', 'url-token', 'OPENAI_API_KEY', 'OLLAMA_HOST'] as $secret) {
            $this->assertStringNotContainsString($secret, $all);
        }
    }

    // ── list ─────────────────────────────────────────────────────────────────

    /** Catches: a wrong key state, a saved path in `server`, or a private host shown for a provider that ignores it. */
    public function testListDescribesEachProfile(): void
    {
        putenv('OPENAI_API_KEY=' . self::ENVIRONMENT);
        $this->seedProfiles([
            self::profile('stored', 'anthropic', 'https://ignored.example.com', true),
            self::profile('env', 'openai', 'https://proxy.example.com:8443/v1'),
            self::profile('missing', 'gemini'),
            self::profile('keyless', 'ollama'),
        ], 'env');
        $this->key('stored');

        $out = $this->admin()->listProfiles([]);

        $this->assertSame([
            'id' => 'stored', 'label' => 'Label stored', 'provider' => 'anthropic', 'model' => 'model-stored', 'server' => 'default',
            'key' => 'stored', 'ready' => true, 'is_default' => false, 'available_to_users' => true,
        ], $out['profiles'][0]);
        $this->assertSame(['default', 'https://proxy.example.com:8443', 'default', 'default'], array_column($out['profiles'], 'server'));
        $this->assertSame(['stored', 'environment', 'missing', 'not_needed'], array_column($out['profiles'], 'key'));
        $this->assertSame([true, true, false, true], array_column($out['profiles'], 'ready'));
        $this->assertSame([false, true, false, false], array_column($out['profiles'], 'is_default'));
        $this->assertSame('env', $out['default_profile_id']);
        $this->assertSame(['requests_per_hour' => 30, 'max_input_chars' => 32000, 'max_concurrent' => 3], $out['limits']);
        $this->assertSame(['private_networks' => false, 'host_allow_list' => false], $out['network']);
        $this->assertSame([4, null], [$out['total'], $out['next_offset']]);
    }

    /** Catches: the network summary naming hosts, or not following the settings. */
    public function testTheNetworkSummaryIsTwoFlags(): void
    {
        $this->seed(UrlGuard::ALLOW_PRIVATE_KEY, '1');
        $this->seed(UrlGuard::ALLOWED_HOSTS_KEY, 'internal.example.com');
        $this->assertSame(['private_networks' => true, 'host_allow_list' => true], $this->admin()->listProfiles([])['network']);
    }

    /** Catches: an off-by-one in next_offset, or a missing lower or upper bound. */
    public function testListPagesAndRefusesPagesOutsideTheLimits(): void
    {
        $this->seedProfiles(array_map(fn (int $i) => self::profile("p$i", 'ollama'), range(1, 3)));
        $first = $this->admin()->listProfiles(['limit' => 2]);
        $this->assertSame([['p1', 'p2'], 3, 2], [array_column($first['profiles'], 'id'), $first['total'], $first['next_offset']]);
        $last = $this->admin()->listProfiles(['limit' => 2, 'offset' => 2]);
        $this->assertSame([['p3'], null], [array_column($last['profiles'], 'id'), $last['next_offset']]);
        $this->assertNull($this->admin()->listProfiles(['limit' => 3])['next_offset']);

        foreach ([['limit' => 0], ['limit' => 101], ['offset' => -1]] as $args) {
            $this->assertStringContainsString('must be', $this->refusal(fn () => $this->admin()->listProfiles($args)));
            $this->assertStringContainsString('must be', $this->refusal(fn () => $this->admin()->showRouting($args)));
        }
    }

    // ── routing ──────────────────────────────────────────────────────────────

    /** Catches: showing the assignment as the result when the assigned profile is not ready. */
    public function testRoutingShowsAssignedAndResolvedProfilesAndBrokenAssignments(): void
    {
        $this->seedProfiles([self::profile('a', 'ollama'), self::profile('b', 'ollama'), self::profile('unready', 'gemini')], 'a');
        $this->seed(ModelRouting::CONFIG_KEY, json_encode([
            'plugins' => ['Kensho' => 'b'], 'features' => ['pulse.digest' => 'unready', 'gone.feature' => 'deleted'], 'locked' => ['pulse.digest'],
        ]));

        $out = $this->admin()->showRouting([]);

        $this->assertSame([
            ['id' => 'kensho.clarify', 'label' => 'Clarify', 'plugin' => 'Kensho', 'assigned_profile_id' => null, 'locked' => false, 'resolved_profile_id' => 'b'],
            ['id' => 'pulse.digest', 'label' => 'Digest', 'plugin' => 'Pulse', 'assigned_profile_id' => 'unready', 'locked' => true, 'resolved_profile_id' => 'a'],
        ], $out['features']);
        $this->assertSame([['plugin' => 'Kensho', 'profile_id' => 'b']], $out['plugins']);
        $this->assertSame([
            ['level' => 'feature', 'target' => 'pulse.digest', 'profile_id' => 'unready', 'reason' => 'not ready'],
            ['level' => 'feature', 'target' => 'gone.feature', 'profile_id' => 'deleted', 'reason' => 'missing'],
        ], $out['broken_assignments']);
        $this->assertSame([2, null, false], [$out['total'], $out['next_offset'], $out['truncated']]);
        $this->assertSame(1, $this->admin()->showRouting(['limit' => 1])['next_offset']);
    }

    /** Catches: a read that calls getContextWindow(), which writes its cache setting. */
    public function testReadingWritesNothing(): void
    {
        $this->seedProfiles([self::profile('a', 'ollama'), self::profile('b', 'gemini')], 'a');
        $this->seed(ModelRouting::CONFIG_KEY, json_encode(['plugins' => ['Kensho' => 'b']]));
        $before = $this->settings();
        $this->admin()->listProfiles([]);
        $this->admin()->showRouting([]);
        $this->assertSame($before, $this->settings());
    }

    // ── models ───────────────────────────────────────────────────────────────

    /** Catches: trusting php-agents' guessed window, not cleaning names, or leaving the request without a total time limit. */
    public function testModelsListsWhatTheProviderOffers(): void
    {
        $this->seedProfiles([self::profile('a', 'openai')], 'a');
        $this->key('a');
        $out = $this->withClient($this->client(self::reply(['data' => [
            ['id' => 'small', 'display_name' => "Sma\x1b[31mll\n", 'context_window' => 8000],
            ['id' => str_repeat('é', 300)],
        ]])))->listModels(['profile_id' => 'a']);

        $this->assertSame(['a', 'provider', 2, null], [$out['profile_id'], $out['source'], $out['total'], $out['next_offset']]);
        $this->assertSame(['id' => 'small', 'name' => 'Sma [31mll', 'context_window' => 8000], $out['models'][0]);
        $this->assertSame([str_repeat('é', 191), null], [$out['models'][1]['id'], $out['models'][1]['context_window']]);
        $this->assertCount(1, $this->requests);
        $this->assertSame('GET', $this->requests[0]['method']);
        $this->assertSame(20.0, $this->requests[0]['options']['max_duration']);
    }

    /** Catches: a body over 2 MiB being read and decoded. */
    public function testAnOversizedModelListIsNotRead(): void
    {
        $this->seedProfiles([self::profile('a', 'openai')], 'a');
        $this->key('a');
        $big = ['data' => [['id' => 'big', 'description' => str_repeat('x', 2_200_000)]]];
        $out = $this->withClient($this->client(self::reply($big)))->listModels(['profile_id' => 'a']);
        $this->assertSame([], $out['models']);
    }

    /** Catches: presenting php-agents' static Claude list as the provider's answer. */
    public function testAnthropicFallbackIsReportedAsTheBuiltInList(): void
    {
        $this->seedProfiles([self::profile('a', 'anthropic')], 'a');
        $this->key('a');
        $registry = $this->registry();
        $registry->setProviderForTesting(new AnthropicProvider(model: 'm', apiKey: self::STORED, httpClient: $this->client(self::reply(['error' => []], 401))));
        $out = $this->admin($registry)->listModels(['profile_id' => 'a']);
        $this->assertSame('built_in_list', $out['source']);
        $this->assertNotEmpty($out['models']);
        $this->assertSame([null], array_values(array_unique(array_column($out['models'], 'context_window'))));
        $this->assertSame(5.0, $this->requests[0]['options']['max_duration']);

        $registry->setProviderForTesting(new AnthropicProvider(model: 'm', apiKey: self::STORED, httpClient: $this->client(
            self::reply(['data' => [['id' => 'claude-x', 'display_name' => 'Claude X', 'max_input_tokens' => 1000]], 'has_more' => false]))));
        $out = $this->admin($registry)->listModels(['profile_id' => 'a']);
        $this->assertSame(['provider', [['id' => 'claude-x', 'name' => 'Claude X', 'context_window' => 1000]]], [$out['source'], $out['models']]);
    }

    /** Catches: using php-agents' Ollama models(), which sends one more request per installed model. */
    public function testOllamaModelsTakeExactlyOneRequest(): void
    {
        $this->seed(UrlGuard::ALLOW_PRIVATE_KEY, '1');
        $this->seedProfiles([self::profile('o', 'ollama', 'http://ollama.lan:11434/v1')], 'o');
        $out = $this->withOllama($this->client(self::reply(['models' => [['name' => 'llama3.2:latest'], ['name' => 'qwen3:8b'], ['name' => 7], 'junk']])))
            ->listModels(['profile_id' => 'o']);

        $this->assertSame(['llama3.2:latest', 'qwen3:8b'], array_column($out['models'], 'id'));
        $this->assertSame([null, null], array_column($out['models'], 'context_window'));
        $this->assertSame([['GET', 'http://ollama.lan:11434/api/tags']], array_map(fn ($r) => [$r['method'], $r['url']], $this->requests));
        $this->assertSame(20.0, $this->requests[0]['options']['max_duration']);
    }

    /** Catches: an Ollama failure escaping as an exception, or its 2 MiB cap being dropped. */
    public function testAnOllamaFailureOrOversizedBodyIsAnEmptyList(): void
    {
        $this->seed(UrlGuard::ALLOW_PRIVATE_KEY, '1');
        $this->seedProfiles([self::profile('o', 'ollama')], 'o');
        foreach ([
            new TransportException('connection refused'),
            new MockResponse('not json'),
            self::reply(['error' => 'x'], 500),
            self::reply(['models' => [['name' => 'big', 'x' => str_repeat('x', 2_200_000)]]]),
        ] as $answer) {
            $out = $this->withOllama($this->client($answer))->listModels(['profile_id' => 'o']);
            $this->assertSame([], $out['models']);
            $this->assertStringContainsString('returned no models', $out['message']);
        }
    }

    /** Catches: an empty answer passed on without saying that the key or the server may be at fault. */
    public function testAnEmptyAnswerExplainsItself(): void
    {
        $this->seedProfiles([self::profile('a', 'openai')], 'a');
        $this->key('a');
        $out = $this->withClient($this->client(self::reply([], 401)))->listModels(['profile_id' => 'a']);
        $this->assertSame([], $out['models']);
        $this->assertSame('The provider returned no models. It may be unreachable, or it may have refused the key.', $out['message']);
    }

    /** Catches: counting before the search filter, or a page that ignores offset. */
    public function testModelsSearchAndPaging(): void
    {
        $this->seedProfiles([self::profile('a', 'openai')], 'a');
        $this->key('a');
        $models = array_map(fn (int $i) => ['id' => "gpt-$i"], range(1, 60));
        $models[] = ['id' => 'other', 'display_name' => 'Fancy GPT'];
        $models[] = ['id' => 'unrelated'];
        $admin = $this->withClient($this->client(self::reply(['data' => $models])));

        $page = $admin->listModels(['profile_id' => 'a', 'search' => 'GPT']);
        $this->assertSame([50, 61, 50], [count($page['models']), $page['total'], $page['next_offset']]);
        $page = $admin->listModels(['profile_id' => 'a', 'search' => 'gpt', 'offset' => 50, 'limit' => 200]);
        $this->assertSame(['gpt-51', 11, null], [$page['models'][0]['id'], count($page['models']), $page['next_offset']]);
        $none = $admin->listModels(['profile_id' => 'a', 'search' => 'zzz']);
        $this->assertSame(0, $none['total']);
        $this->assertArrayNotHasKey('message', $none);

        $sent = count($this->requests);
        foreach ([0, 201] as $limit) {
            $this->refusal(fn () => $admin->listModels(['profile_id' => 'a', 'limit' => $limit]));
        }
        $this->assertCount($sent, $this->requests, 'a refused page sends nothing');
    }

    /** Catches: the guard's message, which names the host, reaching the caller; or a request to a refused host. */
    public function testABlockedHostSendsNothingAndGivesOnlyTheReason(): void
    {
        $this->seedProfiles([self::profile('o', 'ollama', 'http://evil.example/v1'), self::profile('a', 'openai', 'http://evil.example/v1')], 'o');
        $this->key('a');
        $client = $this->client(self::reply(['models' => [['name' => 'x']]]));
        foreach ([fn () => $this->withOllama($client)->listModels(['profile_id' => 'o']), fn () => $this->admin()->listModels(['profile_id' => 'a'])] as $call) {
            $message = $this->refusal($call);
            $this->assertStringContainsString('blocked_address', $message);
            $this->assertStringNotContainsString('evil.example', $message);
        }
        $test = $this->admin()->testProfile(['profile_id' => 'a']);
        $this->assertFalse($test['ok']);
        $this->assertStringContainsString('blocked_address', $test['message']);
        $this->assertStringNotContainsString('evil.example', $test['message']);
        $this->assertSame([], $this->requests);
    }

    /** Catches: contacting a provider for an unknown profile or one without a key, which would also spend quota. */
    public function testUnknownAndKeylessProfilesAreRefusedBeforeAnyRequest(): void
    {
        $this->seedProfiles([self::profile('a', 'openai'), self::profile('nokey', 'openai')], 'a');
        $this->key('a');
        $admin = $this->withClient($this->client(self::reply(['data' => []])));
        foreach (['listModels', 'testProfile', 'setDefaultProfile'] as $handler) {
            $this->assertStringContainsString('Unknown profile', $this->refusal(fn () => $admin->$handler(['profile_id' => 'ghost'])));
            $this->assertStringContainsString('no API key', $this->refusal(fn () => $admin->$handler(['profile_id' => 'nokey'])));
        }
        $this->assertSame([], $this->requests);
        $this->assertSame(0, $this->container['db']->table(AiQuota::TABLE)->count());
        $this->assertSame('a', $this->registry()->getDefaultProfileId());
    }

    // ── test ─────────────────────────────────────────────────────────────────

    private static function chat(string $content): MockResponse
    {
        return self::reply(['id' => 'r', 'model' => 'm', 'choices' => [['message' => ['role' => 'assistant', 'content' => $content], 'finish_reason' => 'stop']]]);
    }

    /** Catches: the 30 s total dropped or raised past the 35 s the official image gives a worker, the request not counting in the quota, or model output being returned. */
    public function testTestSendsOneCappedCountedRequest(): void
    {
        $this->seedProfiles([self::profile('a', 'openai')], 'a');
        $this->key('a');
        $out = $this->withClient($this->client(self::chat('{"ok":true,"note":"model-output"}')))->testProfile(['profile_id' => 'a']);

        $this->assertSame(['ok', 'message', 'duration_ms'], array_keys($out));
        $this->assertTrue($out['ok']);
        $this->assertIsInt($out['duration_ms']);
        $this->assertStringNotContainsString('model-output', json_encode($out));
        $this->assertCount(1, $this->requests);
        $this->assertSame(30.0, $this->requests[0]['options']['max_duration']);
        $this->assertSame(1, (new AiQuota($this->container))->usedThisHour(1));
    }

    /** Catches: the shorter limit leaking into the web test or any other caller of structured(). */
    public function testTheDurationCapBelongsToTheClone(): void
    {
        $registry = $this->registry();
        $registry->setProviderForTesting(new OpenAICompatibleProvider(model: 'm', apiKey: 'k', httpClient: $this->client(self::chat('{}'))));
        $registry->withMaxDuration(45.0)->structured([['role' => 'user', 'content' => 'x']], '{"type":"object"}');
        $registry->structured([['role' => 'user', 'content' => 'x']], '{"type":"object"}');
        $this->assertSame([45.0, 600.0], array_map(fn ($r) => $r['options']['max_duration'], $this->requests));
    }

    /** Catches: asking the provider before the quota. */
    public function testAQuotaRefusalSendsNothing(): void
    {
        $this->seedProfiles([self::profile('a', 'openai')], 'a');
        $this->key('a');
        $this->seed(AiQuota::REQUESTS_PER_HOUR, '1');
        $admin = $this->withClient($this->client(self::chat('{"ok":true}')));
        $this->assertTrue($admin->testProfile(['profile_id' => 'a'])['ok']);
        $out = $admin->testProfile(['profile_id' => 'a']);
        $this->assertFalse($out['ok']);
        $this->assertStringContainsString('AI limit', $out['message']);
        $this->assertCount(1, $this->requests);
    }

    // ── create ───────────────────────────────────────────────────────────────

    /** Catches: the first profile not becoming the default, or the answer losing the page where the key goes. */
    public function testCreateAddsAProfileThatWaitsForItsKey(): void
    {
        $out = $this->admin()->createProfile(['provider' => 'anthropic', 'label' => 'Claude']);

        $id = $out['profile']['id'];
        $this->assertSame(['id' => $id, 'label' => 'Claude', 'provider' => 'anthropic', 'model' => ProviderRegistry::DEFAULT_MODELS['anthropic'],
            'server' => 'default', 'key' => 'missing', 'ready' => false, 'is_default' => true, 'available_to_users' => false], $out['profile']);
        $this->assertStringContainsString('controller=AiConnectorSettingsController', $out['settings_url']);
        $this->assertStringContainsString('edit=' . $id, $out['settings_url']);
        $this->assertStringStartsWith('https://board.example.com/', $out['settings_url']);

        $second = $this->admin()->createProfile(['provider' => 'mistral', 'label' => 'M', 'model' => 'mistral-small']);
        $this->assertFalse($second['profile']['is_default']);
        $this->assertSame([$id, $second['profile']['id']], array_column($this->registry()->getProfiles(), 'id'));
        $this->assertSame('mistral-small', $second['profile']['model']);
    }

    /** Catches: the web screen's provider check left behind in the controller, or an api_key or base_url argument being read. */
    public function testCreateRefusesUnknownProvidersAndIgnoresKeysAndAddresses(): void
    {
        $before = $this->settings();
        $this->refusal(fn () => $this->admin()->createProfile(['provider' => 'llamacpp', 'label' => 'X']));
        $this->assertSame($before, $this->settings());

        $id = $this->admin()->createProfile(['provider' => 'openai', 'label' => 'X', 'api_key' => 'planted', 'base_url' => 'https://proxy.example.com'])['profile']['id'];
        $this->assertFalse($this->registry()->hasStoredKey($id));
        $this->assertSame('', $this->registry()->findProfile($id)['base_url']);
    }

    /** Catches: the SSRF check being skipped for a profile created from a tool. */
    public function testCreateAppliesTheUrlGuard(): void
    {
        $message = $this->refusal(fn () => $this->admin()->createProfile(['provider' => 'ollama', 'label' => 'Local']));
        $this->assertStringContainsString('private_network', $message);
        $this->assertStringNotContainsString('localhost', $message);
        $this->assertStringContainsString('https://board.example.com/?controller=AiConnectorSettingsController&action=show', $message, 'not HTML-escaped');
        $this->assertSame([], $this->registry()->getProfiles());
    }

    /** Catches: the reused address not being copied, or the other profile's key coming along. */
    public function testServerFromReusesTheAddressOfTheSameProvider(): void
    {
        $this->seedProfiles([self::profile('a', 'openai', 'https://proxy.example.com/v1')], 'a');
        $this->key('a');
        $out = $this->admin()->createProfile(['provider' => 'openai', 'label' => 'Second', 'server_from' => 'a']);
        $this->assertSame(['https://proxy.example.com', 'missing'], [$out['profile']['server'], $out['profile']['key']]);
        $this->assertSame('https://proxy.example.com/v1', $this->registry()->findProfile($out['profile']['id'])['base_url']);
    }

    /**
     * Catches: an environment key sent to a server that so far only got its own stored key; the
     * provider check or the unknown-id check dropped from server_from.
     */
    public function testServerFromIsRefusedWhenItWouldRedirectAKeyOrDoesNotMatch(): void
    {
        $this->seedProfiles([
            self::profile('own', 'openai', 'https://proxy.example.com/v1'),
            self::profile('home', 'openai', 'https://api.openai.com/v1'),
            self::profile('shared', 'openai_responses', 'https://proxy.example.com/v1'),
        ], 'own');
        $this->key('own');
        $this->key('home');
        putenv('OPENAI_API_KEY=' . self::ENVIRONMENT);
        $before = $this->settings();
        foreach ([['openai', 'own'], ['openai_responses', 'home'], ['openai', 'ghost'], ['openai', '']] as [$provider, $from]) {
            $this->refusal(fn () => $this->admin()->createProfile(['provider' => $provider, 'label' => 'X', 'server_from' => $from]));
        }
        $this->assertSame($before, $this->settings());

        // The provider's own server, and a server that already gets the environment key, are fine.
        $this->assertSame('environment', $this->admin()->createProfile(['provider' => 'openai', 'label' => 'X', 'server_from' => 'home'])['profile']['key']);
        $this->assertSame('environment', $this->admin()->createProfile(['provider' => 'openai_responses', 'label' => 'X', 'server_from' => 'shared'])['profile']['key']);
    }

    // ── update ───────────────────────────────────────────────────────────────

    /** Catches: an edit that clears the key, moves the server, or drops "available to users". */
    public function testUpdateChangesOnlyLabelAndModel(): void
    {
        $this->seedProfiles([self::profile('a', 'openai', 'https://proxy.example.com/v1', true), self::profile('b', 'gemini')], 'a');
        $this->key('a');
        $out = $this->admin()->updateProfile(['profile_id' => 'a', 'model' => 'new-model', 'provider' => 'ollama', 'base_url' => 'http://evil.example']);

        $this->assertSame(['label' => 'Label a', 'model' => 'model-a'], $out['previous']);
        $this->assertSame('new-model', $out['profile']['model']);
        $this->assertSame(['id' => 'a', 'label' => 'Label a', 'provider' => 'openai', 'model' => 'new-model', 'base_url' => 'https://proxy.example.com/v1', 'available' => true],
            $this->registry()->findProfile('a'));
        $this->assertSame(self::profile('b', 'gemini'), $this->registry()->findProfile('b'));
        $this->assertSame(self::STORED, $this->container['configModel']->get(ProviderRegistry::KEY_PREFIX . 'a'));
        $this->assertSame('Renamed', $this->admin()->updateProfile(['profile_id' => 'a', 'label' => 'Renamed'])['profile']['label']);
    }

    /** Catches: an unknown id creating a new profile, as an unknown id does in the web form. */
    public function testUpdateRefusesUnknownIdsAndEmptyChanges(): void
    {
        $this->seedProfiles([self::profile('a', 'anthropic')], 'a');
        $before = $this->settings();
        $this->refusal(fn () => $this->admin()->updateProfile(['profile_id' => 'ghost', 'label' => 'X']));
        $this->refusal(fn () => $this->admin()->updateProfile(['profile_id' => 'a']));
        $this->assertSame($before, $this->settings());
    }

    // ── set_default and assign_model ─────────────────────────────────────────

    /** Catches: the previous default read after the save. */
    public function testSetDefaultReturnsTheOldDefault(): void
    {
        $this->seedProfiles([self::profile('a', 'ollama'), self::profile('b', 'ollama')]);
        $this->assertSame(['default_profile_id' => 'b', 'previous_default_profile_id' => null], $this->admin()->setDefaultProfile(['profile_id' => 'b']));
        $this->assertSame(['default_profile_id' => 'a', 'previous_default_profile_id' => 'b'], $this->admin()->setDefaultProfile(['profile_id' => 'a']));
        $this->assertSame('a', $this->registry()->getDefaultProfileId());
    }

    /** Catches: validating or rewriting the whole map, which fails when another assignment is already broken. */
    public function testAssignChangesOneAssignmentEvenWhileAnotherIsBroken(): void
    {
        $this->seedProfiles([self::profile('a', 'ollama'), self::profile('b', 'ollama')], 'a');
        $start = ['plugins' => ['Gone' => 'deleted'], 'features' => ['pulse.digest' => 'a'], 'locked' => ['pulse.digest']];
        $this->seed(ModelRouting::CONFIG_KEY, json_encode($start));

        $out = $this->admin()->assignModel(['level' => 'feature', 'target' => 'kensho.clarify', 'profile_id' => 'b']);
        $this->assertSame(['level' => 'feature', 'target' => 'kensho.clarify', 'profile_id' => 'b', 'previous_profile_id' => null, 'resolved_profile_id' => 'b'], $out);
        $start['features']['kensho.clarify'] = 'b';
        $this->assertSame($start, (new ModelRouting($this->container))->assignments());

        $out = $this->admin()->assignModel(['level' => 'plugin', 'target' => 'Kensho', 'profile_id' => 'b']);
        $this->assertSame([null, 'b'], [$out['previous_profile_id'], $out['resolved_profile_id']]);

        $out = $this->admin()->assignModel(['level' => 'feature', 'target' => 'kensho.clarify', 'profile_id' => '']);
        $this->assertSame([null, 'b', 'b'], [$out['profile_id'], $out['previous_profile_id'], $out['resolved_profile_id']], 'inherits from the plugin');
        $out = $this->admin()->assignModel(['level' => 'plugin', 'target' => 'Kensho', 'profile_id' => '']);
        $this->assertSame('a', $out['resolved_profile_id'], 'inherits the default');
        $this->assertSame(['Gone' => 'deleted'], (new ModelRouting($this->container))->assignments()['plugins']);
    }

    /** Catches: an unready profile, an unregistered target or a made-up level being stored. */
    public function testAssignRefusesWhatWouldNotWork(): void
    {
        $this->seedProfiles([self::profile('a', 'ollama'), self::profile('nokey', 'gemini')], 'a');
        $before = $this->settings();
        foreach ([
            ['feature', 'kensho.clarify', 'ghost'], ['feature', 'kensho.clarify', 'nokey'], ['feature', 'Kensho', 'a'],
            ['plugin', 'Nobody', 'a'], ['plugin', 'Nobody', ''], ['locked', 'kensho.clarify', 'a'],
        ] as [$level, $target, $profile]) {
            $this->refusal(fn () => $this->admin()->assignModel(['level' => $level, 'target' => $target, 'profile_id' => $profile]));
        }
        $this->assertSame($before, $this->settings());
    }
}
