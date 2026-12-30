<?php

namespace App\Mcp\Servers;

use App\Domain\Workflow\Actions\ListMcpGatewayWorkflowsAction;
use App\Mcp\Concerns\BootstrapsMcpAuth;
use App\Mcp\Concerns\SupportsDualProtocolFormat;
use App\Mcp\Resources\AgentMonitorResource;
use App\Mcp\Resources\ApprovalsResource;
use App\Mcp\Resources\CrewExecutionResource;
use App\Mcp\Resources\DashboardResource;
use App\Mcp\Resources\ExperimentDetailResource;
use App\Mcp\Resources\WorkflowDagResource;
use App\Mcp\Services\ConnectorMcpRegistrar;
use App\Mcp\Services\ToolAutoDiscoverer;
use App\Mcp\Tools\A2ui\A2uiComponentCatalogTool;
use App\Mcp\Tools\A2ui\A2uiRenderSurfaceTool;
use App\Mcp\Tools\A2ui\A2uiValidateSurfaceTool;
use App\Mcp\Tools\Admin\AdminBillingApplyCreditTool;
use App\Mcp\Tools\Admin\AdminBillingRefundTool;
use App\Mcp\Tools\Admin\AdminSecurityOverviewTool;
use App\Mcp\Tools\Admin\AdminTeamBillingDetailTool;
use App\Mcp\Tools\Admin\AdminTeamSuspendTool;
use App\Mcp\Tools\Admin\AdminUserRevokeSessionsTool;
use App\Mcp\Tools\Admin\AdminUserSendPasswordResetTool;
use App\Mcp\Tools\Agent\AgentCloneTool;
use App\Mcp\Tools\Agent\AgentConfigHistoryTool;
use App\Mcp\Tools\Agent\AgentConstraintTemplatesTool;
use App\Mcp\Tools\Agent\AgentCostsTool;
use App\Mcp\Tools\Agent\AgentCreateTool;
use App\Mcp\Tools\Agent\AgentDeleteTool;
use App\Mcp\Tools\Agent\AgentDryRunTool;
use App\Mcp\Tools\Agent\AgentEquivocationResetTool;
use App\Mcp\Tools\Agent\AgentEquivocationStatusTool;
use App\Mcp\Tools\Agent\AgentExecutionMemoriesTool;
use App\Mcp\Tools\Agent\AgentExecutionsListTool;
use App\Mcp\Tools\Agent\AgentFeedbackListTool;
use App\Mcp\Tools\Agent\AgentFeedbackStatsTool;
use App\Mcp\Tools\Agent\AgentFeedbackSubmitTool;
use App\Mcp\Tools\Agent\AgentGetTool;
use App\Mcp\Tools\Agent\AgentHeartbeatRunNowTool;
use App\Mcp\Tools\Agent\AgentHeartbeatUpdateTool;
use App\Mcp\Tools\Agent\AgentHookCreateTool;
use App\Mcp\Tools\Agent\AgentHookDeleteTool;
use App\Mcp\Tools\Agent\AgentHookListTool;
use App\Mcp\Tools\Agent\AgentHookToggleTool;
use App\Mcp\Tools\Agent\AgentListTool;
use App\Mcp\Tools\Agent\AgentOptimizePromptTool;
use App\Mcp\Tools\Agent\AgentPolicyCreateTool;
use App\Mcp\Tools\Agent\AgentPolicyGetTool;
use App\Mcp\Tools\Agent\AgentPolicyListTool;
use App\Mcp\Tools\Agent\AgentPolicyRollbackTool;
use App\Mcp\Tools\Agent\AgentPolicyUpdateTool;
use App\Mcp\Tools\Agent\AgentResetSessionTool;
use App\Mcp\Tools\Agent\AgentResponseAuditListTool;
use App\Mcp\Tools\Agent\AgentRollbackConfigTool;
use App\Mcp\Tools\Agent\AgentRuntimeStateTool;
use App\Mcp\Tools\Agent\AgentSandboxTool;
use App\Mcp\Tools\Agent\AgentSetReasoningStrategyTool;
use App\Mcp\Tools\Agent\AgentSkillSyncTool;
use App\Mcp\Tools\Agent\AgentStrictModeSetTool;
use App\Mcp\Tools\Agent\AgentTemplatesListTool;
use App\Mcp\Tools\Agent\AgentToggleStatusTool;
use App\Mcp\Tools\Agent\AgentToolApprovalConfigureTool;
use App\Mcp\Tools\Agent\AgentToolDenySetTool;
use App\Mcp\Tools\Agent\AgentToolLockoutListTool;
use App\Mcp\Tools\Agent\AgentToolLockoutReleaseTool;
use App\Mcp\Tools\Agent\AgentToolLockoutSetTool;
use App\Mcp\Tools\Agent\AgentToolPermissionSetTool;
use App\Mcp\Tools\Agent\AgentToolSyncTool;
use App\Mcp\Tools\Agent\AgentUpdateIdentityTool;
use App\Mcp\Tools\Agent\AgentUpdateTool;
use App\Mcp\Tools\Agent\AgentWorkspaceContractGetTool;
use App\Mcp\Tools\Agent\AgentWorkspaceExportTool;
use App\Mcp\Tools\Agent\AgentWorkspaceImportTool;
use App\Mcp\Tools\AgentChatProtocol\A2aDiscoverTool;
use App\Mcp\Tools\AgentChatProtocol\A2aServerStatusTool;
use App\Mcp\Tools\AgentChatProtocol\AgentChatManifestPublishTool;
use App\Mcp\Tools\AgentChatProtocol\AgentChatManifestRevokeTool;
use App\Mcp\Tools\AgentChatProtocol\AgentChatSendTool;
use App\Mcp\Tools\AgentChatProtocol\AgentChatSessionGetTool;
use App\Mcp\Tools\AgentChatProtocol\AgentChatSessionsListTool;
use App\Mcp\Tools\AgentChatProtocol\AgentChatStructuredTool;
use App\Mcp\Tools\AgentChatProtocol\AgentverseInstallTool;
use App\Mcp\Tools\AgentChatProtocol\AgentverseSearchTool;
use App\Mcp\Tools\AgentChatProtocol\ExternalAgentCreateTool;
use App\Mcp\Tools\AgentChatProtocol\ExternalAgentDeleteTool;
use App\Mcp\Tools\AgentChatProtocol\ExternalAgentGetTool;
use App\Mcp\Tools\AgentChatProtocol\ExternalAgentListTool;
use App\Mcp\Tools\AgentChatProtocol\ExternalAgentPingTool;
use App\Mcp\Tools\AgentChatProtocol\ExternalAgentRefreshManifestTool;
use App\Mcp\Tools\AgentChatProtocol\ExternalAgentUpdateTool;
use App\Mcp\Tools\AgentSession\AgentSessionCancelTool;
use App\Mcp\Tools\AgentSession\AgentSessionEventsTool;
use App\Mcp\Tools\AgentSession\AgentSessionForkTool;
use App\Mcp\Tools\AgentSession\AgentSessionGetTool;
use App\Mcp\Tools\AgentSession\AgentSessionHandoffTool;
use App\Mcp\Tools\AgentSession\AgentSessionListTool;
use App\Mcp\Tools\AgentSession\AgentSessionReplayTool;
use App\Mcp\Tools\AgentSession\AgentSessionSleepTool;
use App\Mcp\Tools\AgentSession\AgentSessionStartTool;
use App\Mcp\Tools\AgentSession\AgentSessionWakeTool;
use App\Mcp\Tools\Approval\ActionProposalApproveTool;
use App\Mcp\Tools\Approval\ActionProposalExplainTool;
use App\Mcp\Tools\Approval\ActionProposalGetTool;
use App\Mcp\Tools\Approval\ActionProposalListTool;
use App\Mcp\Tools\Approval\ActionProposalRejectTool;
use App\Mcp\Tools\Approval\ApprovalApproveTool;
use App\Mcp\Tools\Approval\ApprovalCompleteHumanTaskTool;
use App\Mcp\Tools\Approval\ApprovalListTool;
use App\Mcp\Tools\Approval\ApprovalRejectTool;
use App\Mcp\Tools\Approval\ApprovalWebhookTool;
use App\Mcp\Tools\Approval\ListSecurityReviewsTool;
use App\Mcp\Tools\Approval\ResolveSecurityReviewTool;
use App\Mcp\Tools\Artifact\ArtifactContentTool;
use App\Mcp\Tools\Artifact\ArtifactDownloadTool;
use App\Mcp\Tools\Artifact\ArtifactGetTool;
use App\Mcp\Tools\Artifact\ArtifactListTool;
use App\Mcp\Tools\Assistant\AssistantAnnotateMessageTool;
use App\Mcp\Tools\Assistant\AssistantConversationClearTool;
use App\Mcp\Tools\Assistant\AssistantConversationCompactTool;
use App\Mcp\Tools\Assistant\AssistantConversationGetTool;
use App\Mcp\Tools\Assistant\AssistantConversationListTool;
use App\Mcp\Tools\Assistant\AssistantReviewConversationTool;
use App\Mcp\Tools\Assistant\AssistantSendMessageTool;
use App\Mcp\Tools\Audience\AudienceAddMemberTool;
use App\Mcp\Tools\Audience\AudienceCreateTool;
use App\Mcp\Tools\Audience\AudienceGetTool;
use App\Mcp\Tools\Audience\AudienceListTool;
use App\Mcp\Tools\Audience\AudienceUnsubscribeTool;
use App\Mcp\Tools\AuditConsole\AuditConsoleGetDecisionTool;
use App\Mcp\Tools\AuditConsole\AuditConsoleListDecisionsTool;
use App\Mcp\Tools\AuditConsole\AuditConsoleSettingsTool;
use App\Mcp\Tools\AuditConsole\AuditConsoleVerifyBundleTool;
use App\Mcp\Tools\Auth\SocialAccountListTool;
use App\Mcp\Tools\Auth\SocialAccountUnlinkTool;
use App\Mcp\Tools\Bitbucket\BitbucketPrCreateTool;
use App\Mcp\Tools\Bitbucket\BitbucketPrManageTool;
use App\Mcp\Tools\Bitbucket\BitbucketRepoReadFileTool;
use App\Mcp\Tools\Bitbucket\BitbucketRepoSearchTool;
use App\Mcp\Tools\Boruna\BorunaCapabilityListTool;
use App\Mcp\Tools\Boruna\BorunaEvidenceTool;
use App\Mcp\Tools\Boruna\BorunaRunTool;
use App\Mcp\Tools\Boruna\BorunaSkillManageTool;
use App\Mcp\Tools\Boruna\BorunaValidateTool;
use App\Mcp\Tools\Bridge\BridgeConnectTool;
use App\Mcp\Tools\Bridge\BridgeDisconnectTool;
use App\Mcp\Tools\Bridge\BridgeEndpointListTool;
use App\Mcp\Tools\Bridge\BridgeEndpointToggleTool;
use App\Mcp\Tools\Bridge\BridgeListTool;
use App\Mcp\Tools\Bridge\BridgePingTool;
use App\Mcp\Tools\Bridge\BridgeRenameTool;
use App\Mcp\Tools\Bridge\BridgeSetRoutingTool;
use App\Mcp\Tools\Bridge\BridgeStatusTool;
use App\Mcp\Tools\Bridge\BridgeUpdateUrlTool;
use App\Mcp\Tools\Broadcast\BroadcastApproveTool;
use App\Mcp\Tools\Broadcast\BroadcastCancelTool;
use App\Mcp\Tools\Broadcast\BroadcastCreateTool;
use App\Mcp\Tools\Broadcast\BroadcastGetTool;
use App\Mcp\Tools\Broadcast\BroadcastListTool;
use App\Mcp\Tools\Broadcast\BroadcastRequestApprovalTool;
use App\Mcp\Tools\Budget\BudgetAddCreditsTool;
use App\Mcp\Tools\Budget\BudgetCheckTool;
use App\Mcp\Tools\Budget\BudgetCostBreakdownTool;
use App\Mcp\Tools\Budget\BudgetForecastTool;
use App\Mcp\Tools\Budget\BudgetLedgerTool;
use App\Mcp\Tools\Budget\BudgetSummaryTool;
use App\Mcp\Tools\Budget\BudgetTransferTool;
use App\Mcp\Tools\Budget\UpstreamCreditRunwayTool;
use App\Mcp\Tools\Cache\SemanticCachePurgeTool;
use App\Mcp\Tools\Cache\SemanticCacheStatsTool;
use App\Mcp\Tools\Chatbot\ChatbotAnalyticsSummaryTool;
use App\Mcp\Tools\Chatbot\ChatbotAnswerCacheConfigureTool;
use App\Mcp\Tools\Chatbot\ChatbotAnswerCachePurgeTool;
use App\Mcp\Tools\Chatbot\ChatbotAnswerCacheStatsTool;
use App\Mcp\Tools\Chatbot\ChatbotCreateTool;
use App\Mcp\Tools\Chatbot\ChatbotDeleteTool;
use App\Mcp\Tools\Chatbot\ChatbotGetTool;
use App\Mcp\Tools\Chatbot\ChatbotKnowledgeSourceCreateTool;
use App\Mcp\Tools\Chatbot\ChatbotLearningEntriesListTool;
use App\Mcp\Tools\Chatbot\ChatbotListTool;
use App\Mcp\Tools\Chatbot\ChatbotSessionListTool;
use App\Mcp\Tools\Chatbot\ChatbotToggleStatusTool;
use App\Mcp\Tools\Chatbot\ChatbotTokenCreateTool;
use App\Mcp\Tools\Chatbot\ChatbotTokenRevokeTool;
use App\Mcp\Tools\Chatbot\ChatbotUpdateTool;
use App\Mcp\Tools\Codemode\CodemodeExecuteTool;
use App\Mcp\Tools\Codemode\CodemodeSearchTool;
use App\Mcp\Tools\Compute\ComputeManageTool;
use App\Mcp\Tools\ContextGitSync\ContextGitExportNowTool;
use App\Mcp\Tools\ContextGitSync\ContextGitSyncConfigureTool;
use App\Mcp\Tools\ContextGitSync\ContextGitSyncStatusTool;
use App\Mcp\Tools\Credential\CredentialAccessLogTool;
use App\Mcp\Tools\Credential\CredentialCreateTool;
use App\Mcp\Tools\Credential\CredentialDeleteTool;
use App\Mcp\Tools\Credential\CredentialGetTool;
use App\Mcp\Tools\Credential\CredentialListTool;
use App\Mcp\Tools\Credential\CredentialListVersionsTool;
use App\Mcp\Tools\Credential\CredentialOAuthFinalizeTool;
use App\Mcp\Tools\Credential\CredentialOAuthInitiateTool;
use App\Mcp\Tools\Credential\CredentialRollbackTool;
use App\Mcp\Tools\Credential\CredentialRotateTool;
use App\Mcp\Tools\Credential\CredentialSetDomainAllowlistTool;
use App\Mcp\Tools\Credential\CredentialUpdateTool;
use App\Mcp\Tools\Crew\CrewActivateTool;
use App\Mcp\Tools\Crew\CrewBeliefTrajectoryTool;
use App\Mcp\Tools\Crew\CrewBlackboardGetTool;
use App\Mcp\Tools\Crew\CrewBlackboardPostTool;
use App\Mcp\Tools\Crew\CrewBlackboardReadTool;
use App\Mcp\Tools\Crew\CrewCreateTool;
use App\Mcp\Tools\Crew\CrewDecisionListTool;
use App\Mcp\Tools\Crew\CrewDecisionRecordTool;
use App\Mcp\Tools\Crew\CrewDeleteTool;
use App\Mcp\Tools\Crew\CrewExecuteTool;
use App\Mcp\Tools\Crew\CrewExecutionPauseTool;
use App\Mcp\Tools\Crew\CrewExecutionResumeTool;
use App\Mcp\Tools\Crew\CrewExecutionShareEnableTool;
use App\Mcp\Tools\Crew\CrewExecutionShareRevokeTool;
use App\Mcp\Tools\Crew\CrewExecutionsListTool;
use App\Mcp\Tools\Crew\CrewExecutionStatusTool;
use App\Mcp\Tools\Crew\CrewExecutionTerminateTool;
use App\Mcp\Tools\Crew\CrewExecutionTrustModeTool;
use App\Mcp\Tools\Crew\CrewExportYamlTool;
use App\Mcp\Tools\Crew\CrewGenerateFromPromptTool;
use App\Mcp\Tools\Crew\CrewGetMessagesTool;
use App\Mcp\Tools\Crew\CrewGetTool;
use App\Mcp\Tools\Crew\CrewImportYamlTool;
use App\Mcp\Tools\Crew\CrewListTool;
use App\Mcp\Tools\Crew\CrewMemberRemoveTool;
use App\Mcp\Tools\Crew\CrewMemberSetModelOverrideTool;
use App\Mcp\Tools\Crew\CrewMemberUpdatePolicyTool;
use App\Mcp\Tools\Crew\CrewProposeRestructuringTool;
use App\Mcp\Tools\Crew\CrewSendMessageTool;
use App\Mcp\Tools\Crew\CrewUpdateTool;
use App\Mcp\Tools\Decision\DecisionAskTool;
use App\Mcp\Tools\Email\EmailTemplateCreateTool;
use App\Mcp\Tools\Email\EmailTemplateDeleteTool;
use App\Mcp\Tools\Email\EmailTemplateGenerateTool;
use App\Mcp\Tools\Email\EmailTemplateGetTool;
use App\Mcp\Tools\Email\EmailTemplateListTool;
use App\Mcp\Tools\Email\EmailTemplateUpdateTool;
use App\Mcp\Tools\Email\EmailThemeCreateTool;
use App\Mcp\Tools\Email\EmailThemeDeleteTool;
use App\Mcp\Tools\Email\EmailThemeGetTool;
use App\Mcp\Tools\Email\EmailThemeListTool;
use App\Mcp\Tools\Email\EmailThemeUpdateTool;
use App\Mcp\Tools\ErrorMode\ErrorModeAssignLeverTool;
use App\Mcp\Tools\ErrorMode\ErrorModeGetTool;
use App\Mcp\Tools\ErrorMode\ErrorModeListTool;
use App\Mcp\Tools\Evaluation\DriftSignalListTool;
use App\Mcp\Tools\Evaluation\EvaluationCurateFromAnnotationsTool;
use App\Mcp\Tools\Evaluation\EvaluationDatasetManageTool;
use App\Mcp\Tools\Evaluation\EvaluationMonitorSnapshotListTool;
use App\Mcp\Tools\Evaluation\EvaluationReplayDatasetTool;
use App\Mcp\Tools\Evaluation\EvaluationRunTool;
use App\Mcp\Tools\Evaluation\FlowEvaluationDatasetCreateTool;
use App\Mcp\Tools\Evaluation\FlowEvaluationResultsTool;
use App\Mcp\Tools\Evaluation\FlowEvaluationRunStartTool;
use App\Mcp\Tools\Evaluation\RegressionCaseAppendTool;
use App\Mcp\Tools\Evolution\EvolutionAnalyzeTool;
use App\Mcp\Tools\Evolution\EvolutionApplyTool;
use App\Mcp\Tools\Evolution\EvolutionApproveTool;
use App\Mcp\Tools\Evolution\EvolutionDeleteTool;
use App\Mcp\Tools\Evolution\EvolutionGetTool;
use App\Mcp\Tools\Evolution\EvolutionProposalListTool;
use App\Mcp\Tools\Evolution\EvolutionRejectTool;
use App\Mcp\Tools\Evolution\SkillEvolveTool;
use App\Mcp\Tools\Evolution\SkillMutationApplyTool;
use App\Mcp\Tools\Evolution\SkillMutationListTool;
use App\Mcp\Tools\Experiment\ExperimentActivityTimelineTool;
use App\Mcp\Tools\Experiment\ExperimentCheckpointsTool;
use App\Mcp\Tools\Experiment\ExperimentCompleteBuildingTool;
use App\Mcp\Tools\Experiment\ExperimentContextHealthTool;
use App\Mcp\Tools\Experiment\ExperimentCostTool;
use App\Mcp\Tools\Experiment\ExperimentCreateTool;
use App\Mcp\Tools\Experiment\ExperimentDiagnoseTool;
use App\Mcp\Tools\Experiment\ExperimentDoneJudgeRunTool;
use App\Mcp\Tools\Experiment\ExperimentGetTool;
use App\Mcp\Tools\Experiment\ExperimentKillTool;
use App\Mcp\Tools\Experiment\ExperimentListTool;
use App\Mcp\Tools\Experiment\ExperimentPauseTool;
use App\Mcp\Tools\Experiment\ExperimentProvenanceTool;
use App\Mcp\Tools\Experiment\ExperimentResumeFromCheckpointTool;
use App\Mcp\Tools\Experiment\ExperimentResumeTool;
use App\Mcp\Tools\Experiment\ExperimentRetryFromStepTool;
use App\Mcp\Tools\Experiment\ExperimentRetryTool;
use App\Mcp\Tools\Experiment\ExperimentSandboxFilesTool;
use App\Mcp\Tools\Experiment\ExperimentSearchHistoryTool;
use App\Mcp\Tools\Experiment\ExperimentShareTool;
use App\Mcp\Tools\Experiment\ExperimentSkipStageTool;
use App\Mcp\Tools\Experiment\ExperimentStageTelemetryTool;
use App\Mcp\Tools\Experiment\ExperimentStartTool;
use App\Mcp\Tools\Experiment\ExperimentSteerTool;
use App\Mcp\Tools\Experiment\ExperimentStepsTool;
use App\Mcp\Tools\Experiment\ExperimentTrajectoryTool;
use App\Mcp\Tools\Experiment\ExperimentUpdateTool;
use App\Mcp\Tools\Experiment\ExperimentValidTransitionsTool;
use App\Mcp\Tools\Experiment\PlanWithKnowledgeTool;
use App\Mcp\Tools\Experiment\ReasoningBankListTool;
use App\Mcp\Tools\Experiment\ReasoningBankSearchTool;
use App\Mcp\Tools\Experiment\UncertaintyEmitTool;
use App\Mcp\Tools\Experiment\UncertaintyResolveTool;
use App\Mcp\Tools\Experiment\WarmBuildGuardrailsStatusTool;
use App\Mcp\Tools\Experiment\WorkflowSnapshotListTool;
use App\Mcp\Tools\Experiment\WorklogAppendTool;
use App\Mcp\Tools\Experiment\WorklogReadTool;
use App\Mcp\Tools\FeatureFlag\FeatureArchiveTool;
use App\Mcp\Tools\FeatureFlag\FeatureListTool;
use App\Mcp\Tools\FeatureFlag\FeatureRolloutTool;
use App\Mcp\Tools\FeatureFlag\FeatureStatusTool;
use App\Mcp\Tools\FeatureFlag\FeatureToggleTool;
use App\Mcp\Tools\Feedback\FeedbackListTool;
use App\Mcp\Tools\Feedback\FeedbackUpdateTool;
use App\Mcp\Tools\FounderMode\FounderModeInstallTool;
use App\Mcp\Tools\FounderMode\FounderModeStatusTool;
use App\Mcp\Tools\Framework\FrameworkListTool;
use App\Mcp\Tools\GitRepository\CodeCallChainTool;
use App\Mcp\Tools\GitRepository\CodeImpactTool;
use App\Mcp\Tools\GitRepository\CodeSearchTool;
use App\Mcp\Tools\GitRepository\CodeSkimFileTool;
use App\Mcp\Tools\GitRepository\CodeStructureTool;
use App\Mcp\Tools\GitRepository\ExperimentRepoMapTool;
use App\Mcp\Tools\GitRepository\GitBranchCreateTool;
use App\Mcp\Tools\GitRepository\GitCommitTool;
use App\Mcp\Tools\GitRepository\GitFileListTool;
use App\Mcp\Tools\GitRepository\GitFileReadTool;
use App\Mcp\Tools\GitRepository\GitFileWriteTool;
use App\Mcp\Tools\GitRepository\GitPullRequestCreateTool;
use App\Mcp\Tools\GitRepository\GitPullRequestListTool;
use App\Mcp\Tools\GitRepository\GitRepositoryCreateTool;
use App\Mcp\Tools\GitRepository\GitRepositoryDeleteTool;
use App\Mcp\Tools\GitRepository\GitRepositoryGetTool;
use App\Mcp\Tools\GitRepository\GitRepositoryListTool;
use App\Mcp\Tools\GitRepository\GitRepositoryTestTool;
use App\Mcp\Tools\GitRepository\GitRepositoryUpdateTool;
use App\Mcp\Tools\GitRepository\RepoTestRatchetCheckTool;
use App\Mcp\Tools\Inbox\InboxListTool;
use App\Mcp\Tools\Inbox\InboxQueueCreateTool;
use App\Mcp\Tools\Inbox\InboxQueueDeleteTool;
use App\Mcp\Tools\Inbox\InboxQueueListTool;
use App\Mcp\Tools\Inbox\InboxRefineTriageTool;
use App\Mcp\Tools\Integration\ActivepiecesListPiecesTool;
use App\Mcp\Tools\Integration\ActivepiecesSyncTool;
use App\Mcp\Tools\Integration\IntegrationCapabilitiesTool;
use App\Mcp\Tools\Integration\IntegrationConnectTool;
use App\Mcp\Tools\Integration\IntegrationDisconnectTool;
use App\Mcp\Tools\Integration\IntegrationExecuteTool;
use App\Mcp\Tools\Integration\IntegrationListTool;
use App\Mcp\Tools\Integration\IntegrationPingTool;
use App\Mcp\Tools\Integration\IntegrationUpdateTool;
use App\Mcp\Tools\Knowledge\KnowledgeBaseCreateTool;
use App\Mcp\Tools\Knowledge\KnowledgeBaseDeleteTool;
use App\Mcp\Tools\Knowledge\KnowledgeBaseIngestTool;
use App\Mcp\Tools\Knowledge\KnowledgeBaseListTool;
use App\Mcp\Tools\Knowledge\KnowledgeBaseSearchTool;
use App\Mcp\Tools\Knowledge\KnowledgeListSourcesTool;
use App\Mcp\Tools\Knowledge\KnowledgeSyncNowTool;
use App\Mcp\Tools\Marketplace\MarketplaceAnalyticsTool;
use App\Mcp\Tools\Marketplace\MarketplaceBrowseTool;
use App\Mcp\Tools\Marketplace\MarketplaceCategoriesListTool;
use App\Mcp\Tools\Marketplace\MarketplaceInstallTool;
use App\Mcp\Tools\Marketplace\MarketplacePublishTool;
use App\Mcp\Tools\Marketplace\MarketplaceQualityReportTool;
use App\Mcp\Tools\Marketplace\MarketplaceRescanRiskTool;
use App\Mcp\Tools\Marketplace\MarketplaceReviewTool;
use App\Mcp\Tools\Marketplace\MarketplaceUnpublishTool;
use App\Mcp\Tools\Memory\MemoryAddTool;
use App\Mcp\Tools\Memory\MemoryAuditProposalsTool;
use App\Mcp\Tools\Memory\MemoryChunkReadTool;
use App\Mcp\Tools\Memory\MemoryContradictionsTool;
use App\Mcp\Tools\Memory\MemoryDeleteTool;
use App\Mcp\Tools\Memory\MemoryDriftStatusTool;
use App\Mcp\Tools\Memory\MemoryExportTool;
use App\Mcp\Tools\Memory\MemoryFeedbackTool;
use App\Mcp\Tools\Memory\MemoryForgetTool;
use App\Mcp\Tools\Memory\MemoryGetTool;
use App\Mcp\Tools\Memory\MemoryKeywordSearchTool;
use App\Mcp\Tools\Memory\MemoryListProposalsTool;
use App\Mcp\Tools\Memory\MemoryListRecentTool;
use App\Mcp\Tools\Memory\MemoryPromoteTool;
use App\Mcp\Tools\Memory\MemoryProposeTool;
use App\Mcp\Tools\Memory\MemoryRejectProposalTool;
use App\Mcp\Tools\Memory\MemoryRetrievalBenchmarkTool;
use App\Mcp\Tools\Memory\MemorySearchTool;
use App\Mcp\Tools\Memory\MemoryStatsTool;
use App\Mcp\Tools\Memory\MemoryUnifiedSearchTool;
use App\Mcp\Tools\Memory\MemoryUpdateTool;
use App\Mcp\Tools\Memory\MemoryUploadKnowledgeTool;
use App\Mcp\Tools\Memory\SupabaseProvisionMemoryTool;
use App\Mcp\Tools\Metrics\MetricTagValueTool;
use App\Mcp\Tools\Metrics\RocsSummaryTool;
use App\Mcp\Tools\Migration\MigrationDetectSchemaTool;
use App\Mcp\Tools\Migration\MigrationExecuteTool;
use App\Mcp\Tools\Migration\MigrationListTool;
use App\Mcp\Tools\Migration\MigrationStatusTool;
use App\Mcp\Tools\Orchestration\CrewCostEstimateTool;
use App\Mcp\Tools\Orchestration\OrchestrationRecommendTierTool;
use App\Mcp\Tools\Outbound\ConnectorConfigDeleteTool;
use App\Mcp\Tools\Outbound\ConnectorConfigGetTool;
use App\Mcp\Tools\Outbound\ConnectorConfigListTool;
use App\Mcp\Tools\Outbound\ConnectorConfigSaveTool;
use App\Mcp\Tools\Outbound\ConnectorConfigTestTool;
use App\Mcp\Tools\Outbound\NtfySendTool;
use App\Mcp\Tools\Outbound\OutboundProposalListTool;
use App\Mcp\Tools\Phoenix\LocalAgentTranscriptIngestTool;
use App\Mcp\Tools\Phoenix\PhoenixProjectListTool;
use App\Mcp\Tools\Phoenix\PhoenixSpanSearchTool;
use App\Mcp\Tools\Phoenix\PhoenixTraceGetTool;
use App\Mcp\Tools\Phoenix\PhoenixTraceListTool;
use App\Mcp\Tools\ProductGraph\ProductGraphChangesListTool;
use App\Mcp\Tools\ProductGraph\ProductGraphImpactTool;
use App\Mcp\Tools\ProductGraph\ProductGraphNodeTool;
use App\Mcp\Tools\ProductGraph\ProductGraphProposeTool;
use App\Mcp\Tools\ProductGraph\ProductGraphQueryTool;
use App\Mcp\Tools\ProductGraph\ProductGraphReviewTool;
use App\Mcp\Tools\Profile\ProfileConnectedAccountsTool;
use App\Mcp\Tools\Profile\ProfileGetTool;
use App\Mcp\Tools\Profile\ProfileTwoFactorStatusTool;
use App\Mcp\Tools\Profile\ProfileUpdateTool;
use App\Mcp\Tools\Project\ProjectActivateTool;
use App\Mcp\Tools\Project\ProjectArchiveTool;
use App\Mcp\Tools\Project\ProjectCancelRunTool;
use App\Mcp\Tools\Project\ProjectCloneTool;
use App\Mcp\Tools\Project\ProjectCreateTool;
use App\Mcp\Tools\Project\ProjectGetTool;
use App\Mcp\Tools\Project\ProjectHealthTool;
use App\Mcp\Tools\Project\ProjectHeartbeatConfigureTool;
use App\Mcp\Tools\Project\ProjectListTool;
use App\Mcp\Tools\Project\ProjectPauseTool;
use App\Mcp\Tools\Project\ProjectRestartTool;
use App\Mcp\Tools\Project\ProjectResumeTool;
use App\Mcp\Tools\Project\ProjectRunGetTool;
use App\Mcp\Tools\Project\ProjectRunListTool;
use App\Mcp\Tools\Project\ProjectScheduleManageTool;
use App\Mcp\Tools\Project\ProjectScheduleNlpTool;
use App\Mcp\Tools\Project\ProjectSnapshotCreateTool;
use App\Mcp\Tools\Project\ProjectSnapshotListTool;
use App\Mcp\Tools\Project\ProjectSnapshotRestoreTool;
use App\Mcp\Tools\Project\ProjectTriggerRunTool;
use App\Mcp\Tools\Project\ProjectUpdateTool;
use App\Mcp\Tools\RAGFlow\RagflowDatasetCreateTool;
use App\Mcp\Tools\RAGFlow\RagflowDatasetListTool;
use App\Mcp\Tools\RAGFlow\RagflowDocumentParseTool;
use App\Mcp\Tools\RAGFlow\RagflowDocumentUploadTool;
use App\Mcp\Tools\RAGFlow\RagflowKnowledgeGraphBuildTool;
use App\Mcp\Tools\RAGFlow\RagflowRaptorBuildTool;
use App\Mcp\Tools\RAGFlow\RagflowSearchTool;
use App\Mcp\Tools\Release\ReleaseAttachArtifactTool;
use App\Mcp\Tools\Release\ReleaseCreateTool;
use App\Mcp\Tools\Release\ReleaseGetTool;
use App\Mcp\Tools\Release\ReleaseListTool;
use App\Mcp\Tools\Release\ReleasePublishTool;
use App\Mcp\Tools\Release\ReleaseSigningKeyGenerateTool;
use App\Mcp\Tools\Release\ReleaseSigningKeyListTool;
use App\Mcp\Tools\Release\ReleaseSigningKeyRevokeTool;
use App\Mcp\Tools\Release\ReleaseSigningKeyRotateTool;
use App\Mcp\Tools\Release\ReleaseVerifySignatureTool;
use App\Mcp\Tools\Research\DeepResearchBenchmarkImportTool;
use App\Mcp\Tools\Research\DeepResearchBuildTool;
use App\Mcp\Tools\RunPod\RunPodManageTool;
use App\Mcp\Tools\Schema\SchemaDescribeTool;
use App\Mcp\Tools\Search\WebSearchTool;
use App\Mcp\Tools\Shared\ApiTokenManageTool;
use App\Mcp\Tools\Shared\ContactHealthScoreTool;
use App\Mcp\Tools\Shared\CustomEndpointManageTool;
use App\Mcp\Tools\Shared\LocalAgentCustomManageTool;
use App\Mcp\Tools\Shared\LocalAgentUsageGetTool;
use App\Mcp\Tools\Shared\LocalLlmTool;
use App\Mcp\Tools\Shared\ModelCatalogTool;
use App\Mcp\Tools\Shared\NotificationTool;
use App\Mcp\Tools\Shared\PluginManageTool;
use App\Mcp\Tools\Shared\PortkeyGatewayTool;
use App\Mcp\Tools\Shared\PushSubscriptionManageTool;
use App\Mcp\Tools\Shared\TeamAiFeaturesGetTool;
use App\Mcp\Tools\Shared\TeamAiFeaturesUpdateTool;
use App\Mcp\Tools\Shared\TeamByokCredentialManageTool;
use App\Mcp\Tools\Shared\TeamClaudeCodeVpsAccessTool;
use App\Mcp\Tools\Shared\TeamFeatureListTool;
use App\Mcp\Tools\Shared\TeamFeatureSetTool;
use App\Mcp\Tools\Shared\TeamGetTool;
use App\Mcp\Tools\Shared\TeamGraphGetTool;
use App\Mcp\Tools\Shared\TeamInviteMemberTool;
use App\Mcp\Tools\Shared\TeamKeyEscrowTool;
use App\Mcp\Tools\Shared\TeamMemberBudgetTool;
use App\Mcp\Tools\Shared\TeamMembersTool;
use App\Mcp\Tools\Shared\TeamModelAllowlistTool;
use App\Mcp\Tools\Shared\TeamObservabilityGetTool;
use App\Mcp\Tools\Shared\TeamObservabilityTestTool;
use App\Mcp\Tools\Shared\TeamObservabilityUpdateTool;
use App\Mcp\Tools\Shared\TeamRemoveMemberTool;
use App\Mcp\Tools\Shared\TeamUpdateMemberRoleTool;
use App\Mcp\Tools\Shared\TeamUpdateTool;
use App\Mcp\Tools\Shared\TermsAcceptanceHistoryTool;
use App\Mcp\Tools\Shared\TermsAcceptanceStatusTool;
use App\Mcp\Tools\Signal\AlertConnectorTool;
use App\Mcp\Tools\Signal\BugReportAddCommentTool;
use App\Mcp\Tools\Signal\BugReportConfirmResolutionTool;
use App\Mcp\Tools\Signal\BugReportDeleteTool;
use App\Mcp\Tools\Signal\BugReportDetailTool;
use App\Mcp\Tools\Signal\BugReportListTool;
use App\Mcp\Tools\Signal\BugReportProjectConfigTool;
use App\Mcp\Tools\Signal\BugReportResolveStackTool;
use App\Mcp\Tools\Signal\BugReportUpdateStatusTool;
use App\Mcp\Tools\Signal\ClearCueConnectorTool;
use App\Mcp\Tools\Signal\ConnectorBindingDeleteTool;
use App\Mcp\Tools\Signal\ConnectorBindingTool;
use App\Mcp\Tools\Signal\ConnectorSubscriptionTool;
use App\Mcp\Tools\Signal\ContactManageTool;
use App\Mcp\Tools\Signal\EmailReplyTool;
use App\Mcp\Tools\Signal\ForceReevaluateContactRiskTool;
use App\Mcp\Tools\Signal\GetContactRiskScoreTool;
use App\Mcp\Tools\Signal\HttpMonitorTool;
use App\Mcp\Tools\Signal\ImapMailboxTool;
use App\Mcp\Tools\Signal\InboundConnectorManageTool;
use App\Mcp\Tools\Signal\IntentScoreTool;
use App\Mcp\Tools\Signal\KgAddFactTool;
use App\Mcp\Tools\Signal\KgCommunityListTool;
use App\Mcp\Tools\Signal\KgCommunityRebuildTool;
use App\Mcp\Tools\Signal\KgCommunitySearchTool;
use App\Mcp\Tools\Signal\KgEdgeProvenanceTool;
use App\Mcp\Tools\Signal\KgEntityFactsTool;
use App\Mcp\Tools\Signal\KgGraphSearchTool;
use App\Mcp\Tools\Signal\KgInvalidateFactTool;
use App\Mcp\Tools\Signal\KgMergeEntitiesTool;
use App\Mcp\Tools\Signal\KgSearchTool;
use App\Mcp\Tools\Signal\KgSuggestMergesTool;
use App\Mcp\Tools\Signal\ListHighRiskContactsTool;
use App\Mcp\Tools\Signal\RouteMapLookupTool;
use App\Mcp\Tools\Signal\SearxngSearchTool;
use App\Mcp\Tools\Signal\SentryWatchdogRunTool;
use App\Mcp\Tools\Signal\SentryWatchdogStatusTool;
use App\Mcp\Tools\Signal\SignalAssignTool;
use App\Mcp\Tools\Signal\SignalGetTool;
use App\Mcp\Tools\Signal\SignalIngestTool;
use App\Mcp\Tools\Signal\SignalIntentReclassifyTool;
use App\Mcp\Tools\Signal\SignalListByRelevanceTool;
use App\Mcp\Tools\Signal\SignalListTool;
use App\Mcp\Tools\Signal\SignalRelevanceExplainTool;
use App\Mcp\Tools\Signal\SignalSetRelevanceThresholdTool;
use App\Mcp\Tools\Signal\SlackConnectorTool;
use App\Mcp\Tools\Signal\SourceMapUploadTool;
use App\Mcp\Tools\Signal\SupabaseConnectorTool;
use App\Mcp\Tools\Signal\TicketConnectorTool;
use App\Mcp\Tools\Signal\WebclawCrawlTool;
use App\Mcp\Tools\Signal\WebclawScrapeTool;
use App\Mcp\Tools\Simulation\SimulationCreateTool;
use App\Mcp\Tools\Simulation\SimulationGetTool;
use App\Mcp\Tools\Simulation\SimulationPersonasGenerateTool;
use App\Mcp\Tools\Simulation\SimulationRunTool;
use App\Mcp\Tools\Skill\BrowserSkillTool;
use App\Mcp\Tools\Skill\CodeExecutionTool;
use App\Mcp\Tools\Skill\GuardrailTool;
use App\Mcp\Tools\Skill\MultiModelConsensusTool;
use App\Mcp\Tools\Skill\SkillAnnotateTool;
use App\Mcp\Tools\Skill\SkillAutoGenerateRunTool;
use App\Mcp\Tools\Skill\SkillBenchmarkCancelTool;
use App\Mcp\Tools\Skill\SkillBenchmarkListTool;
use App\Mcp\Tools\Skill\SkillBenchmarkStartTool;
use App\Mcp\Tools\Skill\SkillBenchmarkStatusTool;
use App\Mcp\Tools\Skill\SkillCloneTool;
use App\Mcp\Tools\Skill\SkillCreateTool;
use App\Mcp\Tools\Skill\SkillDegradationReportTool;
use App\Mcp\Tools\Skill\SkillDeleteTool;
use App\Mcp\Tools\Skill\SkillExportAgentSkillsTool;
use App\Mcp\Tools\Skill\SkillGenerateImprovementTool;
use App\Mcp\Tools\Skill\SkillGetTool;
use App\Mcp\Tools\Skill\SkillImportAgentSkillsTool;
use App\Mcp\Tools\Skill\SkillImportGitHubTool;
use App\Mcp\Tools\Skill\SkillLiftEvalTool;
use App\Mcp\Tools\Skill\SkillLineageTool;
use App\Mcp\Tools\Skill\SkillLintTool;
use App\Mcp\Tools\Skill\SkillListTool;
use App\Mcp\Tools\Skill\SkillPlaygroundTestTool;
use App\Mcp\Tools\Skill\SkillQualityTool;
use App\Mcp\Tools\Skill\SkillSearchTool;
use App\Mcp\Tools\Skill\SkillTrajectoryExtractTool;
use App\Mcp\Tools\Skill\SkillUpdateTool;
use App\Mcp\Tools\Skill\SkillVersionsTool;
use App\Mcp\Tools\Skill\SupabaseEdgeFunctionSkillTool;
use App\Mcp\Tools\System\AuditChainVerifyTool;
use App\Mcp\Tools\System\AuditLogTool;
use App\Mcp\Tools\System\BlacklistManageTool;
use App\Mcp\Tools\System\ComplianceEuAiActReportTool;
use App\Mcp\Tools\System\DashboardKpisTool;
use App\Mcp\Tools\System\GlobalSettingsUpdateTool;
use App\Mcp\Tools\System\InspectDiffCommentsTool;
use App\Mcp\Tools\System\LangfuseConfigTool;
use App\Mcp\Tools\System\LoopDetectionStatusTool;
use App\Mcp\Tools\System\MetricsAggregationsTool;
use App\Mcp\Tools\System\MetricsModelComparisonTool;
use App\Mcp\Tools\System\SecretProxyStatusTool;
use App\Mcp\Tools\System\SecretScanFindingsTool;
use App\Mcp\Tools\System\SecurityPolicyManageTool;
use App\Mcp\Tools\System\ShadowTrafficSummaryTool;
use App\Mcp\Tools\System\SystemDiscoveryGetTool;
use App\Mcp\Tools\System\SystemHealthTool;
use App\Mcp\Tools\System\SystemRecentErrorsTool;
use App\Mcp\Tools\System\SystemVersionCheckTool;
use App\Mcp\Tools\System\TeamHaltTool;
use App\Mcp\Tools\Telegram\TelegramBotTool;
use App\Mcp\Tools\Testing\TestSuiteGetTool;
use App\Mcp\Tools\Testing\TestSuiteListTool;
use App\Mcp\Tools\Tool\BrowserHarnessRunTool;
use App\Mcp\Tools\Tool\McpRegistryCreateTool;
use App\Mcp\Tools\Tool\McpRegistryInstallTool;
use App\Mcp\Tools\Tool\McpRegistryListTool;
use App\Mcp\Tools\Tool\ToolActivateTool;
use App\Mcp\Tools\Tool\ToolBashPolicyTool;
use App\Mcp\Tools\Tool\ToolCreateTool;
use App\Mcp\Tools\Tool\ToolDeactivateTool;
use App\Mcp\Tools\Tool\ToolDefinitionChangesTool;
use App\Mcp\Tools\Tool\ToolDeleteTool;
use App\Mcp\Tools\Tool\ToolDiscoverMcpTool;
use App\Mcp\Tools\Tool\ToolEmbeddingManageTool;
use App\Mcp\Tools\Tool\ToolEmbeddingSearchTool;
use App\Mcp\Tools\Tool\ToolFederationEnableTool;
use App\Mcp\Tools\Tool\ToolFederationGroupCreateTool;
use App\Mcp\Tools\Tool\ToolFederationGroupListTool;
use App\Mcp\Tools\Tool\ToolFederationStatusTool;
use App\Mcp\Tools\Tool\ToolGetTool;
use App\Mcp\Tools\Tool\ToolImportMcpTool;
use App\Mcp\Tools\Tool\ToolListTool;
use App\Mcp\Tools\Tool\ToolMiddlewareConfigTool;
use App\Mcp\Tools\Tool\ToolMiddlewareListTool;
use App\Mcp\Tools\Tool\ToolPoolListTool;
use App\Mcp\Tools\Tool\ToolProbeRemoteMcpTool;
use App\Mcp\Tools\Tool\ToolProfileListTool;
use App\Mcp\Tools\Tool\ToolSearchTool;
use App\Mcp\Tools\Tool\ToolsetCreateTool;
use App\Mcp\Tools\Tool\ToolsetDeleteTool;
use App\Mcp\Tools\Tool\ToolsetGetTool;
use App\Mcp\Tools\Tool\ToolsetListTool;
use App\Mcp\Tools\Tool\ToolsetUpdateTool;
use App\Mcp\Tools\Tool\ToolSshFingerprintsTool;
use App\Mcp\Tools\Tool\ToolTemplateManageTool;
use App\Mcp\Tools\Tool\ToolUpdateTool;
use App\Mcp\Tools\Trigger\TriggerRuleCreateTool;
use App\Mcp\Tools\Trigger\TriggerRuleDeleteTool;
use App\Mcp\Tools\Trigger\TriggerRuleGetTool;
use App\Mcp\Tools\Trigger\TriggerRuleListTool;
use App\Mcp\Tools\Trigger\TriggerRuleTestTool;
use App\Mcp\Tools\Trigger\TriggerRuleUpdateTool;
use App\Mcp\Tools\VoiceSession\VoiceSessionCreateTool;
use App\Mcp\Tools\VoiceSession\VoiceSessionEndTool;
use App\Mcp\Tools\VoiceSession\VoiceSessionListTool;
use App\Mcp\Tools\VoiceSession\VoiceSessionTranscriptTool;
use App\Mcp\Tools\Webhook\WebhookCreateTool;
use App\Mcp\Tools\Webhook\WebhookDeleteTool;
use App\Mcp\Tools\Webhook\WebhookGetTool;
use App\Mcp\Tools\Webhook\WebhookListTool;
use App\Mcp\Tools\Webhook\WebhookTestTool;
use App\Mcp\Tools\Webhook\WebhookUpdateTool;
use App\Mcp\Tools\Website\WebsiteAnalyticsTool;
use App\Mcp\Tools\Website\WebsiteAssignCrewTool;
use App\Mcp\Tools\Website\WebsiteCreateTool;
use App\Mcp\Tools\Website\WebsiteDeleteTool;
use App\Mcp\Tools\Website\WebsiteDeploymentListTool;
use App\Mcp\Tools\Website\WebsiteDeployTool;
use App\Mcp\Tools\Website\WebsiteExecuteCommandTool;
use App\Mcp\Tools\Website\WebsiteExportTool;
use App\Mcp\Tools\Website\WebsiteGenerateTool;
use App\Mcp\Tools\Website\WebsiteGetTool;
use App\Mcp\Tools\Website\WebsiteListTool;
use App\Mcp\Tools\Website\WebsitePageCreateTool;
use App\Mcp\Tools\Website\WebsitePageGetTool;
use App\Mcp\Tools\Website\WebsitePageListTool;
use App\Mcp\Tools\Website\WebsitePagePublishTool;
use App\Mcp\Tools\Website\WebsitePageUnpublishTool;
use App\Mcp\Tools\Website\WebsitePageUpdateTool;
use App\Mcp\Tools\Website\WebsiteUnpublishTool;
use App\Mcp\Tools\Website\WebsiteUpdateTool;
use App\Mcp\Tools\Workflow\ClassifyPrTierTool;
use App\Mcp\Tools\Workflow\WorkflowActivateTool;
use App\Mcp\Tools\Workflow\WorkflowCompensationRunsTool;
use App\Mcp\Tools\Workflow\WorkflowCreateTool;
use App\Mcp\Tools\Workflow\WorkflowDeactivateTool;
use App\Mcp\Tools\Workflow\WorkflowDeleteTool;
use App\Mcp\Tools\Workflow\WorkflowDisableGatewayTool;
use App\Mcp\Tools\Workflow\WorkflowDuplicateTool;
use App\Mcp\Tools\Workflow\WorkflowEdgeAddTool;
use App\Mcp\Tools\Workflow\WorkflowEdgeDeleteTool;
use App\Mcp\Tools\Workflow\WorkflowEnableGatewayTool;
use App\Mcp\Tools\Workflow\WorkflowEstimateCostTool;
use App\Mcp\Tools\Workflow\WorkflowExecutionChainTool;
use App\Mcp\Tools\Workflow\WorkflowExportPolicyTool;
use App\Mcp\Tools\Workflow\WorkflowExportTool;
use App\Mcp\Tools\Workflow\WorkflowExportYamlTool;
use App\Mcp\Tools\Workflow\WorkflowGatewayTool;
use App\Mcp\Tools\Workflow\WorkflowGenerateTool;
use App\Mcp\Tools\Workflow\WorkflowGetTool;
use App\Mcp\Tools\Workflow\WorkflowImportTool;
use App\Mcp\Tools\Workflow\WorkflowImportYamlTool;
use App\Mcp\Tools\Workflow\WorkflowListGatewayToolsTool;
use App\Mcp\Tools\Workflow\WorkflowListTool;
use App\Mcp\Tools\Workflow\WorkflowNodeAddTool;
use App\Mcp\Tools\Workflow\WorkflowNodeDeleteTool;
use App\Mcp\Tools\Workflow\WorkflowNodeUpdateTool;
use App\Mcp\Tools\Workflow\WorkflowSaveGraphTool;
use App\Mcp\Tools\Workflow\WorkflowSetCompensationNodeTool;
use App\Mcp\Tools\Workflow\WorkflowSimulateTool;
use App\Mcp\Tools\Workflow\WorkflowSuggestionTool;
use App\Mcp\Tools\Workflow\WorkflowTimeGateTool;
use App\Mcp\Tools\Workflow\WorkflowUpdateTool;
use App\Mcp\Tools\Workflow\WorkflowValidateTool;
use App\Mcp\Tools\WorldModel\WorldModelGetTool;
use App\Mcp\Tools\WorldModel\WorldModelRebuildTool;
use Laravel\Mcp\Server;

