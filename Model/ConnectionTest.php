<?php

namespace Kanboard\Plugin\AiConnector\Model;

/**
 * Tests a profile with one minimal structured() request. It is a real provider request, so it
 * counts against the caller's AI limits first. The answer never carries the key, the model's
 * output or the provider's error text.
 */
final class ConnectionTest
{
    public function __construct(private $container, private ?ProviderRegistry $registry = null)
    {
        $this->registry ??= new ProviderRegistry($container);
    }

    /**
     * @param ?string $profileId null tests the default profile
     * @param ?float $maxDuration total seconds allowed; null keeps the provider's own limit
     * @return array{ok: bool, message: string, reason: ?string} reason: the URL guard's code when it refused
     */
    public function run(int $userId, ?string $profileId, ?float $maxDuration = null): array
    {
        $prompt = 'Reply with ok=true to confirm the connection works.';
        $schema = (string) json_encode([
            'name'   => 'test_output',
            'schema' => [
                'type'       => 'object',
                'properties' => ['ok' => ['type' => 'boolean']],
                'required'   => ['ok'],
            ],
        ]);

        try {
            $refusal = (new AiQuota($this->container))->consume($userId, 'aiconnector.test_connection', [$prompt, $schema]);
            if ($refusal !== null) {
                return ['ok' => false, 'message' => $refusal, 'reason' => null];
            }
            $registry = $maxDuration === null ? $this->registry : $this->registry->withMaxDuration($maxDuration);
            $registry->structured([['role' => 'user', 'content' => $prompt]], $schema, $profileId);
            return ['ok' => true, 'message' => t('Connection successful.'), 'reason' => null];
        } catch (UnsafeUrlException $e) {
            // The guard's own message names only the host and the reason.
            $this->container['logger']->error(sprintf('[AiConnector] Test connection refused by the URL guard: %s', $e->reason));
            return ['ok' => false, 'message' => $e->getMessage(), 'reason' => $e->reason];
        } catch (\Throwable $e) {
            // Provider errors can carry upstream response text: log the class
            // and code only, and give the caller a generic message.
            $this->container['logger']->error(sprintf('[AiConnector] Test connection failed: %s (code %s)', get_class($e), (string) $e->getCode()));
            return ['ok' => false, 'message' => t('Connection failed. Check the profile settings and see the server log for details.'), 'reason' => null];
        }
    }
}
