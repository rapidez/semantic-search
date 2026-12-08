<?php

declare(strict_types=1);

namespace Rapidez\SemanticSearch\Actions;

use Illuminate\Support\Sleep;
use OpenSearch\Client as OpenSearchClient;
use OpenSearch\Exception\NotFoundHttpException;
use Throwable;

class DeleteModelGroupAction
{
    /**
     * Deletes the model group when no model versions are left in it. Right after deleting
     * a model OpenSearch can still count it for a moment, so that's retried.
     */
    public function __invoke(OpenSearchClient $client, string $groupId, int $attempts = 5): bool
    {
        for ($attempt = 1; $attempt <= $attempts; $attempt++) {
            try {
                $client->request('DELETE', "/_plugins/_ml/model_groups/{$groupId}");

                return true;
            } catch (NotFoundHttpException) {
                return true;
            } catch (Throwable $exception) {
                throw_unless(str_contains($exception->getMessage(), 'associated model versions'), $exception);
            }

            if ($attempt < $attempts) {
                Sleep::sleep(2);
            }
        }

        return false;
    }
}
