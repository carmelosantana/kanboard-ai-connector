<div class="page-header">
    <h2><?= t('Remove provider profile') ?></h2>
</div>

<div class="confirm">
    <p class="alert alert-info">
        <?= t('Remove the profile “%s”? Its stored key will be cleared. Existing model assignments will fall back to another profile where available.', $profile['label']) ?>
    </p>
    <form method="post" action="<?= $this->url->href('AiConnectorSettingsController', 'delete', ['plugin' => 'AiConnector']) ?>">
        <?= $this->form->csrf() ?>
        <input type="hidden" name="profile_id" value="<?= $this->text->e($profile['id']) ?>">
        <input type="hidden" name="confirmed" value="1">
        <?= $this->modal->submitButtons(['submitLabel' => t('Remove profile'), 'color' => 'red']) ?>
    </form>
</div>
