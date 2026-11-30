<?php

require_once 'tests/units/Base.php';

defined('AICONNECTOR_TESTING') || define('AICONNECTOR_TESTING', true);

use Kanboard\Plugin\AiConnector\Model\UnsafeUrlException;
use Kanboard\Plugin\AiConnector\Model\UrlGuard;
use KanboardTests\units\Base;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The suite's shared IPv4-in-IPv6 vectors (Test/fixtures/ipv4-in-ipv6-vectors.json, a byte-identical copy of
 * kanboard-plugin-ci testing/fixtures/): IPv6 literals carrying a non-public IPv4 in mapped, SIIT, compatible, 6to4,
 * Teredo and NAT64 form. Strictest reading wins: every one is refused by default, and the LAN opt-in still refuses
 * those carrying an always-blocked IPv4 and the always-blocked forms (Teredo, IPv4-compatible).
 */
class Ipv4InIpv6VectorsTest extends Base
{
    protected function tearDown(): void
    {
        UrlGuard::setResolverForTesting(null);
        parent::tearDown();
    }

    /** @return array<string, array{0:string, 1:string, 2:string}> */
    public static function vectors(): array
    {
        $data = json_decode((string) file_get_contents(__DIR__ . '/fixtures/ipv4-in-ipv6-vectors.json'), true, 8, JSON_THROW_ON_ERROR);
        $cases = [];
        foreach ($data['vectors'] as $v) {
            $cases[$v['family'] . ' ' . $v['addr']] = [$v['addr'], $v['family'], $v['class']];
        }
        return $cases;
    }

    private function refusal(UrlGuard $guard, string $url): ?string
    {
        try {
            $guard->check($url);
            return null;
        } catch (UnsafeUrlException $e) {
            return $e->reason;
        }
    }

    /** @dataProvider vectors */
    #[DataProvider('vectors')]
    public function testRefusedByDefault(string $addr, string $family, string $class): void
    {
        $this->assertNotNull($this->refusal(new UrlGuard(), "http://[$addr]/v1"), "literal $addr ($class)");
        UrlGuard::setResolverForTesting(fn (string $host): array => $host === 'llm.example' ? [$addr] : []);
        $this->assertNotNull($this->refusal(new UrlGuard(), 'http://llm.example/v1'), "resolved $addr ($class)");
    }

    /** @dataProvider vectors */
    #[DataProvider('vectors')]
    public function testLanOptInStillRefusesBlockedReadings(string $addr, string $family, string $class): void
    {
        $blocked = in_array($class, ['metadata', 'link-local', 'unspecified'], true) || in_array($family, ['teredo', 'compat'], true);
        UrlGuard::setResolverForTesting(fn (string $host): array => $host === 'llm.example' ? [$addr] : []);
        $reason = $this->refusal(new UrlGuard([], true), 'http://llm.example/v1');
        if ($blocked) {
            $this->assertSame(UnsafeUrlException::BLOCKED_ADDRESS, $reason, "$addr ($family, $class)");
        } elseif (str_starts_with($family, 'nat64-local')) {
            // Decoded at every layout (no listed prefix): another reading may be blocked, so either verdict is strict enough.
            $this->assertContains($reason, [null, UnsafeUrlException::BLOCKED_ADDRESS], "$addr ($family, $class)");
        } else {
            $this->assertNotSame(UnsafeUrlException::BLOCKED_ADDRESS, $reason, "$addr ($family, $class): private, so the opt-in decides");
        }
    }
}
