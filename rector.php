<?php

declare(strict_types=1);

use Rector\Configuration\RectorConfigBuilder;

/** @var RectorConfigBuilder $rectorConfig */
$rectorConfig = require __DIR__ . '/vendor/rapidez/coding-standards/rector.php';

$rectorConfig->withPaths([
    __DIR__ . '/src',
    __DIR__ . '/config',
]);

/** Define additional rules here
 * @see: https://getrector.com/find-rule?activeRectorSetGroup=laravel
 *
 * @see: https://getrector.com/find-rule?activeRectorSetGroup=php
 *
 * @see: https://getrector.com/find-rule?activeRectorSetGroup=core
 */

/** @see: https://getrector.com/documentation/levels */
$rectorConfig->withPreparedSets(
    deadCode: true,
    codeQuality: true,
    codingStyle: true,
    typeDeclarations: true,
    typeDeclarationDocblocks: true,
);

return $rectorConfig;
