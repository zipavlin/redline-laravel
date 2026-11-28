<?php

/*
 * Ability decisions resolve through Support\Abilities or the User::can facade.
 * A role-attribute read anywhere else is a second, hidden authority, so the
 * allowed list is empty: every call site has moved onto the seam, and any entry
 * this scan finds is a regression.
 */
it('reads role attributes only inside the ability seam', function () {
    $expected = [];

    $root = dirname(__DIR__);
    $found = [];

    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root.'/src'));

    foreach ($files as $file) {
        if (! $file->isFile() || $file->getExtension() !== 'php') {
            continue;
        }

        // Comments may name the accessors freely; only code counts.
        $source = php_strip_whitespace($file->getPathname());

        if (preg_match('/(\?->|->)(isAdmin|isDeveloper|isGuest)\b/', $source) === 1) {
            $found[] = str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1));
        }
    }

    expect($found)->toBe($expected);
});
