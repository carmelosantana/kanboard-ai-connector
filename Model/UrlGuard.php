<?php

namespace Kanboard\Plugin\AiConnector\Model;

/**
 * SSRF guard for provider base URLs.
 *
 *  - Host allow-list (admin setting). Empty = any host. Entries are exact
 *    hosts / IPs, or "*.example.com" for subdomains of example.com.
 *  - After DNS resolution, every address must be public. Private networks
 *    (RFC 1918, loopback, CGNAT, IPv6 ULA) need the explicit LAN opt-in, for
 *    a local Ollama and the like. Link-local, cloud metadata, multicast and
 *    reserved addresses are refused even with the opt-in.
 *  - httpClient() returns a Symfony client pinned to the checked address
 *    (the `resolve` option) with redirects and environment proxies off, so a
 *    DNS re-bind, a 30x or a proxy's own lookup cannot move the request
 *    somewhere the check did not see. Callers cannot override those options.
 *  - A host with a trailing dot is refused: the request would keep the dot
 *    and miss the pin, which is keyed on the dot-less host.
 *
 *  - NAT64: an IPv6 address under a NAT64 prefix is also judged by the IPv4
 *    address it carries (RFC 6052). The well-known 64:ff9b::/96 is always
 *    decoded; the local-use 64:ff9b:1::/48 (RFC 8215) is decoded in every
 *    layout that fits under it, strictest result winning, unless an
 *    admin-listed prefix fixes the layout. A NAT64 prefix only ever tightens
 *    the verdict: the IPv6 address's own class still counts. An IP-literal
 *    host also matches the allow-list through its embedded IPv4.
 *
 * The allow-list and LAN opt-in are independent: both must pass.
 *
 * @package Kanboard\Plugin\AiConnector\Model
 */
class UrlGuard
{
    public const ALLOWED_HOSTS_KEY = 'aiconnector_allowed_hosts';
    public const ALLOW_PRIVATE_KEY = 'aiconnector_allow_private';
    public const NAT64_PREFIXES_KEY = 'aiconnector_nat64_prefixes';

    /** RFC 6052 prefix lengths. */
    private const NAT64_LENGTHS = [32, 40, 48, 56, 64, 96];

    /** Strictness order for verdicts. */
    private const RANK = ['public' => 0, 'private' => 1, 'blocked' => 2];

    /** Private networks: allowed only with the LAN opt-in. */
    private const PRIVATE_CIDRS = [
        '10.0.0.0/8', '172.16.0.0/12', '192.168.0.0/16', '127.0.0.0/8', '100.64.0.0/10',
        '198.18.0.0/15', '::1/128', 'fc00::/7',
    ];

    /** Always refused: link-local, cloud metadata, unspecified, multicast, reserved. */
    private const BLOCKED_CIDRS = [
        '0.0.0.0/8', '169.254.0.0/16', '100.100.100.200/32', '192.0.0.0/24', '224.0.0.0/4', '240.0.0.0/4',
        '::/128', 'fe80::/10', 'fd00:ec2::254/128', 'ff00::/8', '2001::/32', '::/96',
        'fec0::/10',       // deprecated site-local
    ];

    /** @var callable(string): string[] | null  Test seam replacing DNS. */
    private static $resolver = null;

    /** @var string[] */
    private array $allowedHosts;

    /** @var list<array{0:string, 1:int}>  Admin NAT64 prefixes: [network bytes, length]. */
    private array $nat64Prefixes = [];

    /**
     * @param string[] $allowedHosts
     * @param string[] $nat64Prefixes  extra NAT64 prefixes ("2001:db8:100::/40"); invalid entries are ignored
     */
    public function __construct(array $allowedHosts = [], private bool $allowPrivate = false, array $nat64Prefixes = [])
    {
        $this->allowedHosts = self::parseHostList(implode("\n", $allowedHosts));
        foreach (self::parsePrefixList(implode("\n", $nat64Prefixes)) as $prefix) {
            if (self::isValidNat64Prefix($prefix)) {
                [$net, $bits] = explode('/', $prefix);
                $this->nat64Prefixes[] = [(string) inet_pton($net), (int) $bits];
            }
        }
    }

    public static function fromConfig(object $configModel): self
    {
        return new self(
            self::parseHostList((string) $configModel->get(self::ALLOWED_HOSTS_KEY, '')),
            (string) $configModel->get(self::ALLOW_PRIVATE_KEY, '') === '1',
            self::parsePrefixList((string) $configModel->get(self::NAT64_PREFIXES_KEY, ''))
        );
    }

