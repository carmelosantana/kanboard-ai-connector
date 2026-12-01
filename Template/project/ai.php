<div class="page-header">
    <h2><?= t('AI') ?></h2>
</div>

<div data-slot="settings-page" data-layout="split" data-scope="project">
    <form method="post" action="<?= $this->url->href('AiConnectorProjectController', 'saveProject', ['project_id' => $project['id'], 'plugin' => 'AiConnector']) ?>" data-settings-form>
        <?= $this->form->csrf() ?>

        <section data-slot="settings-section" id="project-ai-settings">
            <header><h3><?= t('AI') ?></h3></header>
            <div data-part="body">
                <div data-slot="setting" data-width="md">
                    <?= $this->form->label(t('AI profile for this project'), 'ai_profile') ?>
                    <p class="form-help" data-part="desc" id="project-ai-profile-desc">
                        <?= t('Every AI feature in this project uses this profile, unless an admin locked the feature.') ?>
                    </p>
                    <div data-part="control">
                        <select name="ai_profile" id="form-ai_profile" class="form-select" aria-describedby="project-ai-profile-desc">
                            <option value=""><?= t('Use the suite\'s settings') ?></option>
                            <?php foreach ($profiles as $profile): ?>
                                <option value="<?= $this->text->e($profile['id']) ?>" <?= $profile['id'] === $values['ai_profile'] ? 'selected' : '' ?>><?= $this->text->e($profile['label']) ?></option>
                            <?php endforeach ?>
                        </select>
                        <p data-part="error" id="project-ai-profile-error" hidden></p>
                    </div>
                </div>

                <div data-slot="setting" data-kind="toggle">
                    <?= $this->form->label(t('Let members switch the AI model'), 'members_switch') ?>
                    <p class="form-help" data-part="desc" id="project-ai-switch-desc">
                        <?= t('When on, people choose a model where a plugin offers the AI model picker.') ?>
                    </p>
                    <div data-part="control">
                        <input type="checkbox" name="members_switch" id="form-members_switch" value="1" role="switch" data-slot="switch"
                               aria-describedby="project-ai-switch-desc" <?= $values['members_switch'] ? 'checked' : '' ?>>
                        <p data-part="error" id="project-ai-switch-error" hidden></p>
                    </div>
                </div>

                <?php if (! empty($locked)): ?>
                    <div data-slot="setting" data-kind="readonly">
                        <span data-part="label"><?= t('Locked by an admin') ?></span>
                        <p class="form-help" data-part="desc">
                            <?= t('These features always use the profile an admin assigned and ignore the choices above.') ?>
                        </p>
                        <div data-part="control">
                            <ul>
                                <?php foreach ($locked as $feature): ?>
                                    <li><?= $this->text->e($feature['label']) ?></li>
                                <?php endforeach ?>
                            </ul>
                        </div>
                    </div>
                <?php endif ?>
            </div>
        </section>

        <div class="form-actions" data-slot="save-bar">
            <span data-part="state" role="status"><?= t('All changes saved') ?></span>
            <button type="reset" class="btn" data-action="discard"><?= t('Discard') ?></button>
            <button type="submit" class="btn btn-blue"><?= t('Save') ?></button>
        </div>
    </form>
</div>
