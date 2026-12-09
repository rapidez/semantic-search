<?php

declare(strict_types=1);

namespace Rapidez\SemanticSearch\Actions;

use OpenSearch\Client as OpenSearchClient;
use Rapidez\SemanticSearch\Support\ModelSetupState;
use Rapidez\SemanticSearch\Support\OpenSearchResponse;
use RuntimeException;

/**
 * @phpstan-import-type Registration from ModelSetupState
 */
class RegisterModelAction
{
    /**
     * @param  Registration  $registration
     */
    public function __invoke(OpenSearchClient $client, string $name, string $archive, array $registration, string $configJson, int $chunkSize): string
    {
        $size = filesize($archive);
        $hash = hash_file('sha256', $archive);

        throw_if($size === false || $hash === false, RuntimeException::class, "Could not read the model archive at {$archive}.");

        $totalChunks = (int) ceil($size / $chunkSize);

        $description = trim($registration['query_prefix'] . $registration['passage_prefix']) !== ''
            ? "{$name}, prefix queries with '{$registration['query_prefix']}' and documents with '{$registration['passage_prefix']}'"
            : $name;

        $response = OpenSearchResponse::toArray($client->request('POST', '/_plugins/_ml/models/meta', [
            'body' => [
                'name'                        => $name,
                'version'                     => '1.0.0',
                'description'                 => $description,
                'model_format'                => 'ONNX',
                'function_name'               => 'TEXT_EMBEDDING',
                'model_content_hash_value'    => $hash,
                'model_content_size_in_bytes' => $size,
                'total_chunks'                => $totalChunks,
                'model_config'                => [
                    'model_type'          => $registration['model_type'],
                    'embedding_dimension' => $registration['dimension'],
                    'framework_type'      => config('rapidez.semantic-search.semantic.framework_type', 'sentence_transformers'),
                    'pooling_mode'        => $registration['pooling_mode'],
                    'normalize_result'    => $registration['normalize_result'],
                    'model_max_length'    => $registration['model_max_length'],
                    'all_config'          => $configJson,
                ],
            ],
        ]));

        $modelId = $response['model_id'] ?? null;

        throw_unless(is_string($modelId) && $modelId !== '', RuntimeException::class, 'OpenSearch response did not include a model_id: ' . json_encode($response));

        return $modelId;
    }
}
