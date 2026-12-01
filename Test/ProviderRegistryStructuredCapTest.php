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
use CarmeloSantana\PHPAgents\Provider\RequestLimits;
use CarmeloSantana\PHPAgents\Provider\Response;
use CarmeloSantana\PHPAgents\Provider\XAIProvider;
use Kanboard\Plugin\AiConnector\Model\ProviderRegistry;
use Kanboard\Plugin\AiConnector\Stream\Internal\StructuredDecoder;
use Kanboard\Plugin\AiConnector\Test\Fixture\ScriptedProvider;
use KanboardTests\units\Base;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * The blocking ProviderRegistry::structured() applies the rules AiStream applies: the response
 * download is capped at StructuredDecoder::MAX_RESPONSE_BYTES (1 MiB) and the document at
 * StructuredDecoder::MAX_BYTES (256 KiB). An oversized document is output_too_large, which this
 * array API reports as [] (as it reports invalid output), on every provider.
 */
class ProviderRegistryStructuredCapTest extends Base
{
    private const SCHEMA = '{"type":"object","properties":{"title":{"type":"string"}}}';

    /** @var list<string> */
    public array $logged = [];

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        require_once __DIR__ . '/Fixture/ScriptedProvider.php';
    }

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['ANTHROPIC_API_KEY', 'OPENAI_API_KEY', 'XAI_API_KEY', 'GEMINI_API_KEY', 'MISTRAL_API_KEY'] as $v) {
            putenv($v . '=');
        }
        $test = $this;
        $this->container['logger'] = new class($test) extends \Psr\Log\AbstractLogger {
            public function __construct(private $test) {}
            public function log($level, $message, array $context = []): void
            {
                $this->test->logged[] = (string) $message;
            }
        };
    }

    /** Every provider type ProviderRegistry builds, with the wire format its blocking reply uses. */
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

    /** @dataProvider providers */
    public function testADocumentUnderTheCapIsReturned(string $format, \Closure $build): void
    {
        $this->assertSame(['title' => 'Hi'], $this->structured($build(self::client($format, '{"title":"Hi"}'))));
    }

    /** @dataProvider providers */
    public function testADocumentOverTheCapIsOutputTooLarge(string $format, \Closure $build): void
    {
        // ~300 KB: over the 256 KiB document cap, under the 1 MiB download cap.
        $document = '{"title":"' . str_repeat('x', 300_000) . '"}';
        $this->assertSame([], $this->structured($build(self::client($format, $document))));
        $this->assertNotEmpty(array_filter($this->logged, fn ($l) => str_contains($l, 'output_too_large')), 'logged as output_too_large');
        foreach ($this->logged as $line) {
            $this->assertStringNotContainsString('xxxx', $line, 'no document text in logs');
        }
    }

    /** @dataProvider providers */
    public function testAResponseOverTheDownloadCapFailsInTransport(string $format, \Closure $build): void
    {
        // ~2 MB: the transport stops at 1 MiB, so the call throws instead of decoding. Were the
        // cap ignored, the body would decode and the document cap would return [] instead.
        $document = '{"title":"' . str_repeat('x', 2_000_000) . '"}';
        try {
            $this->structured($build(self::client($format, $document)));
            $this->fail('the 2 MB response was read');
        } catch (\Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface $e) {
            $messages = [];
            for ($c = $e; $c !== null; $c = $c->getPrevious()) {
                $messages[] = $c->getMessage();
            }
            $this->assertStringContainsString('response exceeded ' . StructuredDecoder::MAX_RESPONSE_BYTES . ' bytes', implode(' | ', $messages));
        }
    }

    public function testTheProviderCallIsLimitedToTheDownloadCap(): void
    {
        $provider = new ScriptedProvider();
        $provider->structuredAnswer = ['title' => 'Hi'];
        $provider = $provider->withRequestLimits(new RequestLimits(idleTimeout: 42.0, maxResponseBytes: 0));
        $registry = new ProviderRegistry($this->container);
        $registry->setProviderForTesting($provider);
        $this->assertSame(['title' => 'Hi'], $registry->structured([['role' => 'user', 'content' => 'x']], self::SCHEMA));

        $limits = $provider->calls[0]['limits'];
        $this->assertSame(StructuredDecoder::MAX_RESPONSE_BYTES, $limits->maxResponseBytes);
        $this->assertSame(42.0, $limits->idleTimeout, 'the provider\'s other limits are kept');
    }

    /** An already-decoded array or a Response over the cap is [], whatever the provider returns. */
    public function testOversizedProviderResultsAreOutputTooLarge(): void
    {
        $big = ['title' => str_repeat('x', 300_000)];
        foreach ([$big, new Response(content: json_encode($big), finishReason: \CarmeloSantana\PHPAgents\Enum\ProviderFinishReason::Stop)] as $answer) {
            $provider = new ScriptedProvider();
            $provider->structuredAnswer = $answer;
            $registry = new ProviderRegistry($this->container);
            $registry->setProviderForTesting($provider);
            $this->assertSame([], $registry->structured([['role' => 'user', 'content' => 'x']], self::SCHEMA));
        }
    }

    private function structured(object $provider): array
    {
        $registry = new ProviderRegistry($this->container);
        $registry->setProviderForTesting($provider);
        return $registry->structured([['role' => 'user', 'content' => 'title this']], self::SCHEMA);
    }

    /** A client whose blocking reply carries $document. */
    private static function client(string $format, string $document): MockHttpClient
    {
        $body = (string) json_encode(match ($format) {
            'chat' => ['id' => 'r1', 'model' => 'm', 'choices' => [['message' => ['role' => 'assistant', 'content' => $document], 'finish_reason' => 'stop']],
                'usage' => ['prompt_tokens' => 3, 'completion_tokens' => 2, 'total_tokens' => 5]],
            'responses' => ['id' => 'r1', 'model' => 'm', 'status' => 'completed',
                'output' => [['type' => 'function_call', 'call_id' => 'c1', 'name' => 'structured_output', 'arguments' => $document]],
                'usage' => ['input_tokens' => 3, 'output_tokens' => 2, 'total_tokens' => 5]],
            'anthropic' => ['id' => 'r1', 'model' => 'm', 'content' => [['type' => 'text', 'text' => $document]], 'stop_reason' => 'end_turn',
                'usage' => ['input_tokens' => 3, 'output_tokens' => 2]],
            'gemini' => ['candidates' => [['content' => ['role' => 'model', 'parts' => [['text' => $document]]], 'finishReason' => 'STOP']],
                'responseId' => 'r1', 'modelVersion' => 'm', 'usageMetadata' => ['promptTokenCount' => 3, 'candidatesTokenCount' => 2, 'totalTokenCount' => 5]],
        });
        return new MockHttpClient(fn () => new MockResponse($body, ['http_code' => 200, 'response_headers' => ['content-type' => 'application/json']]));
    }
}
