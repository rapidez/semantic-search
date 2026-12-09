<?php

declare(strict_types=1);

namespace Rapidez\SemanticSearch\Support;

use Illuminate\Support\Facades\Validator;

/**
 * Snapshot of progress through SetupSemanticSearchModelCommand, persisted via
 * ModelSetupStateStore so a failed/interrupted run can resume instead of starting over.
 */
/**
 * @phpstan-type Registration array{model_type: string, dimension: int, model_max_length: int, pooling_mode: string, normalize_result: bool, query_prefix: string, passage_prefix: string}
 */
class ModelSetupState
{
    /**
     * @param  Registration  $registration
     * @param  array<int, int>  $uploadedChunks
     */
    public function __construct(
        public string $model,
        public string $settingsHash,
        public array $registration,
        public ?string $modelId = null,
        public array $uploadedChunks = [],
        public bool $deployed = false,
        public bool $verified = false,
        public bool $pipelineSynced = false,
        public bool $envUpdated = false,
    ) {}

    /**
     * @param  Registration  $registration
     */
    public static function make(string $model, array $registration): self
    {
        return new self($model, static::hashRegistration($registration), $registration);
    }

    /**
     * @param  Registration  $registration
     */
    public static function hashRegistration(array $registration): string
    {
        return hash('sha256', json_encode($registration, JSON_THROW_ON_ERROR));
    }

    /**
     * Returns null for a partial/corrupt state file (e.g. truncated by an interrupted write),
     * so the caller treats it the same as "no state" instead of crashing on a missing key.
     *
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): ?self
    {
        $registration = $data['registration'] ?? null;

        if (
            ! isset($data['model'], $data['settings_hash'])
            || ! is_string($data['model'])
            || ! is_string($data['settings_hash'])
            || ! self::isValidRegistration($registration)
        ) {
            return null;
        }

        return new self(
            model: $data['model'],
            settingsHash: $data['settings_hash'],
            registration: $registration,
            modelId: is_string($data['model_id'] ?? null) ? $data['model_id'] : null,
            uploadedChunks: is_array($data['uploaded_chunks'] ?? null) ? $data['uploaded_chunks'] : [],
            deployed: (bool) ($data['deployed'] ?? false),
            verified: (bool) ($data['verified'] ?? false),
            pipelineSynced: (bool) ($data['pipeline_synced'] ?? false),
            envUpdated: (bool) ($data['env_updated'] ?? false),
        );
    }

    /**
     * @phpstan-assert-if-true Registration $registration
     */
    private static function isValidRegistration(mixed $registration): bool
    {
        if (! is_array($registration)) {
            return false;
        }

        return Validator::make($registration, [
            'model_type'       => ['required', 'string'],
            'dimension'        => ['required', 'integer'],
            'model_max_length' => ['required', 'integer'],
            'pooling_mode'     => ['required', 'string'],
            'normalize_result' => ['required', 'boolean'],
            'query_prefix'     => ['required', 'string'],
            'passage_prefix'   => ['required', 'string'],
        ])->passes();
    }

    /**
     * @param  Registration  $registration
     */
    public function matchesRegistration(array $registration): bool
    {
        return $this->settingsHash === static::hashRegistration($registration);
    }

    /**
     * @return array{model: string, settings_hash: string, registration: Registration, model_id: ?string, uploaded_chunks: array<int, int>, deployed: bool, verified: bool, pipeline_synced: bool, env_updated: bool}
     */
    public function toArray(): array
    {
        return [
            'model'           => $this->model,
            'settings_hash'   => $this->settingsHash,
            'registration'    => $this->registration,
            'model_id'        => $this->modelId,
            'uploaded_chunks' => $this->uploadedChunks,
            'deployed'        => $this->deployed,
            'verified'        => $this->verified,
            'pipeline_synced' => $this->pipelineSynced,
            'env_updated'     => $this->envUpdated,
        ];
    }

    /**
     * Resets everything from registration onward, keeping the model/registration answers,
     * for the "start over" path after cleaning up an orphaned OpenSearch model.
     */
    public function resetProgress(): void
    {
        $this->modelId = null;
        $this->uploadedChunks = [];
        $this->deployed = false;
        $this->verified = false;
        $this->pipelineSynced = false;
        $this->envUpdated = false;
    }
}
