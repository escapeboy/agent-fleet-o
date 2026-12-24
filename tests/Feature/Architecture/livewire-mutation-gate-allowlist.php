<?php

/*
 * Lists for LivewireMutationGateGuardTest. Do not add new methods here to get the
 * test green: gate them instead.
 */

$followUp = 'Known gap: no viewer check yet.';

return [
    // Own-account, pre-login or read-only methods that need no team gate.
    'exempt' => [
        'App\Livewire\AgentSessions\AgentSessionDetailPage::downloadExport' => 'Read-only export; execute() only builds the payload.',
        'App\Livewire\Crews\CrewDetailPage::downloadYaml' => 'Read-only export of a crew of the current team.',
        'App\Livewire\Profile\ConnectedAccountsForm::unlink' => 'Own account: removes the user\'s own social login.',
        'App\Livewire\Profile\UpdatePasswordForm::updatePassword' => 'Own account: changes the user\'s own password.',
        'App\Livewire\Setup\SetupPage::createAccount' => 'First-run setup, before any user exists.',
    ],

    // Known ungated methods left for a follow-up.
    'pending' => [
        'App\Livewire\AgentChat\AgentverseBrowsePage::install' => $followUp,
        'App\Livewire\AgentChat\ExternalAgentDetailPage::ping' => $followUp,
        'App\Livewire\AgentChat\ExternalAgentDetailPage::refreshManifest' => $followUp,
        'App\Livewire\Assistant\AssistantPanel::sendMessage' => $followUp,
        'App\Livewire\Chatbots\ChatbotKnowledgeBasePage::reindex' => $followUp,
        'App\Livewire\Integrations\IntegrationDetailPage::ping' => $followUp,
        'App\Livewire\Integrations\IntegrationDetailPage::reconnect' => $followUp,
        'App\Livewire\Integrations\IntegrationListPage::ping' => $followUp,
        'App\Livewire\KnowledgeGraph\KnowledgeGraphBrowserPage::invalidateFact' => $followUp,
        'App\Livewire\KnowledgeGraph\KnowledgeGraphBrowserPage::updateFact' => $followUp,
        'App\Livewire\Memory\KnowledgeSourcesPage::ingest' => $followUp,
        'App\Livewire\Memory\KnowledgeUploadPanel::upload' => $followUp,
        'App\Livewire\Projects\ProjectKanbanPage::updateSortOrder' => $followUp,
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
        'App\Livewire\Tools\RegistryAdminPage::install' => $followUp,
        'App\Livewire\Websites\CreateWebsiteForm::submit' => $followUp,
        'App\Livewire\Workflows\EvaluationListPage::startRun' => $followUp,
        'App\Livewire\Workflows\WorkflowBuilderPage::validateGraph' => $followUp,
        'App\Livewire\Workflows\WorkflowDetailPage::duplicate' => $followUp,
        'App\Livewire\Workflows\WorkflowDetailPage::recalculateCost' => $followUp,
    ],
];
