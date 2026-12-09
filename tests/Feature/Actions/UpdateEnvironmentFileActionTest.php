<?php

declare(strict_types=1);

namespace Rapidez\SemanticSearch\Tests\Feature\Actions;

use Illuminate\Support\Facades\File;
use PHPUnit\Framework\Attributes\Test;
use Rapidez\SemanticSearch\Actions\UpdateEnvironmentFileAction;
use Rapidez\SemanticSearch\Tests\TestCase;

class UpdateEnvironmentFileActionTest extends TestCase
{
    protected ?string $originalEnvironment = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->originalEnvironment = File::exists(base_path('.env')) ? File::get(base_path('.env')) : null;
        File::put(base_path('.env'), "APP_NAME=Rapidez\nOPENSEARCH_EMBEDDING_MODEL_ID=old-model\n");
    }

    protected function tearDown(): void
    {
        $this->originalEnvironment === null
            ? File::delete(base_path('.env'))
            : File::put(base_path('.env'), $this->originalEnvironment);

        parent::tearDown();
    }

    #[Test]
    public function it_replaces_existing_values_and_adds_new_ones(): void
    {
        (new UpdateEnvironmentFileAction)([
            'OPENSEARCH_EMBEDDING_MODEL_ID'  => 'new-model',
            'OPENSEARCH_EMBEDDING_MIN_SCORE' => 0.7,
        ]);

        $this->assertSame(
            "APP_NAME=Rapidez\nOPENSEARCH_EMBEDDING_MODEL_ID=new-model\nOPENSEARCH_EMBEDDING_MIN_SCORE=0.7\n",
            File::get(base_path('.env')),
        );
    }

    #[Test]
    public function it_quotes_values_with_spaces_and_empty_values(): void
    {
        (new UpdateEnvironmentFileAction)([
            'OPENSEARCH_EMBEDDING_QUERY_PREFIX'   => 'query: ',
            'OPENSEARCH_EMBEDDING_PASSAGE_PREFIX' => '',
        ]);

        $environment = File::get(base_path('.env'));

        $this->assertStringContainsString("OPENSEARCH_EMBEDDING_QUERY_PREFIX=\"query: \"\n", $environment);
        $this->assertStringContainsString("OPENSEARCH_EMBEDDING_PASSAGE_PREFIX=\"\"\n", $environment);
    }
}
