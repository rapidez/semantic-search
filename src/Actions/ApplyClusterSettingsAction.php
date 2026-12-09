<?php

declare(strict_types=1);

namespace Rapidez\SemanticSearch\Actions;

use OpenSearch\Client as OpenSearchClient;

class ApplyClusterSettingsAction
{
    public function __invoke(OpenSearchClient $client): void
    {
        $client->request('PUT', '/_cluster/settings', [
            'body' => [
                'persistent' => [
                    // Needed unless the cluster has dedicated ML nodes.
                    'plugins.ml_commons.only_run_on_ml_node' => false,
                    // The circuit breaker otherwise trips while uploading/deploying the model.
                    'plugins.ml_commons.native_memory_threshold' => 99,
                    // Required to register a custom (non-pretrained) model at all, chunked upload included.
                    'plugins.ml_commons.allow_registering_model_via_local_file' => true,
                ],
            ],
        ]);
    }
}
