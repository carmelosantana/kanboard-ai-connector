<?php

require_once 'tests/units/Base.php';

defined('AICONNECTOR_TESTING') || define('AICONNECTOR_TESTING', true);

use Kanboard\Plugin\AiConnector\Model\UnsafeUrlException;
use Kanboard\Plugin\AiConnector\Model\UrlGuard;
use KanboardTests\units\Base;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * SSRF guard for provider base URLs: host allow-list, private / loopback /
 * link-local blocking after DNS resolution, explicit LAN opt-in. No network:
 * DNS goes through the resolver seam (or the numeric-literal fast path).
 */
class UrlGuardTest extends Base
{
    protected function tearDown(): void
    {
        UrlGuard::setResolverForTesting(null);
        parent::tearDown();
    }

    /** @param array<string, string[]> $map */
    private function dns(array $map): void
    {
        UrlGuard::setResolverForTesting(fn (string $host): array => $map[$host] ?? []);
    }

    private function assertRefused(UrlGuard $guard, string $url, string $reason): void
    {
        try {
            $guard->check($url);
            $this->fail("expected $url to be refused ($reason)");
        } catch (UnsafeUrlException $e) {
            $this->assertSame($reason, $e->reason, $url);
        }
    }

    public function testPublicHostIsAllowedAndPinnedToItsAddress(): void
    {
        $this->dns(['api.openai.com' => ['162.159.140.245']]);
        $this->assertSame(
            ['host' => 'api.openai.com', 'ip' => '162.159.140.245'],
            (new UrlGuard())->check('https://api.openai.com/v1')
        );
    }

    /** @dataProvider privateAddresses */
    #[DataProvider('privateAddresses')]
    public function testPrivateAddressesAreRefusedByDefault(string $ip): void
    {
        $this->dns(['internal.example' => [$ip]]);
        $this->assertRefused(new UrlGuard(), 'http://internal.example/v1', UnsafeUrlException::PRIVATE_NETWORK);
    }

    /** @dataProvider privateAddresses */
    #[DataProvider('privateAddresses')]
    public function testPrivateAddressesAreAllowedWithTheLanOptIn(string $ip): void
    {
        $this->dns(['internal.example' => [$ip]]);
        $this->assertSame($ip, (new UrlGuard([], true))->check('http://internal.example/v1')['ip']);
    }

    public static function privateAddresses(): array
    {
        return [
            'loopback v4'       => ['127.0.0.1'],
            'loopback v4 range' => ['127.1.2.3'],
            '10/8'              => ['10.0.0.5'],
            '172.16/12'         => ['172.20.1.1'],
            '192.168/16'        => ['192.168.1.20'],
            'CGNAT/Tailscale'   => ['100.64.0.10'],
            'loopback v6'       => ['::1'],
            'ULA v6'            => ['fd12:3456::1'],
            'v4-mapped private' => ['::ffff:192.168.1.20'],
        ];
    }

    /** @dataProvider alwaysBlockedAddresses */
    #[DataProvider('alwaysBlockedAddresses')]
    public function testMetadataAndLinkLocalStayBlockedEvenWithTheLanOptIn(string $ip): void
    {
        $this->dns(['evil.example' => [$ip]]);
        $this->assertRefused(new UrlGuard(), 'http://evil.example/', UnsafeUrlException::BLOCKED_ADDRESS);
        $this->assertRefused(new UrlGuard([], true), 'http://evil.example/', UnsafeUrlException::BLOCKED_ADDRESS);
    }

    public static function alwaysBlockedAddresses(): array
    {
        return [
            'cloud metadata v4'      => ['169.254.169.254'],
            'link-local v4'          => ['169.254.10.1'],
            'this network'           => ['0.0.0.0'],
            'multicast v4'           => ['224.0.0.1'],
            'broadcast'              => ['255.255.255.255'],
            'link-local v6'          => ['fe80::1'],
            'AWS metadata v6'        => ['fd00:ec2::254'],
            'Alibaba metadata'       => ['100.100.100.200'],
            'unspecified v6'         => ['::'],
            'multicast v6'           => ['ff02::1'],
            'v4-mapped metadata'     => ['::ffff:169.254.169.254'],
            'NAT64 metadata'         => ['64:ff9b::a9fe:a9fe'],
            '6to4 metadata'          => ['2002:a9fe:a9fe::1'],
        ];
    }

