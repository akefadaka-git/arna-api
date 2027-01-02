<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\AI\Providers;

use Illuminate\Support\ServiceProvider;
use MaaleArna\Arna\Core\AI\Contracts\DomainEvidenceSourceContract;
use MaaleArna\Arna\Core\AI\Contracts\ModelGatewayContract;
use MaaleArna\Arna\Core\AI\Contracts\ModelTransportContract;
use MaaleArna\Arna\Core\AI\Contracts\OcrWorkerContract;
use MaaleArna\Arna\Core\AI\Contracts\ToolPermissionContract;
use MaaleArna\Arna\Core\AI\Services\AuthenticatedOcrWorker;
use MaaleArna\Arna\Core\AI\Services\UnavailableOcrWorker;
use MaaleArna\Arna\Core\Domains\Documents\Services\DocumentIngestionPolicy;
use MaaleArna\Arna\Core\AI\Registry\AgentDefinition;
use MaaleArna\Arna\Core\AI\Registry\AgentRegistry;
use MaaleArna\Arna\Core\AI\Services\ModelExecutionPolicy;
use MaaleArna\Arna\Core\AI\Services\PermissionAwareRetrievalService;
use MaaleArna\Arna\Core\AI\Services\PeopleWorkforceToolPermission;
use MaaleArna\Arna\Core\AI\Services\ProviderNeutralModelGateway;
use MaaleArna\Arna\Core\AI\Services\UnavailableModelTransport;
use MaaleArna\Arna\Core\AI\Sources\PeopleWorkforceEvidenceSource;

final class AIServiceProvider extends ServiceProvider
{
    private const CONFIG_PATH = __DIR__ . '/../Config/ai.php';

    public function register(): void
    {
        $this->mergeConfigFrom(self::CONFIG_PATH, 'arna_ai');
        $this->app->singleton(DocumentIngestionPolicy::class);
        $this->app->singleton(ModelTransportContract::class, UnavailableModelTransport::class);
        $this->app->singleton(ModelGatewayContract::class, ProviderNeutralModelGateway::class);
        $this->app->singleton(OcrWorkerContract::class, function ($app): OcrWorkerContract {
            return (bool) $app['config']->get('arna_ai.documents.ocr.worker_enabled', false)
                ? $app->make(AuthenticatedOcrWorker::class)
                : $app->make(UnavailableOcrWorker::class);
        });
        $this->app->singleton(ToolPermissionContract::class, PeopleWorkforceToolPermission::class);
        $this->app->singleton(DomainEvidenceSourceContract::class, PeopleWorkforceEvidenceSource::class);
        $this->app->singleton(ModelExecutionPolicy::class);
        $this->app->singleton(PermissionAwareRetrievalService::class);
        $this->app->singleton(AgentRegistry::class, static fn (): AgentRegistry => new AgentRegistry([
            new AgentDefinition('executive_intelligence', 'Executive Intelligence', 'Governed executive analysis.', [], ['governance', 'organization', 'finance']),
            new AgentDefinition('finance_intelligence', 'Finance Intelligence', 'Read-only financial analysis.', [], ['finance']),
            new AgentDefinition('governance_intelligence', 'Governance Intelligence', 'Governance evidence analysis.', [], ['governance', 'documents']),
            new AgentDefinition('people_intelligence', 'People Intelligence', 'Permission-scoped workforce insights.', [], ['people']),
            new AgentDefinition('document_intelligence', 'Document Intelligence', 'Source-traceable document understanding.', [], ['documents', 'files']),
            new AgentDefinition('communication_intelligence', 'Communication Intelligence', 'Communication drafting and summarization.', [], ['communication']),
            new AgentDefinition('operations_intelligence', 'Operations Intelligence', 'Operational analysis and exceptions.', [], ['operations']),
            new AgentDefinition('analytics_intelligence', 'Analytics Intelligence', 'Analysis of authorized domain evidence.', [], ['analytics']),
            new AgentDefinition('calendar_planning_intelligence', 'Calendar and Planning Intelligence', 'Calendar-aware planning.', [], ['calendar', 'tasks']),
        ]));
    }
}
