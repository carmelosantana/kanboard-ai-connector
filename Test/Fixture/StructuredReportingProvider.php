<?php

namespace Kanboard\Plugin\AiConnector\Test\Fixture;

use CarmeloSantana\PHPAgents\Contract\StructuredStreaming;

/** A ReportingProvider that also streams structured output, reported as structured_stream. */
final class StructuredReportingProvider extends ReportingProvider implements StructuredStreaming
{
    public function structuredEvents(array $messages, string $schema, array $options = []): iterable
    {
        $this->calls[] = ['method' => 'structuredEvents', 'args' => [$messages, $schema, $options], 'limits' => $this->requestLimits()];
        return $this->reported('structured_stream', $this->play());
    }
}