    public function testEveryResolvedAddressMustPass(): void
    {
        $this->dns(['mixed.example' => ['93.184.216.34', '10.0.0.1']]);
        $this->assertRefused(new UrlGuard(), 'https://mixed.example/', UnsafeUrlException::PRIVATE_NETWORK);
    }

    public function testUnresolvableHostIsRefused(): void
    {
        $this->dns([]);
        $this->assertRefused(new UrlGuard(), 'https://nowhere.invalid/', UnsafeUrlException::UNRESOLVABLE);
    }

    public function testIpLiteralsSkipDns(): void
    {
        $this->dns([]);
        $this->assertSame('8.8.8.8', (new UrlGuard())->check('http://8.8.8.8/v1')['ip']);
        $this->assertSame('::1', (new UrlGuard([], true))->check('http://[::1]:11434/v1')['ip']);
        $this->assertRefused(new UrlGuard(), 'http://[::1]:11434/v1', UnsafeUrlException::PRIVATE_NETWORK);
    }

    /** Numeric shorthand (2130706433, 0x7f.1, 0177.0.0.1) is refused outright: resolvers disagree on it. */
    public function testNumericShorthandHostsAreRefused(): void
    {
        $this->dns(['cafe.be' => ['93.184.216.34']]);
        foreach (['http://2130706433/', 'http://0x7f.1/', 'http://0177.0.0.1/', 'http://127.1/'] as $url) {
            $this->assertRefused(new UrlGuard([], true), $url, UnsafeUrlException::INVALID_URL);
        }
        $this->assertSame('cafe.be', (new UrlGuard())->check('https://cafe.be/')['host']);
    }

    public function testLocalhostIsRefusedByDefault(): void
    {
        $this->assertRefused(new UrlGuard(), 'http://localhost:11434/v1', UnsafeUrlException::PRIVATE_NETWORK);
    }

    public function testMalformedUrlsAreRefused(): void
    {
        $this->assertRefused(new UrlGuard(), 'file:///etc/passwd', UnsafeUrlException::INVALID_URL);
        $this->assertRefused(new UrlGuard(), 'https://user:pass@example.com/', UnsafeUrlException::INVALID_URL);
        $this->assertRefused(new UrlGuard(), '', UnsafeUrlException::INVALID_URL);
    }

    public function testAllowListRestrictsHosts(): void
    {
        $this->dns([
            'api.openai.com'   => ['162.159.140.245'],
            'gw.example.com'   => ['93.184.216.34'],
            'a.b.example.com'  => ['93.184.216.34'],
            'example.com'      => ['93.184.216.34'],
            'attacker.net'     => ['93.184.216.35'],
        ]);
        $guard = new UrlGuard(['api.openai.com', '*.example.com']);

        $this->assertSame('api.openai.com', $guard->check('https://API.openai.com/v1')['host']);
        $this->assertSame('gw.example.com', $guard->check('https://gw.example.com/v1')['host']);
        $this->assertSame('a.b.example.com', $guard->check('https://a.b.example.com/v1')['host']);
        $this->assertRefused($guard, 'https://example.com/v1', UnsafeUrlException::HOST_NOT_ALLOWED);
        $this->assertRefused($guard, 'https://attacker.net/v1', UnsafeUrlException::HOST_NOT_ALLOWED);
        $this->assertRefused($guard, 'https://api.openai.com.attacker.net/v1', UnsafeUrlException::HOST_NOT_ALLOWED);
    }

    public function testAllowListDoesNotBypassThePrivateNetworkBlock(): void
    {
        $this->dns(['ollama.lan' => ['192.168.1.20']]);
        $this->assertRefused(new UrlGuard(['ollama.lan']), 'http://ollama.lan:11434/v1', UnsafeUrlException::PRIVATE_NETWORK);
        $this->assertSame('192.168.1.20', (new UrlGuard(['ollama.lan'], true))->check('http://ollama.lan:11434/v1')['ip']);
    }

