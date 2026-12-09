<?php

declare(strict_types=1);

namespace Rapidez\SemanticSearch\Actions;

use OpenSearch\Client as OpenSearchClient;
use OpenSearch\Common\Exceptions\Missing404Exception;
use Rapidez\SemanticSearch\Support\OpenSearchResponse;

class GetModelStateAction
{
    /**
     * Source of truth for resuming a setup run: local state alone can't be trusted, since the
     * model may have been deleted out-of-band since it was last recorded.
     *
     * @return array<string, mixed>|null
     */
    public function __invoke(OpenSearchClient $client, string $modelId): ?array
    {
        try {
            return OpenSearchResponse::toArray($client->request('GET', "/_plugins/_ml/models/{$modelId}"));
        } catch (Missing404Exception) {
            return null;
        }
    }
}
