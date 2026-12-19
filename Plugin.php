<?php

namespace Kanboard\Plugin\AiConnector;

use Kanboard\Core\Plugin\Base;
use Kanboard\Core\Security\Role;
use Kanboard\Plugin\AiConnector\Model\McpAdmin;

/**
 * AiConnector — universal multi-provider AI backend for the Kanboard suite.
 *
 * Owns php-agents (bundled in vendor/) and all provider configuration; exposes
 * the ProviderRegistry PHP API that other plugins consume. See
 * docs/superpowers/specs/2026-07-10-aiconnector-design.md.
 *
 * php-agents load-order rule (HARD): this initialize() require_once's the
 * plugin-local vendor/autoload.php. No CarmeloSantana\PHPAgents\* class is ever
 * referenced here at init time — only at request-handling time in the
 * controller/model, because Kanboard gives no cross-plugin init-order guarantee.
 */
class Plugin extends Base
{
    public function initialize(): void
    {
        // Load the plugin-local vendor autoload (php-agents + deps).
        $autoload = __DIR__ . '/vendor/autoload.php';
        if (file_exists($autoload)) {
            require_once $autoload;
        } else {
            error_log('[AiConnector] vendor/autoload.php not found — run composer install inside the plugin directory.');
        }

        // ── Settings sidebar link ─────────────────────────────────────────────
        $this->hook->on('template:config:sidebar', [
            'template' => 'AiConnector:config/sidebar',
        ]);

        // ── External JS (CSP-safe: provider-to-model auto-fill) ─
        $this->hook->on('template:layout:js', [
            'template' => 'plugins/AiConnector/Assets/js/ai-connector.js',
        ]);

        $this->hook->on('kit:modules', static fn (string $controller, ?string $plugin): array =>
            $plugin === 'AiConnector' && in_array($controller, ['AiConnectorSettingsController', 'AiConnectorProjectController'], true)
                ? ['settings'] : []
        );

        // ── Settings routes ───────────────────────────────────────────────────
        $settingsRoutes = [
            'settings' => 'show',
            'save' => 'save',
            'confirm-remove' => 'confirmRemove',
            'delete' => 'delete',
            'default' => 'setDefault',
            'test' => 'testConnection',
            'test-profile' => 'testProfile',
            'security' => 'retiredSettingsAction',
            'limits' => 'retiredSettingsAction',
            'routing' => 'retiredSettingsAction',
        ];
        foreach ($settingsRoutes as $path => $action) {
            $this->route->addRoute('ai-connector/' . $path, 'AiConnectorSettingsController', $action, 'AiConnector');
        }
        $this->route->addRoute('ai-connector/save-settings', 'AiConnectorSettingsController', 'saveSettings', 'AiConnector');
        // Core reports an unknown query-string action as an internal error.
        // Route those legacy URLs through the same 404 as their pretty URLs.
        if (in_array($this->request->getStringParam('plugin'), ['AiConnector', 'aiConnector'], true)
            && in_array($this->request->getStringParam('controller'), ['AiConnectorSettingsController', 'aiConnectorSettingsController'], true)
            && in_array($this->request->getStringParam('action'), ['saveSecurity', 'saveLimits', 'saveRouting'], true)) {
            $this->request->setParams(['action' => 'retiredSettingsAction']);
        }
        $this->route->addRoute('ai-connector/project/:project_id', 'AiConnectorProjectController', 'show', 'AiConnector');
        $this->route->addRoute('ai-connector/project/:project_id/save', 'AiConnectorProjectController', 'saveProject', 'AiConnector');
        // Its own rule: the old shared name SettingsController took core's admin rule; this one would fall to the app-user default (#7337).
        $this->applicationAccessMap->add('AiConnectorSettingsController', '*', Role::APP_ADMIN);
        $this->projectAccessMap->add('AiConnectorProjectController', ['show', 'saveProject'], Role::PROJECT_MANAGER);

        // ── Project "AI" page (project managers) ──────────────────────────────
        $this->hook->on('template:project:sidebar', ['template' => 'AiConnector:project/sidebar']);
    }

    /** Local handlers for mcp-tools.json, read by McpServer. */
    public function getMcpHandlers(): array
    {
        $admin = new McpAdmin($this->container);
        return [
            'listProfiles' => $admin->listProfiles(...),
            'showRouting' => $admin->showRouting(...),
            'listModels' => $admin->listModels(...),
            'testProfile' => $admin->testProfile(...),
            'createProfile' => $admin->createProfile(...),
            'updateProfile' => $admin->updateProfile(...),
            'setDefaultProfile' => $admin->setDefaultProfile(...),
            'assignModel' => $admin->assignModel(...),
        ];
    }

    public function getPluginName(): string
    {
        return 'AiConnector';
    }

    public function getPluginDescription(): string
    {
        return t('Universal multi-provider AI backend (php-agents) with provider profiles, model context-window discovery, and a shared PHP API.');
    }

    public function getPluginAuthor(): string
    {
        return 'Carmelo Santana';
    }

    public function getPluginVersion(): string
    {
        return '1.11.0';
    }

    public function getPluginHomepage(): string
    {
        return 'https://github.com/carmelosantana/kanboard-ai-connector';
    }

    public function getCompatibleVersion(): string
    {
        return '>=1.2.47';
    }
}