    public function testAllowListMatchesIpLiterals(): void
    {
        $guard = new UrlGuard(['192.168.1.20', '::1'], true);
        $this->assertSame('192.168.1.20', $guard->check('http://192.168.1.20:11434/v1')['ip']);
        $this->assertSame('::1', $guard->check('http://[::1]:11434/v1')['ip']);
        $this->assertRefused($guard, 'http://192.168.1.21:11434/v1', UnsafeUrlException::HOST_NOT_ALLOWED);
    }

    public function testParseHostList(): void
    {
        $this->assertSame(
            ['api.openai.com', '*.example.com', '192.168.1.20', '::1'],
            UrlGuard::parseHostList("API.openai.com\n\n  *.example.com , 192.168.1.20\r\n[::1]\napi.openai.com")
        );
    }

    /** @dataProvider invalidHostEntries */
    #[DataProvider('invalidHostEntries')]
    public function testInvalidHostEntries(string $entry): void
    {
        $this->assertFalse(UrlGuard::isValidHostEntry($entry), $entry);
    }

    public static function invalidHostEntries(): array
    {
        return [
            'url'           => ['https://api.openai.com'],
            'path'          => ['api.openai.com/v1'],
            'port'          => ['api.openai.com:443'],
            'bare wildcard' => ['*'],
            'mid wildcard'  => ['api.*.com'],
            'space'         => ['api openai.com'],
        ];
    }

    public function testValidHostEntries(): void
    {
        foreach (['api.openai.com', '*.example.com', 'ollama', '192.168.1.20', '::1', 'fd12::1'] as $entry) {
            $this->assertTrue(UrlGuard::isValidHostEntry($entry), $entry);
        }
    }

    public function testFromConfigReadsTheSettings(): void
    {
        $this->container['configModel']->save([
            UrlGuard::ALLOWED_HOSTS_KEY => "ollama.lan",
            UrlGuard::ALLOW_PRIVATE_KEY => '1',
        ]);
        $this->container['memoryCache']->flush();
        $this->dns(['ollama.lan' => ['192.168.1.20'], 'other.lan' => ['192.168.1.21']]);

        $guard = UrlGuard::fromConfig($this->container['configModel']);
        $this->assertSame('192.168.1.20', $guard->check('http://ollama.lan/v1')['ip']);
        $this->assertRefused($guard, 'http://other.lan/v1', UnsafeUrlException::HOST_NOT_ALLOWED);
    }

    public function testFromConfigDefaultsToAnyPublicHostAndNoLan(): void
    {
        $this->dns(['ollama.lan' => ['192.168.1.20'], 'api.example.com' => ['93.184.216.34']]);
        $guard = UrlGuard::fromConfig($this->container['configModel']);
        $this->assertSame('93.184.216.34', $guard->check('https://api.example.com/v1')['ip']);
        $this->assertRefused($guard, 'http://ollama.lan/v1', UnsafeUrlException::PRIVATE_NETWORK);
    }

    public function testExceptionMessageIsSafeToShow(): void
    {
        $this->dns(['evil.example' => ['169.254.169.254']]);
        try {
            (new UrlGuard())->check('http://evil.example/latest/meta-data?token=secret');
            $this->fail('expected refusal');
        } catch (UnsafeUrlException $e) {
            $this->assertStringContainsString('evil.example', $e->getMessage());
            $this->assertStringNotContainsString('secret', $e->getMessage());
        }
    }

    public function testHttpClientIsPinnedAndDoesNotFollowRedirects(): void
    {
        $this->dns(['api.example.com' => ['93.184.216.34']]);
        require_once dirname(__DIR__) . '/vendor/autoload.php';

        $client = (new UrlGuard())->httpClient('https://api.example.com/v1', ['timeout' => 7]);
        $ref = new \ReflectionProperty($client, 'defaultOptions');
        $opts = $ref->getValue($client);

        $this->assertSame(['api.example.com' => '93.184.216.34'], $opts['resolve']);
        $this->assertSame(0, $opts['max_redirects']);
        $this->assertSame(7.0, (float) $opts['timeout']);
    }

