<?php

require_once 'tests/units/Base.php';
// Data providers build php-agents objects before setUpBeforeClass() runs.
if (file_exists(dirname(__DIR__) . '/vendor/autoload.php')) {
    require_once dirname(__DIR__) . '/vendor/autoload.php';
}

use CarmeloSantana\PHPAgents\Provider\AnthropicProvider;
use CarmeloSantana\PHPAgents\Provider\GeminiProvider;
use CarmeloSantana\PHPAgents\Provider\MistralProvider;
use CarmeloSantana\PHPAgents\Provider\OllamaProvider;
use CarmeloSantana\PHPAgents\Provider\OpenAICompatibleProvider;
use CarmeloSantana\PHPAgents\Provider\OpenAIResponsesProvider;
use CarmeloSantana\PHPAgents\Provider\XAIProvider;
use Kanboard\Plugin\AiConnector\Model\ProviderRegistry;
use Kanboard\Plugin\AiConnector\Stream\AiRequest;
use Kanboard\Plugin\AiConnector\Stream\AiStream;
use Kanboard\Plugin\AiConnector\Stream\Event\Error;
use Kanboard\Plugin\AiConnector\Stream\Event\Finish;
use Kanboard\Plugin\AiConnector\Stream\Event\StructuredDelta;
use KanboardTests\units\Base;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * Every provider AiConnector builds streams a schema request through the real php-agents
 * provider: the stream ends Stop, and AiConnector decodes the document. A document that does not
 * decode (malformed, or nested past the decoder's depth) is Finish(invalid_output) on every
 * provider, OpenAI Responses included (php-agents 0.22 ends its forced call Stop, not Error).
 */
class AiStreamStructuredProvidersTest extends Base
{
    private const SCHEMA = '{"type":"object","properties":{"title":{"type":"string"}}}';
    private const TOOL = 'structured_output';

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['ANTHROPIC_API_KEY', 'OPENAI_API_KEY', 'XAI_API_KEY', 'GEMINI_API_KEY', 'MISTRAL_API_KEY'] as $v) {
            putenv($v . '=');
        }
        $driver = ['sqlite' => 'Sqlite', 'mysql' => 'Mysql', 'postgres' => 'Postgres'][DB_DRIVER];
        require_once __DIR__ . "/../Schema/$driver.php";
        $pdo = $this->container['db']->getConnection();
        \Kanboard\Plugin\AiConnector\Schema\version_1($pdo);
        \Kanboard\Plugin\AiConnector\Schema\version_2($pdo);
        \Kanboard\Plugin\AiConnector\Schema\version_3($pdo);

        $ana = (int) $this->container['userModel']->create(['username' => 'ana']);
        $_SESSION['user'] = ['id' => $ana, 'username' => 'ana'];
        $db = $this->container['db'];
        foreach ([
            ProviderRegistry::PROFILES_KEY => json_encode([
                ['id' => 'A', 'label' => 'A', 'provider' => 'ollama', 'model' => 'm', 'base_url' => 'http://ollama.example:11434', 'available' => true],
            ]),
            ProviderRegistry::DEFAULT_KEY => 'A',
        ] as $option => $value) {
            $db->table('settings')->eq('option', $option)->remove();
            $db->table('settings')->insert(['option' => $option, 'value' => $value]);
        }
        $this->container['memoryCache']->flush();
        $this->container['hook']->on(ProviderRegistry::FEATURES_HOOK, fn () => [['id' => 't.one', 'label' => 'One', 'plugin' => 'T']]);
    }

    /** Every provider type ProviderRegistry builds, with the wire format its stream speaks. */
    public static function providers(): array
    {
        return [
            'Anthropic' => ['anthropic', fn ($c) => new AnthropicProvider(model: 'm', apiKey: 'k', httpClient: $c)],
            'OpenAI-compatible' => ['chat', fn ($c) => new OpenAICompatibleProvider(model: 'm', apiKey: 'k', httpClient: $c)],
            'OpenAI Responses' => ['responses', fn ($c) => new OpenAIResponsesProvider(model: 'm', apiKey: 'k', httpClient: $c)],
            'xAI' => ['chat', fn ($c) => new XAIProvider(model: 'm', apiKey: 'k', httpClient: $c)],
            'Gemini' => ['gemini', fn ($c) => new GeminiProvider(model: 'm', apiKey: 'k', httpClient: $c)],
            'Mistral' => ['chat', fn ($c) => new MistralProvider(model: 'm', apiKey: 'k', httpClient: $c)],
            'Ollama' => ['chat', fn ($c) => new OllamaProvider(model: 'm', httpClient: $c)],
        ];
    }

    /** Documents that end Stop but do not decode. */
    public static function undecodable(): array
    {
        $cases = [];
        foreach (self::providers() as $name => [$format, $build]) {
            $cases["$name, malformed"] = [$format, $build, '{"title":'];
            $cases["$name, 65 levels"] = [$format, $build, str_repeat('{"a":', 65) . '1' . str_repeat('}', 65)];
        }
        return $cases;
    }

    /** @dataProvider undecodable */
    public function testADocumentThatDoesNotDecodeIsInvalidOutput(string $format, \Closure $build, string $document): void
    {
        $events = $this->drain($build(self::client($format, $document)));
        $terminal = end($events);
        $this->assertInstanceOf(Finish::class, $terminal, $terminal instanceof Error ? 'Error: ' . $terminal->code : '');
        $this->assertSame('invalid_output', $terminal->reason);
        $this->assertNull($terminal->result);
        $this->assertSame($document, implode('', array_map(fn (StructuredDelta $e) => $e->json,
            array_filter($events, fn ($e) => $e instanceof StructuredDelta))), 'the fragments were streamed');
    }

    /** @dataProvider providers */
    public function testADocumentThatDecodesIsStop(string $format, \Closure $build): void
    {
        $events = $this->drain($build(self::client($format, '{"title":"Hi"}')));
        $terminal = end($events);
        $this->assertInstanceOf(Finish::class, $terminal);
        $this->assertSame('stop', $terminal->reason);
        $this->assertSame(['title' => 'Hi'], $terminal->result);
    }

    /**
     * php-agents ends a forced call whose arguments pass maxToolArgumentBytes (4 MiB) with Error,
     * but AiStream applies its own limits and stops reading at StructuredDecoder::MAX_BYTES
     * (256 KiB) first, so an oversized document is output_too_large on every provider.
     *
     * @dataProvider providers
     */
    public function testADocumentOverTheByteCapIsOutputTooLarge(string $format, \Closure $build): void
    {
        $document = '{"title":"' . str_repeat('x', 300_000) . '"}';
        $events = $this->drain($build(self::client($format, $document)));
        $terminal = end($events);
        $this->assertInstanceOf(Finish::class, $terminal);
        $this->assertSame('output_too_large', $terminal->reason);
        $this->assertNull($terminal->result);
    }

    private function drain(object $provider): array
    {
        $registry = new ProviderRegistry($this->container);
        $registry->setProviderForTesting($provider);
        $stream = new AiStream($this->container, null, fn (): float => 0.0);
        $stream->setRegistryForTesting($registry);
        return iterator_to_array($stream->events(new AiRequest('t.one', 'k1', [['role' => 'user', 'content' => 'title this']],
            schema: self::SCHEMA)), false);
    }

    /** A client whose streamed reply carries $document in two fragments and ends Stop. */
    private static function client(string $format, string $document): MockHttpClient
    {
        $half = intdiv(strlen($document), 2);
        [$first, $second] = [substr($document, 0, $half), substr($document, $half)];
        $data = fn (array $e): string => 'data: ' . json_encode($e) . "\n\n";
        $anthropic = fn (array $e): string => 'event: ' . $e['type'] . "\n" . $data($e);
        $chat = fn (array $delta, ?string $finish = null): string => $data(['id' => 'r1', 'model' => 'm', 'choices' => [['delta' => $delta, 'finish_reason' => $finish]]]);
        $gemini = fn (array $parts, array $extra = []): string => $data(['candidates' => [['content' => ['role' => 'model', 'parts' => $parts], ...$extra]], 'responseId' => 'r1', 'modelVersion' => 'm']);

        $body = match ($format) {
            'chat' => $chat(['content' => $first]) . $chat(['content' => $second]) . $chat([], 'stop')
                . $data(['id' => 'r1', 'choices' => [], 'usage' => ['prompt_tokens' => 3, 'completion_tokens' => 2, 'total_tokens' => 5]]) . "data: [DONE]\n\n",
            'responses' => $data(['type' => 'response.output_item.added', 'output_index' => 0, 'item' => ['type' => 'function_call', 'call_id' => 'c1', 'name' => self::TOOL, 'arguments' => '']])
                . $data(['type' => 'response.function_call_arguments.delta', 'output_index' => 0, 'delta' => $first])
                . $data(['type' => 'response.function_call_arguments.delta', 'output_index' => 0, 'delta' => $second])
                . $data(['type' => 'response.output_item.done', 'output_index' => 0, 'item' => ['type' => 'function_call', 'call_id' => 'c1', 'name' => self::TOOL, 'arguments' => $document]])
                . $data(['type' => 'response.completed', 'response' => ['id' => 'r1', 'model' => 'm', 'status' => 'completed', 'usage' => ['input_tokens' => 3, 'output_tokens' => 2, 'total_tokens' => 5]]]),
            'anthropic' => $anthropic(['type' => 'message_start', 'message' => ['id' => 'r1', 'model' => 'm', 'usage' => ['input_tokens' => 3, 'output_tokens' => 1]]])
                . $anthropic(['type' => 'content_block_start', 'index' => 0, 'content_block' => ['type' => 'text', 'text' => '']])
                . $anthropic(['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'text_delta', 'text' => $first]])
                . $anthropic(['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'text_delta', 'text' => $second]])
                . $anthropic(['type' => 'content_block_stop', 'index' => 0])
                . $anthropic(['type' => 'message_delta', 'delta' => ['stop_reason' => 'end_turn'], 'usage' => ['output_tokens' => 2]])
                . $anthropic(['type' => 'message_stop']),
            'gemini' => $gemini([['text' => $first]]) . $gemini([['text' => $second]], ['finishReason' => 'STOP'])
                . $data(['usageMetadata' => ['promptTokenCount' => 3, 'candidatesTokenCount' => 2, 'totalTokenCount' => 5]]),
        };
        return new MockHttpClient(fn () => new MockResponse($body, ['http_code' => 200, 'response_headers' => ['content-type' => 'text/event-stream']]));
    }
}