class AgentFleetServer extends Server
{
    use BootstrapsMcpAuth;
    use SupportsDualProtocolFormat;

    protected string $name = 'FleetQ';

    protected string $version = '1.13.0';

    // Return all tools in a single page — MCP clients like Claude.ai/Codex/Barsy bug-fix-agent
    // don't follow cursors. 1000 covers the current ~540 registered tools with headroom.
    public int $defaultPaginationLength = 1000;

    public int $maxPaginationLength = 1000;

    protected string $instructions = <<<'INSTRUCTIONS'
        FleetQ — AI Agent Mission Control Platform (Laravel 12, multi-tenant, event-driven pipeline)

        DOMAINS — use prefix to navigate to the right tool group:
        agent_*       AI agent CRUD, execution, config history, rollback, runtime state, templates
        experiment_*  Pipeline execution — 20-state machine: draft→scoring→planning→building→executing→completed/killed
        workflow_*    Visual DAG builder — node types: start/end/agent/conditional/human_task/switch/dynamic_fork/do_while
        project_*     Continuous & one-shot projects with scheduling and runs
        crew_*        Multi-agent team execution (hierarchical or sequential process)
        skill_*       Reusable AI building blocks: llm/connector/rule/hybrid/guardrail types
        tool_*        External tools: mcp_stdio/mcp_http/built_in (bash/filesystem/browser)
        credential_*  Encrypted service credentials: api_key/oauth2/bearer_token/basic_auth/custom
        approval_*    Human-in-the-loop: approve/reject decisions, human task forms, webhooks
        signal_*      Inbound signals: webhook/rss/manual connectors, contacts, intent scoring
        budget_*      Credit tracking (1 credit = $0.001 USD), forecast, check before execution
        memory_*      Persistent semantic memory with vector search across agent sessions
        artifact_*    Versioned outputs from experiments, crews, and projects
        outbound_*    Delivery channels: email, Telegram, Slack, webhook
        trigger_*     Event-driven automation rules with condition evaluator
        integration_* Third-party service connections with capability discovery
        marketplace_* Browse, publish, and install skills/agents/workflows
        bridge_*      Local agent relay — connects Claude Code, Codex, Kiro on remote machines
        kg_*          Knowledge graph: entities, typed facts, semantic search (signal_* group)
        evolution_*   AI-suggested agent improvement proposals — apply or reject
        system_*      Health, KPI dashboard, audit log, global settings
        email_*       Email templates + themes with AI generation
        chatbot_*     Embeddable chat widgets with session analytics and learning
        git_*         Git repository management for agent codebases
        team_*        Members, BYOK LLM keys, API tokens, team settings
        assistant_*   Conversational AI assistant — send messages, manage conversations
        voice_session_* LiveKit real-time voice sessions — create/list/end/transcript

