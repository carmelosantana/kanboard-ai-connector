<?php

namespace Kanboard\Plugin\AiConnector\Model;

use Kanboard\Core\Base;

use CarmeloSantana\PHPAgents\Context\TokenCounterFactory;
use CarmeloSantana\PHPAgents\Config\ModelDefinition;
use CarmeloSantana\PHPAgents\Provider\AbstractProvider;
use CarmeloSantana\PHPAgents\Provider\RequestLimits;
use CarmeloSantana\PHPAgents\Security\UntrustedText;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * ModelCatalog — public PHP API for model context-window discovery + token
 * counting. Other plugins consume it directly: new ModelCatalog($container).
 *
 * Resolution (getContextWindow): in-request memo -> persisted configModel cache
 * (24h, keyed by profile+model) -> live Ollama /api/show (Ollama only) ->
 * curated ModelContextTable -> global default 8192.
 *
 * Token counting reuses php-agents TokenCounterFactory (heuristic-only; no
 * tiktoken dependency). All public methods are non-throwing, except listModels().
 *
 * php-agents timing: TokenCounterFactory is referenced only inside method bodies
 * reached at request time, never at class-load, mirroring ProviderRegistry.
 *
 * Secrets: discovery only touches the keyless Ollama live path. listModels() reads
 * the profile's key only to take it out of the provider's text; no key is logged or
 * returned.
 *
 * @package Kanboard\Plugin\AiConnector\Model
 * @author  Carmelo Santana
 */
class ModelCatalog extends Base
{
    /** configModel key holding the JSON context-window cache. */
    public const CACHE_KEY = 'aiconnector_ctx_cache';

    /** Cache freshness window, seconds (24h). */
    public const CACHE_TTL = 86400;

    /** Default output-token headroom reserved by getInputBudget(). */
    public const DEFAULT_RESERVE = 1024;

    /** Longest model id or name listModels() returns, in characters. */
    public const MAX_TEXT = 191;

    /** Most bytes listModels() reads from a provider (per page, for Anthropic). */
    private const MAX_MODELS_BYTES = 2_097_152;

    /** In-request memo, keyed by resolved profile id ('' -> '(default)'). */
    private array $memo = [];

    /** Test seam — fn(array $profile): ?int. When set, replaces live discovery. */
    private $contextResolver = null;

    /** Inject a live-discovery stub so unit tests make no network call. */
    public function setContextResolverForTesting(callable $fn): void
    {
        $this->contextResolver = $fn;
    }

    /**
     * Maximum context length in tokens for the profile's model.
     * null $profileId -> the default profile. Never throws.
     */
    public function getContextWindow(?string $profileId = null): int
    {
        $registry = new ProviderRegistry($this->container);
        $id       = $profileId ?? $registry->getDefaultProfileId();
        $memoKey  = $id === '' ? '(default)' : $id;

        if (array_key_exists($memoKey, $this->memo)) {
            return $this->memo[$memoKey];
        }

        $profile = $id !== '' ? $registry->findProfile($id) : null;
        if ($profile === null) {
            return $this->memo[$memoKey] = ModelContextTable::GLOBAL_DEFAULT;
        }

        $provider = $profile['provider'];
        $model    = $profile['model'] !== ''
            ? $profile['model']
            : (ProviderRegistry::DEFAULT_MODELS[$provider] ?? '');

        $cacheKey = $id . '|' . $model;
        $cached   = $this->readCache($cacheKey);
        if ($cached !== null) {
            return $this->memo[$memoKey] = $cached;
        }

        if ($provider === ProviderRegistry::PROVIDER_OLLAMA) {
            $live = $this->resolveLive($profile, $model);
            if ($live !== null && $live > 0) {
                $this->writeCache($cacheKey, $live, 'live');
                return $this->memo[$memoKey] = $live;
            }
        }

        $window = ModelContextTable::resolve($provider, $model);
        $this->writeCache($cacheKey, $window, 'table');
        return $this->memo[$memoKey] = $window;
    }

    /**
     * Heuristic token-count estimate for $text, using a provider-appropriate
     * chars-per-token ratio (anthropic 3.5, openai/others 4.0). Never throws.
     */
    public function countTokens(string $text, ?string $profileId = null): int
    {
        return ($this->tokenCounter($profileId))($text);
    }

    /**
     * countTokens() for one profile, with the profile and counter resolved once: for counting
     * many texts (every message of a call) without rebuilding the counter each time. Never throws.
     *
     * @return \Closure(string): int
     */
    public function tokenCounter(?string $profileId = null): \Closure
    {
        try {
            $counter = TokenCounterFactory::forModel($this->counterKey($this->providerOf($profileId)) . '/model');
        } catch (\Throwable) {
            $counter = null;
        }
        return static function (string $text) use ($counter): int {
            try {
                if ($counter !== null) {
                    return $counter->count($text);
                }
            } catch (\Throwable) {
            }
            // Self-enforce the non-throwing contract regardless of the vendored counter.
            return max(0, (int) ceil(mb_strlen($text) / 4));
        };
    }