    /**
     * Replace DNS resolution in tests; null restores the real resolver. Inert
     * unless AICONNECTOR_TESTING is defined, which only the tests that use the
     * seam do: in production nothing can swap out DNS.
     */
    public static function setResolverForTesting(?callable $resolver): void
    {
        if (! defined('AICONNECTOR_TESTING')) {
            return;
        }
        self::$resolver = $resolver;
    }

    /**
     * Check $url and return the host and the address to pin it to.
     *
     * @return array{host:string, ip:string}
     * @throws UnsafeUrlException
     */
    public function check(string $url): array
    {
        if (! ProviderRegistry::isValidBaseUrl($url) || $url === '') {
            throw new UnsafeUrlException(UnsafeUrlException::INVALID_URL);
        }
        $rawHost = (string) parse_url($url, PHP_URL_HOST);
        if (str_ends_with($rawHost, '.')) {
            throw new UnsafeUrlException(UnsafeUrlException::INVALID_URL);
        }
        $host = self::normaliseHost($rawHost);
        if (self::isNumericShorthand($host)) {
            throw new UnsafeUrlException(UnsafeUrlException::INVALID_URL);
        }

        if ($this->allowedHosts !== [] && ! $this->hostAllowed($host)) {
            throw new UnsafeUrlException(UnsafeUrlException::HOST_NOT_ALLOWED, $host);
        }

        $ips = self::resolve($host);
        if ($ips === []) {
            throw new UnsafeUrlException(UnsafeUrlException::UNRESOLVABLE, $host);
        }
        foreach ($ips as $ip) {
            $class = $this->classify($ip);
            if ($class === 'blocked') {
                throw new UnsafeUrlException(UnsafeUrlException::BLOCKED_ADDRESS, $host);
            }
            if ($class === 'private' && ! $this->allowPrivate) {
                throw new UnsafeUrlException(UnsafeUrlException::PRIVATE_NETWORK, $host);
            }
        }

        return ['host' => $host, 'ip' => $ips[0]];
    }

    /**
     * A Symfony HTTP client for requests to $url: checked, pinned to the
     * checked address, redirects off, and asking for an uncompressed body.
     *
     * @param array<string, mixed> $options extra default options (e.g. timeout)
     * @throws UnsafeUrlException
     */
    public function httpClient(string $url, array $options = []): \Symfony\Contracts\HttpClient\HttpClientInterface
    {
        ['host' => $host, 'ip' => $ip] = $this->check($url);
        return \Symfony\Component\HttpClient\HttpClient::create([
            'resolve'       => [$host => $ip],
            'max_redirects' => 0,
            'proxy'         => null,
            'no_proxy'      => '*',
        ] + self::uncompressed($options));
    }

    /**
     * A Symfony HTTP client for a provider's fixed vendor host (no base URL to check or pin)
     * that, like httpClient(), asks for an uncompressed body.
     *
     * @param array<string, mixed> $options extra default options
     */
    public static function fixedHostClient(array $options = []): \Symfony\Contracts\HttpClient\HttpClientInterface
    {
        return \Symfony\Component\HttpClient\HttpClient::create(self::uncompressed($options));
    }

    /**
     * $options with `Accept-Encoding: identity` in place of any the caller set. Symfony inflates
     * gzip only when it chose the Accept-Encoding itself, so a response-byte cap then counts the
     * bytes that get decoded, and a compressed body sent anyway fails to decode.
     *
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    private static function uncompressed(array $options): array
    {
        $headers = $options['headers'] ?? [];
        foreach (array_keys($headers) as $name) {
            if (is_string($name) && strcasecmp($name, 'Accept-Encoding') === 0) {
                unset($headers[$name]);
            }
        }
        $headers['Accept-Encoding'] = 'identity';
        return ['headers' => $headers] + $options;
    }

    /**
     * Split a textarea / comma list into normalised, de-duplicated entries.
     *
     * @return string[]
     */
    public static function parseHostList(string $raw): array
    {
        $out = [];
        foreach (preg_split('/[\s,]+/', $raw) ?: [] as $entry) {
            $entry = self::normaliseHost($entry);
            if ($entry !== '' && ! in_array($entry, $out, true)) {
                $out[] = $entry;
            }
        }
        return $out;
    }

