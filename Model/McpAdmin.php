<?php

namespace Kanboard\Plugin\AiConnector\Model;

use InvalidArgumentException;
use JsonRPC\Exception\AccessDeniedException;
use Kanboard\Core\Base;

/**
 * The handlers behind mcp-tools.json. Every one is for app admins, like the settings page.
 *
 * No handler takes or returns an API key, and none takes a server address: a new address is a new
 * place for keys and prompts to go, so a person adds it on the settings page. Refusals are
 * InvalidArgumentException, whose message reaches the caller, so none may name a host or a key.
 * Messages with a link use e(), the translation that does not HTML-escape its values.
 */
final class McpAdmin extends Base
{
    /** Seconds a test may take: the official Kanboard image ends a request after 35 s, and the caller would get a 504. */
    private const TEST_SECONDS = 30.0;
    /** Most plugin assignments and broken assignments routing returns. */
    private const MAX_ASSIGNMENTS = 100;
    private const LEVELS = ['plugin' => 'plugins', 'feature' => 'features'];

    private ProviderRegistry $registry;
    private ModelCatalog $catalog;

    public function __construct($container, ?ProviderRegistry $registry = null, ?ModelCatalog $catalog = null)
    {
        parent::__construct($container);
        $this->registry = $registry ?? new ProviderRegistry($container);
        $this->catalog = $catalog ?? new ModelCatalog($container);
    }

    public function listProfiles(array $args): array
    {
        $this->requireAdmin();
        [$limit, $offset] = $this->page($args, 100);
        $profiles = $this->registry->getProfiles();
        $limits = (new AiQuota($this->container))->values();
        return [
            'profiles' => array_map($this->row(...), array_slice($profiles, $offset, $limit)),
            'total' => count($profiles),
            'next_offset' => $this->next(count($profiles), $limit, $offset),
            'default_profile_id' => $this->orNull($this->registry->getDefaultProfileId()),
            'limits' => [
                'requests_per_hour' => $limits[AiQuota::REQUESTS_PER_HOUR],
                'max_input_chars' => $limits[AiQuota::MAX_INPUT_CHARS],
                'max_concurrent' => $limits[AiQuota::MAX_CONCURRENT],
            ],
            'network' => [
                'private_networks' => (string) $this->configModel->get(UrlGuard::ALLOW_PRIVATE_KEY, '') === '1',
                'host_allow_list' => UrlGuard::parseHostList((string) $this->configModel->get(UrlGuard::ALLOWED_HOSTS_KEY, '')) !== [],
            ],
        ];
    }

    public function showRouting(array $args): array
    {
        $this->requireAdmin();
        [$limit, $offset] = $this->page($args, 100);
        $features = array_values($this->registry->features());
        $assigned = (new ModelRouting($this->container))->assignments();
        $broken = $this->registry->brokenAssignments();
        $level = array_flip(self::LEVELS);

        $plugins = [];
        foreach (array_slice($assigned['plugins'], 0, self::MAX_ASSIGNMENTS, true) as $plugin => $id) {
            $plugins[] = ['plugin' => $this->text($plugin), 'profile_id' => $this->text($id)];
        }
        return [
            'features' => array_map(fn (array $f): array => [
                'id' => $f['id'],
                'label' => $this->text($f['label']),
                'plugin' => $this->text($f['plugin']),
                'assigned_profile_id' => $assigned['features'][$f['id']] ?? null,
                'locked' => in_array($f['id'], $assigned['locked'], true),
                'resolved_profile_id' => $this->orNull($this->registry->resolve($f['id'])),
            ], array_slice($features, $offset, $limit)),
            'total' => count($features),
            'next_offset' => $this->next(count($features), $limit, $offset),
            'default_profile_id' => $this->orNull($this->registry->getDefaultProfileId()),
            'plugins' => $plugins,
            'broken_assignments' => array_map(fn (array $b): array => [
                'level' => $level[$b['level']],
                'target' => $this->text($b['key']),
                'profile_id' => $this->text($b['profile']),
                'reason' => $b['reason'],
            ], array_slice($broken, 0, self::MAX_ASSIGNMENTS)),
            'truncated' => max(count($assigned['plugins']), count($broken)) > self::MAX_ASSIGNMENTS,
        ];
    }

