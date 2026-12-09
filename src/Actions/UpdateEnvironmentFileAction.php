<?php

declare(strict_types=1);

namespace Rapidez\SemanticSearch\Actions;

use Illuminate\Support\Facades\File;

class UpdateEnvironmentFileAction
{
    /**
     * @param  array<string, string|int|float>  $values
     * @return array<string, string>
     */
    public function __invoke(array $values, bool $write = true): array
    {
        // Quoted when empty or with spaces, like the "query: " prefix.
        $values = array_map(fn (string|int|float $value): string => preg_match('/^[^\s"#]+$/', (string) $value) ? (string) $value : '"' . addcslashes((string) $value, '"\\') . '"', $values);

        if (! $write) {
            return $values;
        }

        $path = base_path('.env');
        $env = File::exists($path) ? File::get($path) : '';

        foreach ($values as $key => $value) {
            $pattern = '/^' . preg_quote($key, '/') . '=.*/m';

            if (preg_match($pattern, $env)) {
                // Escape backslashes/$ in the replacement so a value is never misread as a backreference.
                $escapedValue = str_replace(['\\', '$'], ['\\\\', '\\$'], $value);
                $env = preg_replace($pattern, "{$key}={$escapedValue}", $env) ?? $env;
            } else {
                $env = rtrim($env) . "\n{$key}={$value}\n";
            }
        }

        File::put($path, $env);

        return $values;
    }
}
