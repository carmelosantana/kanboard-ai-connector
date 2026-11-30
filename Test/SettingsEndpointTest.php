<?php

require_once 'tests/units/Base.php';

defined('AICONNECTOR_TESTING') || define('AICONNECTOR_TESTING', true);

use Kanboard\Plugin\AiConnector\Controller\AiConnectorSettingsController;
use Kanboard\Core\Http\Request;
use Kanboard\Core\Plugin\Hook;
use Kanboard\Plugin\AiConnector\Model\AiQuota;
use Kanboard\Plugin\AiConnector\Model\ModelRouting;
use Kanboard\Plugin\AiConnector\Model\ProviderRegistry;
use Kanboard\Plugin\AiConnector\Plugin;
use Kanboard\Plugin\AiConnector\Model\UrlGuard;
use KanboardTests\units\Base;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * A stored key stays with the endpoint it was entered for; base URLs are
 * validated; Test Connection returns a generic error. No network.
 */
class SettingsEndpointTest extends Base
{
    private array $json = [];
    private array $flashes = [];

    protected function setUp(): void
    {
        parent::setUp();
        $driver = ['sqlite' => 'Sqlite', 'mysql' => 'Mysql', 'postgres' => 'Postgres'][DB_DRIVER];
        require_once __DIR__."/../Schema/$driver.php";
        \Kanboard\Plugin\AiConnector\Schema\version_1($this->container['db']->getConnection());
        \Kanboard\Plugin\AiConnector\Schema\version_2($this->container['db']->getConnection());
        UrlGuard::setResolverForTesting(fn (string $host): array => match ($host) {
            'api.openai.com', 'other.example.com' => ['93.184.216.34'],
            'localhost'    => ['127.0.0.1'],
            'evil.example' => ['169.254.169.254'],
            default        => [],
        });
    }

    protected function tearDown(): void
    {
        UrlGuard::setResolverForTesting(null);
        parent::tearDown();
    }

    private function seed(string $option, string $value): void
    {
        $db = $this->container['db'];
        if ($db->table('settings')->eq('option', $option)->count() > 0) {
            $db->table('settings')->eq('option', $option)->update(['value' => $value]);
        } else {
            $db->table('settings')->insert(['option' => $option, 'value' => $value]);
        }
        $this->container['memoryCache']->flush();
    }

    private function seedProfile(string $provider, string $baseUrl, string $key = 'stored-key'): void
    {
        $this->seed(ProviderRegistry::PROFILES_KEY, json_encode([
            ['id' => 'p1', 'label' => 'P', 'provider' => $provider, 'model' => 'm', 'base_url' => $baseUrl],
        ]));
        $this->seed(ProviderRegistry::DEFAULT_KEY, 'p1');
        $this->seed(ProviderRegistry::KEY_PREFIX . 'p1', $key);
    }

    private function stubAdmin(array $formValues, array $query = [], bool $post = true): void
    {
        $session = $this->getMockBuilder(\Kanboard\Core\User\UserSession::class)
            ->setConstructorArgs([$this->container])->onlyMethods(['isAdmin', 'getId'])->getMock();
        $session->method('isAdmin')->willReturn(true);
        $session->method('getId')->willReturn(1);
        $this->container['userSession'] = $session;

        $token = $this->getMockBuilder(\Kanboard\Core\Security\Token::class)
            ->setConstructorArgs([$this->container])->onlyMethods(['validateCSRFToken', 'validateReusableCSRFToken'])->getMock();
        $token->method('validateCSRFToken')->willReturn(true);
        $token->method('validateReusableCSRFToken')->willReturn(true);
        $this->container['token'] = $token;

        $request = $this->getMockBuilder(\Kanboard\Core\Http\Request::class)
            ->setConstructorArgs([$this->container])->onlyMethods(['isPost', 'getValues', 'getRawValue', 'getStringParam'])->getMock();
        $request->method('isPost')->willReturn($post);
        $request->method('getValues')->willReturn($formValues);
        $request->method('getRawValue')->willReturn('dummy-csrf');
        $request->method('getStringParam')->willReturnCallback(fn (string $p, $d = '') => $query[$p] ?? $d);
        $this->container['request'] = $request;

        $flash = $this->getMockBuilder(\Kanboard\Core\Session\FlashMessage::class)
            ->setConstructorArgs([$this->container])->onlyMethods(['success', 'failure'])->getMock();
        $flash->method('success')->willReturnCallback(function ($m) { $this->flashes['success'] = $m; });
        $flash->method('failure')->willReturnCallback(function ($m) { $this->flashes['failure'] = $m; });
        $this->container['flash'] = $flash;

        $response = $this->getMockBuilder(\Kanboard\Core\Http\Response::class)
            ->setConstructorArgs([$this->container])->onlyMethods(['redirect', 'json', 'html'])->getMock();
        $response->method('json')->willReturnCallback(function ($data) { $this->json = $data; });
        $this->container['response'] = $response;
    }

