<?php

declare(strict_types=1);

namespace Rapidez\SemanticSearch\Support;

use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Persists ModelSetupState to storage/app/semantic-search/<slug>/state.json, following the
 * same "write a local marker, check it on the next run" approach as rapidez/core's
 * `.last-index` file (see Rapidez\Core\Listeners\UpdateLatestIndexDate), so a run that fails
 * or gets interrupted partway through can be resumed instead of starting over.
 */
class ModelSetupStateStore
{
    public function path(string $model): string
    {
        return 'semantic-search/' . Str::slug($model) . '/state.json';
    }

    public function load(string $model): ?ModelSetupState
    {
        $path = $this->path($model);

        if (! Storage::disk('local')->exists($path)) {
            return null;
        }

        $data = json_decode(Storage::disk('local')->get($path) ?? '', true);

        if (! is_array($data)) {
            return null;
        }

        return ModelSetupState::fromArray($data);
    }

    public function save(ModelSetupState $state): void
    {
        $disk = Storage::disk('local');
        $path = $this->path($state->model);
        $tempPath = $path . '.' . Str::random(8) . '.tmp';

        // Write to a temp file then rename, so a process killed mid-write never leaves
        // a truncated state.json behind for the next run to choke on.
        $disk->put($tempPath, json_encode($state->toArray(), JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
        $disk->move($tempPath, $path);
    }

    public function delete(string $model): void
    {
        Storage::disk('local')->delete($this->path($model));
    }
}
