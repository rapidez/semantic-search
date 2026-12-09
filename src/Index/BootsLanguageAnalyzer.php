<?php

declare(strict_types=1);

namespace Rapidez\SemanticSearch\Index;

use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Str;
use Rapidez\Core\Facades\Rapidez;
use Rapidez\Core\Models\Category;
use TorMorten\Eventy\Facades\Eventy;

trait BootsLanguageAnalyzer
{
    /**
     * @var array{search_attributes: list<string>, category_attribute: bool, product_type_boost: bool}
     */
    protected array $projectSearchkitConfig = ['search_attributes' => [], 'category_attribute' => false, 'product_type_boost' => false];

    protected static function maxCategoryLevel(): int
    {
        return (int) Cache::rememberForever('max_category_level_' . config('rapidez.store'), fn (): mixed => Category::query()
            ->withoutGlobalScopes()->max('level'));
    }

    protected static function languageConfig(string $key, string $default = ''): string
    {
        $language = substr((string) Rapidez::config('general/locale/code'), 0, 2);

        return config()->string("rapidez.semantic-search.languages.{$language}.{$key}", $default);
    }

    /**
     * @return array{search_attributes: list<string>, category_attribute: bool, product_type_boost: bool}
     */
    protected static function projectSearchkitConfig(): array
    {
        return [
            'search_attributes' => array_values(collect(config()->array('rapidez.searchkit.search_attributes', []))
                ->map(fn ($attribute): string => is_string($attribute) ? $attribute : (string) ($attribute['field'] ?? ''))
                ->intersect(['name.language', 'semantic_search_compound_heads', 'semantic_search_compound_modifiers', 'semantic_search_product_type'])
                ->all()),
            'category_attribute' => (bool) config()
                ->array('rapidez.searchkit.category_attribute.fields', []),
            'product_type_boost' => (bool) config()
                ->array('rapidez.searchkit.product_type_boost.fields', []),
        ];
    }

    /**
     * @param  array{search_attributes: list<string>, category_attribute: bool, product_type_boost: bool}  $projectConfig
     */
    protected static function applySearchkitDefaults(array $projectConfig): void
    {
        $searchAttributes = collect(config()->array('rapidez.searchkit.search_attributes', []))
            ->keyBy(fn ($attribute): string => is_string($attribute) ? $attribute : (string) ($attribute['field'] ?? ''));

        Config::set('rapidez.searchkit.search_attributes', $searchAttributes->merge(collect([
            'name.language'                      => ['field' => 'name.language', 'weight' => config()->float('rapidez.semantic-search.language_field_weight', 8.0)],
            'semantic_search_compound_heads'     => ['field' => 'semantic_search_compound_heads', 'weight' => config()->float('rapidez.semantic-search.compound_heads_weight', 6.0)],
            'semantic_search_compound_modifiers' => ['field' => 'semantic_search_compound_modifiers', 'weight' => config()->float('rapidez.semantic-search.compound_modifiers_weight', 3.0)],
            'semantic_search_product_type'       => ['field' => 'semantic_search_product_type', 'weight' => config()->float('rapidez.semantic-search.product_type_weight', 10.0)],
        ])->except($projectConfig['search_attributes']))->values()->all());

        Config::set('rapidez.searchkit.no_fuzzy_attributes', collect(config()->array('rapidez.searchkit.no_fuzzy_attributes', []))
            ->push('name.language', 'semantic_search_compound_heads', 'semantic_search_compound_modifiers', 'semantic_search_product_type')
            ->unique()
            ->values()
            ->all());

        if (! $projectConfig['category_attribute']) {
            Config::set('rapidez.searchkit.category_attribute', [
                'fields' => ['category_lvl2.language', 'category_lvl3.language'],
                'weight' => config()->integer('rapidez.semantic-search.category_weight', 8),
            ]);
        }

        if (! $projectConfig['product_type_boost']) {
            Config::set('rapidez.searchkit.product_type_boost', [
                'fields' => ['semantic_search_product_type', 'category_lvl2.language', 'category_lvl3.language'],
                'factor' => config()->integer('rapidez.semantic-search.product_type_boost_factor', 3),
            ]);
        }
    }

