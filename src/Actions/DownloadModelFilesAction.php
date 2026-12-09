<?php

declare(strict_types=1);

namespace Rapidez\SemanticSearch\Actions;

use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class DownloadModelFilesAction
{
    /**
     * Downloads the ONNX file as model.onnx, with the tokenizer.json and config.json next
     * to it in the repo, or in the repo root (where for example the Xenova exports have them).
     *
     * @param  ?callable(string $file, int $downloadTotal, int $downloadedBytes): void  $onProgress
     */
    public function __invoke(string $model, string $directory, bool $forceRedownload = false, ?callable $onProgress = null, string $onnxFile = 'onnx/model.onnx'): void
    {
        $onnxDirectory = dirname($onnxFile) === '.' ? '' : dirname($onnxFile) . '/';

        $files = [
            'model.onnx'     => [$onnxFile],
            'tokenizer.json' => array_unique([$onnxDirectory . 'tokenizer.json', 'tokenizer.json']),
            'config.json'    => array_unique([$onnxDirectory . 'config.json', 'config.json']),
        ];

        foreach ($files as $file => $candidates) {
            $path = $directory . '/' . $file;

            if (File::exists($path) && ! $forceRedownload) {
                continue;
            }

            if ($file === 'model.onnx') {
                // OpenSearch needs one self-contained file, the weights of these exports are in a separate file.
                throw_if(
                    $this->exists("https://huggingface.co/{$model}/resolve/main/{$onnxFile}_data"),
                    RuntimeException::class,
                    "{$model}/{$onnxFile} stores its weights in a separate {$onnxFile}_data file, which OpenSearch can't load. " .
                    'Choose a single file export with --onnx-file, for example a quantized version.',
                );
            }

            $this->download($model, $candidates, $path, function (int $downloadTotal, int $downloadedBytes) use ($onProgress, $file): void {
                if ($onProgress) {
                    $onProgress($file, $downloadTotal, $downloadedBytes);
                }
            });
        }
    }

    /**
     * @param  array<int, string>  $candidates
     * @param  callable(int $downloadTotal, int $downloadedBytes): void  $onProgress
     */
    protected function download(string $model, array $candidates, string $path, callable $onProgress): void
    {
        foreach ($candidates as $candidate) {
            $url = "https://huggingface.co/{$model}/resolve/main/{$candidate}";

            $response = Http::withOptions([
                'sink'     => $path,
                'progress' => $onProgress,
            ])->connectTimeout(10)->timeout(600)->get($url);

            if ($response->successful()) {
                return;
            }

            File::delete($path);
        }

        throw new RuntimeException(
            'Could not download ' . implode(' or ', $candidates) . " from {$model}. " .
            'Does this model have an ONNX export at that path?',
        );
    }

    protected function exists(string $url): bool
    {
        return Http::connectTimeout(10)->timeout(30)->head($url)->successful();
    }
}
