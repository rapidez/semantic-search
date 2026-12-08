<?php

declare(strict_types=1);

namespace Rapidez\SemanticSearch;

use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;
use Rapidez\SemanticSearch\Commands\GenerateDecompoundWordsCommand;
use Rapidez\SemanticSearch\Commands\RemoveSemanticSearchModelCommand;
use Rapidez\SemanticSearch\Commands\SetupSemanticSearchModelCommand;
use Rapidez\SemanticSearch\Commands\SetupSemanticSearchPipelineCommand;
use Rapidez\SemanticSearch\Index\BootsLanguageAnalyzer;
use Rapidez\SemanticSearch\Index\BootsSemanticSearch;
use TorMorten\Eventy\Facades\Eventy;

class SemanticSearchServiceProvider extends ServiceProvider
{
    use BootsLanguageAnalyzer;
    use BootsSemanticSearch;

    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__ . '/../config/rapidez/semantic-search.php', 'rapidez.semantic-search');
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->commands([
                GenerateDecompoundWordsCommand::class,
                RemoveSemanticSearchModelCommand::class,
                SetupSemanticSearchModelCommand::class,
                SetupSemanticSearchPipelineCommand::class,
            ]);

            $this->publishes([
                __DIR__ . '/../config/rapidez/semantic-search.php' => config_path('rapidez/semantic-search.php'),
            ], 'rapidez-semantic-search-config');
        }

        $this->bootStoreConfig();
        $this->bootLanguageAnalyzer();
        $this->bootSemanticSearch();
        $this->exposeToFrontend();
    }

    protected function bootStoreConfig(): void
    {
        // The config before any store is set, so the values of a previous store
        // never leak into the next one while "rapidez:index" loops the stores.
        $config = config()->array('rapidez.semantic-search', []);

        Event::listen('rapidez:store-set', function (array $store) use ($config): void {
            $storeConfig = config()->array('rapidez.stores.' . $store['code'] . '.semantic-search', []);
            Config::set('rapidez.semantic-search', Eventy::filter('semantic-search.config', array_replace($config, $storeConfig), $store));
            static::applySearchkitDefaults($this->projectSearchkitConfig);
        });
    }

    protected function exposeToFrontend(): void
    {
        Config::set('rapidez.frontend.exposed', collect((array) config('rapidez.frontend.exposed', []))
            ->push('semantic-search')
            ->unique()
            ->values()
            ->all());
    }
}