    private function save(array $values): void
    {
        $this->stubAdmin($values + ['profile_id' => 'p1', 'label' => 'P', 'model' => 'm', 'api_key' => '']);
        (new AiConnectorSettingsController($this->container))->save();
    }

    private function storedKey(): string
    {
        return (string) $this->container['configModel']->get(ProviderRegistry::KEY_PREFIX . 'p1', '');
    }

    private function storedBaseUrl(): string
    {
        return (string) (new ProviderRegistry($this->container))->findProfile('p1')['base_url'];
    }

    public function testEditingAProfileKeepsItsAvailableFlag(): void
    {
        $this->seed(ProviderRegistry::PROFILES_KEY, json_encode([
            ['id' => 'p1', 'label' => 'P', 'provider' => 'anthropic', 'model' => 'm', 'base_url' => '', 'available' => true],
        ]));
        $this->save(['provider' => 'anthropic', 'base_url' => '', 'label' => 'Renamed']);

        $profile = (new ProviderRegistry($this->container))->findProfile('p1');
        $this->assertSame('Renamed', $profile['label']);
        $this->assertTrue($profile['available']);
    }

    public function testAStoredKeyCanBeRemovedFromTheProfileEditor(): void
    {
        $this->seedProfile('openai', '');
        $this->save(['provider' => 'openai', 'base_url' => '', 'api_key_remove' => '1']);

        $this->assertSame('', $this->storedKey());
        $this->assertSame('p1', (new ProviderRegistry($this->container))->getDefaultProfileId());
    }

    public function testReplacingAndRemovingAKeyRefusesTheEntireProfileSave(): void
    {
        $this->seedProfile('anthropic', '');
        $this->save([
            'provider' => 'anthropic', 'label' => 'Changed profile', 'model' => 'another-model',
            'api_key_remove' => '1', 'api_key' => 'replacement-key-must-never-render',
        ]);

        $profile = (new ProviderRegistry($this->container))->findProfile('p1');
        $this->assertSame('P', $profile['label']);
        $this->assertSame('m', $profile['model']);
        $this->assertSame('stored-key', $this->storedKey());
        $this->assertArrayNotHasKey('success', $this->flashes);
        $this->assertArrayHasKey('failure', $this->flashes);
    }

    public function testChangingTheBaseUrlHostClearsTheStoredKey(): void
    {
        $this->seedProfile('openai', 'https://api.openai.com/v1');
        $this->save(['provider' => 'openai', 'base_url' => 'https://other.example.com/v1']);

        $this->assertSame('', $this->storedKey());
        $this->assertSame('https://other.example.com/v1', $this->storedBaseUrl());
        $this->assertStringContainsString('API key', $this->flashes['success']);
    }

    public function testChangingFromTheDefaultEndpointClearsTheStoredKey(): void
    {
        $this->seedProfile('openai', '');
        $this->save(['provider' => 'openai', 'base_url' => 'https://other.example.com/v1']);

        $this->assertSame('', $this->storedKey());
    }

    public function testChangingTheProviderClearsTheStoredKey(): void
    {
        $this->seedProfile('anthropic', '');
        $this->save(['provider' => 'openai', 'base_url' => '']);

        $this->assertSame('', $this->storedKey());
    }

    public function testChangingOnlyThePathKeepsTheStoredKey(): void
    {
        $this->seedProfile('openai', 'https://api.openai.com/v1');
        $this->save(['provider' => 'openai', 'base_url' => 'https://api.openai.com/v2']);

        $this->assertSame('stored-key', $this->storedKey());
    }

    public function testSpellingOutTheDefaultEndpointKeepsTheStoredKey(): void
    {
        $this->seedProfile('openai', '');
        $this->save(['provider' => 'openai', 'base_url' => 'https://API.openai.com/v1']);

        $this->assertSame('stored-key', $this->storedKey());
    }

    public function testANewKeySubmittedWithTheHostChangeIsStored(): void
    {
        $this->seedProfile('openai', 'https://api.openai.com/v1');
        $this->save(['provider' => 'openai', 'base_url' => 'https://other.example.com/v1', 'api_key' => 'new-key']);

        $this->assertSame('new-key', $this->storedKey());
    }

