<?php

require_once 'tests/units/Base.php';

use Kanboard\Plugin\AiConnector\Plugin;
use KanboardTests\units\Base;

/**
 * mcp-tools.json follows the suite's description rules, so every client shows the tools whole.
 * Catches: a renamed handler, a stale version, an over-long text, or a secret or address argument.
 */
class McpManifestTest extends Base
{
    private static function manifest(): array
    {
        return json_decode((string) file_get_contents(dirname(__DIR__) . '/mcp-tools.json'), true, flags: JSON_THROW_ON_ERROR);
    }

    public function testVersionAndHandlersMatchThePlugin(): void
    {
        $plugin = new Plugin($this->container);
        $manifest = self::manifest();
        $json = json_decode(file_get_contents(dirname(__DIR__) . '/plugin.json'), true);
        $this->assertSame('AiConnector', $manifest['plugin']);
        $this->assertSame($json['version'], $manifest['version']);
        $this->assertSame($plugin->getPluginVersion(), $manifest['version']);

        $declared = [];
        foreach ($manifest['tools'] as $tool) {
            array_push($declared, ...array_column($tool['actions'], 'handler'));
        }
        $handlers = $plugin->getMcpHandlers();
        $this->assertEqualsCanonicalizing($declared, array_keys($handlers));
        $this->assertContainsOnlyInstancesOf(\Closure::class, $handlers);
    }

    public function testDescriptionsStayInsideTheRules(): void
    {
        foreach (self::manifest()['tools'] as $tool) {
            $name = $tool['name'];
            $this->assertMatchesRegularExpression('/^aiconnector_[a-z_]+$/', $name);
            $this->assertLessThanOrEqual(32, strlen($name), $name);
            $this->assertNotEmpty($tool['title']);
            $this->assertLessThanOrEqual(64, strlen($tool['title']), $name);
            $this->assertStringNotContainsString('_', $tool['title']);

            $length = strlen($tool['description']);
            $this->assertGreaterThanOrEqual(200, $length, $name);
            $this->assertLessThanOrEqual(600, $length, $name);
            $sentences = preg_split('/(?<=\.)\s+/', $tool['description']);
            $this->assertGreaterThanOrEqual(2, count($sentences), $name);
            $this->assertLessThanOrEqual(5, count($sentences), $name);
            $this->assertLessThan(250, strlen($sentences[0]), $name);
            $this->assertStringContainsString('App admins only', $tool['description']);
            $this->assertLessThanOrEqual(8, count($tool['actions']), $name);
            $this->assertSame(['admin'], $tool['profiles'], $name);

            $usage = [];
            foreach ($tool['actions'] as $action) {
                foreach (['required', 'optional'] as $kind) {
                    foreach ($action['params'][$kind] as $argument) {
                        $usage[$argument][] = $action['name'] . " ($kind)";
                    }
                }
            }
            $this->assertEqualsCanonicalizing(array_keys($usage), array_keys($tool['argumentSchemas']), $name);
            // The schema as McpServer publishes it, with the text it adds (FoldSpec::inputSchema()).
            $published = ['action' => ['type' => 'string', 'enum' => array_column($tool['actions'], 'name'), 'description' => 'Action to run']];
            foreach ($tool['argumentSchemas'] as $argument => $schema) {
                $this->assertLessThanOrEqual(160, strlen($schema['description'] ?? ''), "$name.$argument");
                $this->assertDoesNotMatchRegularExpression('/key|token|secret|password|url|host|address/i', $argument);
                if ($schema['type'] === 'string') {
                    $this->assertTrue(isset($schema['enum']) || isset($schema['maxLength']), "$name.$argument is bounded");
                }
                $schema['description'] = trim(($schema['description'] ?? '') . ' Used by ' . implode(', ', $usage[$argument]) . '.');
                $published[$argument] = $schema;
            }
            $this->assertLessThan(5000, strlen(json_encode(['type' => 'object', 'properties' => $published, 'required' => ['action']])), $name);
        }
    }

    /** Catches: opening the paid check or a write to read-only tokens. */
    public function testOnlyTheProfileReadIsOpenToReadOnlyTokens(): void
    {
        $open = array_filter(self::manifest()['tools'], fn (array $t) => ($t['readTokens'] ?? false) || $t['annotations']['readOnlyHint']);
        $this->assertSame(['aiconnector_profiles'], array_column($open, 'name'));
    }
}
