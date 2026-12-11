<li <?= $this->app->checkMenuSelection('AiConnectorSettingsController', '', 'AiConnector') ?>>
    <?= $this->url->link(t('AI Connector'), 'AiConnectorSettingsController', 'show', ['plugin' => 'AiConnector']) ?>
</li>
