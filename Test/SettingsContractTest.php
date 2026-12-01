<?php

namespace Kanboard\Plugin\AiConnector\Test;

require_once 'tests/units/Base.php';

use Dom\HTMLDocument;
use Kanboard\Core\Http\Request;
use Kanboard\Core\Http\Response;
use Kanboard\Core\Plugin\Hook;
use Kanboard\Core\Security\Role;
use Kanboard\Middleware\ProjectAuthorizationMiddleware;
use Kanboard\Plugin\AiConnector\Controller\AiConnectorProjectController;
use Kanboard\Plugin\AiConnector\Controller\AiConnectorSettingsController;
use Kanboard\Plugin\AiConnector\Model\AiQuota;
use Kanboard\Plugin\AiConnector\Model\ModelRouting;
use Kanboard\Plugin\AiConnector\Model\ProviderRegistry;
use Kanboard\Plugin\AiConnector\Plugin;
use KanboardTests\units\Base;

final class SettingsContractTest extends Base
{
    private string $html;

    protected function setUp(): void
    {
        parent::setUp();
        $_SESSION['user'] = $this->container['userModel']->getById(1);
        $this->container['hook'] = new Hook();
        (new Plugin($this->container))->initialize();
        $this->container['hook']->on(ProviderRegistry::FEATURES_HOOK, static fn () => [
            ['id' => 'example.one', 'label' => 'Example feature', 'plugin' => 'Example'],
        ]);
        $this->container['configModel']->save([
            ProviderRegistry::PROFILES_KEY => json_encode([
                ['id' => 'p1', 'label' => 'Example profile', 'provider' => 'anthropic', 'model' => 'example-model', 'base_url' => ''],
                ['id' => 'p2', 'label' => 'Another profile', 'provider' => 'ollama', 'model' => 'example-model', 'base_url' => '', 'available' => true],
            ]),
            ProviderRegistry::DEFAULT_KEY => 'p1',
            ProviderRegistry::KEY_PREFIX . 'p1' => 'test-stored-key-must-never-render',
        ]);
        $this->container['memoryCache']->flush();
        $this->container['request']->setParams(['edit' => 'p1']);
        $response = $this->createMock(Response::class);
        $response->method('html')->willReturnCallback(function (string $html): void {
            $this->html = $html;
        });
        $this->container['response'] = $response;
    }

    private function document(): HTMLDocument
    {
        (new AiConnectorSettingsController($this->container))->show();
        return HTMLDocument::createFromString($this->html, LIBXML_NOERROR);
    }

    public function testLabelsPointToUniqueFormControls(): void
    {
        $doc = $this->document();
        $content = $doc->querySelector('#config-section .sidebar-content');
        $this->assertNotNull($content);
        $labels = $content->querySelectorAll('label[for]');
        $this->assertGreaterThan(5, $labels->length);
        $ids = [];
        foreach ($content->querySelectorAll('[id]') as $element) {
            $id = $element->getAttribute('id');
            $this->assertArrayNotHasKey($id, $ids, 'Duplicate id ' . $id);
            $ids[$id] = $element;
        }
        foreach ($labels as $label) {
            $id = $label->getAttribute('for');
            $this->assertArrayHasKey($id, $ids, 'Missing control for ' . $id);
            $this->assertContains($ids[$id]->localName, ['input', 'select', 'textarea']);
        }
    }

