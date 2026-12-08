<?php

declare(strict_types=1);

namespace Rapidez\SemanticSearch\Commands;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use OpenSearch\Client as OpenSearchClient;
use Rapidez\ScoutElasticSearch\Creator\ProxyClient;
use Rapidez\SemanticSearch\Actions\ApplyClusterSettingsAction;
use Rapidez\SemanticSearch\Actions\BuildModelArchiveAction;
use Rapidez\SemanticSearch\Actions\CreateOrUpdatePipelineAction;
use Rapidez\SemanticSearch\Actions\DeployModelAction;
use Rapidez\SemanticSearch\Actions\DownloadModelFilesAction;
use Rapidez\SemanticSearch\Actions\GetModelStateAction;
use Rapidez\SemanticSearch\Actions\RegisterModelAction;
use Rapidez\SemanticSearch\Actions\UndeployAndDeleteModelAction;
use Rapidez\SemanticSearch\Actions\UpdateEnvironmentFileAction;
use Rapidez\SemanticSearch\Actions\UploadModelChunksAction;
use Rapidez\SemanticSearch\Actions\VerifyModelAction;
use Rapidez\SemanticSearch\Support\ClusterResourceName;
use Rapidez\SemanticSearch\Support\ModelSetupState;
use Rapidez\SemanticSearch\Support\ModelSetupStateStore;
use RuntimeException;

/**
 * @phpstan-import-type Registration from ModelSetupState
 */
#[Description('Download, register, upload and deploy an embedding model in OpenSearch for semantic search')]
#[Signature('rapidez:semantic-search:setup-model
        {--model= : HuggingFace model repo to register, defaults to config(rapidez.semantic-search.semantic.model)}
        {--onnx-file= : Path of the ONNX file in the repo, defaults to the model preset or onnx/model.onnx}
        {--chunk-size=10000000 : Upload chunk size in bytes, OpenSearch splits larger uploads anyway}
        {--keep-download : Keep the downloaded model files afterwards instead of deleting them}')]
