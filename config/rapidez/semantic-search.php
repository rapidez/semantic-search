<?php

declare(strict_types=1);

return [
    'semantic' => [
        'model'    => env('OPENSEARCH_EMBEDDING_MODEL', 'intfloat/multilingual-e5-small'),
        'model_id' => env('OPENSEARCH_EMBEDDING_MODEL_ID'),

        // Namespaced with SCOUT_PREFIX: the OpenSearch/Elasticsearch cluster used for testing is
        // shared across multiple Rapidez installations, so an un-namespaced pipeline id would
        // collide between them.
        'pipeline' => implode('_', array_filter([env('SCOUT_PREFIX'), 'rapidez-semantic-search-product-embedding'])),

        // These have to match the model, these defaults are for intfloat/multilingual-e5-small.
        // "php artisan rapidez:semantic-search:setup-model" writes them to the .env file.
        'dimension'      => (int) env('OPENSEARCH_EMBEDDING_MODEL_DIMENSION', 384),
        'query_prefix'   => (string) env('OPENSEARCH_EMBEDDING_QUERY_PREFIX', 'query: '),
        'passage_prefix' => (string) env('OPENSEARCH_EMBEDDING_PASSAGE_PREFIX', 'passage: '),

        // Number of nearest products the semantic match is applied to. The similarity
        // scores differ per query, so a fixed threshold alone drops good matches for
        // some queries ("backpack") and lets noise through for others. Set to null to
        // only use the min_score below.
        'k' => 30,

        // Minimum similarity score: (1 + cosine similarity) / 2, below this it's noise.
        // Each model has its own range of scores, see model_presets below.
        'min_score' => (float) env('OPENSEARCH_EMBEDDING_MIN_SCORE', 0.905),

        // Multiplier for the score above the min_score so it counts against the keyword score.
        'scale' => (int) env('OPENSEARCH_EMBEDDING_SCALE', 3000),

        // Defaults used by "php artisan rapidez:semantic-search:setup-model" when
        // registering the model above in OpenSearch. Only relevant for that command,
        // adjust them there if a different model needs different values.
        'framework_type'   => 'sentence_transformers',
        'pooling_mode'     => 'MEAN',
        'normalize_result' => true,
        'model_max_length' => 512,
    ],

    // Known working models with their settings, used as the defaults by
    // "php artisan rapidez:semantic-search:setup-model". Other HuggingFace models work
    // too, the command then asks for the values.
    // - onnx_file: OpenSearch needs a single file, so not an export with external data
    //   (a "model.onnx_data" file next to it).
    // - min_score / scale: the scores of a model are in a model-specific range, these
    //   separate relevant products from noise for that model.
    'model_presets' => [
        'intfloat/multilingual-e5-small' => [
            'onnx_file'        => 'onnx/model.onnx',
            'pooling_mode'     => 'MEAN',
            'normalize_result' => true,
            'model_max_length' => 512,
            'query_prefix'     => 'query: ',
            'passage_prefix'   => 'passage: ',
            'min_score'        => 0.905,
            'scale'            => 3000,
        ],
        // BAAI/bge-m3: better at synonyms and other languages ("backpack" finds "rugtas"),
        // but about 2x slower per query and 1024 instead of 384 dimensions. The official
        // export uses external data, this is the int8 quantized single file version.
        'Xenova/bge-m3' => [
            'onnx_file'        => 'onnx/model_int8.onnx',
            'pooling_mode'     => 'CLS',
            'normalize_result' => true,
            // The model supports 8192 tokens, the product text is a lot shorter.
            'model_max_length' => 512,
            'query_prefix'     => '',
            'passage_prefix'   => '',
            'min_score'        => 0.75,
            'scale'            => 800,
        ],
    ],

    // Languages for which the compound-word / stemming logic is applied, keyed by the
    // first 2 letters of the store's locale. Add a language here to enable it.
    'languages' => [
        'nl' => [
            'stemmer'                   => 'dutch_kp',
            'stopwords'                 => '_dutch_',
            'content_description_label' => 'Omschrijving',
            'content_category_label'    => 'Categorie',
            // Common endings which are skipped while generating the decompound word
            // list, since they're not words on their own.
            'decompound_stopwords' => [
                'aars', 'aren', 'atic', 'atisch', 'atische', 'baar', 'bare', 'eerd', 'elbaar', 'elbare', 'elen', 'eling', 'elingen',
                'enset', 'eren', 'erset', 'eset', 'etische', 'heid', 'iend', 'ielen', 'iening', 'ijven', 'inder', 'inders',
                'ingen', 'isch', 'ische', 'lijk', 'matic', 'matisch', 'matische', 'ogen', 'oden', 'ound', 'sets', 'sset', 'ters',
                'tion', 'usief',
            ],
        ],
        'de' => [
            'stemmer'                   => 'light_german',
            'stopwords'                 => '_german_',
            'content_description_label' => 'Beschreibung',
            'content_category_label'    => 'Kategorie',
            'decompound_stopwords'      => [],
        ],
        'en' => [
            'stemmer'                   => 'light_english',
            'stopwords'                 => '_english_',
            'content_description_label' => 'Description',
            'content_category_label'    => 'Category',
            'decompound_stopwords'      => [],
        ],
    ],

    // Also search the query with the spaces removed, so a typo like "back pack"
    // still finds the compound word "backpack".
    'join_query_words' => true,

    // How many words of the search query have to match in the keyword queries, see:
    // https://docs.opensearch.org/latest/query-dsl/minimum-should-match/
    // Disabled (null) by default: any word matches. For example "2<-25%" requires all words
    // up to 2 words, and 75% of the words for longer queries, so "yoga bag" doesn't show every "yoga" product.
    'minimum_should_match' => null,

    // For queries with multiple words: all words have to match, spread over these fields.
    // Disabled (no fields) by default. With the compound word fields "zipper sweat shirt" finds "Zipper Sweatshirt":
    // 'fields' => ['name.language^8', 'semantic_search_compound_heads^6', 'semantic_search_compound_modifiers^3'],
    'compound_cross_fields' => [
        'fields' => [],
        'boost'  => 2,
    ],

    // Extra OpenSearch char filters for the language analyzers, keyed by name. They run
    // before tokenizing, at index and search time, for example to make "full-zip",
    // "full zip" and "fullzip" the same word:
    // 'fullzip' => ['type' => 'pattern_replace', 'pattern' => '(?i)\\b(full)[\\s-]+(zip)', 'replacement' => '$1$2'],
    // For more control, hook into the "semantic-search.analysis" Eventy filter, it
    // receives the analysis settings and the language code.
    'char_filters' => [],

    // Multiply the search score of products with a value for these attributes, keyed by
    // attribute code, e.g. 'style_general' => 2 so a search for "yoga" shows the clothing
    // before the yoga gear.
    'boost_attributes' => [],

    // Attribute codes that describe what the product actually is (e.g. style_general,
    // style_bottom, style_bags), so a search for "short" ranks shorts above a
    // "Short-Sleeve Tee". Combined with the last category step into "semantic_search_product_type".
    'product_type_attributes' => [],

    // Category paths starting with one of these are skipped when building the
    // product type, e.g. marketing collections that don't describe the product,
    // like 'Collections', 'Promotions' and 'What\'s New'.
    'product_type_excluded_category_prefixes' => [],

    // Attribute codes read from the product index when generating the decompound
    // word list with: php artisan rapidez:semantic-search:decompound-words
    'decompound_source_attributes' => ['name', 'category_lvl2', 'category_lvl3'],

    // Attribute codes included in the text that's embedded into a vector, with the
    // label used in front of their value, e.g. 'Material' => 'material'. Order matters: the
    // model truncates long texts, so put the most important attributes first.
    'content_attributes' => [],

    // The attribute and (truncated) length used for the description in the embedded text.
    // The label in front of it is per-language, see languages.*.content_description_label above.
    'content_description_attribute' => 'description',
    'content_description_length'    => 500,

    // Weights for the Searchkit fields this package adds to search_attributes, and the
    // boost factor for product_type_boost, see Index\BootsLanguageAnalyzer::applySearchkitDefaults().
    'language_field_weight'     => 8.0,
    'compound_heads_weight'     => 6.0,
    'compound_modifiers_weight' => 3.0,
    'product_type_weight'       => 10.0,
    'category_weight'           => 8,
    'product_type_boost_factor' => 3,
];
