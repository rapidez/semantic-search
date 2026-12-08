<?php

declare(strict_types=1);

namespace Rapidez\SemanticSearch\Commands;

use Elastic\Elasticsearch\Client as ElasticsearchClient;
use Elastic\Elasticsearch\Response\Elasticsearch as ElasticsearchResponse;
use Http\Promise\Promise;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use OpenSearch\Client as OpenSearchClient;
use Rapidez\Core\Facades\Rapidez;
use Rapidez\Core\Models\Store;
use Rapidez\ScoutElasticSearch\Creator\ProxyClient;
use RuntimeException;

#[Description('Generate the word list used to split compound words like "veiligheidsschoen" in the product index')]
#[Signature('rapidez:semantic-search:decompound-words {--s|store=1 : The Magento store ID to read the product index from}')]
class GenerateDecompoundWordsCommand extends Command
{
    public function handle(ProxyClient $proxy): int
    {
        $client = $proxy->getInheritance();
        if (! $client instanceof OpenSearchClient && ! $client instanceof ElasticsearchClient) {
            $this->error('Unsupported search client');

            return static::FAILURE;
        }

        $storeOption = $this->option('store');
        if (is_array($storeOption)) {
            $this->error('The --store option must be a single store id.');

            return static::FAILURE;
        }

        $store = Store::query()
            ->whereKey($storeOption)
            ->firstOrFail();
        $language = substr((string) Rapidez::withStore($store, fn (): string => (string) Rapidez::config('general/locale/code')), 0, 2);
        $words = (array) Rapidez::withStore($store, fn (): array => $this->words($this->tokens($client), $language));

        $path = resource_path('search/decompound/' . $language . '.txt');
        File::ensureDirectoryExists(dirname($path));

        // Manually maintained additions, for words that are only used within compound words
        $extraPath = resource_path('search/decompound/' . $language . '.extra.txt');
        if (File::exists($extraPath)) {
            $words = array_unique([...$words, ...(file($extraPath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [])]);
            sort($words);
        }

        File::put($path, implode("\n", $words) . "\n");

        $this->info(count($words) . ' words saved to ' . $path . ', reindex with: php artisan rapidez:index');

        return static::SUCCESS;
    }

    /**
     * All words from the configured source attributes with their document count.
     *
     * @return array<string, int>
     */
    protected function tokens(OpenSearchClient|ElasticsearchClient $client): array
    {
        $tokens = [];
        $response = $this->toArray($client->search([
            'index'   => config('scout.prefix') . '_products_' . config('rapidez.store'),
            'scroll'  => '1m',
            'size'    => 2000,
            '_source' => config()->array('rapidez.semantic-search.decompound_source_attributes', []),
        ]));

        while (count($response['hits']['hits'])) {
            foreach ($response['hits']['hits'] as $hit) {
                $text = collect((array) ($hit['_source'] ?? []))->flatten()->filter(fn ($value): bool => is_string($value))->implode(' ');
                $text = mb_strtolower(@iconv('UTF-8', 'ASCII//TRANSLIT', $text) ?: $text);

                foreach (array_unique(preg_split('/[^a-z]+/', $text, -1, PREG_SPLIT_NO_EMPTY) ?: []) as $token) {
                    $tokens[$token] = ($tokens[$token] ?? 0) + 1;
                }
            }

            $response = $this->toArray($client->scroll(['scroll_id' => (string) $response['_scroll_id'], 'scroll' => '1m']));
        }

        return $tokens;
    }

    /**
     * Words used on their own that are also part of other words, like "boormachine"
     * and words used at the end of compound words, like "schoen" in "werkschoen".
     *
     * @param  array<string, int>  $tokens
     * @return array<int, string>
     */
    protected function words(array $tokens, string $language): array
    {
        $stopwords = config()->array("rapidez.semantic-search.languages.{$language}.decompound_stopwords", []);
        $vocabulary = array_keys($tokens);

        $words = array_filter($vocabulary, function (string $word) use ($tokens, $vocabulary): bool {
            if (strlen($word) < 4 || $tokens[$word] < 3) {
                return false;
            }

            $count = 0;

            foreach ($vocabulary as $token) {
                if ($token !== $word && strlen($token) > strlen($word) + 2 && str_contains($token, $word) && ++$count >= 2) {
                    return true;
                }
            }

            return false;
        });

        // Dutch-style compound words end with the main word: werk + schoen, veiligheid + s + schoen
        $heads = [];
        foreach ($vocabulary as $token) {
            for ($i = 3; $i <= strlen($token) - 5; $i++) {
                $left = substr($token, 0, $i);
                if (isset($tokens[$left]) || (str_ends_with($left, 's') && isset($tokens[substr($left, 0, -1)]))) {
                    $heads[substr($token, $i)][$token] = true;
                }
            }
        }

        $heads = array_filter($heads, fn (array $compounds): bool => count($compounds) >= 2);
        $heads = array_filter(array_keys($heads), function (string $head) use ($heads, $tokens): bool {
            // Skip parts of other words, like "choen" from "schoen" because of the linking s,
            // but keep "schoen" when "handschoen" exists as "hand" is a word on its own.
            foreach ($heads as $longer => $compounds) {
                $extra = substr($longer, 0, strlen($longer) - strlen($head));
                if (strlen($extra) >= 1 && strlen($extra) <= 4 && (strlen($extra) < 3 || ! isset($tokens[$extra])) && str_ends_with($longer, $head) && count($compounds) * 2 >= count($heads[$head])) {
                    return false;
                }
            }

            return true;
        });

        $words = array_diff(array_unique([...$words, ...$heads]), $stopwords);
        sort($words);

        return $words;
    }

    /**
     * Both supported clients can return a plain array; only the Elasticsearch client can also
     * return a response object (always array-like in our synchronous, non-"future" usage) or,
     * strictly by its type declarations, a Promise (which would only happen in async mode, which
     * this command never requests).
     *
     * @param  array<string, mixed>|ElasticsearchResponse|Promise  $response
     * @return array<string, mixed>
     */
    private function toArray(array|ElasticsearchResponse|Promise $response): array
    {
        if (is_array($response)) {
            return $response;
        }

        if ($response instanceof ElasticsearchResponse) {
            return $response->asArray();
        }

        throw new RuntimeException('Unexpected asynchronous response from the search client.');
    }
}