    /**
     * The pinned client asks for an uncompressed body, so Symfony never inflates one: the
     * provider's response-byte cap then counts the bytes that are decoded, and a compressed
     * body sent anyway reaches the decoder still compressed and fails. Callers cannot turn it off.
     */
    public function testHttpClientRefusesCompressedBodies(): void
    {
        $this->dns(['api.example.com' => ['93.184.216.34']]);
        require_once dirname(__DIR__) . '/vendor/autoload.php';

        $client = (new UrlGuard())->httpClient('https://api.example.com/v1', ['headers' => ['Accept-Encoding' => 'gzip', 'X-Keep' => 'y']]);
        $opts = (new \ReflectionProperty($client, 'defaultOptions'))->getValue($client);

        $this->assertSame(['Accept-Encoding: identity'], $opts['normalized_headers']['accept-encoding'] ?? null);
        $this->assertSame(['X-Keep: y'], $opts['normalized_headers']['x-keep'] ?? null, 'other caller headers are kept');
    }

    public function testHttpClientRefusesBeforeConnecting(): void
    {
        $this->dns(['evil.example' => ['169.254.169.254']]);
        $this->expectException(UnsafeUrlException::class);
        (new UrlGuard())->httpClient('http://evil.example/');
    }

    /**
     * A trailing dot names the same host, but Symfony and curl keep it, so the
     * `resolve` pin (keyed on the dot-less host) would never match and curl
     * would resolve the name again: a DNS re-bind past the check (#7549).
     */
    public function testTrailingDotHostIsRefused(): void
    {
        $this->dns(['rebind.example' => ['93.184.216.34'], 'rebind.example.' => ['93.184.216.34']]);
        $this->assertRefused(new UrlGuard(), 'http://rebind.example./v1', UnsafeUrlException::INVALID_URL);
        $this->assertRefused(new UrlGuard(), 'https://REBIND.example../v1', UnsafeUrlException::INVALID_URL);
    }

    /** IPv6 forms that carry or translate to an internal IPv4 address (#7549). */
    public static function translatedInternalAddresses(): array
    {
        return [
            'SIIT loopback'        => ['::ffff:0:7f00:1', UnsafeUrlException::PRIVATE_NETWORK],
            'SIIT metadata'        => ['::ffff:0:a9fe:a9fe', UnsafeUrlException::BLOCKED_ADDRESS],
            'SIIT RFC 1918'        => ['::ffff:0:a00:1', UnsafeUrlException::PRIVATE_NETWORK],
            'local NAT64 metadata' => ['64:ff9b:1::a9fe:a9fe', UnsafeUrlException::BLOCKED_ADDRESS],
            'local NAT64 0/8'      => ['64:ff9b:1:2:3::5db8:d822', UnsafeUrlException::BLOCKED_ADDRESS],
            'site-local'           => ['fec0::1', UnsafeUrlException::BLOCKED_ADDRESS],
        ];
    }

    /** @dataProvider translatedInternalAddresses */
    #[DataProvider('translatedInternalAddresses')]
    public function testTranslatedAndSiteLocalAddressesAreNotPublic(string $ip, string $reason): void
    {
        $this->dns(['sneaky.example' => [$ip]]);
        $this->assertRefused(new UrlGuard(), 'http://sneaky.example/', $reason);
    }

    public function testSiitAddressOfAPublicHostStaysPublic(): void
    {
        $this->dns(['ok.example' => ['::ffff:0:5db8:d822']]); // 93.184.216.34
        $this->assertSame('ok.example', (new UrlGuard())->check('http://ok.example/')['host']);
    }

    /**
     * An environment proxy (https_proxy, all_proxy) would resolve the host
     * itself and void the pin, so the client never uses one (#7549).
     */
    public function testHttpClientIgnoresEnvironmentProxies(): void
    {
        $this->dns(['api.example.com' => ['93.184.216.34']]);
        require_once dirname(__DIR__) . '/vendor/autoload.php';

        $client = (new UrlGuard())->httpClient('https://api.example.com/v1', ['no_proxy' => '', 'resolve' => ['api.example.com' => '10.0.0.1'], 'max_redirects' => 5]);
        $opts = (new \ReflectionProperty($client, 'defaultOptions'))->getValue($client);

        $this->assertSame('*', $opts['no_proxy']);
        $this->assertNull($opts['proxy'] ?? null);
        $this->assertSame(['api.example.com' => '93.184.216.34'], $opts['resolve'], 'callers cannot override the pin');
        $this->assertSame(0, $opts['max_redirects'], 'callers cannot turn redirects back on');
    }

