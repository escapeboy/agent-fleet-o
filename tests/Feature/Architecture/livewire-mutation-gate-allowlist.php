<?php

/*
 * Lists for LivewireMutationGateGuardTest. Do not add new methods here to get the
 * test green: gate them instead.
 */

$followUp = 'Known gap: no viewer check yet.';
$deploymentGateOnly = 'Known gap: the only gate checks the deployment, so a self-hosted viewer passes it.';
$artifactClick = 'authorizeArtifactClick() refuses the Viewer role before the message is sent.';

return [
    // Own-account, pre-login or read-only methods that need no team gate, and
    // methods whose own role check the guard cannot recognise.
    'exempt' => [
        'App\Livewire\AgentSessions\AgentSessionDetailPage::downloadExport' => 'Read-only export; execute() only builds the payload.',
        'App\Livewire\Assistant\AssistantPanel::handleArtifactChoice' => $artifactClick,
        'App\Livewire\Assistant\AssistantPanel::handleArtifactConfirm' => $artifactClick,
        'App\Livewire\Assistant\AssistantPanel::handleArtifactDismiss' => $artifactClick,
        'App\Livewire\Assistant\AssistantPanel::handleArtifactFormSubmit' => $artifactClick,
        'App\Livewire\Crews\CrewDetailPage::downloadYaml' => 'Read-only export of a crew of the current team.',
        'App\Livewire\Profile\ConnectedAccountsForm::unlink' => 'Own account: removes the user\'s own social login.',
        'App\Livewire\Profile\UpdatePasswordForm::updatePassword' => 'Own account: changes the user\'s own password.',
        'App\Livewire\Setup\SetupPage::createAccount' => 'First-run setup, before any user exists.',
        'App\Livewire\Teams\TeamSettingsPage::saveCreditMargin' => 'Aborts with 403 unless the user is a super admin.',
    ],

    // Known ungated methods left for a follow-up.
    'pending' => [
        'App\Livewire\Admin\SentryWatchdogPage::runNow' => $deploymentGateOnly,
        'App\Livewire\AgentChat\AgentverseBrowsePage::install' => $followUp,
        'App\Livewire\AgentChat\ExternalAgentDetailPage::ping' => $followUp,
        'App\Livewire\AgentChat\ExternalAgentDetailPage::refreshManifest' => $followUp,
        'App\Livewire\Assistant\AssistantPanel::sendMessage' => $followUp,
        'App\Livewire\Assistant\AssistantPanel::updatedSelectedModel' => $followUp,
        'App\Livewire\Assistant\AssistantPanel::updatedSelectedProvider' => $followUp,
        'App\Livewire\Chatbots\ChatbotKnowledgeBasePage::reindex' => $followUp,
        'App\Livewire\Integrations\IntegrationDetailPage::ping' => $followUp,
        'App\Livewire\Integrations\IntegrationDetailPage::reconnect' => $followUp,
        'App\Livewire\Integrations\IntegrationListPage::ping' => $followUp,
        'App\Livewire\KnowledgeGraph\KnowledgeGraphBrowserPage::invalidateFact' => $followUp,
        'App\Livewire\KnowledgeGraph\KnowledgeGraphBrowserPage::updateFact' => $followUp,
        'App\Livewire\Memory\KnowledgeSourcesPage::ingest' => $followUp,
        'App\Livewire\Memory\KnowledgeUploadPanel::upload' => $followUp,
        'App\Livewire\Projects\ProjectKanbanPage::updateSortOrder' => $followUp,
        'App\Livewire\Settings\GlobalSettingsPage::addBlacklistEntry' => $deploymentGateOnly,
        'App\Livewire\Settings\GlobalSettingsPage::importSelectedServers' => $deploymentGateOnly,
        'App\Livewire\Settings\GlobalSettingsPage::removeBlacklistEntry' => $deploymentGateOnly,
        'App\Livewire\Settings\GlobalSettingsPage::saveAiRoutingSettings' => $followUp,
        'App\Livewire\Settings\GlobalSettingsPage::saveApprovalSettings' => $followUp,
        'App\Livewire\Settings\GlobalSettingsPage::saveAssistantLlm' => $followUp,
        'App\Livewire\Settings\GlobalSettingsPage::saveBudgetSettings' => $followUp,
        'App\Livewire\Settings\GlobalSettingsPage::saveDefaultLlm' => $followUp,
        'App\Livewire\Settings\GlobalSettingsPage::saveMediaAnalysisSettings' => $followUp,
        'App\Livewire\Settings\GlobalSettingsPage::savePlatformAiDefaults' => $followUp,
        'App\Livewire\Settings\GlobalSettingsPage::saveRateLimitSettings' => $followUp,
        'App\Livewire\Settings\GlobalSettingsPage::saveUpdateSettings' => $followUp,
        'App\Livewire\Settings\GlobalSettingsPage::toggleAgent' => $deploymentGateOnly,
        'App\Livewire\Settings\PluginsPage::togglePlugin' => $deploymentGateOnly,
        'App\Livewire\Settings\SecurityPolicyPanel::resetPolicy' => $deploymentGateOnly,
        'App\Livewire\Settings\SecurityPolicyPanel::save' => $deploymentGateOnly,
        'App\Livewire\Signals\BugReportDetailPage::delegateToAgent' => $followUp,
        'App\Livewire\Signals\BugReportDetailPage::submitAssign' => $followUp,
        'App\Livewire\Signals\BugReportDetailPage::updateStatus' => $followUp,
        'App\Livewire\Signals\BugReportListPage::reopen' => $followUp,
        'App\Livewire\Signals\ConnectorBindingsPage::block' => $followUp,
        'App\Livewire\Signals\ConnectorSetupPanel::open' => $followUp,
        'App\Livewire\Signals\SignalConnectorsPage::updateImapConnector' => $followUp,
        'App\Livewire\Skills\SkillDetailPage::cancelBenchmark' => $followUp,
        'App\Livewire\Skills\SkillPlayground::annotate' => $followUp,
        'App\Livewire\Teams\TeamSettingsPage::pingBridge' => $followUp,
        'App\Livewire\Teams\TeamSettingsPage::removeFalCredential' => $followUp,
        'App\Livewire\Teams\TeamSettingsPage::removeReplicateCredential' => $followUp,
        'App\Livewire\Teams\TeamSettingsPage::removeRunPodCredential' => $followUp,
        'App\Livewire\Teams\TeamSettingsPage::removeVastCredential' => $followUp,
        'App\Livewire\Teams\TeamSettingsPage::saveFalCredential' => $followUp,
        'App\Livewire\Teams\TeamSettingsPage::saveReplicateCredential' => $followUp,
        'App\Livewire\Teams\TeamSettingsPage::saveRunPodCredential' => $followUp,
        'App\Livewire\Teams\TeamSettingsPage::saveVastCredential' => $followUp,
        'App\Livewire\Tools\RegistryAdminPage::install' => $followUp,
        'App\Livewire\Websites\CreateWebsiteForm::submit' => $followUp,
        'App\Livewire\Workflows\EvaluationListPage::startRun' => $followUp,
        'App\Livewire\Workflows\WorkflowBuilderPage::validateGraph' => $followUp,
        'App\Livewire\Workflows\WorkflowDetailPage::duplicate' => $followUp,
        'App\Livewire\Workflows\WorkflowDetailPage::recalculateCost' => $followUp,
    ],
];
