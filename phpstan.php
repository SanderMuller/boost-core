<?php declare(strict_types=1);

use SanderMuller\PhpstanPreset\Preset;

return Preset::package()
    ->withExcludePaths([
        'tests/Fixtures/*',
    ])
    // boost-core's own choice: constants stay untyped.
    ->withParameters([
        'type_coverage' => ['constant' => 0],
    ])
    // Pest's `$this->foo` in beforeEach binds dynamic properties on the test scope.
    ->withIgnoredError(identifier: 'property.notFound', paths: ['tests/*'], reportUnmatched: false)
    ->withIgnoredError(identifier: 'method.nonObject', paths: ['tests/*'], reportUnmatched: false)
    // putenv is the only reliable way to set env vars that getenv() reads.
    ->withIgnoredError(identifier: 'disallowed.function', message: '#Calling putenv\(\) is forbidden#', paths: ['tests/*'], reportUnmatched: false)
    ->build();