class SetupSemanticSearchModelCommand extends Command
{
    public function handle(
        ProxyClient $proxy,
        ModelSetupStateStore $stateStore,
        ApplyClusterSettingsAction $applyClusterSettings,
        DownloadModelFilesAction $downloadModelFiles,
        BuildModelArchiveAction $buildModelArchive,
        RegisterModelAction $registerModel,
        UploadModelChunksAction $uploadModelChunks,
        DeployModelAction $deployModel,
        VerifyModelAction $verifyModel,
        GetModelStateAction $getModelState,
        UndeployAndDeleteModelAction $undeployAndDeleteModel,
        CreateOrUpdatePipelineAction $createOrUpdatePipeline,
        UpdateEnvironmentFileAction $updateEnvironmentFile,
    ): int {
        $client = $proxy->getInheritance();
        if (! $client instanceof OpenSearchClient) {
            $this->components->error('Semantic search requires OpenSearch, set SCOUT_SEARCH_BACKEND=opensearch');

            return static::FAILURE;
        }

        $chunkSize = (int) $this->option('chunk-size');

        $this->components->info('Setting up a semantic search embedding model in OpenSearch');

        $model = (string) ($this->option('model') ?: $this->ask(
            'Which HuggingFace model do you want to download and register?',
            config()->string('rapidez.semantic-search.semantic.model', 'intfloat/multilingual-e5-small'),
        ));

        if ($this->confirm('Apply the required cluster settings (ml_commons only_run_on_ml_node / native_memory_threshold / allow_registering_model_via_local_file)?', true)) {
            $this->components->task('Applying ml_commons cluster settings', function () use ($client, $applyClusterSettings): true {
                $applyClusterSettings($client);

                return true;
            });
        }

        $this->components->warn(
            'Make sure "indices.query.bool.max_clause_count: 8192" is set in opensearch.yml on every node ' .
            "and the cluster has been restarted — without it, complex queries will fail. This can't be set via the API.",
        );
        $this->components->warn(
            'The ml_commons settings applied above can alternatively be set statically in opensearch.yml if your ' .
            "environment doesn't support dynamic cluster settings for them. Note: Amazon's managed OpenSearch Service " .
            'does not support setting allow_registering_model_via_local_file dynamically at all — on managed/AWS ' .
            'OpenSearch that one specifically must go in opensearch.yml (self-hosted only) or be left false.',
        );
        if (! $this->confirm("Continue once that's confirmed?", true)) {
            return static::SUCCESS;
        }

        $preset = $this->preset($model);
        $onnxFile = (string) ($this->option('onnx-file') ?: $this->ask(
            'Which ONNX file in the repo? It has to be a single file, not an export with a separate .onnx_data file',
            (string) ($preset['onnx_file'] ?? 'onnx/model.onnx'),
        ));

        $directory = storage_path('app/semantic-search/' . Str::slug($model . '-' . $onnxFile));
        File::ensureDirectoryExists($directory);

        $forceRedownload = (File::exists($directory . '/model.onnx') || File::exists($directory . '/tokenizer.json') || File::exists($directory . '/config.json'))
            && $this->confirm('Model files already downloaded, redownload them?', false);

        $this->components->task('Downloading model files', function () use ($model, $directory, $forceRedownload, $downloadModelFiles, $onnxFile): true {
            $bar = $this->output->createProgressBar();
            $bar->setFormat('  Downloading %current%/%max% bytes [%bar%] %percent:3s%%');

            $downloadModelFiles($model, $directory, $forceRedownload, function (string $file, int $downloadTotal, int $downloadedBytes) use ($bar): void {
                if ($downloadTotal > 0) {
                    $bar->setMaxSteps($downloadTotal);
                    $bar->setProgress($downloadedBytes);
                }
            }, $onnxFile);

            $bar->finish();
            $this->newLine();

            return true;
        });

        $modelConfig = (array) (json_decode(File::get($directory . '/config.json'), true) ?: []);
        $registration = $this->askRegistrationDetails($model, $modelConfig, $preset);

        $state = $this->resolveState($model, $registration, $stateStore, $client, $getModelState, $undeployAndDeleteModel);

        $archive = $buildModelArchive($directory);
        $name = ClusterResourceName::for($model);

        if (! $state->modelId) {
            $this->components->task('Registering model metadata', function () use (&$state, $client, $registerModel, $name, $archive, $registration, $directory, $chunkSize, $stateStore): true {
                $configJson = File::get($directory . '/config.json');
                $state->modelId = $registerModel($client, $name, $archive, $registration, $configJson, $chunkSize);
                $stateStore->save($state);

                return true;
            });
        }

        throw_if($state->modelId === null, RuntimeException::class, 'Model registration did not produce a model id.');

        $modelId = $state->modelId;

        $this->components->twoColumnDetail('Model id', $modelId);

        $size = filesize($archive);
        throw_if($size === false, RuntimeException::class, "Could not read the model archive at {$archive}.");

        $totalChunks = (int) ceil($size / $chunkSize);
        if (count($state->uploadedChunks) < $totalChunks) {
            $bar = $this->output->createProgressBar($totalChunks);
            $bar->setFormat('  Uploading chunks %current%/%max% [%bar%] %percent:3s%%');
            $bar->setProgress(count($state->uploadedChunks));
            $bar->start();

            $uploadModelChunks($client, $modelId, $archive, $chunkSize, $state->uploadedChunks, function (int $index) use (&$state, $stateStore, $bar): void {
                $state->uploadedChunks[] = $index;
                $stateStore->save($state);
                $bar->advance();
            });

            $bar->finish();
            $this->newLine();
        }

        if (! $state->deployed) {
            $this->components->task('Deploying model', function () use (&$state, $client, $deployModel, $stateStore, $modelId): true {
                $deployModel($client, $modelId);
                $state->deployed = true;
                $stateStore->save($state);

                return true;
            });
        }

        if (! $state->verified) {
            $this->components->task('Verifying the model responds to a test query', function () use (&$state, $client, $verifyModel, $registration, $stateStore, $modelId): true {
                $verifyModel($client, $modelId, $registration['query_prefix']);
                $state->verified = true;
                $stateStore->save($state);

                return true;
            });
        }

        if (! $this->option('keep-download')) {
            File::deleteDirectory($directory);
        }

        if (! $state->envUpdated) {
            $environment = [
                'OPENSEARCH_EMBEDDING_MODEL'           => $model,
                'OPENSEARCH_EMBEDDING_MODEL_ID'        => $modelId,
                'OPENSEARCH_EMBEDDING_MODEL_DIMENSION' => $registration['dimension'],
                'OPENSEARCH_EMBEDDING_QUERY_PREFIX'    => $registration['query_prefix'],
                'OPENSEARCH_EMBEDDING_PASSAGE_PREFIX'  => $registration['passage_prefix'],
                ...$this->askScoreSettings($preset),
            ];

            if ($this->confirm('Write the model id and settings (' . implode(', ', array_keys($environment)) . ') to .env?', true)) {
                $updateEnvironmentFile($environment);
                $state->envUpdated = true;
            } else {
                $values = $updateEnvironmentFile($environment, write: false);
                $this->components->warn('Set these manually: ' . collect($values)->map(fn ($value, $key): string => "{$key}={$value}")->implode(' '));
            }

            $stateStore->save($state);
        }

        $this->components->info('Model "' . $modelId . '" is deployed and ready.');

        if (! $state->pipelineSynced) {
            if ($this->confirm('Create/update the ingest pipeline now?', true)) {
                $pipelineId = config()
                    ->string('rapidez.semantic-search.semantic.pipeline');
                $createOrUpdatePipeline($client, $pipelineId, $modelId);
                $this->components->info('Pipeline "' . $pipelineId . '" saved.');
                $state->pipelineSynced = true;
            }

            $stateStore->save($state);
        }

        $stateStore->delete($model);

        $this->components->info('Reindex to start using it: php artisan rapidez:index --types=products');

        return static::SUCCESS;
    }

