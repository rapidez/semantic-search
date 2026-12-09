<?php

declare(strict_types=1);

namespace Rapidez\SemanticSearch\Actions;

use Illuminate\Support\Facades\File;
use RuntimeException;
use ZipArchive;

class BuildModelArchiveAction
{
    /**
     * Zips model.onnx + tokenizer.json uncompressed (the model is binary already),
     * matching what OpenSearch expects for an ONNX text-embedding model.
     */
    public function __invoke(string $directory): string
    {
        $archive = $directory . '/model.zip';
        File::delete($archive);

        $zip = new ZipArchive;
        $openResult = $zip->open($archive, ZipArchive::CREATE | ZipArchive::OVERWRITE);

        throw_unless($openResult === true, RuntimeException::class, "Could not create the model archive at {$archive} (ZipArchive error code {$openResult}).");

        foreach (['model.onnx', 'tokenizer.json'] as $file) {
            throw_unless($zip->addFile($directory . '/' . $file, $file), RuntimeException::class, "Could not add {$file} to the model archive at {$archive}.");
            $zip->setCompressionName($file, ZipArchive::CM_STORE);
        }

        throw_unless($zip->close(), RuntimeException::class, "Could not finalize the model archive at {$archive}.");

        return $archive;
    }
}
