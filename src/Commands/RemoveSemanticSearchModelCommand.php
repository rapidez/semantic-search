<?php

declare(strict_types=1);

namespace Rapidez\SemanticSearch\Commands;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use OpenSearch\Client as OpenSearchClient;
use Rapidez\ScoutElasticSearch\Creator\ProxyClient;
use Rapidez\SemanticSearch\Actions\DeleteModelGroupAction;
use Rapidez\SemanticSearch\Actions\ListModelsAction;
use Rapidez\SemanticSearch\Actions\UndeployAndDeleteModelAction;
use Rapidez\SemanticSearch\Support\ClusterResourceName;

#[Description('Undeploy and delete embedding models that are no longer used, to free the memory they take in OpenSearch')]
#[Signature('rapidez:semantic-search:remove-model
        {model_ids?* : Model ids to remove, asks which ones when empty}
        {--all : Also show models of other installations on this cluster, not only the ones with this SCOUT_PREFIX}
        {--force : Remove without asking for confirmation, except for the model in use}')]
class RemoveSemanticSearchModelCommand extends Command
{
    public function handle(
        ProxyClient $proxy,
        ListModelsAction $listModels,
        UndeployAndDeleteModelAction $undeployAndDeleteModel,
        DeleteModelGroupAction $deleteModelGroup,
    ): int {
        $client = $proxy->getInheritance();
        if (! $client instanceof OpenSearchClient) {
            $this->components->error('Semantic search requires OpenSearch, set SCOUT_SEARCH_BACKEND=opensearch');

            return static::FAILURE;
        }

        $currentModelId = config('rapidez.semantic-search.semantic.model_id');
        $prefix = ClusterResourceName::for('');

        // The cluster can be shared, models of other installations are only shown with --all.
        $models = collect($listModels($client))
            ->filter(fn (array $model): bool => $this->option('all') || $prefix === '' || str_starts_with($model['name'], $prefix . '_'))
            ->keyBy('id');

        if ($models->isEmpty()) {
            $this->components->info('No models found' . ($this->option('all') ? '.' : ', use --all to show models of other installations.'));

            return static::SUCCESS;
        }

        $this->table(['Id', 'Name', 'State', 'In use'], $models->map(fn (array $model): array => [
            $model['id'],
            $model['name'],
            $model['state'],
            $model['id'] === $currentModelId ? 'yes (OPENSEARCH_EMBEDDING_MODEL_ID)' : '',
        ])->all());

        /** @var array<int, string> $modelIds */
        $modelIds = (array) $this->argument('model_ids');

        if ($modelIds === []) {
            if (! $this->input->isInteractive()) {
                $this->components->error('Pass the model ids to remove.');

                return static::FAILURE;
            }

            $modelIds = (array) $this->choice('Which models do you want to remove? Separate multiple with a comma', $models->keys()->all(), multiple: true);
        }

        if ($unknown = array_diff($modelIds, $models->keys()->all())) {
            $this->components->error('Unknown model ids: ' . implode(', ', $unknown) . ($this->option('all') ? '' : ', use --all for models of other installations'));

            return static::FAILURE;
        }

        // --force never removes the model in use, that always needs a confirmation.
        if (in_array($currentModelId, $modelIds, true)) {
            $this->components->warn("Model {$currentModelId} is the configured OPENSEARCH_EMBEDDING_MODEL_ID, semantic search and indexing stop working without it.");

            if (! $this->input->isInteractive() || ! $this->confirm("Remove the model in use ({$currentModelId}) anyway?", false)) {
                $this->components->error('Not removed, set up another model first or remove it interactively.');

                return static::FAILURE;
            }
        }

        if (! $this->option('force') && ! $this->confirm('Undeploy and delete ' . implode(', ', $modelIds) . '?', true)) {
            return static::SUCCESS;
        }

        foreach ($models->only($modelIds) as $modelId => $model) {
            $this->components->task("Removing {$model['name']} ({$modelId})", function () use ($client, $undeployAndDeleteModel, $modelId): true {
                $undeployAndDeleteModel($client, $modelId);

                return true;
            });

            // Only possible when no other versions of the model are left in the group.
            if ($model['group_id'] && ! $deleteModelGroup($client, $model['group_id'])) {
                $this->components->warn("Model group {$model['group_id']} still has other model versions, it's kept.");
            }
        }

        return static::SUCCESS;
    }
}