    /**
     * Loads any resumable state for $model and reconciles it against the actual OpenSearch
     * model state (the real source of truth — local state alone could be stale if the model
     * was deleted out-of-band). Returns a state ready to continue the run from.
     *
     * @param  Registration  $registration
     */
    protected function resolveState(
        string $model,
        array $registration,
        ModelSetupStateStore $stateStore,
        OpenSearchClient $client,
        GetModelStateAction $getModelState,
        UndeployAndDeleteModelAction $undeployAndDeleteModel,
    ): ModelSetupState {
        $state = $stateStore->load($model);

        if (! $state instanceof ModelSetupState) {
            return ModelSetupState::make($model, $registration);
        }

        if (! $state->modelId) {
            // Registration itself never completed last time, nothing to reconcile against OpenSearch.
            if (! $state->matchesRegistration($registration)) {
                return ModelSetupState::make($model, $registration);
            }

            return $state;
        }

        $remote = $getModelState($client, $state->modelId);

        if (! $remote) {
            $this->components->warn('The previously registered model "' . $state->modelId . '" no longer exists in OpenSearch, registering it again.');
            $state->resetProgress();

            return $state->matchesRegistration($registration) ? $state : ModelSetupState::make($model, $registration);
        }

        if (! $state->matchesRegistration($registration)) {
            $this->components->warn('Registration settings changed since the incomplete run for "' . $model . '" — the previous model must be undeployed and deleted before starting over.');

            throw_unless(
                $this->confirm('Undeploy and delete model "' . $state->modelId . '" to start over?', true),
                RuntimeException::class,
                'Cannot continue: registration settings changed and the previous model was not cleaned up.',
            );

            $undeployAndDeleteModel($client, $state->modelId);

            return ModelSetupState::make($model, $registration);
        }

        $this->components->warn(sprintf(
            'Found an incomplete setup for "%s": registered (id=%s), %d/%d chunks uploaded, %s, %s.',
            $model,
            $state->modelId,
            count($state->uploadedChunks),
            $remote['total_chunks'] ?? '?',
            $state->deployed ? 'deployed' : 'not yet deployed',
            $state->verified ? 'verified' : 'not yet verified',
        ));

        if ($this->choice('Resume from here, or start over?', ['Resume', 'Start over'], 0) === 'Start over') {
            $this->components->info('Undeploying and deleting the previous incomplete model ' . $state->modelId . '...');
            $undeployAndDeleteModel($client, $state->modelId);

            return ModelSetupState::make($model, $registration);
        }

        return $state;
    }

