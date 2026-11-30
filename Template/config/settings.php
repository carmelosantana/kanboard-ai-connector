<?php

use Kanboard\Plugin\AiConnector\Model\AiQuota;

$settingsController = 'AiConnectorSettingsController';
$plugin = ['plugin' => 'AiConnector'];
$profileLabels = array_column($profiles, 'label', 'id');
$broken = [];
foreach ($routing_broken as $assignment) {
    $broken[$assignment['level'] . '.' . $assignment['key']] = $assignment['reason'];
}
$fieldAttributes = static function (string $id, ?string $error): string {
    return $error === null
        ? 'aria-describedby="' . $id . '-desc"'
        : 'aria-invalid="true" aria-describedby="' . $id . '-desc ' . $id . '-error"';
};
$fieldError = static function (string $id, ?string $error): void {
    ?>
    <p data-part="error" id="<?= $id ?>-error"<?= $error === null ? ' hidden' : '' ?>><?= $error ?? '' ?></p>
    <?php
};
$testAction = function (string $profileId, string $label) use ($settingsController, $plugin): void {
    $params = $plugin + ['profile' => $profileId];
    ?>
    <form method="post" action="<?= $this->url->href($settingsController, 'testProfile', $params) ?>">
        <?= $this->form->csrf() ?>
        <div data-slot="test-action">
            <button type="submit" class="btn"
                    data-test-url="<?= $this->url->href($settingsController, 'testConnection', $params) ?>"><?= $label ?></button>
            <output role="status"></output>
        </div>
    </form>
    <?php
};
$routingSelect = function (string $id, string $name, string $selected, string $inheritLabel, ?string $error) use ($fieldAttributes, $profiles): void {
    ?>
    <select id="<?= $id ?>" name="<?= $this->text->e($name) ?>" class="form-select" <?= $fieldAttributes($id, $error) ?>>
        <option value=""><?= $inheritLabel ?></option>
        <?php foreach ($profiles as $profile): ?>
            <option value="<?= $this->text->e($profile['id']) ?>" <?= $profile['id'] === $selected ? 'selected' : '' ?>><?= $this->text->e($profile['label']) ?></option>
        <?php endforeach ?>
    </select>
    <?php
};
$limitDetails = [
    AiQuota::REQUESTS_PER_HOUR => ['xs', t('requests/hour'), t('Counts requests across all AI features for each person in a sliding hour.')],
    AiQuota::MAX_INPUT_CHARS => ['sm', t('characters'), t('Caps the total input sent in one AI request.')],
    AiQuota::MAX_CONCURRENT => ['xs', t('requests'), t('Caps the AI requests each person can run at the same time.')],
];
?>