    /** Outside the tests nothing can swap out DNS: the seam is inert without AICONNECTOR_TESTING (#7549). */
    public function testResolverSeamIsInertInProduction(): void
    {
        $file = var_export(dirname(__DIR__) . '/Model/UrlGuard.php', true);
        $code = 'namespace Kanboard\Plugin\AiConnector\Model; class ProviderRegistry {} class UnsafeUrlException extends \Exception {}'
            . ' require ' . $file . ';'
            . ' UrlGuard::setResolverForTesting(fn ($h) => ["8.8.8.8"]);'
            . ' echo (new \ReflectionProperty(UrlGuard::class, "resolver"))->getValue() === null ? "inert" : "live";';
        $out = shell_exec(escapeshellarg(PHP_BINARY) . ' -n -r ' . escapeshellarg($code) . ' 2>&1');
        $this->assertSame('inert', trim((string) $out));
    }

    // ── NAT64 (#7565) ────────────────────────────────────────────────────────────

    /** RFC 6052 §2.4 layouts carrying 10.0.0.5, one per prefix length. */
    public static function networkSpecificNat64(): array
    {
        return [
            '/32' => ['2001:db8::/32', '2001:db8:a00:5::'],
            '/40' => ['2001:db8:100::/40', '2001:db8:10a:0:5::'],
            '/48' => ['2001:db8:122::/48', '2001:db8:122:a00:0:500::'],
            '/56' => ['2001:db8:122:300::/56', '2001:db8:122:30a:0:5::'],
            '/64' => ['2001:db8:122:344::/64', '2001:db8:122:344:a:0:500:0'],
            '/96' => ['2001:db8:122:344::/96', '2001:db8:122:344::a00:5'],
        ];
    }

    /** @dataProvider networkSpecificNat64 */
    #[DataProvider('networkSpecificNat64')]
    public function testConfiguredNat64PrefixIsJudgedByTheEmbeddedIpv4(string $prefix, string $ip): void
    {
        $this->dns(['nat64.example' => [$ip]]);
        $this->assertSame($ip, (new UrlGuard())->check('http://nat64.example/')['ip'], 'unlisted prefix: a public IPv6 address');
        $this->assertRefused(new UrlGuard([], false, [$prefix]), 'http://nat64.example/', UnsafeUrlException::PRIVATE_NETWORK);
        $this->assertSame($ip, (new UrlGuard([], true, [$prefix]))->check('http://nat64.example/')['ip']);
    }

    /** RFC 6052 §2.4's own examples for 192.0.2.33, matched through the allow-list. */
    public static function rfc6052Examples(): array
    {
        return [
            '/32' => ['2001:db8::/32', '2001:db8:c000:221::'],
            '/40' => ['2001:db8:100::/40', '2001:db8:1c0:2:21::'],
            '/48' => ['2001:db8:122::/48', '2001:db8:122:c000:2:2100::'],
            '/56' => ['2001:db8:122:300::/56', '2001:db8:122:3c0:0:221::'],
            '/64' => ['2001:db8:122:344::/64', '2001:db8:122:344:c0:2:2100:0'],
            '/96' => ['2001:db8:122:344::/96', '2001:db8:122:344::c000:221'],
        ];
    }

    /** @dataProvider rfc6052Examples */
    #[DataProvider('rfc6052Examples')]
    public function testAllowListedIpv4MatchesItsNat64Literal(string $prefix, string $ip): void
    {
        $url = 'http://[' . $ip . ']/v1';
        $this->assertRefused(new UrlGuard(['192.0.2.33']), $url, UnsafeUrlException::HOST_NOT_ALLOWED);
        $this->assertSame($ip, (new UrlGuard(['192.0.2.33'], false, [$prefix]))->check($url)['ip']);
        $this->assertRefused(new UrlGuard(['192.0.2.34'], false, [$prefix]), $url, UnsafeUrlException::HOST_NOT_ALLOWED);
    }

