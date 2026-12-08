<?php

declare(strict_types=1);

namespace Rapidez\SemanticSearch\Support;

use RuntimeException;

/**
 * OpenSearchClient::request() is typed `iterable|string|null` since it's a generic passthrough
 * for any raw endpoint — every ml_commons endpoint used by this package responds with a JSON
 * object, so this narrows that back down to an array for the call sites that need one.
 */
class OpenSearchResponse
{
    /**
     * @param  iterable<mixed, mixed>|string|null  $response
     * @return array<string, mixed>
     */
    public static function toArray(iterable|string|null $response): array
    {
        if (is_array($response)) {
            $data = $response;
        } elseif (is_string($response)) {
            $decoded = json_decode($response, true);

            throw_unless(is_array($decoded), RuntimeException::class, 'Expected a JSON object response from OpenSearch, got invalid JSON: ' . $response);

            $data = $decoded;
        } elseif (is_iterable($response)) {
            $data = iterator_to_array($response);
        } else {
            throw new RuntimeException('Expected a JSON object response from OpenSearch, got: ' . get_debug_type($response));
        }

        throw_if(isset($data['error']), RuntimeException::class, 'OpenSearch returned an error: ' . json_encode($data['error'] ?? ''));

        return $data;
    }
}
