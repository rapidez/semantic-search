<?php

declare(strict_types=1);

namespace Rapidez\SemanticSearch\Actions;

use OpenSearch\Client as OpenSearchClient;

class CreateOrUpdatePipelineAction
{
    public function __invoke(OpenSearchClient $client, string $pipelineId, string $modelId): void
    {
        $client->ingest()->putPipeline([
            'id'   => $pipelineId,
            'body' => [
                'description' => 'Creates the product content vectors for semantic search',
                'processors'  => [
                    [
                        'text_embedding' => [
                            'model_id'  => $modelId,
                            'field_map' => [
                                'semantic_search_content' => 'semantic_search_embedding',
                            ],
                        ],
                    ],
                ],
            ],
        ]);
    }
}