    public function testSettingsFollowTheHarborContractWithCoreAlone(): void
    {
        $doc = $this->document();
        $content = $doc->querySelector('#config-section .sidebar-content');
        $this->assertNotNull($content);
        $this->assertCount(1, $content->querySelectorAll('[data-slot="settings-page"]'));
        $page = $content->querySelector('[data-slot="settings-page"]');
        $this->assertSame('split', $page->getAttribute('data-layout'));
        $this->assertCount(0, $content->querySelectorAll('[style], .btn-grey'));

        $this->assertCount(1, $page->querySelectorAll('form[action*="action=saveSettings"]'));
        $form = $page->querySelector('form[data-settings-form][action*="action=saveSettings"]');
        $this->assertSame('post', $form->getAttribute('method'));
        $this->assertStringContainsString('action=saveSettings', $form->getAttribute('action'));
        $this->assertNotNull($form->querySelector('input[name="csrf_token"]'));
        $this->assertCount(1, $page->querySelectorAll('[data-slot="save-bar"]'));
        $bar = $form->querySelector('.form-actions[data-slot="save-bar"]');
        $this->assertNotNull($bar);
        $this->assertSame('Save', trim($bar->querySelector('button[type="submit"]')->textContent));
        $this->assertSame('All changes saved', trim($bar->querySelector('[data-part="state"]')->textContent));
        $this->assertNotNull($bar->querySelector('button[data-action="discard"]'));

        $headings = [];
        foreach ($form->querySelectorAll('section[data-slot="settings-section"] h3') as $heading) {
            $headings[] = trim($heading->textContent);
        }
        $this->assertSame(['Network security', 'Model routing', 'AI limits'], $headings);
        $profiles = $page->querySelector('section[data-slot="settings-section"][data-own-actions]');
        $this->assertNotNull($profiles);
        $this->assertFalse($form->contains($profiles));
        $this->assertSame('Provider profiles', trim($profiles->querySelector('h3')->textContent));
        $records = $profiles->querySelector('[data-slot="record-list"]');
        $this->assertNotNull($records);
        $this->assertCount(2, $records->querySelectorAll('[data-part="record"]'));
        foreach ($records->querySelectorAll('[data-part="record"] [data-slot="test-action"]') as $action) {
            $this->assertStringContainsString('action=testConnection', $action->querySelector('button[data-test-url]')->getAttribute('data-test-url'));
            $this->assertNotNull($action->querySelector('output[role="status"]'));
            $this->assertNotNull($action->closest('form')->querySelector('[name="csrf_token"]'));
        }
        $this->assertCount(2, $records->querySelectorAll('[data-part="record"] [data-slot="test-action"]'));
        $editor = $records->querySelector('[data-part="editor"]');
        $this->assertNotNull($editor);
        $this->assertSame('Save profile', trim($editor->querySelector('form[action*="action=save"] button[type="submit"]')->textContent));
        $this->assertNotNull($editor->querySelector('a[href*="action=show"]'));
        $this->assertNotNull($editor->querySelector('[data-slot="test-action"] button[data-test-url]'));
        $this->assertCount(2, $page->querySelectorAll('[data-tone="danger"] a.js-modal-confirm[href*="action=confirmRemove"]'));

        foreach ([
            'label' => 'md',
            'provider' => 'md',
            'model' => 'md',
            'base_url' => 'lg',
            'api_key' => 'lg',
            'allowed_hosts' => 'full',
            AiQuota::REQUESTS_PER_HOUR => 'xs',
            AiQuota::MAX_INPUT_CHARS => 'sm',
            AiQuota::MAX_CONCURRENT => 'xs',
        ] as $name => $width) {
            $field = $page->querySelector('[name="' . $name . '"]');
            $this->assertNotNull($field, $name);
            $this->assertSame($width, $field->closest('[data-slot="setting"]')->getAttribute('data-width'), $name);
            $this->assertNotNull($field->closest('[data-part="control"]'), $name);
        }
        $this->assertStringNotContainsString('test-stored-key-must-never-render', $this->html);
        $this->assertNotNull($form->querySelector('[data-slot="list-editor"] textarea[name="allowed_hosts"]'));
        $this->assertCount(3, $form->querySelectorAll('[data-part="with-unit"] input[type="number"]'));
        foreach ($page->querySelectorAll('[data-slot="setting"]') as $setting) {
            $desc = $setting->querySelector('.form-help[data-part="desc"]');
            $this->assertNotNull($desc);
            $this->assertNotSame('', trim($desc->textContent));
        }
    }

