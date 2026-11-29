<?php

/**
 * Harness integrity guard: PHPUnit 12 silently ignores the deprecated @test
 * docblock annotation, so an annotated method is never collected and the suite
 * stays green while the tests disappear. A test needs it()/test() or the real
 * #[Test] attribute; the regex only matches a line carrying the annotation
 * alone, so prose mentioning it stays legal.
 */
it('collects every test without relying on the deprecated docblock annotation', function () {
    $offender = null;

    $sources = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(
        dirname(__DIR__).'/tests',
        FilesystemIterator::SKIP_DOTS,
    ));

    foreach ($sources as $source) {
        if (! $source->isFile() || $source->getExtension() !== 'php') {
            continue;
        }

        foreach (file($source->getPathname()) as $number => $line) {
            if (preg_match('/^\s*(\/\*\*|\*)\s*@test\s*(\*\/)?\s*$/', $line) === 1) {
                $offender = ['path' => $source->getPathname(), 'line' => $number + 1];

                break 2;
            }
        }
    }

    expect($offender)->toBeNull();
});
