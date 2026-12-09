<?php

declare(strict_types=1);

namespace Rapidez\SemanticSearch\Tests\Feature;

use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\File;
use PHPUnit\Framework\Attributes\Test;
use Rapidez\Core\Facades\Rapidez;
use Rapidez\SemanticSearch\SemanticSearchServiceProvider;
use Rapidez\SemanticSearch\Tests\TestCase;
use TorMorten\Eventy\EventServiceProvider;
use TorMorten\Eventy\Facades\Eventy;

class LanguageAnalyzerTest extends TestCase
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

        File::ensureDirectoryExists(resource_path('search/decompound'));
        File::put(resource_path('search/decompound/nl.txt'), "fiets\nhelm\nkinder\ntas\n");
    }

    protected function tearDown(): void
    {
        File::deleteDirectory(resource_path('search'));

        parent::tearDown();
    }

    #[Test]
    public function it_indexes_the_first_part_of_a_compound_word_when_it_is_a_word_on_its_own(): void
    {
        $data = Eventy::filter('index.product.data', ['name' => 'Urban Iki Kinderhelm']);

        $this->assertSame('helm', $data['semantic_search_compound_heads']);
        $this->assertSame('kinder', $data['semantic_search_compound_modifiers']);
    }

    #[Test]
    public function it_does_not_index_the_first_part_of_a_compound_word_that_is_not_a_word_on_its_own(): void
    {
        $data = Eventy::filter('index.product.data', ['name' => 'Basil Zadeltas']);

        $this->assertSame('tas', $data['semantic_search_compound_heads']);
        $this->assertSame('', $data['semantic_search_compound_modifiers']);
    }

    #[Test]
    public function it_adds_the_configured_char_filters_to_both_language_analyzers(): void
    {
        config()->set('rapidez.semantic-search.char_filters', [
            'ebike' => ['type' => 'pattern_replace', 'pattern' => '(?i)\be[\s-]+(bike)', 'replacement' => 'e$1'],
        ]);

        $analysis = Eventy::filter('index.product.settings', [])['index']['analysis'];

        $this->assertSame('pattern_replace', $analysis['char_filter']['language_ebike']['type']);
        $this->assertSame(['language_ebike'], $analysis['analyzer']['language']['char_filter']);
        $this->assertSame(['language_ebike'], $analysis['analyzer']['language_search']['char_filter']);
    }

    #[Test]
    public function it_leaves_out_the_char_filter_definitions_without_configured_char_filters(): void
    {
        $analysis = Eventy::filter('index.product.settings', [])['index']['analysis'];

        $this->assertArrayNotHasKey('char_filter', $analysis);
        $this->assertSame([], $analysis['analyzer']['language']['char_filter']);
    }

    #[Test]
    public function it_lets_the_decompound_words_be_changed_through_an_eventy_filter(): void
    {
        Eventy::addFilter('semantic-search.decompound_words', fn (array $words, string $language): array => [...$words, $language === 'nl' ? 'slot' : ''], 20, 2);

        $data = Eventy::filter('index.product.data', ['name' => 'Kettingslot']);

        $this->assertSame('slot', $data['semantic_search_compound_heads']);
    }

    #[Test]
    public function it_lets_the_stemmer_overrides_be_changed_through_an_eventy_filter(): void
    {
        File::ensureDirectoryExists(resource_path('search/stemmer'));
        File::put(resource_path('search/stemmer/nl.txt'), "fiets => fiets\n");
        Eventy::addFilter('semantic-search.stemmer_overrides', fn (array $overrides): array => [...$overrides, 'fietsen => fiets']);

        $analysis = Eventy::filter('index.product.settings', [])['index']['analysis'];

        $this->assertSame(['fiets => fiets', 'fietsen => fiets'], $analysis['filter']['language_stemmer_override']['rules']);
    }

    #[Test]
    public function it_lets_the_analysis_be_changed_through_an_eventy_filter(): void
    {
        Eventy::addFilter('semantic-search.analysis', function (array $analysis, string $language): array {
            $analysis['analyzer']['language']['tokenizer'] = 'whitespace_' . $language;

            return $analysis;
        }, 20, 2);

        $analysis = Eventy::filter('index.product.settings', [])['index']['analysis'];

        $this->assertSame('whitespace_nl', $analysis['analyzer']['language']['tokenizer']);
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
}