    public function testWellKnownNat64PrefixIsAlwaysDecoded(): void
    {
        $this->dns(['a.example' => ['64:ff9b::a00:5'], 'b.example' => ['64:ff9b::7f00:1'], 'c.example' => ['64:ff9b::5db8:d822']]);
        $this->assertRefused(new UrlGuard(), 'http://a.example/', UnsafeUrlException::PRIVATE_NETWORK);
        $this->assertRefused(new UrlGuard(), 'http://b.example/', UnsafeUrlException::PRIVATE_NETWORK);
        $this->assertSame('c.example', (new UrlGuard())->check('http://c.example/')['host']);
        $this->assertSame('64:ff9b::5db8:d822', (new UrlGuard(['93.184.216.34']))->check('http://[64:ff9b::5db8:d822]/')['ip']);
    }

    /**
     * 64:ff9b:1::/48 is local-use (RFC 8215): the operator picks the layout. Unlisted,
     * every RFC 6052 layout that fits under /48 is decoded and the strictest result wins.
     */
    public function testLocalUseNat64IsJudgedByEveryPossibleLayout(): void
    {
        $this->dns([
            'pub.example'  => ['64:ff9b:1:5d5d:5d:5d5d:5d5d:5d5d'], // 93.93.93.93 in every layout
            'lan.example'  => ['64:ff9b:1:a0a:a:a0a:a0a:a0a'],      // 10.10.10.10 in every layout
            'meta.example' => ['64:ff9b:1::a9fe:a9fe'],
        ]);
        $this->assertSame('pub.example', (new UrlGuard())->check('http://pub.example/')['host']);
        $this->assertRefused(new UrlGuard(), 'http://lan.example/', UnsafeUrlException::PRIVATE_NETWORK);
        $this->assertSame('lan.example', (new UrlGuard([], true))->check('http://lan.example/')['host']);
        $this->assertRefused(new UrlGuard([], true), 'http://meta.example/', UnsafeUrlException::BLOCKED_ADDRESS);
    }

    /** A configured prefix inside 64:ff9b:1::/48 fixes the layout: only that one is decoded. */
    public function testConfiguredLayoutReplacesTheLocalUseGuess(): void
    {
        $ip = '64:ff9b:1:a:5d:b8d8:2200:0'; // /64: 93.184.216.34; /48: 0.10.93.184
        $this->dns(['nat.example' => [$ip]]);
        $this->assertRefused(new UrlGuard(), 'http://nat.example/', UnsafeUrlException::BLOCKED_ADDRESS);
        $this->assertSame($ip, (new UrlGuard([], false, ['64:ff9b:1:a::/64']))->check('http://nat.example/')['ip']);
    }

    /** A NAT64 prefix can only tighten the guard: the IPv6 address's own class still counts. */
    public function testConfiguredPrefixNeverLoosensTheIpv6Class(): void
    {
        $this->dns(['ula.example' => ['fd00:64::5db8:d822'], 'll.example' => ['fe80::5db8:d822']]);
        $guard = new UrlGuard([], false, ['fd00:64::/96', 'fe80::/96']);
        $this->assertRefused($guard, 'http://ula.example/', UnsafeUrlException::PRIVATE_NETWORK);
        $this->assertRefused($guard, 'http://ll.example/', UnsafeUrlException::BLOCKED_ADDRESS);
    }

    /**
     * A prefix inside 6to4 or Teredo would give one address two IPv4 readings; it is not
     * accepted, so an allow-listed IPv4 cannot vouch for the other one.
     */
    public function testNat64PrefixInsideAnotherEmbeddingIsIgnored(): void
    {
        $this->assertFalse(UrlGuard::isValidNat64Prefix('2002:101::/40'));
        $this->assertFalse(UrlGuard::isValidNat64Prefix('2001:0:101::/48'));
        $url = 'http://[2002:101:5d:b8d8:22::]/'; // /40: 93.184.216.34; 6to4: 1.1.0.93
        $this->assertRefused(new UrlGuard(['93.184.216.34'], false, ['2002:101::/40']), $url, UnsafeUrlException::HOST_NOT_ALLOWED);
    }

