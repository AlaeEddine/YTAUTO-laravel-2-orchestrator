<?php

namespace App\Providers;

use App\Contracts\NarrationGateway;
use App\Contracts\SourceReader;
use App\Integration\Narration\HttpNarrationGateway;
use App\Integration\Sources\DbSourceReader;
use App\Services\Editorial\EditorialService;
use App\Services\Editorial\PromptComposer;
use App\Services\Editorial\TemplateLoader;
use App\Services\L6\L6StrategyClient;
use App\Services\L6\RecommendationIntakeService;
use App\Services\Llm\LlmManager;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Integration layer: contracts bound to the REAL adapters. Swap the
        // binding (not the pipeline) if the Livliv module interface moves.
        $this->app->bind(SourceReader::class, DbSourceReader::class);
        $this->app->bind(NarrationGateway::class, HttpNarrationGateway::class);

        // LLM + editorial layers.
        $this->app->singleton(LlmManager::class);
        $this->app->singleton(TemplateLoader::class);
        $this->app->singleton(PromptComposer::class);
        $this->app->singleton(EditorialService::class);

        // Consommateur L6 : additif, totalement inerte tant que les flags
        // L2_L6_INTEGRATION_* restent desactives.
        $this->app->singleton(L6StrategyClient::class);
        $this->app->singleton(RecommendationIntakeService::class);
    }

    public function boot(): void
    {
        //
    }
}
