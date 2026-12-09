<?php

declare(strict_types=1);

namespace Rapidez\SemanticSearch\Support;

class ClusterResourceName
{
    /**
     * Namespaces a resource name with the install's scout prefix, so multiple Rapidez
     * installations sharing one OpenSearch cluster don't collide on the same model/pipeline name.
     */
    public static function for(string $resource): string
    {
        return implode('_', array_filter(
            [config()
                ->string('scout.prefix'), $resource],
            fn (string $value): bool => $value !== '',
        ));
    }
}
