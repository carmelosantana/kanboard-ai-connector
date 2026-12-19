<?php

namespace Kanboard\Plugin\AiConnector\Controller;

use Kanboard\Controller\BaseController;
use Kanboard\Core\Controller\AccessForbiddenException;
use Kanboard\Plugin\AiConnector\Model\AiQuota;
use Kanboard\Plugin\AiConnector\Model\ConnectionTest;
use Kanboard\Plugin\AiConnector\Model\ModelRouting;
use Kanboard\Plugin\AiConnector\Model\ProviderRegistry;
use Kanboard\Plugin\AiConnector\Model\UnsafeUrlException;
use Kanboard\Plugin\AiConnector\Model\UrlGuard;

/**
 * AiConnector settings — admin-only CRUD over provider profiles.
 *
 * Keys are stored separately (aiconnector_key_<id>), never echoed, and never
 * overwritten by an empty/placeholder submission (KEY_PLACEHOLDER pattern).
 *
 * @package Kanboard\Plugin\AiConnector\Controller
 * @author  Carmelo Santana
 */
class AiConnectorSettingsController extends BaseController
{
    private const SETTINGS_REJECTION = 'aiconnector_settings_rejection';
    private const KEY_CONFLICT = 'aiconnector_key_conflict';

    public function show(): void
    {
        if (! $this->userSession->isAdmin()) {
            throw new AccessForbiddenException();
        }

        $registry = new ProviderRegistry($this->container);
        $editId = $this->request->getStringParam('edit', '');
        $editProfile = is_string($editId) && $editId !== '' ? $registry->findProfile($editId) : null;
        $storedKey = $editProfile !== null && $registry->hasStoredKey($editProfile['id']);
        $environmentKey = $editProfile !== null && $registry->resolveKey($editProfile['provider'], '') !== '';
        $rejection = session_get(self::SETTINGS_REJECTION) ?? [];
        session_remove(self::SETTINGS_REJECTION);
        $keyConflict = session_get(self::KEY_CONFLICT) === ($editProfile['id'] ?? '');
        session_remove(self::KEY_CONFLICT);
        $profiles = $registry->getProfiles();

        $this->response->html($this->helper->layout->config('AiConnector:config/settings', [
            'title'          => t('Settings') . ' &gt; ' . t('AI Connector'),
            'profiles'       => $profiles,
            'default_id'     => $registry->getDefaultProfileId(),
            'providers'      => ProviderRegistry::PROVIDERS,
            'default_models' => ProviderRegistry::DEFAULT_MODELS,
            'edit_profile'   => $editProfile,
            'edit_key_state' => $storedKey ? 'stored' : ($environmentKey ? 'env' : 'unset'),
            'edit_key_error' => $keyConflict ? t('Choose either a new key or Remove, not both') : null,
            'settings_errors' => $rejection['errors'] ?? [],
            'allowed_hosts'  => $rejection['allowed_hosts'] ?? implode("\n", UrlGuard::parseHostList((string) $this->configModel->get(UrlGuard::ALLOWED_HOSTS_KEY, ''))),
            'allow_private'  => $rejection['allow_private'] ?? ((string) $this->configModel->get(UrlGuard::ALLOW_PRIVATE_KEY, '') === '1'),
            'nat64_prefixes' => $rejection['nat64_prefixes'] ?? implode("\n", UrlGuard::parsePrefixList((string) $this->configModel->get(UrlGuard::NAT64_PREFIXES_KEY, ''))),
            'ai_limits'      => $rejection['ai_limits'] ?? (new AiQuota($this->container))->values(),
            'routing'          => $rejection['routing'] ?? (new ModelRouting($this->container))->assignments(),
            'routing_available' => $rejection['routing_available'] ?? array_column($profiles, 'available', 'id'),
            'routing_features' => $this->featuresByPlugin($registry->features()),
            'routing_resolved' => array_map(fn (array $f) => $registry->resolve($f['id']), $registry->features()),
            'routing_broken'   => $registry->brokenAssignments(),
        ]));
    }