    /**
     * The known settings of a model, see config(rapidez.semantic-search.model_presets).
     *
     * @return array<string, mixed>
     */
    protected function preset(string $model): array
    {
        // Not with dot notation, model names can contain dots.
        $preset = config()->array('rapidez.semantic-search.model_presets', [])[$model] ?? [];

        return is_array($preset) ? $preset : [];
    }

    /**
     * Each model has its own range of similarity scores, so these differ per model.
     *
     * @param  array<string, mixed>  $preset
     * @return array{OPENSEARCH_EMBEDDING_MIN_SCORE: float, OPENSEARCH_EMBEDDING_SCALE: int}
     */
    protected function askScoreSettings(array $preset): array
    {
        if ($preset === []) {
            $this->components->warn('No preset for this model: tune the min score and scale by comparing the scores of relevant products and noise.');
        }

        return [
            'OPENSEARCH_EMBEDDING_MIN_SCORE' => (float) $this->ask(
                'Minimum similarity score, below this the semantic match is noise',
                (string) ($preset['min_score'] ?? config()->float('rapidez.semantic-search.semantic.min_score', 0.905)),
            ),
            'OPENSEARCH_EMBEDDING_SCALE' => (int) $this->ask(
                'Multiplier for the similarity score above the minimum',
                (string) ($preset['scale'] ?? config()->integer('rapidez.semantic-search.semantic.scale', 3000)),
            ),
        ];
    }

    /**
     * @param  array<string, mixed>  $modelConfig
     * @param  array<string, mixed>  $preset
     * @return Registration
     */
    protected function askRegistrationDetails(string $model, array $modelConfig, array $preset = []): array
    {
        $isDefaultModel = $model === config()->string('rapidez.semantic-search.semantic.model', '');

        $modelType = (string) ($modelConfig['model_type'] ?? 'bert');

        $dimension = (int) $this->ask(
            "Embedding dimension (the model's hidden size, also written as embedding size)",
            (string) ($modelConfig['hidden_size'] ?? config()->integer('rapidez.semantic-search.semantic.dimension', 384)),
        );

        $modelMaxLength = (int) $this->ask(
            'Maximum input tokens',
            (string) ($preset['model_max_length'] ?? $modelConfig['max_position_embeddings'] ?? config()->integer('rapidez.semantic-search.semantic.model_max_length', 512)),
        );

        $poolingMode = strtoupper((string) $this->ask('Pooling mode (MEAN or CLS)', (string) ($preset['pooling_mode'] ?? config()->string('rapidez.semantic-search.semantic.pooling_mode', 'MEAN'))));

        $normalizeResult = $this->confirm('Normalize the embedding result?', (bool) ($preset['normalize_result'] ?? config()->boolean('rapidez.semantic-search.semantic.normalize_result', true)));

        $queryPrefix = (string) $this->ask(
            "Prefix to put in front of search queries (empty if this model doesn't need one)",
            (string) ($preset['query_prefix'] ?? ($isDefaultModel ? config()->string('rapidez.semantic-search.semantic.query_prefix', 'query: ') : '')),
        );

        $passagePrefix = (string) $this->ask(
            "Prefix to put in front of indexed product text (empty if this model doesn't need one)",
            (string) ($preset['passage_prefix'] ?? ($isDefaultModel ? config()->string('rapidez.semantic-search.semantic.passage_prefix', 'passage: ') : '')),
        );

        return [
            'model_type'       => $modelType,
            'dimension'        => $dimension,
            'model_max_length' => $modelMaxLength,
            'pooling_mode'     => $poolingMode,
            'normalize_result' => $normalizeResult,
            'query_prefix'     => $queryPrefix,
            'passage_prefix'   => $passagePrefix,
        ];
    }
}
