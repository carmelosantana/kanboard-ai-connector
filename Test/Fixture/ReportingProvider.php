<?php

namespace Kanboard\Plugin\AiConnector\Test\Fixture;

use CarmeloSantana\PHPAgents\Contract\StructuredStreaming;
use CarmeloSantana\PHPAgents\Enum\ProviderFinishReason;
use CarmeloSantana\PHPAgents\Provider\Response;
use CarmeloSantana\PHPAgents\Provider\Stream\Finish;
use CarmeloSantana\PHPAgents\Provider\Usage;
use CarmeloSantana\PHPAgents\Provider\UsageReport;

/**
 * A ScriptedProvider that reports usage the way php-agents providers do: once per physical
 * request, through AbstractProvider::reportUsage(). A blocking call reports when it returns
 * (failed when it throws). A stream reports when its Finish arrives (failed when the finish is
 * an error); a stream that throws or is abandoned before its Finish reports once in finally,
 * failed, with whatever usage was scripted.
 */
class ReportingProvider extends ScriptedProvider implements StructuredStreaming
{
    /** The usage each report carries (null: the provider returned none). */
    public ?Usage $usage;

    /** @param list<object> $events */
    public function __construct(array $events = [], ?\Throwable $throw = null, ?Usage $usage = null)
    {
        parent::__construct($events, $throw, 'reporting-model');
        $this->usage = $usage ?? new Usage(11, 22, 33, cacheReadTokens: 5, cacheWriteTokens: null, reasoningTokens: 0);
    }

    public function chat(array $messages, array $tools = [], array $options = []): Response
    {
        $failed = true;
        try {
            $response = parent::chat($messages, $tools, $options);
            $failed = false;
            return $response;
        } finally {
            $this->report('chat', $failed);
        }
    }

    public function structured(array $messages, string $schema, array $options = []): mixed
    {
        $failed = true;
        try {
            $result = parent::structured($messages, $schema, $options);
            $failed = false;
            return $result;
        } finally {
            $this->report('structured', $failed);
        }
    }

    public function streamEvents(array $messages, array $tools = [], array $options = []): iterable
    {
        $this->calls[] = ['method' => 'streamEvents', 'args' => [$messages, $tools, $options], 'limits' => $this->requestLimits()];
        return $this->reported('stream', $this->play());
    }

    public function structuredEvents(array $messages, string $schema, array $options = []): iterable
    {
        $this->calls[] = ['method' => 'structuredEvents', 'args' => [$messages, $schema, $options], 'limits' => $this->requestLimits()];
        return $this->reported('structured_stream', $this->play());
    }

    private function reported(string $operation, \Generator $events): \Generator
    {
        $reported = false;
        try {
            foreach ($events as $event) {
                if ($event instanceof Finish) {
                    $reported = true;
                    $this->report($operation, $event->reason === ProviderFinishReason::Error);
                }
                yield $event;
            }
        } finally {
            if (! $reported) {
                $this->report($operation, true);
            }
        }
    }

    private function report(string $operation, bool $failed): void
    {
        $this->reportUsage(new UsageReport(
            operation: $operation,
            provider: 'ReportingProvider',
            requestedModel: $this->getModel(),
            model: $failed ? $this->getModel() : 'reporting-model-2026-01-01',
            usage: $this->usage,
            requestId: 'req_1',
            responseId: $failed ? null : 'resp_1',
            finishReason: $failed ? ProviderFinishReason::Error : ProviderFinishReason::Stop,
            durationMs: 12,
            failed: $failed,
        ));
    }
}