    public function listModels(array $args): array
    {
        $this->requireAdmin();
        [$limit, $offset] = $this->page($args, 200);
        $id = $this->readyProfile($args['profile_id'])['id'];
        try {
            ['source' => $source, 'models' => $models] = $this->catalog->listModels($id, $this->registry);
        } catch (UnsafeUrlException $e) {
            throw new InvalidArgumentException($this->guardRefusal($e->reason));
        }
        $empty = $models === [];

        $search = trim((string) ($args['search'] ?? ''));
        if ($search !== '') {
            $models = array_values(array_filter($models, static fn (array $m): bool =>
                mb_stripos($m['id'], $search, 0, 'UTF-8') !== false || mb_stripos($m['name'], $search, 0, 'UTF-8') !== false));
        }
        $out = [
            'profile_id' => $id,
            'source' => $source,
            'models' => array_slice($models, $offset, $limit),
            'total' => count($models),
            'next_offset' => $this->next(count($models), $limit, $offset),
        ];
        // php-agents gives the same empty list for "none", "unreachable" and "key refused".
        return $empty
            ? $out + ['message' => t('The provider returned no models. It may be unreachable, or it may have refused the key.')]
            : $out;
    }

    public function testProfile(array $args): array
    {
        $this->requireAdmin();
        $id = $this->readyProfile($args['profile_id'])['id'];
        $start = hrtime(true);
        $result = (new ConnectionTest($this->container, $this->registry))->run((int) $this->userSession->getId(), $id, self::TEST_SECONDS);
        return [
            'ok' => $result['ok'],
            'message' => $result['reason'] === null ? $result['message'] : $this->guardRefusal($result['reason']),
            'duration_ms' => intdiv(hrtime(true) - $start, 1_000_000),
        ];
    }

    public function createProfile(array $args): array
    {
        $this->requireAdmin();
        $provider = $args['provider'];
        $baseUrl = isset($args['server_from']) ? $this->reusableBaseUrl($provider, $args['server_from']) : '';
        return $this->save('', $provider, trim($args['label']), trim($args['model'] ?? ''), $baseUrl);
    }

    public function updateProfile(array $args): array
    {
        $this->requireAdmin();
        if (! isset($args['label']) && ! isset($args['model'])) {
            throw new InvalidArgumentException(t('Send a label or a model to change.'));
        }
        $profile = $this->profile($args['profile_id']);
        return $this->save(
            $profile['id'],
            $profile['provider'],
            trim($args['label'] ?? $profile['label']),
            trim($args['model'] ?? $profile['model']),
            $profile['base_url'],
        ) + ['previous' => ['label' => $this->text($profile['label']), 'model' => $this->text($profile['model'])]];
    }

    public function setDefaultProfile(array $args): array
    {
        $this->requireAdmin();
        $id = $this->readyProfile($args['profile_id'])['id'];
        $previous = $this->registry->getDefaultProfileId();
        $this->registry->setDefault($id);
        return ['default_profile_id' => $id, 'previous_default_profile_id' => $this->orNull($previous)];
    }

    public function assignModel(array $args): array
    {
        $this->requireAdmin();
        ['level' => $level, 'target' => $target, 'profile_id' => $id] = $args;
        $map = self::LEVELS[$level] ?? throw new InvalidArgumentException(t('The level must be plugin or feature.'));
        if ($id !== '') {
            $this->readyProfile($id);
        }
        $routing = new ModelRouting($this->container);
        $previous = $routing->assignments()[$map][$target] ?? null;
        $errors = $routing->assign($map, $target, $id, $this->registry->features(), array_column($this->registry->getProfiles(), 'id'));
        if ($errors !== []) {
            throw new InvalidArgumentException(implode(' ', $errors));
        }
        // A plugin inherits the default; a feature inherits its plugin's profile, then the default.
        $default = $this->registry->getDefaultProfileId();
        $resolved = $level === 'feature' ? $this->registry->resolve($target)
            : ($id !== '' ? $id : ($this->registry->profileReady($default) ? $default : ''));
        return [
            'level' => $level,
            'target' => $target,
            'profile_id' => $this->orNull($id),
            'previous_profile_id' => $previous,
            'resolved_profile_id' => $this->orNull($resolved),
        ];
    }

    // ── Private helpers ───────────────────────────────────────────────────────