    /** An allow-list entry: hostname, IP literal, or "*.domain". */
    public static function isValidHostEntry(string $entry): bool
    {
        $entry = self::normaliseHost($entry);
        if (filter_var($entry, FILTER_VALIDATE_IP) !== false) {
            return true;
        }
        if (str_starts_with($entry, '*.')) {
            $entry = substr($entry, 2);
        }
        return $entry !== ''
            && ! str_contains($entry, '*')
            && filter_var($entry, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) !== false;
    }

    /**
     * Split a NAT64 prefix list into canonical "network/length" entries,
     * de-duplicated. Entries that do not parse are kept as typed so the
     * settings form can name them.
     *
     * @return string[]
     */
    public static function parsePrefixList(string $raw): array
    {
        $out = [];
        foreach (preg_split('/[\s,]+/', $raw) ?: [] as $entry) {
            $entry = strtolower(trim($entry));
            if ($entry === '') {
                continue;
            }
            $parts = explode('/', $entry, 2);
            $bin = @inet_pton($parts[0]);
            if ($bin !== false && strlen($bin) === 16 && isset($parts[1])) {
                $entry = inet_ntop($bin) . '/' . (ctype_digit($parts[1]) ? (string) (int) $parts[1] : $parts[1]);
            }
            if (! in_array($entry, $out, true)) {
                $out[] = $entry;
            }
        }
        return $out;
    }

    /**
     * An IPv6 network with an RFC 6052 length (32, 40, 48, 56, 64, 96), no host
     * bits set, outside the other IPv4-carrying ranges (IPv4-compatible,
     * mapped, SIIT, Teredo, 6to4), link-local and multicast. Inside 64:ff9b::/32 only
     * a prefix within the local-use 64:ff9b:1::/48 is accepted: the well-known
     * /96 is built in, and a wider one would hide the local-use check.
     */
    public static function isValidNat64Prefix(string $entry): bool
    {
        $parts = explode('/', trim($entry));
        if (count($parts) !== 2 || ! ctype_digit($parts[1]) || ! in_array((int) $parts[1], self::NAT64_LENGTHS, true)) {
            return false;
        }
        $bits = (int) $parts[1];
        $bin  = @inet_pton($parts[0]);
        if ($bin === false || strlen($bin) !== 16 || trim(substr($bin, intdiv($bits, 8)), "\0") !== '') {
            return false;
        }
        // Other IPv4-carrying forms (IPv4-compatible, mapped, SIIT, Teredo, 6to4), link-local, multicast:
        // a NAT64 prefix there would give one address two IPv4 readings.
        if (self::inAny($bin, ['::/96', '::ffff:0:0/96', '::ffff:0:0:0/96', '2001::/32', '2002::/16', 'fe80::/10', 'ff00::/8'])) {
            return false;
        }
        return ! self::inAny($bin, ['64:ff9b::/32']) || ($bits >= 48 && self::inAny($bin, ['64:ff9b:1::/48']));
    }

    // ── internals ────────────────────────────────────────────────────────────────

    private static function normaliseHost(string $host): string
    {
        return rtrim(strtolower(trim(trim($host), '[]')), '.');
    }

