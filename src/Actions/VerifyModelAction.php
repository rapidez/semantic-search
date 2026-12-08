<?php

declare(strict_types=1);

namespace Rapidez\SemanticSearch\Actions;

use Illuminate\Support\Sleep;
use OpenSearch\Client as OpenSearchClient;
use Rapidez\SemanticSearch\Support\OpenSearchResponse;
use RuntimeException;
use Throwable;

class VerifyModelAction
{
    public function __invoke(OpenSearchClient $client, string $modelId, string $queryPrefix, int $attempts = 10): void
    {
        for ($attempt = 1; $attempt <= $attempts; $attempt++) {
            try {
                $response = OpenSearchResponse::toArray($client->request('POST', '/_plugins/_ml/_predict/text_embedding/' . $modelId, [
                    'body' => ['text_docs' => [$queryPrefix . 'bike']],
                ]));

                if (filled($response['inference_results'])) {
                    return;
                }
            } catch (Throwable) {
                // Not ready yet, retried below.
            }

            if ($attempt < $attempts) {
                Sleep::sleep(10);
            }
        }

        throw new RuntimeException('Model did not become ready in time, check it manually: POST /_plugins/_ml/_predict/text_embedding/' . $modelId);
    }
}