        SEQUENCING — order matters:
        1. Before executing: call budget_check — experiments and crews consume credits
        2. Experiments: call experiment_valid_transitions before experiment_transition to see allowed next states
        3. Workflows: must have status="active" before execution — call workflow_activate first if draft/archived
        4. Agents: must have status="active" to run — call agent_toggle_status to enable if disabled
        5. Human tasks: read the form_schema from approval_list first, then approval_complete_human_task
        6. Credentials: never returned in full after creation — use credential_rotate to update secrets

        CONSTRAINTS:
        - All operations are scoped to the authenticated team (team_id is implicit — never pass it)
        - All IDs are UUID v7 strings (e.g. "018e4b2a-7c3f-7000-9b1a-000000000001")
        - Pagination: limit (default 20, max 100) + cursor (opaque token from previous response's next_cursor)
        - Experiment states are a strict state machine — invalid transitions return a validation error
        - Credential secret values are write-only — read operations never return secret data

        SELF-CORRECTION:
        - On tool errors: read the returned message field — it contains corrective guidance
        - Experiment stuck: use experiment_valid_transitions to see what transitions are currently allowed
        - Budget error: call budget_check to inspect remaining credits and reservation state
        - Not sure which tool: start with {domain}_list to orient, then {domain}_get for details
        INSTRUCTIONS;

    protected function boot(): void
    {
        $this->bootDualProtocolFormat();
        $this->bootstrapMcpAuth();

        // Auto-discover Tool classes from `app/Mcp/Tools/**`. Catches files added
        // to the filesystem but missing from the curated $tools array — the array
        // is now redundant for correctness and kept only as documentation of the
        // intended tool taxonomy. Discovery is wrapped in a try/catch so a
        // reflection failure on one tool can't break the whole server boot.
        try {
            $discovered = app(ToolAutoDiscoverer::class)->discover();
            $existing = array_flip(array_filter($this->tools, 'is_string'));
            foreach ($discovered as $toolClass) {
                if (! isset($existing[$toolClass])) {
                    $this->tools[] = $toolClass;
                    $existing[$toolClass] = true;
                }
            }
        } catch (\Throwable $e) {
            \Log::warning('AgentFleetServer: tool auto-discovery skipped', ['error' => $e->getMessage()]);
        }

        // Append plugin-contributed MCP tools (registered via FleetPluginServiceProvider::$mcpTools)
        foreach (app('fleet.mcp.tool_classes') as $toolClass) {
            if (! in_array($toolClass, $this->tools, true)) {
                $this->tools[] = $toolClass;
            }
        }

        // Trendshift top-5 sprint, build #3: Activepieces-inspired auto-MCP for opt-in connectors.
        // Discovers tagged services implementing AutoRegistersAsMcpTool and synthesises a Tool
        // subclass per connector. Falls back silently if the service isn't bound yet (e.g. partial test boot).
        try {
            $existing = [];
            foreach ($this->tools as $cls) {
                if (is_string($cls) && class_exists($cls)) {
                    try {
                        $existing[(new $cls)->name()] = true;
                    } catch (\Throwable) {
                        // Skip tools that can't be instantiated for name comparison.
                    }
                }
            }
            foreach (app(ConnectorMcpRegistrar::class)->discoverToolClasses() as $synthCls) {
                $name = (new $synthCls)->name();
                if (! isset($existing[$name])) {
                    $this->tools[] = $synthCls;
                    $existing[$name] = true;
                }
            }
        } catch (\Throwable $e) {
            \Log::warning('AgentFleetServer: synthetic connector MCP discovery skipped', ['error' => $e->getMessage()]);
        }

        // Dynamically register each MCP-exposed workflow as a named gateway tool.
        // ServerContext supports both class-string and Tool instances.
        // Only the calling team's workflows are registered, so clients never see
        // other teams' workflow names or descriptions.
        try {
            $teamId = (app()->bound('mcp.team_id') ? app('mcp.team_id') : null) ?? auth()->user()?->current_team_id;
            $exposed = app(ListMcpGatewayWorkflowsAction::class)->execute($teamId ? (string) $teamId : null);

            foreach ($exposed as $workflow) {
                $this->tools[] = app(WorkflowGatewayTool::class, ['workflow' => $workflow]);
            }
        } catch (\Throwable) {
            // Silently skip if DB is unavailable (e.g. during migrations or tests)
        }
    }

    protected array $tools = [
        // Agent Chat Protocol (14) — peer-to-peer agent interop (ASI1 + A2A)
        ExternalAgentListTool::class,
        ExternalAgentGetTool::class,
        ExternalAgentCreateTool::class,
        ExternalAgentUpdateTool::class,
        ExternalAgentDeleteTool::class,
        ExternalAgentRefreshManifestTool::class,
        A2aDiscoverTool::class,
        A2aServerStatusTool::class,
        ExternalAgentPingTool::class,
        AgentChatSendTool::class,
        AgentChatStructuredTool::class,
        AgentChatManifestPublishTool::class,
        AgentChatManifestRevokeTool::class,
        AgentChatSessionsListTool::class,
        AgentChatSessionGetTool::class,
        AgentverseSearchTool::class,
        AgentverseInstallTool::class,

        // Agent (23)
        AgentListTool::class,
        AgentPolicyListTool::class,
        AgentPolicyGetTool::class,
        AgentPolicyCreateTool::class,
        AgentPolicyUpdateTool::class,
        AgentPolicyRollbackTool::class,
        AgentToolLockoutSetTool::class,
        AgentToolLockoutListTool::class,
        AgentToolLockoutReleaseTool::class,
        AgentGetTool::class,
        AgentCreateTool::class,
        AgentUpdateTool::class,
        AgentToggleStatusTool::class,
        AgentEquivocationStatusTool::class,
        AgentEquivocationResetTool::class,
        AgentSetReasoningStrategyTool::class,
        AgentTemplatesListTool::class,
        AgentConstraintTemplatesTool::class,
        AgentSkillSyncTool::class,
        AgentToolSyncTool::class,
        AgentFeedbackSubmitTool::class,
        AgentFeedbackListTool::class,
        AgentFeedbackStatsTool::class,
        AgentDeleteTool::class,
        AgentDryRunTool::class,
        AgentConfigHistoryTool::class,
        AgentRollbackConfigTool::class,
        AgentOptimizePromptTool::class,
        AgentRuntimeStateTool::class,
        AgentWorkspaceContractGetTool::class,
        AgentResetSessionTool::class,
        AgentSandboxTool::class,
        AgentToolDenySetTool::class,
        AgentHeartbeatUpdateTool::class,
        AgentHeartbeatRunNowTool::class,
        AgentHookListTool::class,
        AgentHookCreateTool::class,
        AgentHookToggleTool::class,
        AgentHookDeleteTool::class,
        AgentUpdateIdentityTool::class,
        AgentToolApprovalConfigureTool::class,
        AgentWorkspaceExportTool::class,
        AgentWorkspaceImportTool::class,
        AgentExecutionMemoriesTool::class,
        AgentStrictModeSetTool::class,
        AgentResponseAuditListTool::class,
        AgentToolPermissionSetTool::class,
        AgentCloneTool::class,
        AgentExecutionsListTool::class,
        AgentCostsTool::class,

        // Evolution (10)
        EvolutionProposalListTool::class,
        EvolutionAnalyzeTool::class,
        EvolutionApproveTool::class,
        EvolutionApplyTool::class,
        EvolutionRejectTool::class,
        EvolutionGetTool::class,
        EvolutionDeleteTool::class,
        SkillEvolveTool::class,
        SkillMutationListTool::class,
        SkillMutationApplyTool::class,

        // Simulation (4)
        SimulationCreateTool::class,
        SimulationPersonasGenerateTool::class,
        SimulationRunTool::class,
        SimulationGetTool::class,

        // Crew (27)
        CrewListTool::class,
        CrewGetTool::class,
        CrewDecisionRecordTool::class,
        CrewDecisionListTool::class,
        CrewCreateTool::class,
        CrewUpdateTool::class,
        CrewExecuteTool::class,
        CrewExecutionStatusTool::class,
        CrewExecutionTrustModeTool::class,
        CrewExecutionPauseTool::class,
        CrewExecutionResumeTool::class,
        CrewExecutionTerminateTool::class,
        CrewExecutionShareEnableTool::class,
        CrewExecutionShareRevokeTool::class,
        CrewExecutionsListTool::class,
        CrewSendMessageTool::class,
        CrewGetMessagesTool::class,
        CrewMemberUpdatePolicyTool::class,
        CrewMemberSetModelOverrideTool::class,
        CrewGenerateFromPromptTool::class,
        CrewProposeRestructuringTool::class,
        CrewActivateTool::class,
        CrewDeleteTool::class,
        CrewMemberRemoveTool::class,
        CrewBlackboardPostTool::class,
        CrewBlackboardReadTool::class,
        CrewBeliefTrajectoryTool::class,
        CrewExportYamlTool::class,
        CrewImportYamlTool::class,

        // Experiment (16)
        ExperimentListTool::class,
        ExperimentGetTool::class,
        ExperimentCreateTool::class,
        ExperimentDiagnoseTool::class,
        ExperimentActivityTimelineTool::class,
        ExperimentSandboxFilesTool::class,
        ExperimentStartTool::class,
        ExperimentPauseTool::class,
        ExperimentResumeTool::class,
        ExperimentSteerTool::class,
        ExperimentRetryTool::class,
        ExperimentRetryFromStepTool::class,
        ExperimentResumeFromCheckpointTool::class,
        ExperimentStageTelemetryTool::class,
        ExperimentKillTool::class,
        ExperimentCompleteBuildingTool::class,
        ExperimentValidTransitionsTool::class,
        ExperimentCostTool::class,
        ExperimentProvenanceTool::class,
        ExperimentStepsTool::class,
        ExperimentShareTool::class,
        ExperimentSearchHistoryTool::class,
        ExperimentContextHealthTool::class,
        WarmBuildGuardrailsStatusTool::class,
        ExperimentSkipStageTool::class,
        ExperimentDoneJudgeRunTool::class,
        ExperimentUpdateTool::class,
        ExperimentTrajectoryTool::class,
        WorkflowSnapshotListTool::class,
        UncertaintyEmitTool::class,
        UncertaintyResolveTool::class,
        WorklogAppendTool::class,
        WorklogReadTool::class,
        PlanWithKnowledgeTool::class,
        ReasoningBankSearchTool::class,

        // Skill (22)
        SkillListTool::class,
        SkillGetTool::class,
        SkillCreateTool::class,
        SkillUpdateTool::class,
        SkillDeleteTool::class,
        SkillVersionsTool::class,
        SkillQualityTool::class,
        SkillLiftEvalTool::class,
        SkillLintTool::class,
        SkillSearchTool::class,
        SkillLineageTool::class,
        SkillDegradationReportTool::class,
        GuardrailTool::class,
        MultiModelConsensusTool::class,
        CodeExecutionTool::class,
        BrowserSkillTool::class,
        SupabaseEdgeFunctionSkillTool::class,
        SkillPlaygroundTestTool::class,
        SkillAnnotateTool::class,
        SkillGenerateImprovementTool::class,
        SkillBenchmarkStartTool::class,
        SkillBenchmarkStatusTool::class,
        SkillBenchmarkCancelTool::class,
        SkillBenchmarkListTool::class,
        SkillAutoGenerateRunTool::class,
        SkillCloneTool::class,
        SkillTrajectoryExtractTool::class,
        SkillExportAgentSkillsTool::class,
        SkillImportAgentSkillsTool::class,
        SkillImportGitHubTool::class,

        // Tool (25) — Browser Harness (build #4)
        BrowserHarnessRunTool::class,
        ToolListTool::class,
        ToolGetTool::class,
        ToolCreateTool::class,
        ToolUpdateTool::class,
        ToolDeleteTool::class,
        ToolActivateTool::class,
        ToolDeactivateTool::class,
        ToolDiscoverMcpTool::class,
        ToolImportMcpTool::class,
        ToolProbeRemoteMcpTool::class,
        ToolDefinitionChangesTool::class,
        // Platform-curated MCP server registry (Agentforce-borrowed sprint 2026-05-28)
        McpRegistryListTool::class,
        McpRegistryCreateTool::class,
        McpRegistryInstallTool::class,
        ToolSshFingerprintsTool::class,
        ToolBashPolicyTool::class,
        ToolEmbeddingManageTool::class,
        ToolEmbeddingSearchTool::class,
        ToolPoolListTool::class,
        ToolFederationStatusTool::class,
        ToolFederationEnableTool::class,
        ToolFederationGroupListTool::class,
        ToolFederationGroupCreateTool::class,
        ToolProfileListTool::class,
        ToolSearchTool::class,
        ToolMiddlewareListTool::class,
        ToolMiddlewareConfigTool::class,
        ToolTemplateManageTool::class,
        ToolsetListTool::class,
        ToolsetGetTool::class,
        ToolsetCreateTool::class,
        ToolsetUpdateTool::class,
        ToolsetDeleteTool::class,

        // Credential (12)
        CredentialListTool::class,
        CredentialGetTool::class,
        CredentialCreateTool::class,
        CredentialUpdateTool::class,
        CredentialDeleteTool::class,
        CredentialRotateTool::class,
        CredentialOAuthInitiateTool::class,
        CredentialOAuthFinalizeTool::class,
        CredentialListVersionsTool::class,
        CredentialRollbackTool::class,
        CredentialSetDomainAllowlistTool::class,
        CredentialAccessLogTool::class,

        // Release (5) — versioned artifact bundles
        ReleaseListTool::class,
        ReleaseGetTool::class,
        ReleaseCreateTool::class,
        ReleasePublishTool::class,
        ReleaseAttachArtifactTool::class,

        // Release crypto (5) — Ed25519 signing
        ReleaseSigningKeyListTool::class,
        ReleaseSigningKeyGenerateTool::class,
        ReleaseSigningKeyRotateTool::class,
        ReleaseSigningKeyRevokeTool::class,
        ReleaseVerifySignatureTool::class,

        // Workflow (23) — Kestra-inspired YAML Git Sync (build #5)
        WorkflowExportYamlTool::class,
        WorkflowImportYamlTool::class,
        WorkflowListTool::class,
        WorkflowGetTool::class,
        WorkflowCreateTool::class,
        WorkflowUpdateTool::class,
        WorkflowValidateTool::class,
        ClassifyPrTierTool::class,
        WorkflowActivateTool::class,
        WorkflowDuplicateTool::class,
        WorkflowSaveGraphTool::class,
        WorkflowEstimateCostTool::class,
        WorkflowGenerateTool::class,
        WorkflowSuggestionTool::class,
        WorkflowTimeGateTool::class,
        WorkflowExecutionChainTool::class,
        WorkflowNodeUpdateTool::class,
        WorkflowNodeAddTool::class,
        WorkflowNodeDeleteTool::class,
        WorkflowEdgeAddTool::class,
        WorkflowEdgeDeleteTool::class,
        WorkflowExportTool::class,
        WorkflowImportTool::class,
        WorkflowExportPolicyTool::class,
        WorkflowEnableGatewayTool::class,
        WorkflowDisableGatewayTool::class,
        WorkflowListGatewayToolsTool::class,
        WorkflowSetCompensationNodeTool::class,
        WorkflowDeactivateTool::class,
        WorkflowDeleteTool::class,

        // Project (16)
        ProjectListTool::class,
        ProjectGetTool::class,
        ProjectHealthTool::class,
        ProjectCreateTool::class,
        ProjectUpdateTool::class,
        ProjectActivateTool::class,
        ProjectPauseTool::class,
        ProjectResumeTool::class,
        ProjectRestartTool::class,
        ProjectTriggerRunTool::class,
        ProjectArchiveTool::class,
        ProjectScheduleManageTool::class,
        ProjectScheduleNlpTool::class,
        ProjectSnapshotCreateTool::class,
        ProjectSnapshotListTool::class,
        ProjectSnapshotRestoreTool::class,
        ProjectHeartbeatConfigureTool::class,
        ProjectRunListTool::class,
        ProjectRunGetTool::class,
        ProjectCancelRunTool::class,
        ProjectCloneTool::class,

        // Approval (5)
        ApprovalListTool::class,
        InboxListTool::class,
        InboxQueueListTool::class,
        InboxQueueCreateTool::class,
        InboxQueueDeleteTool::class,
        InboxRefineTriageTool::class,
        ApprovalApproveTool::class,
        ApprovalRejectTool::class,
        ActionProposalListTool::class,
        ActionProposalGetTool::class,
        ActionProposalApproveTool::class,
        ActionProposalRejectTool::class,
        ActionProposalExplainTool::class,
        ApprovalCompleteHumanTaskTool::class,
        ApprovalWebhookTool::class,
        ListSecurityReviewsTool::class,
        ResolveSecurityReviewTool::class,

        // Signal (24)
        SignalListTool::class,
        SignalGetTool::class,
        SignalIngestTool::class,
        SignalAssignTool::class,
        SignalIntentReclassifyTool::class,
        SignalSetRelevanceThresholdTool::class,
        SignalListByRelevanceTool::class,
        SignalRelevanceExplainTool::class,
        SentryWatchdogStatusTool::class,
        SentryWatchdogRunTool::class,
        TicketConnectorTool::class,
        AlertConnectorTool::class,
        SlackConnectorTool::class,
        HttpMonitorTool::class,
        InboundConnectorManageTool::class,
        ConnectorBindingTool::class,
        ConnectorBindingDeleteTool::class,
        ContactManageTool::class,
        GetContactRiskScoreTool::class,
        ListHighRiskContactsTool::class,
        ForceReevaluateContactRiskTool::class,
        ImapMailboxTool::class,
        EmailReplyTool::class,
        ClearCueConnectorTool::class,
        SupabaseConnectorTool::class,
        ConnectorSubscriptionTool::class,
        IntentScoreTool::class,
        BugReportListTool::class,
        BugReportDetailTool::class,
        BugReportUpdateStatusTool::class,
        BugReportAddCommentTool::class,
        BugReportConfirmResolutionTool::class,
        BugReportDeleteTool::class,
        BugReportProjectConfigTool::class,
        BugReportResolveStackTool::class,
        RouteMapLookupTool::class,
        SourceMapUploadTool::class,

        // Web Search (1)
        SearxngSearchTool::class,

        // Webclaw (2)
        WebclawScrapeTool::class,
        WebclawCrawlTool::class,

        // KnowledgeGraph (9)
        KgSearchTool::class,
        KgEntityFactsTool::class,
        KgAddFactTool::class,
        KgInvalidateFactTool::class,
        KgGraphSearchTool::class,
        KgEdgeProvenanceTool::class,
        KgCommunitySearchTool::class,
        KgSuggestMergesTool::class,
        KgMergeEntitiesTool::class,

        // ProductGraph (6)
        ProductGraphQueryTool::class,
        ProductGraphNodeTool::class,
        ProductGraphImpactTool::class,
        ProductGraphChangesListTool::class,
        ProductGraphProposeTool::class,
        ProductGraphReviewTool::class,

        // Budget (8)
        BudgetSummaryTool::class,
        BudgetCheckTool::class,
        BudgetForecastTool::class,
        BudgetLedgerTool::class,
        BudgetAddCreditsTool::class,
        BudgetTransferTool::class,
        BudgetCostBreakdownTool::class,
        UpstreamCreditRunwayTool::class,

        // Evaluation (10)
        EvaluationDatasetManageTool::class,
        EvaluationRunTool::class,
        EvaluationCurateFromAnnotationsTool::class,
        EvaluationReplayDatasetTool::class,
        FlowEvaluationDatasetCreateTool::class,
        FlowEvaluationRunStartTool::class,
        FlowEvaluationResultsTool::class,
        DriftSignalListTool::class,
        EvaluationMonitorSnapshotListTool::class,
        RegressionCaseAppendTool::class,

        // Cache (2)
        SemanticCacheStatsTool::class,
        SemanticCachePurgeTool::class,

        // Marketplace (8)
        MarketplaceBrowseTool::class,
        MarketplacePublishTool::class,
        MarketplaceInstallTool::class,
        MarketplaceAnalyticsTool::class,
        MarketplaceReviewTool::class,
        MarketplaceCategoriesListTool::class,
        MarketplaceQualityReportTool::class,
        MarketplaceUnpublishTool::class,
        MarketplaceRescanRiskTool::class,

        // Knowledge Bases (5)
        KnowledgeBaseListTool::class,
        KnowledgeBaseCreateTool::class,
        KnowledgeBaseIngestTool::class,
        KnowledgeBaseSearchTool::class,
        KnowledgeBaseDeleteTool::class,

        // RAGFlow — deep document understanding & hybrid retrieval (7)
        RagflowDatasetCreateTool::class,
        RagflowDatasetListTool::class,
        RagflowDocumentUploadTool::class,
        RagflowDocumentParseTool::class,
        RagflowSearchTool::class,
        RagflowKnowledgeGraphBuildTool::class,
        RagflowRaptorBuildTool::class,

        // Memory (17) — A-RAG hierarchical retrieval (build #1)
        MemorySearchTool::class,
        MemoryKeywordSearchTool::class,
        MemoryChunkReadTool::class,
        MemoryFeedbackTool::class,
        MemoryUnifiedSearchTool::class,
        MemoryListRecentTool::class,
        MemoryStatsTool::class,
        MemoryDriftStatusTool::class,
        MemoryContradictionsTool::class,
        MemoryDeleteTool::class,
        MemoryForgetTool::class,
        MemoryUploadKnowledgeTool::class,
        MemoryAddTool::class,
        SupabaseProvisionMemoryTool::class,
        MemoryProposeTool::class,
        MemoryPromoteTool::class,
        MemoryListProposalsTool::class,
        MemoryRejectProposalTool::class,
        MemoryAuditProposalsTool::class,
        MemoryRetrievalBenchmarkTool::class,
        PhoenixProjectListTool::class,
        PhoenixTraceListTool::class,
        PhoenixTraceGetTool::class,
        PhoenixSpanSearchTool::class,
        LocalAgentTranscriptIngestTool::class,
        MemoryUpdateTool::class,
        MemoryExportTool::class,
        MemoryGetTool::class,

        // Knowledge Ingestion (2)
        KnowledgeListSourcesTool::class,
        KnowledgeSyncNowTool::class,

        // Data Migration (4)
        MigrationDetectSchemaTool::class,
        MigrationExecuteTool::class,
        MigrationStatusTool::class,
        MigrationListTool::class,

        // World Model (2)
        WorldModelGetTool::class,
        WorldModelRebuildTool::class,

        // Artifact (4)
        ArtifactListTool::class,
        ArtifactGetTool::class,
        ArtifactContentTool::class,
        ArtifactDownloadTool::class,

        // Framework taxonomy + Founder Mode pack (3)
        FrameworkListTool::class,
        FounderModeStatusTool::class,
        FounderModeInstallTool::class,

        // Outbound (6)
        ConnectorConfigListTool::class,
        ConnectorConfigGetTool::class,
        ConnectorConfigSaveTool::class,
        ConnectorConfigDeleteTool::class,
        ConnectorConfigTestTool::class,
        NtfySendTool::class,

        // Audiences (5)
        AudienceListTool::class,
        AudienceGetTool::class,
        AudienceCreateTool::class,
        AudienceAddMemberTool::class,
        AudienceUnsubscribeTool::class,

        // Broadcasts (6)
        BroadcastListTool::class,
        BroadcastGetTool::class,
        BroadcastCreateTool::class,
        BroadcastRequestApprovalTool::class,
        BroadcastApproveTool::class,
        BroadcastCancelTool::class,

        // Webhook (6)
        WebhookListTool::class,
        WebhookGetTool::class,
        WebhookCreateTool::class,
        WebhookUpdateTool::class,
        WebhookDeleteTool::class,
        WebhookTestTool::class,

        // Shared (19)
        ContactHealthScoreTool::class,
        NotificationTool::class,
        TeamFeatureListTool::class,
        TeamFeatureSetTool::class,
        TeamGetTool::class,
        TeamGraphGetTool::class,
        TeamUpdateTool::class,
        TeamKeyEscrowTool::class,
        TeamMembersTool::class,
        TeamAiFeaturesGetTool::class,
        TeamAiFeaturesUpdateTool::class,
        TeamModelAllowlistTool::class,
        TeamObservabilityGetTool::class,
        TeamObservabilityUpdateTool::class,
        TeamObservabilityTestTool::class,
        LocalLlmTool::class,
        ModelCatalogTool::class,
        LocalAgentCustomManageTool::class,
        LocalAgentUsageGetTool::class,
        TeamByokCredentialManageTool::class,
        TeamClaudeCodeVpsAccessTool::class,
        PortkeyGatewayTool::class,
        CustomEndpointManageTool::class,
        ApiTokenManageTool::class,
        TermsAcceptanceStatusTool::class,
        TermsAcceptanceHistoryTool::class,
        PushSubscriptionManageTool::class,
        PluginManageTool::class,
        TeamInviteMemberTool::class,
        TeamUpdateMemberRoleTool::class,
        TeamMemberBudgetTool::class,
        TeamRemoveMemberTool::class,

        // Telegram (1)
        TelegramBotTool::class,

        // Trigger (5)
        TriggerRuleListTool::class,
        TriggerRuleGetTool::class,
        TriggerRuleCreateTool::class,
        TriggerRuleUpdateTool::class,
        TriggerRuleDeleteTool::class,
        TriggerRuleTestTool::class,

        // Integration (9)
        IntegrationListTool::class,
        IntegrationConnectTool::class,
        IntegrationUpdateTool::class,
        IntegrationDisconnectTool::class,
        IntegrationPingTool::class,
        IntegrationExecuteTool::class,
        IntegrationCapabilitiesTool::class,
        ActivepiecesSyncTool::class,
        ActivepiecesListPiecesTool::class,

        // Agent Session (8)
        AgentSessionStartTool::class,
        AgentSessionListTool::class,
        AgentSessionGetTool::class,
        AgentSessionEventsTool::class,
        AgentSessionWakeTool::class,
        AgentSessionSleepTool::class,
        AgentSessionCancelTool::class,
        AgentSessionHandoffTool::class,
        AgentSessionForkTool::class,
        AgentSessionReplayTool::class,

        // Decision models (1) — typed answers, not text
        DecisionAskTool::class,

        // Compute (1)
        ComputeManageTool::class,

        // RunPod (1)
        RunPodManageTool::class,

        // Web Search — provider-agnostic seam (1)
        WebSearchTool::class,

        // Deep Research — workflow builder + benchmark eval (2)
        DeepResearchBuildTool::class,
        DeepResearchBenchmarkImportTool::class,

        // Feature Flag — Tier-2 runtime flags (5)
        FeatureListTool::class,
        FeatureStatusTool::class,
        FeatureToggleTool::class,
        FeatureRolloutTool::class,
        FeatureArchiveTool::class,

        // Email (11)
        EmailThemeListTool::class,
        EmailThemeGetTool::class,
        EmailThemeCreateTool::class,
        EmailThemeUpdateTool::class,
        EmailThemeDeleteTool::class,
        EmailTemplateListTool::class,
        EmailTemplateGetTool::class,
        EmailTemplateCreateTool::class,
        EmailTemplateUpdateTool::class,
        EmailTemplateDeleteTool::class,
        EmailTemplateGenerateTool::class,

        // System (14)
        DashboardKpisTool::class,
        SecretProxyStatusTool::class,
        SystemHealthTool::class,
        LoopDetectionStatusTool::class,
        SystemRecentErrorsTool::class,
        SystemVersionCheckTool::class,
        ShadowTrafficSummaryTool::class,
        SystemDiscoveryGetTool::class,
        AuditLogTool::class,
        ComplianceEuAiActReportTool::class,
        AuditChainVerifyTool::class,
        SecretScanFindingsTool::class,
        CrewBlackboardGetTool::class,
        ExperimentCheckpointsTool::class,
        ReasoningBankListTool::class,
        OutboundProposalListTool::class,
        WorkflowCompensationRunsTool::class,
        WorkflowSimulateTool::class,
        TestSuiteListTool::class,
        TestSuiteGetTool::class,
        ErrorModeListTool::class,
        ErrorModeGetTool::class,
        ErrorModeAssignLeverTool::class,
        KgCommunityListTool::class,
        KgCommunityRebuildTool::class,
        GlobalSettingsUpdateTool::class,
        BlacklistManageTool::class,
        SecurityPolicyManageTool::class,
        TeamHaltTool::class,
        InspectDiffCommentsTool::class,
        LangfuseConfigTool::class,
        MetricsAggregationsTool::class,
        MetricsModelComparisonTool::class,
        RocsSummaryTool::class,
        MetricTagValueTool::class,
        CrewCostEstimateTool::class,
        OrchestrationRecommendTierTool::class,

        // Chatbot (10)
        ChatbotListTool::class,
        ChatbotGetTool::class,
        ChatbotCreateTool::class,
        ChatbotUpdateTool::class,
        ChatbotDeleteTool::class,
        ChatbotToggleStatusTool::class,
        ChatbotTokenCreateTool::class,
        ChatbotTokenRevokeTool::class,
        ChatbotSessionListTool::class,
        ChatbotAnalyticsSummaryTool::class,
        ChatbotAnswerCacheConfigureTool::class,
        ChatbotAnswerCacheStatsTool::class,
        ChatbotAnswerCachePurgeTool::class,
        ChatbotLearningEntriesListTool::class,
        ChatbotKnowledgeSourceCreateTool::class,

        // Bridge (10)
        BridgeStatusTool::class,
        BridgeListTool::class,
        BridgeConnectTool::class,
        BridgePingTool::class,
        BridgeUpdateUrlTool::class,
        BridgeEndpointListTool::class,
        BridgeEndpointToggleTool::class,
        BridgeDisconnectTool::class,
        BridgeRenameTool::class,
        BridgeSetRoutingTool::class,

        // Assistant (5)
        AssistantConversationListTool::class,
        AssistantConversationGetTool::class,
        AssistantSendMessageTool::class,
        AssistantConversationClearTool::class,
        AssistantConversationCompactTool::class,
        AssistantAnnotateMessageTool::class,
        AssistantReviewConversationTool::class,

        // Feedback (2) — super admin only
        FeedbackListTool::class,
        FeedbackUpdateTool::class,

        // Git Repository (17)
        GitRepositoryListTool::class,
        GitRepositoryGetTool::class,
        GitRepositoryCreateTool::class,
        GitRepositoryUpdateTool::class,
        GitRepositoryDeleteTool::class,
        GitRepositoryTestTool::class,
        GitFileReadTool::class,
        GitFileWriteTool::class,
        GitFileListTool::class,
        GitBranchCreateTool::class,
        GitCommitTool::class,
        GitPullRequestCreateTool::class,
        GitPullRequestListTool::class,
        CodeSearchTool::class,
        CodeStructureTool::class,
        CodeCallChainTool::class,
        CodeImpactTool::class,
        CodeSkimFileTool::class,
        ExperimentRepoMapTool::class,
        RepoTestRatchetCheckTool::class,

        // Auth / Social Login (2)
        SocialAccountListTool::class,
        SocialAccountUnlinkTool::class,

        // Profile (5)
        ProfileGetTool::class,
        ProfileUpdateTool::class,
        // ProfilePasswordUpdateTool removed — password changes must not be callable by an LLM.
        // Prompt injection can trigger account takeover, especially for social-login users.
        ProfileTwoFactorStatusTool::class,
        ProfileConnectedAccountsTool::class,

        // Audit Console (4)
        AuditConsoleListDecisionsTool::class,
        AuditConsoleGetDecisionTool::class,
        AuditConsoleVerifyBundleTool::class,
        AuditConsoleSettingsTool::class,

        // Bitbucket (4) — basic-auth, workspace-scoped read/write for bug-fix-agent
        BitbucketRepoReadFileTool::class,
        BitbucketRepoSearchTool::class,
        BitbucketPrCreateTool::class,
        BitbucketPrManageTool::class,

        // Boruna (5)
        BorunaRunTool::class,
        BorunaValidateTool::class,
        BorunaEvidenceTool::class,
        BorunaCapabilityListTool::class,
        BorunaSkillManageTool::class,

        // Admin (7) — super admin only
        AdminTeamSuspendTool::class,
        AdminTeamBillingDetailTool::class,
        AdminBillingApplyCreditTool::class,
        AdminBillingRefundTool::class,
        AdminSecurityOverviewTool::class,
        AdminUserRevokeSessionsTool::class,
        AdminUserSendPasswordResetTool::class,

        // Voice Sessions (4) — LiveKit real-time voice agent sessions
        VoiceSessionListTool::class,
        VoiceSessionCreateTool::class,
        VoiceSessionEndTool::class,
        VoiceSessionTranscriptTool::class,

        // A2UI (3) — Agent-to-UI protocol rendering
        A2uiComponentCatalogTool::class,
        A2uiRenderSurfaceTool::class,
        A2uiValidateSurfaceTool::class,

        // Website (19)
        WebsiteListTool::class,
        WebsiteGetTool::class,
        WebsiteCreateTool::class,
        WebsiteUpdateTool::class,
        WebsiteDeleteTool::class,
        WebsiteUnpublishTool::class,
        WebsitePageListTool::class,
        WebsitePageGetTool::class,
        WebsitePageCreateTool::class,
        WebsitePageUpdateTool::class,
        WebsitePagePublishTool::class,
        WebsitePageUnpublishTool::class,
        WebsiteGenerateTool::class,
        WebsiteExportTool::class,
        WebsiteAnalyticsTool::class,
        WebsiteDeployTool::class,
        WebsiteDeploymentListTool::class,
        WebsiteAssignCrewTool::class,
        WebsiteExecuteCommandTool::class,

        // Context Git Sync (3) — git-backed team context export (kanwas sprint)
        ContextGitSyncStatusTool::class,
        ContextGitSyncConfigureTool::class,
        ContextGitExportNowTool::class,

        // Code Mode (2) — lazy tool discovery + dispatch for agents that want to
        // avoid loading every tool schema upfront. Pair search + execute.
        CodemodeSearchTool::class,
        CodemodeExecuteTool::class,

        // Schema (1) — enum/state introspection so agents discover valid values.
        SchemaDescribeTool::class,
    ];

    /** @var array<int, class-string<Server\Resource>> */
    protected array $resources = [
        // MCP Apps UI resources — only exposed to clients that declare MCP Apps capability
        ApprovalsResource::class,
        ExperimentDetailResource::class,
        AgentMonitorResource::class,
        WorkflowDagResource::class,
        CrewExecutionResource::class,
        DashboardResource::class,
    ];
}
