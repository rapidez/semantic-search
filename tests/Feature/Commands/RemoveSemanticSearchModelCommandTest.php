<?php

declare(strict_types=1);

namespace Rapidez\SemanticSearch\Tests\Feature\Commands;

use Mockery\MockInterface;
use OpenSearch\Client as OpenSearchClient;
use PHPUnit\Framework\Attributes\Test;
use Rapidez\ScoutElasticSearch\Creator\ProxyClient;
use Rapidez\SemanticSearch\Actions\DeleteModelGroupAction;
use Rapidez\SemanticSearch\Actions\ListModelsAction;
use Rapidez\SemanticSearch\Actions\UndeployAndDeleteModelAction;
use Rapidez\SemanticSearch\Tests\TestCase;

class RemoveSemanticSearchModelCommandTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config()->set('scout.prefix', 'shop');
        config()->set('rapidez.semantic-search.semantic.model_id', 'in-use');

        $this->app->instance(ProxyClient::class, new ProxyClient($this->mock(OpenSearchClient::class)));
        $this->mock(ListModelsAction::class, fn (MockInterface $mock) => $mock->allows('__invoke')->andReturn([
            ['id' => 'in-use', 'name' => 'shop_intfloat/multilingual-e5-small', 'state' => 'DEPLOYED', 'group_id' => 'group-in-use'],
            ['id' => 'old', 'name' => 'shop_Xenova/bge-m3', 'state' => 'DEPLOYED', 'group_id' => 'group-old'],
            ['id' => 'other-shop', 'name' => 'other_intfloat/multilingual-e5-small', 'state' => 'DEPLOYED', 'group_id' => 'group-other'],
        ]));
    }

    #[Test]
    public function it_removes_an_unused_model_and_its_group(): void
    {
        $this->mock(UndeployAndDeleteModelAction::class)->expects('__invoke')->withArgs(fn ($client, string $modelId): bool => $modelId === 'old');
        $this->mock(DeleteModelGroupAction::class)->expects('__invoke')->withArgs(fn ($client, string $groupId): bool => $groupId === 'group-old')->andReturn(true);

        $this->artisan('rapidez:semantic-search:remove-model', ['model_ids' => ['old'], '--force' => true])
            ->assertSuccessful();
    }

    #[Test]
    public function it_does_not_remove_the_model_in_use_with_force(): void
    {
        $this->mock(UndeployAndDeleteModelAction::class)->expects('__invoke')->never();

        $this->artisan('rapidez:semantic-search:remove-model', ['model_ids' => ['in-use'], '--force' => true, '--no-interaction' => true])
            ->assertFailed();
    }

    #[Test]
    public function it_does_not_remove_models_of_other_installations_without_all(): void
    {
        $this->mock(UndeployAndDeleteModelAction::class)->expects('__invoke')->never();

        $this->artisan('rapidez:semantic-search:remove-model', ['model_ids' => ['other-shop'], '--force' => true])
            ->expectsOutputToContain('Unknown model ids: other-shop')
            ->assertFailed();
    }
}