    public function save(): void
    {
        if (! $this->userSession->isAdmin()) {
            throw new AccessForbiddenException();
        }
        $this->checkCSRFForm();

        $values   = $this->request->getValues();
        $registry = new ProviderRegistry($this->container);

        $id = trim((string) ($values['profile_id'] ?? ''));
        $submitted = trim((string) ($values['api_key'] ?? ''));
        $replaceKey = $submitted !== '' && $submitted !== ProviderRegistry::KEY_PLACEHOLDER;
        $removeKey = ($values['api_key_remove'] ?? null) === '1';
        if ($replaceKey && $removeKey) {
            $editId = $registry->findProfile($id)['id'] ?? '';
            session_set(self::KEY_CONFLICT, $editId);
            $this->flash->failure(t('Profile not saved.'));
            $this->redirectToShow($editId);
            return;
        }

        try {
            $keyCleared = $registry->saveProfile(
                $id,
                (string) ($values['provider'] ?? ''),
                trim((string) ($values['label'] ?? '')),
                trim((string) ($values['model'] ?? '')),
                trim((string) ($values['base_url'] ?? '')),
                $replaceKey ? $submitted : '',
                $removeKey,
            )['key_cleared'];
        } catch (UnsafeUrlException $e) {
            $this->flash->failure(t('Profile not saved.') . ' ' . $e->getMessage());
            $this->redirectToShow();
            return;
        } catch (\InvalidArgumentException $e) {
            $this->flash->failure($e->getMessage());
            $this->redirectToShow();
            return;
        }

        $this->flash->success($keyCleared
            ? t('Profile saved.') . ' ' . t('The provider or base URL changed, so the stored API key was cleared. Enter the API key again.')
            : t('Profile saved.'));
        $this->redirectToShow();
    }

    public function saveSettings(): void
    {
        if (! $this->userSession->isAdmin() || ! $this->request->isPost()) {
            throw new AccessForbiddenException();
        }
        $this->checkCSRFForm();

        $values = $this->request->getValues();
        $errors = [];
        $security = $this->networkSettings($values, $errors);
        [$profiles, $routing] = $this->routingSettings($values, $errors);
        if ($errors === []) {
            $errors = $this->saveLimits($values);
        }

        if ($errors !== []) {
            $stringFields = array_filter($values, 'is_string');
            session_set(self::SETTINGS_REJECTION, [
                'errors' => $errors,
                'allowed_hosts' => $stringFields['allowed_hosts'] ?? '',
                'allow_private' => ($stringFields['allow_private'] ?? null) === '1',
                'nat64_prefixes' => $stringFields['nat64_prefixes'] ?? '',
                'ai_limits' => array_intersect_key($stringFields, AiQuota::FIELDS) + array_fill_keys(array_keys(AiQuota::FIELDS), ''),
                'routing' => $routing,
                'routing_available' => array_column($profiles, 'available', 'id'),
            ]);
            $this->flash->failure(t('Settings were not saved.') . ' ' . implode(' ', $errors));
        } else {
            session_remove(self::SETTINGS_REJECTION);
            if ($this->configModel->save($security + [
                ProviderRegistry::PROFILES_KEY => json_encode(array_values($profiles)),
                ModelRouting::CONFIG_KEY => json_encode($routing),
            ])) {
                $this->flash->success(t('Settings saved.'));
            } else {
                $this->flash->failure(t('Settings could not be saved.'));
            }
            $this->memoryCache->flush();
        }
        $this->redirectToShow();
    }

    /** Return the network settings to write, or report invalid input. */
    private function networkSettings(array $values, array &$errors): array
    {
        $postedHosts = $values['allowed_hosts'] ?? '';
        $hosts = UrlGuard::parseHostList(is_string($postedHosts) ? $postedHosts : '');
        $invalid = array_values(array_filter($hosts, fn (string $h) => ! UrlGuard::isValidHostEntry($h)));
        if (! is_string($postedHosts) || $invalid !== []) {
            $errors['allowed_hosts'] = $invalid === []
                ? t('Enter one host name or IP address per line.')
                : t('Not a host name or IP address: %s', implode(', ', $invalid));
        }
        $postedPrefixes = $values['nat64_prefixes'] ?? '';
        $prefixes = UrlGuard::parsePrefixList(is_string($postedPrefixes) ? $postedPrefixes : '');
        $invalid  = array_values(array_filter($prefixes, fn (string $p) => ! UrlGuard::isValidNat64Prefix($p)));
        if (! is_string($postedPrefixes) || $invalid !== []) {
            $errors['nat64_prefixes'] = $invalid === []
                ? t('Enter one NAT64 prefix per line.')
                : t('Not a NAT64 prefix (an IPv6 network of length 32, 40, 48, 56, 64 or 96): %s', implode(', ', $invalid));
        }

        return [
            UrlGuard::ALLOWED_HOSTS_KEY => implode("\n", $hosts),
            UrlGuard::ALLOW_PRIVATE_KEY => ($values['allow_private'] ?? null) === '1' ? '1' : '0',
            UrlGuard::NAT64_PREFIXES_KEY => implode("\n", $prefixes),
        ];
    }

    /** Check plugin, feature and profile options before changing anything. */
    private function routingSettings(array $values, array &$errors): array
    {
        $registry = new ProviderRegistry($this->container);
        $routing = new ModelRouting($this->container);
        $profiles = $registry->getProfiles();
        $ids = array_column($profiles, 'id');

        // One feature list and one validation for the whole save.
        [$routingErrors, $clean] = $routing->validate($values, $registry->features(), $ids);
        $errors += $routingErrors;
        $available = is_array($values['available'] ?? null) ? $values['available'] : [];
        foreach (array_keys($available) as $id) {
            if (! in_array((string) $id, $ids, true)) {
                $errors['available.' . $id] = t('A profile marked available no longer exists.');
            }
        }

        foreach ($profiles as $i => $p) {
            $profiles[$i]['available'] = isset($available[$p['id']]);
        }
        return [$profiles, $clean];
    }