    public function testBaseUrlIgnoredByTheProviderKeepsTheStoredKey(): void
    {
        $this->seedProfile('anthropic', '');
        $this->save(['provider' => 'anthropic', 'base_url' => 'https://other.example.com']);

        $this->assertSame('stored-key', $this->storedKey());
    }

    /** @dataProvider invalidBaseUrls */
    #[DataProvider('invalidBaseUrls')]
    public function testInvalidBaseUrlIsRefused(string $url): void
    {
        $this->seedProfile('openai', 'https://api.openai.com/v1');
        $this->save(['provider' => 'openai', 'base_url' => $url]);

        $this->assertArrayHasKey('failure', $this->flashes);
        $this->assertSame('https://api.openai.com/v1', $this->storedBaseUrl());
        $this->assertSame('stored-key', $this->storedKey());
    }

    public static function invalidBaseUrls(): array
    {
        return [
            'ftp scheme'     => ['ftp://example.com/v1'],
            'javascript'     => ['javascript:alert(1)'],
            'no host'        => ['https://'],
            'relative'       => ['/v1'],
            'credentials'    => ['https://user:pass@example.com/v1'],
            'file'           => ['file:///etc/passwd'],
        ];
    }

    public function testLanBaseUrlNeedsTheOptIn(): void
    {
        $this->seedProfile('ollama', '', '');
        $this->save(['provider' => 'ollama', 'base_url' => 'http://192.168.1.20:11434/v1']);

        $this->assertArrayHasKey('failure', $this->flashes);
        $this->assertStringContainsString('private network', $this->flashes['failure']);
        $this->assertSame('', $this->storedBaseUrl());
    }

    public function testLanBaseUrlIsAcceptedWithTheOptIn(): void
    {
        $this->seed(UrlGuard::ALLOW_PRIVATE_KEY, '1');
        $this->seedProfile('ollama', '', '');
        $this->save(['provider' => 'ollama', 'base_url' => 'http://192.168.1.20:11434/v1']);

        $this->assertArrayNotHasKey('failure', $this->flashes);
        $this->assertSame('http://192.168.1.20:11434/v1', $this->storedBaseUrl());
    }

    public function testDefaultLocalOllamaNeedsTheOptIn(): void
    {
        $this->seedProfile('anthropic', '');
        $this->save(['provider' => 'ollama', 'base_url' => '']);

        $this->assertArrayHasKey('failure', $this->flashes);
        $this->assertSame('anthropic', (new ProviderRegistry($this->container))->findProfile('p1')['provider']);
    }

    public function testMetadataBaseUrlIsRefusedEvenWithTheOptIn(): void
    {
        $this->seed(UrlGuard::ALLOW_PRIVATE_KEY, '1');
        $this->seedProfile('openai', 'https://api.openai.com/v1');
        $this->save(['provider' => 'openai', 'base_url' => 'http://evil.example/latest']);

        $this->assertArrayHasKey('failure', $this->flashes);
        $this->assertSame('https://api.openai.com/v1', $this->storedBaseUrl());
        $this->assertSame('stored-key', $this->storedKey());
    }

    public function testHostOutsideTheAllowListIsRefused(): void
    {
        $this->seed(UrlGuard::ALLOWED_HOSTS_KEY, 'api.openai.com');
        $this->seedProfile('openai', 'https://api.openai.com/v1');
        $this->save(['provider' => 'openai', 'base_url' => 'https://other.example.com/v1']);

        $this->assertArrayHasKey('failure', $this->flashes);
        $this->assertStringContainsString('allow-list', $this->flashes['failure']);
        $this->assertSame('stored-key', $this->storedKey());
    }

    public function testBaseUrlIgnoredByTheProviderIsNotResolved(): void
    {
        $this->seedProfile('anthropic', '');
        $this->save(['provider' => 'anthropic', 'base_url' => 'http://evil.example/']);

        $this->assertArrayNotHasKey('failure', $this->flashes);
    }

    // ── network security settings ────────────────────────────────────────────────

    private function saveSecurity(array $values): void
    {
        $this->stubAdmin($values + array_map('strval', (new AiQuota($this->container))->values()));
        (new AiConnectorSettingsController($this->container))->saveSettings();
    }

    private function config(string $key): string
    {
        $this->container['memoryCache']->flush();
        return (string) $this->container['configModel']->get($key, '');
    }

