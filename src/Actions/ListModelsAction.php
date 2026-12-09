<?php

declare(strict_types=1);

namespace Rapidez\SemanticSearch\Actions;

use OpenSearch\Client as OpenSearchClient;
use Rapidez\SemanticSearch\Support\OpenSearchResponse;

class ListModelsAction
{
    /**
     * All registered models, without their uploaded chunks (stored as models too).
     *
     * @return array<int, array{id: string, name: string, state: string, group_id: ?string}>
     */
    public function __invoke(OpenSearchClient $client): array
    {
        $response = OpenSearchResponse::toArray($client->request('POST', '/_plugins/_ml/models/_search', [
            'body' => [
                'size'    => 1000,
                '_source' => ['name', 'model_state', 'model_group_id'],
                'query'   => ['bool' => ['must_not' => ['exists' => ['field' => 'chunk_number']]]],
                'sort'    => [['created_time' => 'desc']],
            ],
        ]));

        $hits = (array) (((array) ($response['hits'] ?? []))['hits'] ?? []);

        return collect($hits)
            ->map(fn ($hit): array => [
                'id'       => (string) data_get($hit, '_id'),
                'name'     => (string) data_get($hit, '_source.name'),
                'state'    => (string) data_get($hit, '_source.model_state'),
                'group_id' => is_string($groupId = data_get($hit, '_source.model_group_id')) ? $groupId : null,
            ])
            ->values()
            ->all();
    }
}
