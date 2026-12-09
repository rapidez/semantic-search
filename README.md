# Rapidez Semantic Search

Semantic (vector) search for the Rapidez product search with an OpenSearch ML model. It also adds a language analyzer (stemming, compound words and product type boosting). See the [Rapidez semantic search docs](https://docs.rapidez.io/5.x/semantic-search.html).

## Requirements

- OpenSearch (`SCOUT_SEARCH_BACKEND=opensearch`) with the `ml-commons`, `k-NN` and `neural-search` plugins (regular Opensearch installs have these)
- `indices.query.bool.max_clause_count: 8192` in `opensearch.yml`

## Installation

```bash
composer require rapidez/semantic-search
php artisan rapidez:semantic-search:setup-model
php artisan rapidez:semantic-search:pipeline
php artisan rapidez:semantic-search:decompound-words
php artisan rapidez:index --types=products
```

The `setup-model` command downloads the model, deploys it in OpenSearch and writes the `OPENSEARCH_EMBEDDING_*` variables to your `.env`.

The search query of the product listing and the autocomplete changes automatically with a relevance query modifier. Other indexes are not changed.

### Change the search query

Add your own relevance query modifier. Modifiers run in the order they are added, so a modifier in your `app.js` gets the query of this package:

```js
import { addRelevanceQueryModifier } from 'Vendor/rapidez/core/resources/js/stores/useRelevanceQueryModifiers'
import { isProductIndex } from 'Vendor/rapidez/semantic-search/resources/js/semanticSearchQuery'

addRelevanceQueryModifier((relevanceQuery, { indexName }) => {
    if (!isProductIndex(indexName)) {
        return relevanceQuery
    }

    return {
        function_score: {
            query: relevanceQuery,
            field_value_factor: { field: 'search_weight', modifier: 'log2p', missing: 0 },
            boost_mode: 'multiply',
        },
    }
})
```

## Configuration

```bash
php artisan vendor:publish --tag=rapidez-semantic-search-config
```

The most important options in `config/rapidez/semantic-search.php`:

| Option | Description |
|---|---|
| `product_type_attributes` | Attribute codes that describe what the product is |
| `product_type_excluded_category_prefixes` | Category paths that do not describe the product |
| `content_attributes` | `'Label' => 'attribute_code'` pairs in the embedded text, most important first |
| `decompound_source_attributes` | Attributes used to generate the compound word list |
| `boost_attributes` | `'attribute_code' => factor`, boosts products with a value for the attribute |
| `minimum_should_match` | How many words of the query have to match. Disabled (`null`, any word matches) by default. For example `2<-25%`: all words up to 2 words, 75% for longer queries |
| `compound_cross_fields` | `fields` and `boost` of the query that matches all words over the name and the compound word parts, so "zipper sweat shirt" finds "Zipper Sweatshirt". Disabled (no fields) by default |
| `char_filters` | Extra OpenSearch char filters, for example to make "full-zip" and "full zip" the same |
| `*_weight`, `product_type_boost_factor` | Weights of the fields this package adds to `rapidez.searchkit` |

Use the `semantic-search.config` and `semantic-search.analysis` Eventy filters for more control.

Word lists go in `resources/search/decompound/{language}.txt` and `resources/search/stemmer/{language}.txt`.

To match words over multiple attributes (like "cotton hoodie"), add this to `config/rapidez/searchkit.php`:

```php
'cross_fields_attributes' => ['fields' => ['name', 'material'], 'weight' => 4],
```

## Models

| Model | Dimensions | Notes |
|---|---|---|
| `intfloat/multilingual-e5-small` (default) | 384 | Fast, scores are close together so `min_score` is sensitive |
| `Xenova/bge-m3` | 1024 | Better with synonyms and other languages, about 2x slower |

```bash
php artisan rapidez:semantic-search:setup-model --model=Xenova/bge-m3
php artisan rapidez:index --types=products
```

Remove models you do not use, they use memory in OpenSearch:

```bash
php artisan rapidez:semantic-search:remove-model
```

## License

GNU General Public License v3. Please see [License File](LICENSE) for more information.
