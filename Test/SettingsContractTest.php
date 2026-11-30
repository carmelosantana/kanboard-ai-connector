<?php

namespace Kanboard\Plugin\AiConnector\Test;

require_once 'tests/units/Base.php';

use Dom\HTMLDocument;
use Kanboard\Core\Http\Request;
use Kanboard\Core\Http\Response;
use Kanboard\Core\Plugin\Hook;
use Kanboard\Plugin\AiConnector\Controller\AiConnectorSettingsController;
use Kanboard\Plugin\AiConnector\Model\AiQuota;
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

        $this->assertCount(1, $page->querySelectorAll('form[data-settings-form]'));
        $form = $page->querySelector('form[data-settings-form]');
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
        $this->assertNotNull($editor->querySelector('[data-slot="secret"][data-state="stored"] input[type="password"][name="api_key"][value=""]'));
        $this->assertNotNull($editor->querySelector('[data-slot="secret"] input[name="api_key_remove"]'));
        $this->assertStringNotContainsString('test-stored-key-must-never-render', $this->html);
        $this->assertNotNull($form->querySelector('[data-slot="list-editor"] textarea[name="allowed_hosts"]'));
        $this->assertCount(3, $form->querySelectorAll('[data-part="with-unit"] input[type="number"]'));
        foreach ($page->querySelectorAll('[data-slot="setting"]') as $setting) {
            $desc = $setting->querySelector('.form-help[data-part="desc"]');
            $this->assertNotNull($desc);
            $this->assertNotSame('', trim($desc->textContent));
        }
    }

    public function testOnlyAiConnectorSettingsRequestTheHarborModule(): void
    {
        foreach ([
            ['AiConnectorSettingsController', 'AiConnector', ['settings']],
            ['AiConnectorProjectController', 'AiConnector', []],
            ['AiConnectorSettingsController', 'Other', []],
            ['AiConnectorSettingsController', null, []],
        ] as [$controller, $plugin, $expected]) {
            $modules = [];
            $this->container['hook']->merge('kit:modules', $modules, [$controller, $plugin]);
            $this->assertSame($expected, $modules);
        }
    }

    public function testRejectedSettingsPointToTheFieldError(): void
    {
        $request = $this->createMock(Request::class);
        $request->method('isPost')->willReturn(true);
        $request->method('getRawValue')->with('csrf_token')->willReturn($this->container['token']->getCSRFToken());
        $request->method('getValues')->willReturn(['allowed_hosts' => 'https://api.openai.com']);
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
    }
}