    public function testSecretSupportsHarborAndNativeControls(): void
    {
        $doc = $this->document();
        $form = $doc->querySelector('[data-part="editor"] form[data-settings-form]');
        $this->assertNotNull($form, 'Harbor only binds secrets inside forms marked data-settings-form');
        $secret = $form->querySelector('[data-slot="secret"][data-state="stored"]');
        $this->assertNotNull($secret);
        foreach (['replace', 'remove'] as $action) {
            $this->assertNotNull($secret->querySelector('[data-part="current"] button[type="button"][data-action="' . $action . '"]'));
        }
        $entry = $secret->querySelector('[data-part="entry"][data-collapsed]');
        $this->assertNotNull($entry);
        $this->assertNotNull($entry->querySelector('input[type="password"][name="api_key"][value=""]'));
        $this->assertNotNull($entry->querySelector('button[type="button"][data-action="reveal"][aria-controls="ai-api-key"]'));
        $this->assertTrue($entry->parentElement->isSameNode($secret), 'Harbor CSS requires the entry to be a direct child of the secret slot');
        $this->assertNull($entry->closest('[hidden], details:not([open])'));

        // With no Harbor script, checking the native control submits 1 after the hidden default.
        $flags = $secret->querySelectorAll('input[name="api_key_remove"]');
        $this->assertCount(2, $flags);
        $this->assertSame('hidden', $flags[0]->getAttribute('type'));
        $this->assertSame('0', $flags[0]->getAttribute('value'));
        $this->assertSame('checkbox', $flags[1]->getAttribute('type'));
        $this->assertSame('1', $flags[1]->getAttribute('value'));
        $this->assertNull($flags[1]->closest('[hidden], noscript'));
        $this->assertNotNull($flags[1]->closest('details')->querySelector('summary'));
    }

    public function testProjectAiPageRendersTheScopedSettingsContract(): void
    {
        $projectId = (int) $this->container['projectModel']->create(['name' => 'Routed project']);
        $managerId = $this->container['userModel']->create(['username' => 'manager', 'role' => Role::APP_USER]);
        $this->assertTrue($this->container['projectUserRoleModel']->addUser($projectId, $managerId, Role::PROJECT_MANAGER));
        $_SESSION['user'] = $this->container['userModel']->getById($managerId);
        $this->container['configModel']->save([
            ModelRouting::CONFIG_KEY => json_encode(['features' => ['example.one' => 'p1'], 'locked' => ['example.one']]),
        ]);
        $this->container['memoryCache']->flush();
        $routing = new ModelRouting($this->container);
        $this->assertSame([], $routing->saveProject($projectId, 'p2', true, ['p1', 'p2']));

        $this->container['request']->setParams([
            'controller' => 'AiConnectorProjectController', 'action' => 'show',
            'plugin' => 'AiConnector', 'project_id' => $projectId,
        ]);
        $this->container['router']->dispatch();
        (new ProjectAuthorizationMiddleware($this->container))->execute();
        (new AiConnectorProjectController($this->container))->show();

        $this->assertSettingsContract($this->html, 'split', '.sidebar-content', 'project');
        $doc = HTMLDocument::createFromString($this->html, LIBXML_NOERROR);
        $form = $doc->querySelector('.sidebar-content form[data-settings-form]');
        $this->assertSame('post', $form->getAttribute('method'));
        $this->assertStringContainsString('action=saveProject', $form->getAttribute('action'));
        $this->assertNotNull($form->querySelector('input[name="csrf_token"]'));
        $this->assertSame('All changes saved', trim($form->querySelector('[data-slot="save-bar"] [data-part="state"]')->textContent));
        $this->assertSame('Discard', trim($form->querySelector('button[type="reset"][data-action="discard"]')->textContent));
        $sections = $form->querySelectorAll('section[data-slot="settings-section"]');
        $this->assertCount(1, $sections);
        $section = $sections->item(0);
        $this->assertSame('AI', trim($section->querySelector('h3')->textContent));
        $this->assertCount(3, $section->querySelectorAll('[data-slot="setting"]'));

        $profile = $section->querySelector('[data-slot="setting"][data-width="md"] [data-part="control"] select[name="ai_profile"]');
        $this->assertNotNull($profile);
        $this->assertCount(3, $profile->querySelectorAll('option'));
        $this->assertNotNull($profile->querySelector('option[value="p1"]'));
        $this->assertNotNull($profile->querySelector('option[value="p2"][selected]'));
        $switch = $section->querySelector('[data-slot="setting"][data-kind="toggle"] [data-part="control"] input[name="members_switch"][type="checkbox"][data-slot="switch"][checked]');
        $this->assertNotNull($switch);
        foreach ([$profile, $switch] as $field) {
            $row = $field->closest('[data-slot="setting"]');
            $this->assertNotNull($row->querySelector('label[for="' . $field->getAttribute('id') . '"]'));
            $desc = $row->querySelector('[data-part="desc"]');
            $this->assertSame($desc->getAttribute('id'), $field->getAttribute('aria-describedby'));
            $error = $row->querySelector('[data-part="error"][hidden]');
            $this->assertNotNull($error);
            $this->assertSame('', trim($error->textContent));
        }
        $readonly = $section->querySelector('[data-slot="setting"][data-kind="readonly"]');
        $this->assertNotNull($readonly);
        $this->assertSame('Locked by an admin', trim($readonly->querySelector('[data-part="label"]')->textContent));
        $this->assertSame('Example feature', trim($readonly->querySelector('[data-part="control"] ul li')->textContent));
    }