    protected function bootLanguageAnalyzer(): static
    {
        // Static closures: To prevent Eventy from serializing the $this context.
        $language = static fn (): string => substr((string) Rapidez::config('general/locale/code'), 0, 2);
        $lines = static fn (string $file): array => file_exists($file) ? (file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: []) : [];
        $words = static function () use ($language, $lines): array {
            /** @var array<int, string> $words */
            $words = Eventy::filter('semantic-search.decompound_words', $lines(resource_path('search/decompound/' . $language() . '.txt')), $language());

            return $words;
        };

        Eventy::addFilter('index.product.settings', static function ($settings) use ($language, $lines): array {
            if (! $config = config()->array('rapidez.semantic-search.languages', [])[$language()] ?? null) {
                return $settings ?: [];
            }

            // Words the stemmer cuts wrong, like "fiets" to "fiet" while "fietsen" becomes "fiets"
            /** @var array<int, string> $overrides Eventy documents filter() as void */
            $overrides = Eventy::filter('semantic-search.stemmer_overrides', $lines(resource_path('search/stemmer/' . $language() . '.txt')), $language());
            $charFilters = config()->array('rapidez.semantic-search.char_filters', []);
            $charFilterNames = array_map(fn (int|string $name): string => 'language_' . $name, array_keys($charFilters));

            $analysis = array_filter([
                'char_filter' => array_combine($charFilterNames, array_values($charFilters)),
                'filter'      => array_filter([
                    'language_stop' => [
                        'type'      => 'stop',
                        'stopwords' => $config['stopwords'],
                    ],
                    'language_stemmer_override' => $overrides !== [] ? [
                        'type'  => 'stemmer_override',
                        'rules' => $overrides,
                    ] : null,
                    'language_stemmer' => [
                        'type'     => 'stemmer',
                        'language' => $config['stemmer'],
                    ],
                ]),
                'analyzer' => [
                    'language' => [
                        'char_filter' => $charFilterNames,
                        'tokenizer'   => 'standard',
                        'filter'      => array_values(array_filter(['lowercase', 'asciifolding', 'language_stop', $overrides !== [] ? 'language_stemmer_override' : null, 'language_stemmer'])),
                    ],
                    // The synonym filter is defined by Rapidez, see: \Rapidez\Core\Index\WithSynonyms
                    'language_search' => [
                        'char_filter' => $charFilterNames,
                        'tokenizer'   => 'standard',
                        'filter'      => array_values(array_filter(['lowercase', 'asciifolding', 'synonym', 'language_stop', $overrides !== [] ? 'language_stemmer_override' : null, 'language_stemmer'])),
                    ],
                ],
            ]);

            return array_merge_recursive($settings ?: [], [
                'index' => [
                    // Hook in here to change the language analyzers from outside this package.
                    'analysis' => Eventy::filter('semantic-search.analysis', $analysis, $language()),
                ],
            ]);
        });

        Eventy::addFilter('index.product.mapping', static function ($mapping) use ($language): array {
            if (! isset(config()->array('rapidez.semantic-search.languages', [])[$language()])) {
                return $mapping ?: [];
            }

            $languageField = [
                'type'            => 'text',
                'analyzer'        => 'language',
                'search_analyzer' => 'language_search',
            ];

            // Category paths, so a category like "Women's bikes" ranks above an accessory
            // when searching for "bike".
            $categoryField = [
                'type'   => 'text',
                'fields' => [
                    'keyword' => [
                        'type'         => 'keyword',
                        'ignore_above' => 256,
                    ],
                    'language' => $languageField,
                ],
            ];

            return array_merge_recursive($mapping ?: [], [
                'properties' => [
                    'name' => [
                        'fields' => [
                            'language' => $languageField,
                        ],
                    ],
                    'semantic_search_compound_heads'     => $languageField,
                    'semantic_search_compound_modifiers' => $languageField,
                    'semantic_search_product_type'       => $languageField,
                    ...collect()->range(1, static::maxCategoryLevel())->map(fn ($level): string => 'category_lvl' . $level)->mapWithKeys(fn ($field): array => [$field => $categoryField])->all(),
                ],
            ]);
        });

        Eventy::addFilter('index.product.data', static function (array $data) use ($words, $language): array {
            // Keyed by store, not a single value: "rapidez:index" switches store (and so
            // language and the filtered words) in a loop within one process, and this closure is only created once.
            static $lists = [];
            $list = $lists[config('rapidez.store') . '_' . $language()] ??= collect($words())->sortByDesc(fn ($word): int => strlen($word))->values()->all();

            $productTypeAttributes = config()->array('rapidez.semantic-search.product_type_attributes', []);
            $excludedPrefixes = config()->array('rapidez.semantic-search.product_type_excluded_category_prefixes', []);

            // What the product is: product names don't always say it's e.g. an e-bike,
            // the configured type attributes and the last category step do.
            $data['semantic_search_product_type'] = collect([
                ...collect($productTypeAttributes)
                    ->flatMap(fn ($attribute) => Arr::wrap($data[$attribute] ?? []))
                    ->map(fn ($value) => is_int($value) || is_float($value) ? (string) $value : $value),
                ...collect($data)
                    ->filter(fn ($value, $key): bool => str_starts_with((string) $key, 'category_lvl'))
                    ->flatten()
                    ->reject(fn ($path) => collect($excludedPrefixes)->contains(fn ($prefix): bool => str_starts_with((string) $path, (string) $prefix)))
                    ->map(fn ($path) => Str::afterLast((string) $path, ' > ')),
            ])->filter(fn ($value): bool => is_string($value) && $value !== '')->unique()->implode(', ');

            $tokens = preg_split('/[^a-z]+/', Str::lower(Str::ascii((string) ($data['name'] ?? ''))), -1, PREG_SPLIT_NO_EMPTY) ?: [];
            $heads = collect($tokens)
                ->mapWithKeys(fn ($token): array => [$token => collect((array) $list)->first(fn ($word): bool => strlen($token) - strlen($word) >= 3 && str_ends_with($token, $word))])
                ->filter();

            $data['semantic_search_compound_heads'] = $heads->unique()->implode(' ');

            // The first part of a compound word, when it's a word on its own: "kinder"
            // from "kinderhelm", so "kinder helm" matches with both words. Separate from
            // the heads: a "fietstas" isn't a "fiets".
            $data['semantic_search_compound_modifiers'] = $heads
                ->map(fn ($head, $token): string => substr((string) $token, 0, -strlen((string) $head)))
                ->filter(fn ($modifier): bool => in_array($modifier, (array) $list, true))
                ->unique()
                ->implode(' ');

            return $data;
        });

        $this->projectSearchkitConfig = static::projectSearchkitConfig();
        static::applySearchkitDefaults($this->projectSearchkitConfig);

        return $this;
    }
}
