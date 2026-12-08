<?php

declare(strict_types=1);

namespace Rapidez\SemanticSearch\Commands;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use OpenSearch\Client as OpenSearchClient;
use Rapidez\ScoutElasticSearch\Creator\ProxyClient;
use Rapidez\SemanticSearch\Actions\CreateOrUpdatePipelineAction;

#[Description('Create or update the OpenSearch ingest pipeline that creates the product vectors')]
#[Signature('rapidez:semantic-search:pipeline')]
class SetupSemanticSearchPipelineCommand extends Command
{
    public function handle(ProxyClient $proxy, CreateOrUpdatePipelineAction $createOrUpdatePipeline): int
    {
        $client = $proxy->getInheritance();
        if (! $client instanceof OpenSearchClient) {
            $this->error('Semantic search requires OpenSearch, set SCOUT_SEARCH_BACKEND=opensearch');

            return static::FAILURE;
        }

        $modelId = config('rapidez.semantic-search.semantic.model_id');

        if (! is_string($modelId) || $modelId === '') {
            $this->error('Set OPENSEARCH_EMBEDDING_MODEL_ID first');

            return static::FAILURE;
        }

        $pipelineId = config()->string('rapidez.semantic-search.semantic.pipeline', '');

        $createOrUpdatePipeline($client, $pipelineId, $modelId);

        $this->info('Pipeline "' . $pipelineId . '" saved, reindex with: php artisan rapidez:index');

        return static::SUCCESS;
    }
}