    public function testSaveSecurityStoresTheNormalisedAllowListAndOptIn(): void
    {
        $this->saveSecurity(['allowed_hosts' => "API.openai.com\n*.example.com\n\n", 'allow_private' => '1']);

        $this->assertArrayNotHasKey('failure', $this->flashes);
        $this->assertSame("api.openai.com\n*.example.com", $this->config(UrlGuard::ALLOWED_HOSTS_KEY));
        $this->assertSame('1', $this->config(UrlGuard::ALLOW_PRIVATE_KEY));
    }

    public function testSaveSecurityUncheckedOptInIsStoredAsOff(): void
    {
        $this->seed(UrlGuard::ALLOW_PRIVATE_KEY, '1');
        $this->saveSecurity(['allowed_hosts' => '']);

        $this->assertSame('0', $this->config(UrlGuard::ALLOW_PRIVATE_KEY));
        $this->assertSame('', $this->config(UrlGuard::ALLOWED_HOSTS_KEY));
    }

    public function testSaveSecurityRefusesInvalidEntries(): void
    {
        $this->seed(UrlGuard::ALLOWED_HOSTS_KEY, 'api.openai.com');
        $this->saveSecurity(['allowed_hosts' => "https://api.openai.com/v1", 'allow_private' => '1']);

        $this->assertArrayHasKey('failure', $this->flashes);
        $this->assertSame('api.openai.com', $this->config(UrlGuard::ALLOWED_HOSTS_KEY));
        $this->assertSame('', $this->config(UrlGuard::ALLOW_PRIVATE_KEY));
    }

    public function testSaveSecurityStoresTheNat64Prefixes(): void
    {
        $this->saveSecurity(['allowed_hosts' => '', 'nat64_prefixes' => "2001:DB8:100::/40\n64:ff9b:1:a::/64\n"]);

        $this->assertArrayNotHasKey('failure', $this->flashes);
        $this->assertSame("2001:db8:100::/40\n64:ff9b:1:a::/64", $this->config(UrlGuard::NAT64_PREFIXES_KEY));
    }

    public function testSaveSecurityRefusesInvalidNat64Prefixes(): void
    {
        $this->seed(UrlGuard::NAT64_PREFIXES_KEY, '2001:db8::/32');
        $this->saveSecurity(['allowed_hosts' => '', 'nat64_prefixes' => "2001:db8::/33", 'allow_private' => '1']);

        $this->assertArrayHasKey('failure', $this->flashes);
        $this->assertSame('2001:db8::/32', $this->config(UrlGuard::NAT64_PREFIXES_KEY));
        $this->assertSame('', $this->config(UrlGuard::ALLOW_PRIVATE_KEY));
    }

    public function testOnePostPersistsAllThreeSettingsSections(): void
    {
        $this->seedProfile('anthropic', '');
        $this->container['hook']->on(ProviderRegistry::FEATURES_HOOK, fn () => [
            ['id' => 'example.one', 'label' => 'One', 'plugin' => 'Example'],
        ]);
        $this->stubAdmin([
            'allowed_hosts' => 'api.openai.com',
            'allow_private' => '1',
            'nat64_prefixes' => '2001:db8::/32',
            'plugins' => ['Example' => 'p1'],
            'available' => ['p1' => '1'],
            AiQuota::REQUESTS_PER_HOUR => '5',
            AiQuota::MAX_INPUT_CHARS => '100',
            AiQuota::MAX_CONCURRENT => '2',
        ]);
        (new AiConnectorSettingsController($this->container))->saveSettings();

        $this->assertSame('api.openai.com', $this->config(UrlGuard::ALLOWED_HOSTS_KEY));
        $this->assertSame('1', $this->config(UrlGuard::ALLOW_PRIVATE_KEY));
        $this->assertSame('2001:db8::/32', $this->config(UrlGuard::NAT64_PREFIXES_KEY));
        $this->assertSame(['Example' => 'p1'], (new ModelRouting($this->container))->assignments()['plugins']);
        $this->assertTrue((new ProviderRegistry($this->container))->findProfile('p1')['available']);
        $this->assertSame([5, 100, 2], array_values((new AiQuota($this->container))->values()));
    }

