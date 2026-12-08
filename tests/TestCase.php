<?php

declare(strict_types=1);

namespace Rapidez\SemanticSearch\Tests;

use Orchestra\Testbench\TestCase as Orchestra;
use Rapidez\SemanticSearch\SemanticSearchServiceProvider;
use TorMorten\Eventy\EventServiceProvider;

class TestCase extends Orchestra
{
    protected function getPackageProviders($app): array
    {
        return [
            EventServiceProvider::class,
            SemanticSearchServiceProvider::class,
        ];
    }
}