    public function testParseNat64PrefixList(): void
    {
        $this->assertSame(
            ['2001:db8:100::/40', '64:ff9b:1:a::/64'],
            UrlGuard::parsePrefixList("2001:DB8:100::/40\n\n 64:ff9b:1:a::/64 , 2001:db8:0100::/040")
        );
    }

    public function testValidNat64Prefixes(): void
    {
        foreach (['2001:db8::/32', '64:ff9b:1::/48', '64:ff9b:1:a::/64', '64:ff9b:1:a::/96', 'fd00:64::/96'] as $entry) {
            $this->assertTrue(UrlGuard::isValidNat64Prefix($entry), $entry);
        }
    }

    /**
     * A listed prefix can only fix the layout of the local-use range from inside it: one
     * that encloses 64:ff9b:1::/48 is not accepted, so the strict every-layout check stays.
     */
    public function testAPrefixEnclosingTheLocalUseRangeDoesNotReplaceItsCheck(): void
    {
        $this->dns(['meta.example' => ['64:ff9b:1:101:1:101:a9fe:a9fe'], 'lo.example' => ['64:ff9b:1:101:1:101:7f00:1']]);
        foreach ([[], ['64:ff9b::/40'], ['64:ff9b::/32']] as $prefixes) {
            $this->assertRefused(new UrlGuard([], true, $prefixes), 'http://meta.example/', UnsafeUrlException::BLOCKED_ADDRESS);
            $this->assertRefused(new UrlGuard([], false, $prefixes), 'http://lo.example/', UnsafeUrlException::PRIVATE_NETWORK);
        }
    }

    /** Allow-list matching takes only a canonical RFC 6052 address: zero "u" octet and suffix. */
    public function testAllowListMatchNeedsACanonicalNat64Address(): void
    {
        $guard = new UrlGuard(['1.1.1.1'], false, ['2001:db8:100::/40']);
        $this->assertSame('2001:db8:101:101:1::', $guard->check('http://[2001:db8:101:101:1::]/')['ip']);
        $this->assertRefused($guard, 'http://[2001:db8:101:101:ff01::]/', UnsafeUrlException::HOST_NOT_ALLOWED);
        $this->assertRefused($guard, 'http://[2001:db8:101:101:1:1::]/', UnsafeUrlException::HOST_NOT_ALLOWED);
    }

    /** @dataProvider invalidNat64Prefixes */
    #[DataProvider('invalidNat64Prefixes')]
    public function testInvalidNat64Prefixes(string $entry): void
    {
        $this->assertFalse(UrlGuard::isValidNat64Prefix($entry), $entry);
    }

    public static function invalidNat64Prefixes(): array
    {
        return [
            'no length'     => ['2001:db8::'],
            'bad length'    => ['2001:db8::/33'],
            'length 128'    => ['2001:db8::/128'],
            'ipv4'          => ['10.0.0.0/8'],
            'host bits set' => ['2001:db8::1/32'],
            'garbage'       => ['nat64'],
            'non-numeric'   => ['2001:db8::/3x'],
            'well-known /32'   => ['64:ff9b::/32'],
            'well-known /96'   => ['64:ff9b::/96'],
            'encloses local'   => ['64:ff9b::/40'],
            'local-use itself is fine, its parent is not' => ['64:ff9b::/48'],
            'IPv4-mapped'      => ['::ffff:0:0/96'],
            'IPv4-compatible'  => ['::/96'],
            'link-local'       => ['fe80::/64'],
            'multicast'        => ['ff00::/32'],
        ];
    }

    public function testFromConfigReadsTheNat64Prefixes(): void
    {
        $this->container['configModel']->save([UrlGuard::NAT64_PREFIXES_KEY => '2001:db8::/32']);
        $this->container['memoryCache']->flush();
        $this->dns(['nat64.example' => ['2001:db8:a00:5::']]);
        $this->assertRefused(UrlGuard::fromConfig($this->container['configModel']), 'http://nat64.example/', UnsafeUrlException::PRIVATE_NETWORK);
    }
}
