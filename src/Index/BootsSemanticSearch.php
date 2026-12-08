<?php

declare(strict_types=1);

namespace Rapidez\SemanticSearch\Index;

use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use TorMorten\Eventy\Facades\Eventy;

trait BootsSemanticSearch
{
    /**
     * Index a vector of the product content, created by the OpenSearch ingest pipeline.
     * See: https://docs.rapidez.io/5.x/semantic-search.html
     */
    protected function bootSemanticSearch(): static
    {
        if (! config('rapidez.semantic-search.semantic.model_id')) {
            return $this;
        }

        Eventy::addFilter('index.product.settings', static fn ($settings): array => array_merge_recursive($settings ?: [], [
            'index.knn'        => true,
            'default_pipeline' => config('rapidez.semantic-search.semantic.pipeline'),
        ]));

        Eventy::addFilter('index.product.mapping', static fn ($mapping): array => array_merge_recursive($mapping ?: [], [
            'properties' => [
                'semantic_search_embedding' => [
                    'type'      => 'knn_vector',
                    'dimension' => config('rapidez.semantic-search.semantic.dimension'),
                    'method'    => [
                        'name'       => 'hnsw',
                        'space_type' => 'cosinesimil',
                        'engine'     => 'lucene',
                    ],
                ],
            ],
        ]));

        // The most important data first, the model truncates long texts.
        Eventy::addFilter('index.product.data', static function (array $data): array {
            $labeled = config()->array('rapidez.semantic-search.content_attributes', []);
            $descriptionAttribute = config()->string('rapidez.semantic-search.content_description_attribute', 'description');
            $descriptionLength = config()->integer('rapidez.semantic-search.content_description_length', 500);

            $categories = collect($data)
                ->filter(fn ($value, $key): bool => str_starts_with((string) $key, 'category_lvl'))
                ->sortKeys(SORT_NATURAL)
                ->last();

            // Super attributes (configurable options) are indexed as option ids, the labels are in "*_values".
            // The configurable itself has no value for the attribute, so fall back to its super attribute.
            $value = function ($key) use ($data): string {
                $values = match (true) {
                    isset($data["{$key}_values"])                                     => Arr::pluck($data["{$key}_values"], 'label'),
                    blank($data[$key] ?? null) && isset($data["super_{$key}_values"]) => Arr::pluck($data["super_{$key}_values"], 'label'),
                    default                                                           => Arr::wrap($data[$key] ?? []),
                };

                return implode(', ', array_filter($values, is_scalar(...)));
            };
            $description = Str::limit(trim(preg_replace('/\s+/', ' ', strip_tags(html_entity_decode((string) ($data[$descriptionAttribute] ?? '')))) ?? ''), $descriptionLength);

            $data['semantic_search_content'] = config()->string('rapidez.semantic-search.semantic.passage_prefix', '') . collect([
                $data['name'] ?? null,
                $categories ? static::languageConfig('content_category_label', 'Category') . ': ' . implode(', ', Arr::wrap($categories)) : null,
                ...collect($labeled)->map(fn ($key, $label): ?string => $value($key) ? $label . ': ' . $value($key) : null),
                $description ? static::languageConfig('content_description_label', 'Description') . ': ' . $description : null,
            ])->filter()->implode('. ');

            return $data;
        });

        return $this;
    }
}