    public function testRetiredRoutesGiveNotFound(): void
    {
        $this->stubAdmin([]);
        $this->container['request'] = new Request($this->container);
        $this->container['hook'] = new Hook();
        $this->container['route']->enable();
        $controller = new AiConnectorSettingsController($this->container);
        $this->container['response']->expects($this->exactly(6))->method('html')->with($this->anything(), 404);
        foreach (['security' => 'saveSecurity', 'routing' => 'saveRouting', 'limits' => 'saveLimits'] as $path => $oldAction) {
            $this->container['request']->setParams([
                'controller' => 'AiConnectorSettingsController',
                'plugin' => 'AiConnector',
                'action' => $oldAction,
            ]);
            (new Plugin($this->container))->initialize();
            $this->assertFalse(is_callable([$controller, $oldAction]), $oldAction);

            $this->container['router']->dispatch();
            $queryAction = $this->container['router']->getAction();
            $controller->$queryAction();

            $route = $this->container['route']->findRoute('ai-connector/' . $path);
            $this->assertSame('AiConnector', $route['plugin']);
            $controller->{$route['action']}();
        }
    }

    public function testConfirmRemoveRendersTheNamedProfileAndConfirmedPost(): void
    {
        $this->seedProfile('anthropic', '');
        $this->stubAdmin([], ['profile' => 'p1'], post: false);
        $this->container['response']->expects($this->once())->method('html')->with($this->callback(function (string $html): bool {
            $doc = \Dom\HTMLDocument::createFromString($html, LIBXML_NOERROR);
            $this->assertStringContainsString('Remove the profile “P”?', $doc->querySelector('p')->textContent);
            $form = $doc->querySelector('form[method="post"]');
            $this->assertStringContainsString('action=delete', $form->getAttribute('action'));
            $this->assertNotNull($form->querySelector('input[name="csrf_token"]'));
            $this->assertNotNull($form->querySelector('input[name="profile_id"][value="p1"]'));
            $this->assertNotNull($form->querySelector('input[name="confirmed"][value="1"]'));
            return true;
        }));
        (new AiConnectorSettingsController($this->container))->confirmRemove();
    }

    public function testTheCoreTestFormReportsFailureAndRedirects(): void
    {
        $this->stubAdmin([], ['profile' => 'no-such-profile-xyz']);
        $this->container['response']->expects($this->once())->method('redirect');
        $this->container['response']->expects($this->never())->method('json');
        (new AiConnectorSettingsController($this->container))->testProfile();

        $this->assertStringContainsString('Connection failed', $this->flashes['failure']);
    }

    public function testTestConnectionReturnsAGenericError(): void
    {
        $this->stubAdmin([], ['profile' => 'no-such-profile-xyz', 'csrf_token' => 't']);
        (new AiConnectorSettingsController($this->container))->testConnection();

        $this->assertSame(['ok', 'message'], array_keys($this->json));
        $this->assertFalse($this->json['ok']);
        $this->assertStringNotContainsString('no-such-profile-xyz', $this->json['message']);
        $this->assertStringNotContainsString('AiConnector]', $this->json['message']);
    }

    public function testTestConnectionRefusesGetEvenWithAReusableToken(): void
    {
        $this->stubAdmin([], ['profile' => 'p1', 'csrf_token' => 't'], post: false);
        $this->container['response']->expects($this->once())->method('json')
            ->with(['ok' => false, 'message' => 'Access denied.'], 403);
        (new AiConnectorSettingsController($this->container))->testConnection();

        $this->assertSame(0, $this->container['db']->table(AiQuota::TABLE)->count());
    }

    public function testTestConnectionExplainsAGuardRefusal(): void
    {
        $this->seedProfile('openai', 'http://evil.example/v1', 'super-secret-key');
        $this->stubAdmin([], ['profile' => 'p1', 'csrf_token' => 't']);
        (new AiConnectorSettingsController($this->container))->testConnection();

        $this->assertSame(['ok', 'message'], array_keys($this->json));
        $this->assertFalse($this->json['ok']);
        $this->assertStringContainsString('always blocked', $this->json['message']);
        $this->assertStringNotContainsString('super-secret-key', $this->json['message']);
    }

    public function testTestConnectionCountsAgainstTheAdminsQuota(): void
    {
        $this->seedProfile('openai', 'http://evil.example/v1', 'super-secret-key');
        $this->seed(\Kanboard\Plugin\AiConnector\Model\AiQuota::REQUESTS_PER_HOUR, '1');
        $this->container['db']->table(\Kanboard\Plugin\AiConnector\Model\AiQuota::TABLE)
            ->insert(['user_id' => 1, 'feature' => 'seed', 'created_at' => time()]);
        $this->stubAdmin([], ['profile' => 'p1', 'csrf_token' => 't']);
        (new AiConnectorSettingsController($this->container))->testConnection();

        $this->assertSame(['ok', 'message'], array_keys($this->json));
        $this->assertFalse($this->json['ok']);
        $this->assertStringContainsString('AI limit', $this->json['message']);
    }
}