    private function assertSettingsContract(string $html, string $layout, string $contentSelector, ?string $scope = null): void
    {
        $document = \Dom\HTMLDocument::createFromString($html, LIBXML_NOERROR);
        $content = $document->querySelector($contentSelector);
        $this->assertNotNull($content);
        $pages = $content->querySelectorAll('[data-slot="settings-page"]');
        $this->assertCount(1, $pages);
        $page = $pages->item(0);
        $this->assertContains($layout, ['split', 'indexed']);
        $this->assertSame($layout, $page->getAttribute('data-layout'));
        if ($scope === null) {
            $this->assertFalse($page->hasAttribute('data-scope'));
        } else {
            $this->assertSame($scope, $page->getAttribute('data-scope'));
        }

        $forms = $content->querySelectorAll('form[data-settings-form]');
        $this->assertCount(1, $forms);
        $form = $forms->item(0);
        $this->assertTrue($page->contains($form));
        $bars = $content->querySelectorAll('[data-slot="save-bar"]');
        $this->assertCount(1, $bars);
        $bar = $bars->item(0);
        $this->assertTrue($form->contains($bar));
        $this->assertTrue($bar->classList->contains('form-actions'));
        $submit = $bar->querySelector('button[type="submit"]');
        $this->assertNotNull($submit);
        $this->assertSame('Save', trim($submit->textContent));

        $settings = $page->querySelectorAll('[data-slot="setting"]');
        $this->assertGreaterThan(0, $settings->length);
        foreach ($settings as $setting) {
            $description = $setting->querySelector('[data-part="desc"].form-help');
            $this->assertNotNull($description);
            $this->assertNotSame('', trim($description->textContent));
            $width = $setting->getAttribute('data-width');
            $widthOptional = in_array($setting->getAttribute('data-kind'), ['toggle', 'action', 'readonly'], true);
            if (!$widthOptional || $setting->hasAttribute('data-width')) {
                $this->assertContains($width, ['xs', 'sm', 'md', 'lg', 'full']);
            }
        }

        foreach ($content->querySelectorAll('label[for]') as $label) {
            $id = $label->getAttribute('for');
            $this->assertNotNull($document->getElementById($id), 'Missing control for label targeting ' . $id);
        }
        $this->assertCount(0, $content->querySelectorAll('[style]'));
    }

    public function testConflictingKeyChangesRenderAFieldErrorWithAnEmptyKey(): void
    {
        $request = $this->createMock(Request::class);
        $request->method('getRawValue')->with('csrf_token')->willReturn($this->container['token']->getCSRFToken());
        $request->method('getValues')->willReturn([
            'profile_id' => 'p1', 'provider' => 'anthropic', 'api_key_remove' => '1',
            'api_key' => 'replacement-key-must-never-render',
        ]);
        $request->method('getStringParam')->with('edit', '')->willReturn('p1');
        unset($this->container['request']);
        $this->container['request'] = $request;
        $this->container['response']->expects($this->once())->method('redirect')
            ->with($this->stringContains('edit=p1'));
        (new AiConnectorSettingsController($this->container))->save();

        $doc = $this->document();
        $key = $doc->getElementById('ai-api-key');
        $this->assertSame('true', $key->getAttribute('aria-invalid'));
        $this->assertSame('', $key->getAttribute('value'));
        $this->assertContains('ai-api-key-error', explode(' ', $key->getAttribute('aria-describedby')));
        $error = $doc->getElementById('ai-api-key-error');
        $this->assertFalse($error->hasAttribute('hidden'));
        $this->assertSame('Choose either a new key or Remove, not both', trim($error->textContent));
        $this->assertStringNotContainsString('replacement-key-must-never-render', $this->html);
    }

