<?php

declare(strict_types=1);

namespace Rapidez\SemanticSearch\Actions;

use OpenSearch\Client as OpenSearchClient;

class DeployModelAction
{
    public function __invoke(OpenSearchClient $client, string $modelId): void
    {
        $client->request('POST', "/_plugins/_ml/models/{$modelId}/_deploy");
    }
}