    /**
     * Prompt-token budget: how many input tokens fit once output headroom is
     * reserved. = max(0, getContextWindow() - reserve), with reserve clamped to
     * at most half the window (guards tiny-context local models). Never throws.
     */
    public function getInputBudget(?string $profileId = null, int $reserveOutputTokens = self::DEFAULT_RESERVE): int
    {
        $window  = $this->getContextWindow($profileId);
        $reserve = min(max(0, $reserveOutputTokens), intdiv($window, 2));
        return max(0, $window - $reserve);
    }

    /**
     * The models the profile's provider offers, asked live. `source` is `built_in_list` when the
     * provider did not answer and php-agents returned its own list (Anthropic only); any other
     * failure is an empty list. A context window is null unless the provider reported it. Ids and
     * names are outside text: cleaned, cut to MAX_TEXT, with the profile's keys taken out.
     *
     * Sends one request, or one per page for Anthropic (at most 10, 5 s each). Writes nothing.
     *
     * @return array{source: string, models: list<array{id:string,name:string,context_window:?int}>}
     * @throws \RuntimeException for an unknown profile
     * @throws UnsafeUrlException when the SSRF guard refuses the address
     */
    public function listModels(string $profileId, ?ProviderRegistry $registry = null): array
    {
        $registry ??= new ProviderRegistry($this->container);
        $profile = $registry->findProfile($profileId) ?? throw new \RuntimeException('[AiConnector] Unknown provider profile.');

        $builtIn = false;
        if ($profile['provider'] === ProviderRegistry::PROVIDER_OLLAMA) {
            $found = array_map(static fn (string $name): array => [$name, $name, null], $this->ollamaTags($profile));
        } else {
            $provider = $registry->buildProvider($profileId);
            if ($provider instanceof AbstractProvider) {
                $seconds = $profile['provider'] === ProviderRegistry::PROVIDER_ANTHROPIC ? 5.0 : 20.0;
                $provider = $provider->withRequestLimits(new RequestLimits(
                    idleTimeout: $seconds,
                    maxDuration: $seconds,
                    maxResponseBytes: self::MAX_MODELS_BYTES,
                ));
            }
            $found = [];
            foreach ($provider->models() as $m) {
                $builtIn = $builtIn || $m->metadataSource === 'static-fallback';
                $found[] = [$m->id, $m->name, ($m->fieldSources['contextWindow'] ?? '') === 'provider-api' ? $m->contextWindow : null];
            }
        }

        $stored = (string) $this->configModel->get(ProviderRegistry::KEY_PREFIX . $profileId, '');
        $keys = array_filter([$stored, $registry->resolveKey($profile['provider'], '')], static fn (string $key): bool => $key !== '');
        $clean = static fn (string $text): string => mb_substr(
            str_replace($keys, '[redacted]', UntrustedText::forDisplay($text, 10_000)), 0, self::MAX_TEXT, 'UTF-8');
        return [
            'source' => $builtIn ? 'built_in_list' : 'provider',
            'models' => array_map(static fn (array $m): array => ['id' => $clean($m[0]), 'name' => $clean($m[1]), 'context_window' => $m[2]], $found),
        ];
    }

    /**
     * The names in Ollama's GET /api/tags, or [] on any failure. Not php-agents' models(), which
     * sends one more request per installed model and so has no overall time limit.
     *
     * @return list<string>
     * @throws UnsafeUrlException
     */
    private function ollamaTags(array $profile): array
    {
        $base = (new ProviderRegistry($this->container))->effectiveBaseUrl(ProviderRegistry::PROVIDER_OLLAMA, $profile['base_url']);
        // SSRF guard: refused hosts throw here, before any request.
        $client = $this->httpClient($base);
        $limits = new RequestLimits(idleTimeout: 20.0, maxDuration: 20.0, maxResponseBytes: self::MAX_MODELS_BYTES);
        try {
            $data = $client->request('GET', preg_replace('#/v1/?$#', '', rtrim($base, '/')) . '/api/tags', $limits->apply([]))->toArray();
        } catch (\Throwable) {
            return [];
        }
        $models = is_array($data['models'] ?? null) ? $data['models'] : [];
        return array_values(array_filter(
            array_map(static fn ($m) => is_array($m) ? $m['name'] ?? null : null, $models),
            static fn ($name): bool => is_string($name) && $name !== '',
        ));
    }

    /** A client for $baseUrl, checked and pinned by the SSRF guard (a test seam). */
    protected function httpClient(string $baseUrl): HttpClientInterface
    {
        return UrlGuard::fromConfig($this->configModel)->httpClient($baseUrl);
    }

    // ── live discovery (seam; production HTTP added in Task 3) ───────────────────