    /** 2130706433, 0x7f.1, 0177.0.0.1, 127.1 — numeric but not a canonical IP. */
    private static function isNumericShorthand(string $host): bool
    {
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return false;
        }
        foreach (explode('.', $host) as $label) {
            if (! preg_match('/^(0x[0-9a-f]*|[0-9]+)$/i', $label)) {
                return false;
            }
        }
        return true;
    }

    private function hostAllowed(string $host): bool
    {
        if ($this->entryAllowed($host)) {
            return true;
        }
        // An IPv6 literal under a NAT64 prefix: in every layout it may use, it must be a
        // canonical RFC 6052 address (zero "u" octet and suffix) whose IPv4 is listed.
        $bin = filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false ? inet_pton($host) : false;
        $lengths = $bin !== false ? $this->nat64Lengths($bin) : [];
        foreach ($lengths as $bits) {
            $canonical = $bits === 96 || ($bin[8] === "\0" && trim(substr($bin, intdiv($bits, 8) + 5), "\0") === '');
            if (! $canonical || ! $this->entryAllowed((string) inet_ntop(self::nat64Decode($bin, $bits)))) {
                return false;
            }
        }
        return $lengths !== [];
    }

    private function entryAllowed(string $host): bool
    {
        foreach ($this->allowedHosts as $entry) {
            if ($entry === $host) {
                return true;
            }
            if (str_starts_with($entry, '*.') && str_ends_with($host, substr($entry, 1))) {
                return true;
            }
        }
        return false;
    }

    /** @return string[] */
    private static function resolve(string $host): array
    {
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return [$host];
        }
        if (self::$resolver !== null) {
            return array_values((self::$resolver)($host));
        }
        $ips = gethostbynamel($host) ?: [];
        foreach (@dns_get_record($host, DNS_AAAA) ?: [] as $record) {
            if (isset($record['ipv6'])) {
                $ips[] = $record['ipv6'];
            }
        }
        return array_values(array_unique($ips));
    }

    /** 'public' | 'private' | 'blocked' (anything unparseable is blocked). */
    private function classify(string $ip): string
    {
        $bin = @inet_pton($ip);
        if ($bin === false) {
            return 'blocked';
        }
        if (strlen($bin) !== 16) {
            return self::classifyBin($bin);
        }
        // IPv6 forms that carry an IPv4 address: judge every embedded one too.
        $embedded = array_map(fn (int $bits) => self::nat64Decode($bin, $bits), $this->nat64Lengths($bin));
        if (str_starts_with($bin, str_repeat("\0", 10) . "\xff\xff")            // ::ffff:a.b.c.d
            || str_starts_with($bin, str_repeat("\0", 8) . "\xff\xff\0\0")) { // ::ffff:0:a.b.c.d SIIT
            $embedded[] = substr($bin, 12, 4);
        }
        if (str_starts_with($bin, "\x20\x02")) { // 2002::/16 6to4
            $embedded[] = substr($bin, 2, 4);
        }
        $verdict = self::classifyBin($bin);
        foreach ($embedded as $v4) {
            $class = self::classifyBin($v4);
            if (self::RANK[$class] > self::RANK[$verdict]) {
                $verdict = $class;
            }
        }
        return $verdict;
    }

    /**
     * The RFC 6052 prefix lengths an IPv6 address may use through NAT64, one per
     * possible layout; empty when it is under no NAT64 prefix.
     *
     * @return int[]
     */
    private function nat64Lengths(string $bin): array
    {
        $lengths = [];
        foreach ($this->nat64Prefixes as [$net, $bits]) {
            if (self::inPrefix($bin, $net, $bits)) {
                $lengths[] = $bits;
            }
        }
        // Local-use 64:ff9b:1::/48: the operator's layout is unknown unless listed above
        // (a valid listed prefix that matches here always lies inside the /48).
        if ($lengths === [] && self::inAny($bin, ['64:ff9b:1::/48'])) {
            $lengths = [48, 56, 64, 96];
        }
        if (self::inAny($bin, ['64:ff9b::/96'])) {
            $lengths[] = 96;
        }
        return array_values(array_unique($lengths));
    }

    /** The 4-byte IPv4 address in $bin's RFC 6052 layout for a /$bits prefix. */
    private static function nat64Decode(string $bin, int $bits): string
    {
        // RFC 6052 §2.2: the IPv4 bits skip the reserved "u" octet (bits 64-71).
        $tail = substr($bin, 0, 8) . substr($bin, 9);
        return substr($tail, intdiv($bits, 8) - ($bits > 64 ? 1 : 0), 4);
    }

    private static function classifyBin(string $bin): string
    {
        if ($bin === inet_pton('::1')) {
            return 'private'; // loopback; the rest of ::/96 is deprecated and blocked
        }
        if (self::inAny($bin, self::BLOCKED_CIDRS)) {
            return 'blocked';
        }
        return self::inAny($bin, self::PRIVATE_CIDRS) ? 'private' : 'public';
    }

    private static function inPrefix(string $bin, string $netBin, int $bits): bool
    {
        return self::inAny($bin, [inet_ntop($netBin) . '/' . $bits]);
    }

    /** @param string[] $cidrs */
    private static function inAny(string $bin, array $cidrs): bool
    {
        foreach ($cidrs as $cidr) {
            [$net, $bits] = explode('/', $cidr);
            $netBin = inet_pton($net);
            if (strlen($netBin) !== strlen($bin)) {
                continue;
            }
            $bits  = (int) $bits;
            $bytes = intdiv($bits, 8);
            if (substr($bin, 0, $bytes) !== substr($netBin, 0, $bytes)) {
                continue;
            }
            $rem = $bits % 8;
            if ($rem === 0) {
                return true;
            }
            $mask = (0xff << (8 - $rem)) & 0xff;
            if ((ord($bin[$bytes]) & $mask) === (ord($netBin[$bytes]) & $mask)) {
                return true;
            }
        }
        return false;
    }
}
