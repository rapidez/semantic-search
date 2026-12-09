<?php

declare(strict_types=1);

namespace Rapidez\SemanticSearch\Actions;

use Illuminate\Support\Sleep;
use InvalidArgumentException;
use OpenSearch\Client as OpenSearchClient;
use OpenSearch\Exception\TooManyRequestsHttpException;
use RuntimeException;

class UploadModelChunksAction
{
    /**
     * @param  int[]  $skipChunks
     * @param  ?callable(int $index): void  $onChunkUploaded
     */
    public function __invoke(
        OpenSearchClient $client,
        string $modelId,
        string $archive,
        int $chunkSize,
        array $skipChunks = [],
        ?callable $onChunkUploaded = null,
    ): void {
        throw_if($chunkSize < 1, InvalidArgumentException::class, 'chunkSize must be at least 1 byte.');

        $handle = fopen($archive, 'rb');
        $size = filesize($archive);

        throw_if($handle === false || $size === false, RuntimeException::class, "Could not read the model archive at {$archive}.");

        $totalChunks = (int) ceil($size / $chunkSize);
        $skipChunks = array_flip($skipChunks);

        try {
            for ($i = 0; $i < $totalChunks; $i++) {
                $chunk = fread($handle, $chunkSize);

                throw_if($chunk === false, RuntimeException::class, "Could not read chunk {$i} from the model archive at {$archive}.");

                if (isset($skipChunks[$i])) {
                    continue;
                }

                $this->uploadChunkWithRetry($client, $modelId, $i, $chunk);
                $onChunkUploaded && $onChunkUploaded($i);
            }
        } finally {
            fclose($handle);
        }
    }

    private function uploadChunkWithRetry(OpenSearchClient $client, string $modelId, int $index, string $chunk, int $attempt = 1): void
    {
        try {
            $client->request('POST', "/_plugins/_ml/models/{$modelId}/upload_chunk/{$index}", [
                'body'    => $chunk,
                'options' => ['headers' => ['Content-Type' => 'application/octet-stream']],
            ]);
        } catch (TooManyRequestsHttpException $tooManyRequestsHttpException) {
            throw_if($attempt >= 5, $tooManyRequestsHttpException);

            Sleep::sleep($attempt * 2);
            $this->uploadChunkWithRetry($client, $modelId, $index, $chunk, $attempt + 1);
        }
    }
}
