<?php

namespace Kanboard\Plugin\AiConnector\Model;

use CarmeloSantana\PHPAgents\Contract\UsageListener;
use CarmeloSantana\PHPAgents\Provider\UsageReport;
use Kanboard\Event\GenericEvent;
use Pimple\Container;

/**
 * Turns each php-agents UsageReport (one per physical provider request) into one Kanboard
 * event, ProviderRegistry::USAGE_EVENT, carrying numeric metadata and the caller's attribution
 * only: never prompt or response text, tool arguments or schemas.
 *
 * One emitter is attached per buildProvider() call and shared by every copy of that provider
 * (withRequestLimits(), withModel()), so the caller's context goes on its first report only and
 * an agent loop's later tool steps carry []. Accounting never fails an AI call: anything that
 * throws in here, a subscriber included, is caught and logged by exception class only.
 */
final class UsageEmitter implements UsageListener
{
    /** Kanboard plugin directory names; anything else from a caller is not recorded. */
    private const PLUGIN_PATTERN = '/^[A-Za-z0-9_]{1,64}\z/';

    private const UNATTRIBUTED = 'unattributed';

    /** Context category names (instructions, sources_cap, …) and how many a report may carry. */
    private const CONTEXT_KEY_PATTERN = '/^[a-z][a-z0-9_]{0,31}\z/';
    private const CONTEXT_MAX = 16;
    /** Estimated tokens one context category may claim; a larger count is dropped. */
    private const CONTEXT_TOKENS_MAX = 10_000_000;

    /**
     * The provider (or a hostile OpenAI-compatible endpoint) controls the returned model, the ids
     * and, through options, the operation: each is held to a short identifier shape, so no prose,
     * whitespace or control character can travel in the payload.
     */
    private const OPERATIONS = ['chat', 'stream', 'structured', 'structured_stream'];
    private const MODEL_PATTERN = '/^[A-Za-z0-9][A-Za-z0-9._:\/@+-]{0,190}\z/';
    private const ID_PATTERN = '/^[A-Za-z0-9][A-Za-z0-9._:\/+=-]{0,127}\z/';

    /** The attribution part of the payload, resolved on the first report. */
    private ?array $resolved = null;

    private bool $contextSent = false;

    public function __construct(
        private Container $container,
        private string $profileId,
        private string $providerType,
        private string $baseUrl,
        private array $attribution = [],
    ) {}

    public function onUsage(UsageReport $report): void
    {
        try {
            $context = $this->contextSent ? [] : self::context($this->attribution['context'] ?? []);
            $this->contextSent = true;
            $this->resolved ??= $this->resolve();
            $usage = $report->usage;

            $this->container['dispatcher']->dispatch(new GenericEvent([
                'profile_id' => $this->profileId,
                'provider_type' => $this->providerType,
                'base_url' => $this->baseUrl,
                'requested_model' => self::matching($report->requestedModel, self::MODEL_PATTERN) ?? '',
                'model' => self::matching($report->model, self::MODEL_PATTERN) ?? '',
                'operation' => in_array($report->operation, self::OPERATIONS, true) ? $report->operation : 'other',
                'feature' => $this->resolved['feature'],
                'request_id' => self::matching($report->requestId, self::ID_PATTERN),
                'response_id' => self::matching($report->responseId, self::ID_PATTERN),
                'duration_ms' => $report->durationMs,
                'failed' => $report->failed,
                'input' => $usage?->promptTokens,
                'cache_read' => $usage?->cacheReadTokens,
                'cache_write' => $usage?->cacheWriteTokens,
                'output' => $usage?->completionTokens,
                'reasoning' => $usage?->reasoningTokens,
                'usage_complete' => ! $report->failed && $usage !== null,
                'plugin' => $this->resolved['plugin'],
                'user_id' => $this->resolved['user_id'],
                'project_id' => $this->resolved['project_id'],
                'task_id' => $this->resolved['task_id'],
                'run_id' => $this->resolved['run_id'],
                'context' => $context,
            ]), ProviderRegistry::USAGE_EVENT);
        } catch (\Throwable $e) {
            try {
                $this->container['logger']->error(sprintf('[AiConnector] usage event failed: %s', get_class($e)));
            } catch (\Throwable) {
                // Logging is best-effort: the AI call's outcome is never replaced.
            }
        }
    }

    /**
     * The feature when it is a well-formed feature id; the plugin from that feature's
     * registration, else the caller's plugin, else unattributed (never guessed from a
     * backtrace); the caller's user, else the session user (null in CLI and jobs).
     *
     * @return array{feature: ?string, plugin: string, user_id: ?int, project_id: ?int, task_id: ?int, run_id: ?int}
     */
    private function resolve(): array
    {
        $a = $this->attribution;
        $feature = is_string($a['feature'] ?? null) && preg_match(ProviderRegistry::FEATURE_ID_PATTERN, $a['feature']) === 1
            ? $a['feature']
            : null;

        $registered = $feature !== null ? ((new ProviderRegistry($this->container))->features()[$feature]['plugin'] ?? null) : null;
        $caller = is_string($a['plugin'] ?? null) && preg_match(self::PLUGIN_PATTERN, $a['plugin']) === 1 ? $a['plugin'] : null;

        return [
            'feature' => $feature,
            'plugin' => $registered ?? $caller ?? self::UNATTRIBUTED,
            'user_id' => self::id($a['user_id'] ?? null) ?? self::id($this->container['userSession']->getId()),
            'project_id' => self::id($a['project_id'] ?? null),
            'task_id' => self::id($a['task_id'] ?? null),
            'run_id' => self::id($a['run_id'] ?? null),
        ];
    }

    /** $value when it matches $pattern, else null. */
    private static function matching(?string $value, string $pattern): ?string
    {
        return $value !== null && preg_match($pattern, $value) === 1 ? $value : null;
    }

    /** A positive integer id (an int or a digit string), else null. */
    private static function id(mixed $value): ?int
    {
        $id = is_int($value) || is_string($value) ? filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) : false;
        return $id === false ? null : $id;
    }

    /**
     * Category => estimated tokens: the first CONTEXT_MAX entries whose key is a short category
     * name (CONTEXT_KEY_PATTERN) and whose value is an int from 0 to CONTEXT_TOKENS_MAX. Anything else is dropped,
     * so message text can never become a key.
     *
     * @return array<string, int>
     */
    private static function context(mixed $context): array
    {
        if (! is_array($context)) {
            return [];
        }
        $out = [];
        foreach ($context as $category => $tokens) {
            if (count($out) === self::CONTEXT_MAX) {
                break;
            }
            if (is_string($category) && preg_match(self::CONTEXT_KEY_PATTERN, $category) === 1 && is_int($tokens) && $tokens >= 0 && $tokens <= self::CONTEXT_TOKENS_MAX) {
                $out[$category] = $tokens;
            }
        }
        return $out;
    }
}