    /** Resolve context live: injected stub if set, else the production path. */
    protected function resolveLive(array $profile, string $model): ?int
    {
        if ($this->contextResolver !== null) {
            return ($this->contextResolver)($profile);
        }
        return $this->ollamaShowContext($profile, $model);
    }

    /**
     * Production live Ollama discovery: one POST {baseUrl}/api/show, parsed to a
     * native context length. Reuses php-agents ModelDefinition::fromDiscovery for
     * normalization. Any failure (unreachable, timeout, missing field) -> null,
     * so resolution falls through to the curated table. Never throws.
     */
    protected function ollamaShowContext(array $profile, string $model): ?int
    {
        try {
            $registry = new ProviderRegistry($this->container);
            $base = $registry->effectiveBaseUrl(ProviderRegistry::PROVIDER_OLLAMA, (string) ($profile['base_url'] ?? ''));
            // SSRF guard: refused hosts throw here, before any request.
            $client = UrlGuard::fromConfig($this->configModel)->httpClient($base);
            $base = preg_replace('#/v1/?$#', '', rtrim($base, '/'));

            $response = $client->request('POST', $base . '/api/show', [
                'json'    => ['name' => $model],
                'timeout' => 5,
            ]);
            $data = $response->toArray(false);

            $ctx = $this->extractOllamaContext($data);
            if ($ctx === null || $ctx <= 0) {
                return null;
            }
            $def = ModelDefinition::fromDiscovery('ollama', [
                'id'            => $model !== '' ? $model : 'ollama',
                'contextWindow' => $ctx,
            ]);
            return $def?->contextWindow;
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * Extract the native context length from an Ollama /api/show payload:
     * model_info["<general.architecture>.context_length"]. Null when absent or
     * non-numeric. Mirrors OllamaProvider's own extraction.
     *
     * @param array<string, mixed> $showPayload
     */
    protected function extractOllamaContext(array $showPayload): ?int
    {
        $modelInfo = is_array($showPayload['model_info'] ?? null) ? $showPayload['model_info'] : [];
        $arch      = $modelInfo['general.architecture'] ?? null;
        if (! is_string($arch) || $arch === '') {
            return null;
        }
        $value = $modelInfo[$arch . '.context_length'] ?? null;
        if (is_int($value)) {
            return $value;
        }
        if (is_string($value) && is_numeric($value)) {
            return (int) $value;
        }
        return null;
    }

    // ── private helpers ─────────────────────────────────────────────────────────

    /** Provider type for a profile id (null -> default). '' when unresolved. */
    private function providerOf(?string $profileId): string
    {
        $registry = new ProviderRegistry($this->container);
        $id       = $profileId ?? $registry->getDefaultProfileId();
        if ($id === '') {
            return '';
        }
        $profile = $registry->findProfile($id);
        return is_array($profile) ? (string) $profile['provider'] : '';
    }

    /** Map a provider type to the TokenCounterFactory provider prefix. */
    private function counterKey(string $provider): string
    {
        return match ($provider) {
            ProviderRegistry::PROVIDER_ANTHROPIC => 'anthropic',
            ProviderRegistry::PROVIDER_OPENAI,
            ProviderRegistry::PROVIDER_OPENAI_RESPONSES => 'openai',
            default => 'other',
        };
    }

    /** Read a fresh (non-stale) cached window for $cacheKey, or null. */
    private function readCache(string $cacheKey): ?int
    {
        $raw = $this->configModel->get(self::CACHE_KEY, '');
        if (! is_string($raw) || $raw === '') {
            return null;
        }
        $map = json_decode($raw, true);
        if (! is_array($map) || ! isset($map[$cacheKey]) || ! is_array($map[$cacheKey])) {
            return null;
        }
        $entry = $map[$cacheKey];
        $window = (int) ($entry['context_window'] ?? 0);
        $ts     = (int) ($entry['verified_at'] ?? 0);
        if ($window <= 0 || (time() - $ts) > self::CACHE_TTL) {
            return null;
        }
        return $window;
    }

    /** Persist a resolved window. Best-effort — never breaks resolution. */
    private function writeCache(string $cacheKey, int $window, string $source): void
    {
        try {
            $raw = $this->configModel->get(self::CACHE_KEY, '');
            $map = (is_string($raw) && $raw !== '') ? json_decode($raw, true) : [];
            if (! is_array($map)) {
                $map = [];
            }
            $map[$cacheKey] = [
                'context_window' => $window,
                'source'         => $source,
                'verified_at'    => time(),
            ];
            $this->configModel->save([self::CACHE_KEY => json_encode($map)]);
            // Flush so the just-written configModel cache key is re-readable (Kanboard has no targeted invalidation).
            $this->container['memoryCache']->flush();
        } catch (\Throwable $e) {
            // Persistence is best-effort; the in-request memo still applies.
        }
    }
}