    private function requireAdmin(): void
    {
        if (! $this->userSession->isAdmin()) {
            throw new AccessDeniedException();
        }
    }

    /** What a caller may know about a profile: never a key, a key hint or a base URL's path. */
    private function row(array $p): array
    {
        $usesServer = in_array($p['provider'], ProviderRegistry::BASE_URL_PROVIDERS, true) && $p['base_url'] !== '';
        return [
            'id' => $p['id'],
            'label' => $this->text($p['label']),
            'provider' => $p['provider'],
            'model' => $this->text($p['model']),
            'server' => $usesServer ? ProviderRegistry::origin($p['base_url']) : 'default',
            'key' => match (true) {
                in_array($p['provider'], ProviderRegistry::KEYLESS, true) => 'not_needed',
                $this->registry->hasStoredKey($p['id']) => 'stored',
                $this->registry->resolveKey($p['provider'], '') !== '' => 'environment',
                default => 'missing',
            },
            'ready' => $this->registry->profileReady($p['id']),
            'is_default' => $p['id'] === $this->registry->getDefaultProfileId(),
            'available_to_users' => $p['available'],
        ];
    }

    /** @return array{profile: array, settings_url: string} */
    private function save(string $id, string $provider, string $label, string $model, string $baseUrl): array
    {
        try {
            $id = $this->registry->saveProfile($id, $provider, $label, $model, $baseUrl)['id'];
        } catch (UnsafeUrlException $e) {
            throw new InvalidArgumentException($this->guardRefusal($e->reason));
        }
        return ['profile' => $this->row($this->profile($id)), 'settings_url' => $this->settingsUrl(['edit' => $id])];
    }

    /**
     * The base URL of profile $id, for another profile of the same provider.
     *
     * Refused when that server so far gets only the profile's own stored key and an environment
     * key exists: the new profile has no stored key, so it would send the environment key there.
     */
    private function reusableBaseUrl(string $provider, string $id): string
    {
        $from = $this->profile($id);
        if ($from['provider'] !== $provider) {
            throw new InvalidArgumentException(t('server_from must be a profile of the same provider.'));
        }
        $ownServer = ProviderRegistry::endpoint($provider, $from['base_url']) === ProviderRegistry::endpoint($provider, '');
        if (! $ownServer && $this->registry->hasStoredKey($id) && $this->registry->resolveKey($provider, '') !== '') {
            throw new InvalidArgumentException(e('That server uses its own stored key, and a new profile would send it the environment key instead. A person adds this profile at %s', $this->settingsUrl()));
        }
        return $from['base_url'];
    }

    private function profile(string $id): array
    {
        return $this->registry->findProfile($id)
            ?? throw new InvalidArgumentException(t('Unknown profile. Use aiconnector_profiles list to find its id.'));
    }

    private function readyProfile(string $id): array
    {
        $profile = $this->profile($id);
        if (! $this->registry->profileReady($id)) {
            throw new InvalidArgumentException(e('This profile has no API key. A person adds it at %s', $this->settingsUrl(['edit' => $id])));
        }
        return $profile;
    }

    /** The guard's own message can name a host that came from the environment; its code cannot. */
    private function guardRefusal(string $reason): string
    {
        return e('The network rules refused this server (%s). A person can change them at %s', $reason, $this->settingsUrl());
    }

    private function settingsUrl(array $params = []): string
    {
        return $this->helper->url->to('AiConnectorSettingsController', 'show', ['plugin' => 'AiConnector'] + $params, '', true);
    }

    /** @return array{int, int} limit and offset */
    private function page(array $args, int $max): array
    {
        $limit = $args['limit'] ?? 50;
        $offset = $args['offset'] ?? 0;
        if ($limit < 1 || $limit > $max || $offset < 0) {
            throw new InvalidArgumentException(t('limit must be from 1 to %d, and offset must be 0 or more.', $max));
        }
        return [$limit, $offset];
    }

    private function next(int $total, int $limit, int $offset): ?int
    {
        return $offset + $limit < $total ? $offset + $limit : null;
    }

    private function text(string $text): string
    {
        return mb_substr($text, 0, ModelCatalog::MAX_TEXT, 'UTF-8');
    }

    private function orNull(string $id): ?string
    {
        return $id === '' ? null : $id;
    }
}