<div data-slot="settings-page" data-layout="split">
    <div data-slot="settings-intro">
        <div class="page-header"><h2><?= t('AI Connector') ?></h2></div>
        <p><?= t('Configure the AI provider profiles and defaults used by installed plugins.') ?></p>
    </div>

    <section data-slot="settings-section" id="ai-provider-profiles" data-own-actions>
        <header><h3><?= t('Provider profiles') ?></h3></header>
        <div data-part="body">
            <div data-slot="record-list">
                <?php if ($profiles === []): ?>
                    <p class="form-help"><?= t('No provider profiles yet. Add one below.') ?></p>
                <?php endif ?>
                <?php foreach ($profiles as $profile): ?>
                    <div data-part="record">
                        <div data-part="title">
                            <?= $this->text->e($profile['label']) ?>
                            <?php if ($profile['id'] === $default_id): ?>
                                <span><?= t('Default') ?></span>
                            <?php endif ?>
                        </div>
                        <div data-part="meta">
                            <?= $this->text->e($providers[$profile['provider']] ?? $profile['provider']) ?>
                            · <?= $this->text->e($profile['model']) ?>
                        </div>
                        <div data-part="actions">
                            <?= $this->url->link(t('Edit'), $settingsController, 'show', $plugin + ['edit' => $profile['id']], false, 'btn') ?>
                            <?php if ($profile['id'] !== $default_id): ?>
                                <form method="post" action="<?= $this->url->href($settingsController, 'setDefault', $plugin) ?>">
                                    <?= $this->form->csrf() ?>
                                    <input type="hidden" name="profile_id" value="<?= $this->text->e($profile['id']) ?>">
                                    <button type="submit" class="btn"><?= t('Make default') ?></button>
                                </form>
                            <?php endif ?>
                            <?php $testAction($profile['id'], t('Test')); ?>
                        </div>
                    </div>
                <?php endforeach ?>

                <div data-part="editor">
                    <h4><?= $edit_profile ? t('Edit profile') : t('Add profile') ?></h4>
                    <form method="post" action="<?= $this->url->href($settingsController, 'save', $plugin) ?>" data-settings-form>
                        <?= $this->form->csrf() ?>
                        <input type="hidden" name="profile_id" value="<?= $this->text->e($edit_profile['id'] ?? '') ?>">

                        <div data-slot="setting" data-width="md">
                            <label for="ai-label"><?= t('Label') ?></label>
                            <p class="form-help" data-part="desc" id="ai-label-desc"><?= t('Name shown in the profile list and model pickers.') ?></p>
                            <div data-part="control">
                                <input type="text" name="label" id="ai-label" class="form-text" aria-describedby="ai-label-desc"
                                       value="<?= $this->text->e($edit_profile['label'] ?? '') ?>">
                            </div>
                        </div>

                        <div data-slot="setting" data-width="md">
                            <label for="ai_provider"><?= t('Provider') ?></label>
                            <p class="form-help" data-part="desc" id="ai-provider-desc"><?= t('Service that receives requests from this profile.') ?></p>
                            <div data-part="control">
                                <select name="provider" id="ai_provider" class="form-select auto-select" aria-describedby="ai-provider-desc"
                                        data-defaults='<?= $this->text->e(json_encode($default_models)) ?>'>
                                    <?php foreach ($providers as $key => $label): ?>
                                        <option value="<?= $this->text->e($key) ?>" <?= ($edit_profile['provider'] ?? '') === $key ? 'selected' : '' ?>>
                                            <?= $this->text->e($label) ?>
                                        </option>
                                    <?php endforeach ?>
                                </select>
                            </div>
                        </div>

                        <div data-slot="setting" data-width="md">
                            <label for="ai_model"><?= t('Model') ?></label>
                            <p class="form-help" data-part="desc" id="ai-model-desc"><?= t('Enter the provider’s model ID or leave blank to use its default.') ?></p>
                            <div data-part="control">
                                <input type="text" name="model" id="ai_model" class="form-text" aria-describedby="ai-model-desc"
                                       value="<?= $this->text->e($edit_profile['model'] ?? '') ?>"
                                       placeholder="<?= $this->text->e($default_models[$edit_profile['provider'] ?? array_key_first($providers)] ?? '') ?>">
                            </div>
                        </div>

                        <div data-slot="setting" data-width="lg">
                            <label for="ai-base-url"><?= t('Base URL (optional)') ?></label>
                            <p class="form-help" data-part="desc" id="ai-base-url-desc">
                                <?= t('OpenAI-compatible, OpenAI Responses and Ollama profiles use this address. Leave blank to use the provider’s default.') ?>
                            </p>
                            <div data-part="control">
                                <input type="text" name="base_url" id="ai-base-url" class="form-text" aria-describedby="ai-base-url-desc"
                                       value="<?= $this->text->e($edit_profile['base_url'] ?? '') ?>">
                            </div>
                        </div>

                        <div data-slot="setting" data-kind="secret" data-width="lg">
                            <label for="ai-api-key"><?= t('API key') ?></label>
                            <p class="form-help" data-part="desc" id="ai-api-key-desc">
                                <?= t('Leave blank to retain a stored key. The server can supply a key through environment variables. Ollama does not require one.') ?>
                            </p>
                            <div data-part="control">
                                <div data-slot="secret" data-state="<?= $edit_key_state ?>">
                                    <div data-part="current">
                                        <span><?= match ($edit_key_state) {
                                            'stored' => t('Stored key'),
                                            'env' => t('Key supplied by the server environment'),
                                            default => t('No key set'),
                                        } ?></span>
                                        <?php if ($edit_key_state === 'stored'): ?>
                                            <button type="button" class="btn" data-action="replace"><?= t('Replace') ?></button>
                                            <button type="button" class="btn" data-action="remove"><?= t('Remove') ?></button>
                                        <?php endif ?>
                                    </div>
                                    <?php // Harbor CSS hides collapsed direct children even if its script is unavailable. ?>
                                    <div>
                                        <div data-part="entry"<?= $edit_key_state === 'stored' ? ' data-collapsed' : '' ?>>
                                            <input type="password" name="api_key" id="ai-api-key" class="form-text" value=""
                                                   autocomplete="new-password" <?= $fieldAttributes('ai-api-key', $edit_key_error) ?>>
                                            <button type="button" class="btn" data-action="reveal" aria-controls="ai-api-key" aria-pressed="false"><?= t('Show') ?></button>
                                        </div>
                                    </div>
                                    <input type="hidden" name="api_key_remove" value="0">
                                    <?php if ($edit_key_state === 'stored'): ?>
                                        <details>
                                            <summary><?= t('Remove stored key manually') ?></summary>
                                            <label for="ai-api-key-remove"><input type="checkbox" id="ai-api-key-remove" name="api_key_remove" value="1" aria-describedby="ai-api-key-remove-desc"> <?= t('Remove stored key') ?></label>
                                            <p class="form-help" id="ai-api-key-remove-desc">
                                                <?= t('Clear the stored key when you save this profile. A server environment key can still be used.') ?>
                                            </p>
                                        </details>
                                    <?php endif ?>
                                </div>
                                <?php $fieldError('ai-api-key', $edit_key_error); ?>
                            </div>
                        </div>
                        <div class="form-actions">
                            <button type="submit" class="btn btn-blue"><?= t('Save profile') ?></button>
                            <?= $this->url->link(t('Cancel'), $settingsController, 'show', $plugin) ?>
                        </div>
                    </form>
                    <?php if ($edit_profile): ?>
                        <p class="form-help"><?= t('Tests use the saved profile. Save your changes before testing them.') ?></p>
                        <?php $testAction($edit_profile['id'], t('Test connection')); ?>
                    <?php else: ?>
                        <button type="button" class="btn" disabled aria-describedby="ai-test-needs-profile"><?= t('Test connection') ?></button>
                        <p class="form-help" id="ai-test-needs-profile"><?= t('Save the profile before testing its connection.') ?></p>
                    <?php endif ?>
                </div>
            </div>
        </div>
    </section>

    <form method="post" action="<?= $this->url->href($settingsController, 'saveSettings', $plugin) ?>" data-settings-form>
        <?= $this->form->csrf() ?>

        <section data-slot="settings-section" id="ai-network-security">
            <header><h3><?= t('Network security') ?></h3></header>
            <div data-part="body">
                <p class="form-help">
                    <?= t('These rules apply to OpenAI-compatible, OpenAI Responses and Ollama endpoints on save and before each request, after DNS resolution.') ?>
                </p>
                <div data-slot="setting" data-kind="list" data-width="full">
                    <label for="form-allowed_hosts"><?= t('Allowed hosts') ?></label>
                    <p class="form-help" data-part="desc" id="form-allowed_hosts-desc">
                        <?= t('Enter one host or IP address per line. A pattern such as *.example.com matches its subdomains. Leave empty to allow any public host.') ?>
                    </p>
                    <div data-part="control">
                        <div data-slot="list-editor">
                            <textarea name="allowed_hosts" id="form-allowed_hosts" class="form-textarea" rows="4" spellcheck="false"
                                      <?= $fieldAttributes('form-allowed_hosts', $settings_errors['allowed_hosts'] ?? null) ?>><?= $this->text->e($allowed_hosts) ?></textarea>
                        </div>
                        <?php $fieldError('form-allowed_hosts', $settings_errors['allowed_hosts'] ?? null); ?>
                    </div>
                </div>

                <div data-slot="setting" data-kind="toggle">
                    <label for="ai-allow-private"><?= t('Allow private networks') ?></label>
                    <p class="form-help" data-part="desc" id="ai-allow-private-desc">
                        <?= t('Permit providers on LAN or localhost, such as a local Ollama server. Link-local and cloud metadata addresses are always blocked. Use the allowed hosts list to restrict access to known servers.') ?>
                    </p>
                    <div data-part="control">
                        <input type="checkbox" name="allow_private" value="1" id="ai-allow-private" role="switch" data-slot="switch"
                               aria-describedby="ai-allow-private-desc" <?= $allow_private ? 'checked' : '' ?>>
                    </div>
                </div>

                <div data-slot="setting" data-kind="list" data-width="full">
                    <label for="form-nat64_prefixes"><?= t('NAT64 prefixes') ?></label>
                    <p class="form-help" data-part="desc" id="form-nat64_prefixes-desc">
                        <?= t('If your network runs NAT64, enter one IPv6 prefix per line with length 32, 40, 48, 56, 64 or 96. Addresses under it are checked against the IPv4 address they carry. Prefixes 64:ff9b::/96 and 64:ff9b:1::/48 are always checked. List a prefix inside 64:ff9b:1::/48 to set its length.') ?>
                    </p>
                    <div data-part="control">
                        <div data-slot="list-editor">
                            <textarea name="nat64_prefixes" id="form-nat64_prefixes" class="form-textarea" rows="2" spellcheck="false"
                                      placeholder="2001:db8:100::/40" <?= $fieldAttributes('form-nat64_prefixes', $settings_errors['nat64_prefixes'] ?? null) ?>><?= $this->text->e($nat64_prefixes) ?></textarea>
                        </div>
                        <?php $fieldError('form-nat64_prefixes', $settings_errors['nat64_prefixes'] ?? null); ?>
                    </div>
                </div>
            </div>
        </section>

        <section data-slot="settings-section" id="ai-model-routing">
            <header><h3><?= t('Model routing') ?></h3></header>
            <div data-part="body">
                <p class="form-help">
                    <?= t('The most specific profile choice wins in this order: person, project, feature, plugin, global default. A locked feature always uses its assignment.') ?>
                </p>
                <?php if ($profiles !== []): ?>
                    <h4><?= t('Available to users') ?></h4>
                    <?php foreach ($profiles as $i => $profile): ?>
                        <?php $id = 'ai-available-' . $i; ?>
                        <div data-slot="setting" data-kind="toggle">
                            <label for="<?= $id ?>"><?= $this->text->e($profile['label']) ?></label>
                            <p class="form-help" data-part="desc" id="<?= $id ?>-desc">
                                <?= $profile['id'] === $default_id
                                    ? t('The default profile is always offered.')
                                    : t('Offer this profile to people and project managers in model pickers.') ?>
                            </p>
                            <div data-part="control">
                                <input type="checkbox" id="<?= $id ?>" name="available[<?= $this->text->e($profile['id']) ?>]" value="1"
                                       role="switch" data-slot="switch" aria-describedby="<?= $id ?>-desc" <?= ! empty($routing_available[$profile['id']]) ? 'checked' : '' ?>>
                            </div>
                        </div>
                    <?php endforeach ?>
                <?php endif ?>

                <?php if ($routing_features === []): ?>
                    <p class="form-help"><?= t('No installed plugin has registered an AI feature yet.') ?></p>
                <?php endif ?>
                <?php foreach ($routing_features as $pluginName => $features): ?>
                    <?php
                    $key = 'plugins.' . $pluginName;
                    $id = 'ai-routing-' . bin2hex($key);
                    $error = $settings_errors[$key] ?? null;
                    ?>
                    <div data-slot="setting" data-width="md">
                        <label for="<?= $id ?>"><?= t('%s profile', $pluginName) ?></label>
                        <p class="form-help" data-part="desc" id="<?= $id ?>-desc"><?= t('Default profile for this plugin’s features.') ?></p>
                        <div data-part="control">
                            <?php $routingSelect($id, 'plugins[' . $pluginName . ']', $routing['plugins'][$pluginName] ?? '', t('Use the global default'), $error); ?>
                            <?php $fieldError($id, $error); ?>
                            <?php if (isset($broken[$key])): ?>
                                <span class="alert-error"><?= $broken[$key] === 'missing' ? t('Profile deleted') : t('Profile not ready') ?></span>
                            <?php endif ?>
                        </div>
                    </div>
                    <?php foreach ($features as $feature): ?>
                        <?php
                        $featureId = $feature['id'];
                        $key = 'features.' . $featureId;
                        $id = 'ai-routing-' . bin2hex($key);
                        $error = $settings_errors[$key] ?? null;
                        ?>
                        <div data-slot="setting" data-width="md">
                            <label for="<?= $id ?>"><?= $this->text->e($feature['label']) ?></label>
                            <p class="form-help" data-part="desc" id="<?= $id ?>-desc">
                                <?= t('Profile for this feature. Currently uses %s.', $profileLabels[$routing_resolved[$featureId] ?? ''] ?? t('none')) ?>
                            </p>
                            <div data-part="control">
                                <?php $routingSelect($id, 'features[' . $featureId . ']', $routing['features'][$featureId] ?? '', t('Use the plugin’s choice'), $error); ?>
                                <?php $fieldError($id, $error); ?>
                                <?php if (isset($broken[$key])): ?>
                                    <span class="alert-error"><?= $broken[$key] === 'missing' ? t('Profile deleted') : t('Profile not ready') ?></span>
                                <?php endif ?>
                            </div>
                        </div>
                        <div data-slot="setting" data-kind="toggle">
                            <label for="<?= $id ?>-lock"><?= t('Lock %s', $feature['label']) ?></label>
                            <p class="form-help" data-part="desc" id="<?= $id ?>-lock-desc"><?= t('Prevent people and projects from overriding the assigned profile.') ?></p>
                            <div data-part="control">
                                <input type="checkbox" id="<?= $id ?>-lock" name="locked[]" value="<?= $this->text->e($featureId) ?>" role="switch" data-slot="switch"
                                       aria-describedby="<?= $id ?>-lock-desc" <?= in_array($featureId, $routing['locked'], true) ? 'checked' : '' ?>>
                            </div>
                        </div>
                    <?php endforeach ?>
                <?php endforeach ?>
            </div>
        </section>

        <section data-slot="settings-section" id="ai-limits">
            <header><h3><?= t('AI limits') ?></h3></header>
            <div data-part="body">
                <?php foreach (AiQuota::FIELDS as $key => $label): ?>
                    <?php
                    [$width, $unit, $description] = $limitDetails[$key];
                    $id = 'form-' . $key;
                    $error = $settings_errors[$key] ?? null;
                    ?>
                    <div data-slot="setting" data-width="<?= $width ?>">
                        <label for="<?= $id ?>"><?= t($label) ?></label>
                        <p class="form-help" data-part="desc" id="<?= $id ?>-desc">
                            <?= $description ?> <?= t('Enter a whole number from 1 to %d.', AiQuota::CEILINGS[$key]) ?>
                        </p>
                        <div data-part="control">
                            <span data-part="with-unit">
                                <input type="number" min="1" max="<?= AiQuota::CEILINGS[$key] ?>" step="1" required name="<?= $key ?>" id="<?= $id ?>"
                                       class="form-number" value="<?= $this->text->e((string) $ai_limits[$key]) ?>" <?= $fieldAttributes($id, $error) ?>>
                                <?= $unit ?>
                            </span>
                            <?php $fieldError($id, $error); ?>
                        </div>
                    </div>
                <?php endforeach ?>
            </div>
        </section>

        <div class="form-actions" data-slot="save-bar">
            <span data-part="state" role="status">
                <?= match (count($settings_errors)) {
                    0 => t('All changes saved'),
                    1 => t('1 field needs fixing'),
                    default => t('%d fields need fixing', count($settings_errors)),
                } ?>
            </span>
            <?php if ($settings_errors !== []): ?>
                <a class="btn" data-action="discard" href="<?= $this->url->href($settingsController, 'show', $plugin) ?>"><?= t('Discard') ?></a>
            <?php else: ?>
                <button type="reset" class="btn" data-action="discard"><?= t('Discard') ?></button>
            <?php endif ?>
            <button type="submit" class="btn btn-blue"><?= t('Save') ?></button>
        </div>
    </form>

    <?php if ($profiles !== []): ?>
        <section data-slot="settings-section" id="ai-remove-profiles" data-tone="danger" data-own-actions>
            <header><h3><?= t('Remove provider profiles') ?></h3></header>
            <div data-part="body">
                <?php foreach ($profiles as $profile): ?>
                    <div data-slot="setting" data-kind="action">
                        <span data-part="label"><?= $this->text->e($profile['label']) ?></span>
                        <p class="form-help" data-part="desc"><?= t('Removes this profile and clears its stored API key.') ?></p>
                        <div data-part="control">
                            <?= $this->modal->confirm('trash-o', t('Remove %s', $profile['label']), $settingsController, 'confirmRemove', $plugin + ['profile' => $profile['id']]) ?>
                        </div>
                    </div>
                <?php endforeach ?>
            </div>
        </section>
    <?php endif ?>
</div>