    /**
     * @param array<string, array{id:string,label:string,plugin:string}> $features
     * @return array<string, list<array{id:string,label:string,plugin:string}>>
     */
    private function featuresByPlugin(array $features): array
    {
        $out = [];
        foreach ($features as $f) {
            $out[$f['plugin']][] = $f;
        }
        ksort($out);
        return $out;
    }

    private function saveLimits(array $values): array
    {
        return (new AiQuota($this->container))->save($values);
    }

    public function retiredSettingsAction(): void
    {
        $this->response->html(t('Page not found'), 404);
    }

    public function confirmRemove(): void
    {
        if (! $this->userSession->isAdmin()) {
            throw new AccessForbiddenException();
        }

        $id = $this->request->getStringParam('profile', '');
        $profile = is_string($id) ? (new ProviderRegistry($this->container))->findProfile($id) : null;
        if ($profile === null) {
            $this->response->html(t('Profile not found.'), 404);
            return;
        }
        $this->response->html($this->template->render('AiConnector:config/remove_confirm', [
            'profile' => $profile,
        ]));
    }

    public function delete(): void
    {
        if (! $this->userSession->isAdmin() || ! $this->request->isPost()) {
            throw new AccessForbiddenException();
        }
        $this->checkCSRFForm();

        $values = $this->request->getValues();
        if (($values['confirmed'] ?? null) !== '1') {
            throw new AccessForbiddenException();
        }

        $id = $values['profile_id'] ?? '';
        $registry = new ProviderRegistry($this->container);
        if (! is_string($id) || $registry->findProfile($id) === null) {
            $this->response->html(t('Profile not found.'), 404);
            return;
        }

        $profiles = array_values(array_filter(
            $registry->getProfiles(),
            fn (array $p) => $p['id'] !== $id
        ));
        $settings = [
            ProviderRegistry::PROFILES_KEY => json_encode($profiles),
            ProviderRegistry::KEY_PREFIX . $id => '',
        ];
        if ($registry->getDefaultProfileId() === $id) {
            $settings[ProviderRegistry::DEFAULT_KEY] = $profiles[0]['id'] ?? '';
        }

        if ($this->configModel->save($settings)) {
            $this->flash->success(t('Profile removed.'));
        } else {
            $this->flash->failure(t('Profile could not be removed.'));
        }
        $this->memoryCache->flush();
        $this->redirectToShow();
    }

    public function setDefault(): void
    {
        if (! $this->userSession->isAdmin()) {
            throw new AccessForbiddenException();
        }
        $this->checkCSRFForm();

        // The forms POST profile_id in the body; getStringParam() only reads the query string.
        $id = trim((string) ($this->request->getValues()['profile_id'] ?? ''));
        if ((new ProviderRegistry($this->container))->setDefault($id)) {
            $this->flash->success(t('Default profile updated.'));
        } else {
            $this->flash->failure(t('Unknown profile.'));
        }
        $this->redirectToShow();
    }

    /**
     * Test a profile's connection (ConnectionTest). Admin and CSRF gated. Returns {ok,message}
     * — never the key or the raw model output.
     */
    public function testConnection(): void
    {
        if (! $this->userSession->isAdmin() || ! $this->request->isPost()) {
            $this->response->json(['ok' => false, 'message' => t('Access denied.')], 403);
            return;
        }

        $this->checkCSRFForm();
        $this->response->json($this->connectionResult());
    }

    /** Core form fallback for Test when Harbor is absent. */
    public function testProfile(): void
    {
        if (! $this->userSession->isAdmin() || ! $this->request->isPost()) {
            throw new AccessForbiddenException();
        }
        $this->checkCSRFForm();
        $result = $this->connectionResult();
        if ($result['ok']) {
            $this->flash->success($result['message']);
        } else {
            $this->flash->failure($result['message']);
        }
        $this->redirectToShow();
    }

    /** @return array{ok: bool, message: string} */
    private function connectionResult(): array
    {
        $profileId = $this->request->getStringParam('profile', '');
        $result = (new ConnectionTest($this->container))->run((int) $this->userSession->getId(), $profileId !== '' ? $profileId : null);
        return ['ok' => $result['ok'], 'message' => $result['message']];
    }

    // ── Private helpers ───────────────────────────────────────────────────────

    private function redirectToShow(string $editId = ''): void
    {
        $params = ['plugin' => 'AiConnector'];
        if ($editId !== '') {
            $params['edit'] = $editId;
        }
        $this->response->redirect($this->helper->url->to('AiConnectorSettingsController', 'show', $params));
    }
}
