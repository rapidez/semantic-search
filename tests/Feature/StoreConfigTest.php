<?php

declare(strict_types=1);

namespace Rapidez\SemanticSearch\Tests\Feature;

use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Event;
use Orchestra\Testbench\Attributes\DefineEnvironment;
use PHPUnit\Framework\Attributes\Test;
use Rapidez\SemanticSearch\Tests\TestCase;
use TorMorten\Eventy\Facades\Eventy;

class StoreConfigTest extends TestCase
{
    /**
     * @param  array<string, mixed>  $store
     */
    protected function setStore(array $store): void
    {
        config()->set('rapidez.store', $store['store_id']);
        Event::dispatch('rapidez:store-set', [$store]);
    }

    /**
     * @return array<string, float|int|string>
     */
    protected function searchAttributeWeights(): array
    {
        return collect(config()->array('rapidez.searchkit.search_attributes'))
            ->mapWithKeys(fn ($attribute): array => [$attribute['field'] => $attribute['weight']])
            ->all();
    }

    #[Test]
    public function it_applies_the_config_filter_when_the_store_is_set(): void
    {
        Eventy::addFilter('semantic-search.config', function (array $config, array $store): array {
            $config['boost_attributes'] = ['ebike_type' => $store['store_id']];
            $config['semantic']['scale'] = 500;

            return $config;
        }, 20, 2);

        $this->setStore(['store_id' => 2, 'code' => 'nl']);

        $this->assertSame(['ebike_type' => 2], config('rapidez.semantic-search.boost_attributes'));
        $this->assertSame(500, config('rapidez.semantic-search.semantic.scale'));
        $this->assertSame('intfloat/multilingual-e5-small', config('rapidez.semantic-search.semantic.model'));
    }

    #[Test]
    public function it_does_not_keep_the_filtered_config_of_the_previous_store(): void
    {
        Eventy::addFilter('semantic-search.config', function (array $config, array $store): array {
            if ($store['code'] === 'nl') {
                $config['join_query_words'] = false;
            }

            return $config;
        }, 20, 2);

        $this->setStore(['store_id' => 1, 'code' => 'nl']);
        $this->assertFalse(config('rapidez.semantic-search.join_query_words'));

        $this->setStore(['store_id' => 2, 'code' => 'de']);
        $this->assertTrue(config('rapidez.semantic-search.join_query_words'));
    }

    #[Test]
    public function it_updates_the_searchkit_weights_with_the_filtered_config(): void
    {
        Eventy::addFilter('semantic-search.config', function (array $config): array {
            $config['compound_heads_weight'] = 12.0;
            $config['product_type_boost_factor'] = 5;

            return $config;
        });

        $this->setStore(['store_id' => 1, 'code' => 'nl']);

        $this->assertSame(12.0, $this->searchAttributeWeights()['semantic_search_compound_heads']);
        $this->assertSame(5, config('rapidez.searchkit.product_type_boost.factor'));
        $this->assertCount(4, config()->array('rapidez.searchkit.search_attributes'));
    }

    #[Test]
    #[DefineEnvironment('usesProjectSearchkitConfig')]
    public function it_keeps_the_searchkit_entries_the_project_configured_itself(): void
    {
        Eventy::addFilter('semantic-search.config', function (array $config): array {
            $config['language_field_weight'] = 20.0;
            $config['product_type_boost_factor'] = 5;

            return $config;
        });

        $this->setStore(['store_id' => 1, 'code' => 'nl']);

        $this->assertSame(1, $this->searchAttributeWeights()['name.language']);
        $this->assertSame(['fields' => ['brand'], 'factor' => 7], config('rapidez.searchkit.product_type_boost'));
    }

    /**
     * @param  Application  $app
     */
    protected function usesProjectSearchkitConfig($app): void
    {
        $app['config']->set('rapidez.searchkit.search_attributes', [['field' => 'name.language', 'weight' => 1]]);
        $app['config']->set('rapidez.searchkit.product_type_boost', ['fields' => ['brand'], 'factor' => 7]);
    }
}
