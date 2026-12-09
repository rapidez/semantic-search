<?php

declare(strict_types=1);

namespace Rapidez\SemanticSearch\Tests\Feature\Actions;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\Test;
use Rapidez\SemanticSearch\Actions\DownloadModelFilesAction;
use Rapidez\SemanticSearch\Tests\TestCase;
use RuntimeException;

class DownloadModelFilesActionTest extends TestCase
{
    protected string $directory;

    protected function setUp(): void
    {
        parent::setUp();

        $this->directory = storage_path('framework/testing/semantic-search-download');
        File::ensureDirectoryExists($this->directory);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->directory);

        parent::tearDown();
    }

    #[Test]
    public function it_downloads_the_tokenizer_and_config_from_the_repo_root_when_they_are_not_next_to_the_onnx_file(): void
    {
        Http::fake([
            'huggingface.co/Xenova/bge-m3/resolve/main/onnx/model_int8.onnx'      => Http::response('onnx'),
            'huggingface.co/Xenova/bge-m3/resolve/main/onnx/model_int8.onnx_data' => Http::response('', 404),
            'huggingface.co/Xenova/bge-m3/resolve/main/onnx/*'                    => Http::response('', 404),
            'huggingface.co/Xenova/bge-m3/resolve/main/tokenizer.json'            => Http::response('tokenizer'),
            'huggingface.co/Xenova/bge-m3/resolve/main/config.json'               => Http::response('config'),
        ]);

        (new DownloadModelFilesAction)('Xenova/bge-m3', $this->directory, onnxFile: 'onnx/model_int8.onnx');

        $this->assertSame('onnx', File::get($this->directory . '/model.onnx'));
        $this->assertSame('tokenizer', File::get($this->directory . '/tokenizer.json'));
        $this->assertSame('config', File::get($this->directory . '/config.json'));
    }

    #[Test]
    public function it_rejects_an_onnx_export_with_its_weights_in_a_separate_file(): void
    {
        Http::fake([
            'huggingface.co/BAAI/bge-m3/resolve/main/onnx/model.onnx_data' => Http::response(),
        ]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('stores its weights in a separate onnx/model.onnx_data file');

        try {
            (new DownloadModelFilesAction)('BAAI/bge-m3', $this->directory);
        } finally {
            Http::assertNotSent(fn (Request $request): bool => $request->method() === 'GET');
        }
    }
}