    public function testOnlyAiConnectorSettingsRequestTheHarborModule(): void
    {
        foreach ([
            ['AiConnectorSettingsController', 'show', 'AiConnector', ['settings']],
            ['AiConnectorProjectController', 'show', 'AiConnector', ['settings']],
            ['AiConnectorProjectController', 'saveProject', 'AiConnector', ['settings']],
            ['OtherController', 'show', 'AiConnector', []],
            ['AiConnectorProjectController', 'show', 'Other', []],
            ['AiConnectorSettingsController', 'show', 'Other', []],
            ['ProjectViewController', 'show', '', []],
        ] as [$controller, $action, $plugin, $expected]) {
            $this->container['request']->setParams(compact('controller', 'action', 'plugin'));
            $router = $this->container['router'];
            $router->dispatch();
            $modules = [];
            $this->container['hook']->merge('kit:modules', $modules, [$router->getController(), $router->getPlugin() ?: null]);
            $this->assertSame($expected, $modules);
        }
    }

    public function testRejectedSettingsShowTheFieldErrorAndKeepPendingEdits(): void
    {
        $request = $this->createMock(Request::class);
        $request->method('isPost')->willReturn(true);
        $request->method('getRawValue')->with('csrf_token')->willReturn($this->container['token']->getCSRFToken());
        $hosts = "https://api.openai.com\nother.example.com";
        $request->method('getValues')->willReturn([
            'allowed_hosts' => $hosts,
            'allow_private' => '1',
            'nat64_prefixes' => '64:ff9b:1:a::/64',
            'plugins' => ['Example' => 'p2'],
            'features' => ['example.one' => 'p1'],
            'locked' => ['example.one'],
            'available' => ['p1' => '1'],
            AiQuota::REQUESTS_PER_HOUR => '7',
            AiQuota::MAX_INPUT_CHARS => '100',
            AiQuota::MAX_CONCURRENT => '2',
            'api_key' => 'unrelated-posted-key-must-never-render',
        ]);
        $request->method('getStringParam')->willReturn('');
        unset($this->container['request']);
        $this->container['request'] = $request;
        (new AiConnectorSettingsController($this->container))->saveSettings();

        $doc = $this->document();
        $field = $doc->getElementById('form-allowed_hosts');
        $this->assertNotNull($field);
        $this->assertSame('true', $field->getAttribute('aria-invalid'));
        $error = $field->closest('[data-slot="setting"]')->querySelector('[data-part="error"]');
        $this->assertNotNull($error);
        $this->assertFalse($error->hasAttribute('hidden'));
        $this->assertStringContainsString('https://api.openai.com', $error->textContent);
        $this->assertContains($error->getAttribute('id'), explode(' ', $field->getAttribute('aria-describedby')));
        $this->assertSame('1 field needs fixing', trim($doc->querySelector('[data-slot="save-bar"] [data-part="state"]')->textContent));
        $this->assertNotNull($doc->querySelector('[data-slot="save-bar"] a[data-action="discard"][href*="action=show"]'));
        $this->assertSame($hosts, $field->textContent);
        $this->assertSame('64:ff9b:1:a::/64', $doc->querySelector('[name="nat64_prefixes"]')->textContent);
        $this->assertNotNull($doc->querySelector('[name="allow_private"][checked]'));
        $this->assertNotNull($doc->querySelector('[name="plugins[Example]"] option[value="p2"][selected]'));
        $this->assertNotNull($doc->querySelector('[name="features[example.one]"] option[value="p1"][selected]'));
        $this->assertNotNull($doc->querySelector('[name="locked[]"][value="example.one"][checked]'));
        $this->assertNotNull($doc->querySelector('[name="available[p1]"][checked]'));
        $this->assertNull($doc->querySelector('[name="available[p2]"][checked]'));
        foreach ([AiQuota::REQUESTS_PER_HOUR => '7', AiQuota::MAX_INPUT_CHARS => '100', AiQuota::MAX_CONCURRENT => '2'] as $limit => $value) {
            $this->assertSame($value, $doc->querySelector('[name="' . $limit . '"]')->getAttribute('value'));
        }
        $this->assertStringNotContainsString('unrelated-posted-key-must-never-render', $this->html);
        $this->assertSame('', $this->container['configModel']->get(AiQuota::REQUESTS_PER_HOUR, ''));
    }
}
