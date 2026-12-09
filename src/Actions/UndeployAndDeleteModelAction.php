<?php

declare(strict_types=1);

namespace Rapidez\SemanticSearch\Actions;

use OpenSearch\Client as OpenSearchClient;
use OpenSearch\Exception\NotFoundHttpException;

class UndeployAndDeleteModelAction
{
    /**
     * Cleans up an orphaned/incomplete model before a "start over" re-registration.
     */
    public function __invoke(OpenSearchClient $client, string $modelId): void
    {
        try {
            $client->request('POST', "/_plugins/_ml/models/{$modelId}/_undeploy");
        } catch (NotFoundHttpException) {
            // Already undeployed, never deployed, or already gone — fine, delete will surface anything real.
        }

        try {
            $client->request('DELETE', "/_plugins/_ml/models/{$modelId}");
        } catch (NotFoundHttpException) {
            // Already deleted out-of-band — nothing left to clean up.
        }
    }
}
