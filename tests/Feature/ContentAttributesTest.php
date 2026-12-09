<?php

declare(strict_types=1);

namespace Rapidez\SemanticSearch\Tests\Feature;

use Illuminate\Foundation\Application;
use PHPUnit\Framework\Attributes\Test;
use Rapidez\Core\Facades\Rapidez;
use Rapidez\SemanticSearch\SemanticSearchServiceProvider;
use Rapidez\SemanticSearch\Tests\TestCase;
use TorMorten\Eventy\EventServiceProvider;
use TorMorten\Eventy\Facades\Eventy;

class ContentAttributesTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Only the store locale is read from the Magento config.
        Rapidez::swap(new class
        {
            public function config(): string
            {
                return 'nl_NL';
            }
        });
    }

    #[Test]
    public function it_uses_the_super_attribute_labels_for_configurable_products(): void
    {
        $data = Eventy::filter('index.product.data', [
            'name'                        => 'Cube Kathmandu',
            'brand'                       => 'CUBE',
            'supplier_color'              => null,
            'super_supplier_color'        => [36077, 36458],
            'super_supplier_color_values' => [
                36077 => (object) ['children' => [1], 'value' => 36077, 'label' => 'Cedar / Chrome'],
                36458 => (object) ['children' => [2], 'value' => 36458, 'label' => 'Siverstar / Reflex'],
            ],
        ]);

        $this->assertStringContainsString('Merk: CUBE. Kleur: Cedar / Chrome, Siverstar / Reflex', $data['semantic_search_content']);
        $this->assertStringNotContainsString('36077', $data['semantic_search_content']);
    }

    #[Test]
    public function it_uses_the_labels_when_a_super_attribute_is_configured_directly(): void
    {
        config()->set('rapidez.semantic-search.content_attributes', ['Kleur' => 'super_supplier_color']);

        $data = Eventy::filter('index.product.data', [
            'name'                        => 'Cube Kathmandu',
            'super_supplier_color'        => [36077],
            'super_supplier_color_values' => [
                36077 => ['children' => [1], 'value' => 36077, 'label' => 'Cedar / Chrome'],
            ],
        ]);

        $this->assertStringContainsString('Kleur: Cedar / Chrome', $data['semantic_search_content']);
        $this->assertStringNotContainsString('36077', $data['semantic_search_content']);
    }

    #[Test]
    public function it_uses_the_attribute_value_for_simple_products(): void
    {
        $data = Eventy::filter('index.product.data', [
            'name'           => 'Basil Fietstas',
            'brand'          => 'Basil',
            'supplier_color' => 'Zwart',
        ]);

        $this->assertStringContainsString('Merk: Basil. Kleur: Zwart', $data['semantic_search_content']);
    }

    /**
     * @param  Application  $app
     * @return array<int, class-string>
     */
    protected function getPackageProviders($app): array
    {
        return [
            EventServiceProvider::class,
            SemanticSearchServiceProvider::class,
        ];
    }

    /**
     * @param  Application  $app
     */
    protected function defineEnvironment($app): void
    {
        $app['config']->set('rapidez.semantic-search.semantic.model_id', 'test-model');
        $app['config']->set('rapidez.semantic-search.content_attributes', [
            'Merk'  => 'brand',
            'Kleur' => 'supplier_color',
        ]);
    }
}
