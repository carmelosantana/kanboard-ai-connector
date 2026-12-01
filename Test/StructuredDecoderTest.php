<?php

require_once 'tests/units/Base.php';

use CarmeloSantana\PHPAgents\Enum\ProviderFinishReason;
use CarmeloSantana\PHPAgents\Provider\Response;
use Kanboard\Plugin\AiConnector\Stream\Internal\StructuredDecoder;
use KanboardTests\units\Base;

class StructuredDecoderTest extends Base
{
    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        $autoload = dirname(__DIR__) . '/vendor/autoload.php';
        if (file_exists($autoload)) {
            require_once $autoload;
        }
    }

    private function response(string $content): Response
    {
        return new Response($content, ProviderFinishReason::Stop);
    }

    public function testDecodesAnObject(): void
    {
        $this->assertSame(['a' => 1, 'b' => [true]], StructuredDecoder::decode('{"a":1,"b":[true]}'));
    }

    public function testScalarOrInvalidIsNull(): void
    {
        $this->assertNull(StructuredDecoder::decode('42'));
        $this->assertNull(StructuredDecoder::decode('"x"'));
        $this->assertNull(StructuredDecoder::decode('not json'));
        $this->assertNull(StructuredDecoder::decode(''));
    }

    public function testDepthOver64IsNull(): void
    {
        $deep = str_repeat('[', 70) . str_repeat(']', 70);
        $this->assertNull(StructuredDecoder::decode($deep));
        $ok = str_repeat('[', 63) . str_repeat(']', 63);
        $this->assertIsArray(StructuredDecoder::decode($ok));
        $this->assertSame([], StructuredDecoder::normalize($this->response($deep)));
    }

    private static function nested(int $levels): array
    {
        $value = [];
        for ($i = 1; $i < $levels; $i++) {
            $value = ['n' => $value];
        }
        return $value;
    }

    public function testDecodedArrayDepthFollowsTheJsonTextRule(): void
    {
        // An array already decoded by the provider gets the same depth rule as JSON text.
        foreach ([1, 2, 63] as $levels) {
            $array = self::nested($levels);
            $this->assertIsArray(StructuredDecoder::decode(json_encode($array)), "$levels levels as text");
            $this->assertSame($array, StructuredDecoder::normalize($array), "$levels levels as an array");
        }
        foreach ([64, 65, 200] as $levels) {
            $array = self::nested($levels);
            $this->assertNull(StructuredDecoder::decode(json_encode($array, 0, 1024)), "$levels levels as text");
            $this->assertSame([], StructuredDecoder::normalize($array), "$levels levels as an array");
        }
        $list = [[1, 2], ['a' => [true]], self::nested(62)];
        $this->assertSame($list, StructuredDecoder::normalize($list), 'a wide array nested 63 deep');
        $list[] = self::nested(63);
        $this->assertSame([], StructuredDecoder::normalize($list), 'one deep branch among shallow ones');
    }

    public function testNormalizeMatchesTheOldRegistryRule(): void
    {
        $this->assertSame(['k' => 'v'], StructuredDecoder::normalize(['k' => 'v']));
        $this->assertSame(['k' => 'v'], StructuredDecoder::normalize($this->response('{"k":"v"}')));
        $this->assertSame([], StructuredDecoder::normalize($this->response('Sure, here you go')));
        $this->assertSame([], StructuredDecoder::normalize(null));
    }

    /** An array that cannot be JSON-encoded is never measured as 0 bytes: invalid_output, whatever its size. */
    public function testAnUnencodableArrayIsInvalidOutput(): void
    {
        foreach ([
            ['title' => str_repeat("\xff", 300_000)],
            ['title' => "bad \xff utf-8"],
            ['n' => INF],
            ['n' => NAN],
        ] as $raw) {
            $this->assertSame(['invalid_output', [], ''], StructuredDecoder::document($raw));
        }
    }

    /** A value that is not a document still shows what the provider returned, then invalid_output. */
    public function testANonDocumentKeepsItsDelta(): void
    {
        $this->assertSame(['invalid_output', [], 'null'], StructuredDecoder::document(null));
        $this->assertSame(['invalid_output', [], '{"a":1}'], StructuredDecoder::document((object) ['a' => 1]));
        $this->assertSame(['invalid_output', [], '42'], StructuredDecoder::document(42));
    }

    public function testDocumentOutcomes(): void
    {
        $this->assertSame(['stop', ['a' => 1], '{"a":1}'], StructuredDecoder::document(['a' => 1]));
        $this->assertSame(['stop', ['a' => 1], '{"a":1}'], StructuredDecoder::document('{"a":1}'));
        $this->assertSame(['output_too_large', [], ''], StructuredDecoder::document(['t' => str_repeat('x', 300_000)]));
        $this->assertSame(['output_too_large', [], ''], StructuredDecoder::document((object) ['t' => str_repeat('x', 300_000)]));
        $this->assertSame(['invalid_output', [], 'Sure'], StructuredDecoder::document($this->response('Sure')));
    }

    /** Text that decodes to a value JSON cannot hold (1e400 is INF) is invalid_output, from a string or a Response. */
    public function testTextThatDecodesToANonFiniteNumberIsInvalidOutput(): void
    {
        foreach (['{"x":1e400}', '{"x":-1e400}', '{"a":{"b":[1e999]}}'] as $text) {
            $this->assertSame('invalid_output', StructuredDecoder::document($text)[0], $text);
            $this->assertSame([], StructuredDecoder::document($text)[1]);
            $this->assertSame('invalid_output', StructuredDecoder::document($this->response($text))[0], $text);
        }
    }

    /** Objects inside an array are converted to arrays and held to the same depth rule as text. */
    public function testObjectsInsideAnArrayAreNormalisedAndDepthChecked(): void
    {
        $deep = new \stdClass();
        $node = $deep;
        for ($i = 0; $i < 80; $i++) {
            $node->n = new \stdClass();
            $node = $node->n;
        }
        $this->assertSame('invalid_output', StructuredDecoder::document(['document' => $deep])[0]);

        [$outcome, $decoded] = StructuredDecoder::document(['a' => (object) ['b' => 1]]);
        $this->assertSame('stop', $outcome);
        $this->assertSame(['a' => ['b' => 1]], $decoded, 'objects become arrays');
    }

    /** Empty or undecodable text keeps the provider's text as its delta. */
    public function testInvalidTextKeepsItsText(): void
    {
        $this->assertSame(['invalid_output', [], '{}'], StructuredDecoder::document('{}'));
        $this->assertSame(['invalid_output', [], '{"t":'], StructuredDecoder::document('{"t":'));
    }

    /** Numbers keep their PHP type through the canonical re-encode: 1.0 stays a float. */
    public function testFloatsKeepTheirType(): void
    {
        $text = '{"f":1.0,"z":-0.0,"g":2.5,"i":3}';
        foreach ([$text, $this->response($text), ['f' => 1.0, 'z' => -0.0, 'g' => 2.5, 'i' => 3]] as $raw) {
            [$outcome, $decoded] = StructuredDecoder::document($raw);
            $this->assertSame('stop', $outcome);
            $this->assertSame(1.0, $decoded['f']);
            $this->assertSame(-0.0, $decoded['z']);
            $this->assertSame(2.5, $decoded['g']);
            $this->assertSame(3, $decoded['i']);
        }
    }

    /** The size measure is the document as sent: emoji, accents and slashes are not escaped. */
    public function testUnicodeAndSlashesAreMeasuredUnescaped(): void
    {
        foreach (['emoji' => str_repeat("\u{1F600}", 50_000), 'slash' => str_repeat('/', 200_000), 'accent' => str_repeat('é', 100_000)] as $name => $value) {
            $text = json_encode(['t' => $value], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            foreach ([$text, ['t' => $value]] as $raw) {
                [$outcome, $decoded, $json] = StructuredDecoder::document($raw);
                $this->assertSame('stop', $outcome, $name);
                $this->assertSame($value, $decoded['t'], $name);
                $this->assertSame(strlen($text), strlen($json), "$name is measured as sent");
            }
        }
    }
}
