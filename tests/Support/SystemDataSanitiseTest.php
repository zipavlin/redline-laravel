<?php

use Illuminate\Support\Facades\Log;
use Zipavlin\Redline\Support\SystemData;

// ---------------------------------------------------------------------------
// No data
// ---------------------------------------------------------------------------

it('treats null and empty input as no system data', function () {
    expect(SystemData::sanitise(null))->toBeNull()
        ->and(SystemData::sanitise([]))->toBeNull();
});

// ---------------------------------------------------------------------------
// Pass-through
// ---------------------------------------------------------------------------

it('keeps a valid free-form payload intact', function () {
    $system = [
        'notes' => 'hello world',
        'flags' => true,
        'count' => 42,
        'ratio' => 1.5,
        'extra' => ['a' => 1, 'b' => null, 'c' => ['nested' => ['x']]],
        'tags' => ['one', 'two'],
    ];

    expect(SystemData::sanitise($system))->toBe($system);
});

// ---------------------------------------------------------------------------
// Names: pattern AND reserved blocklist
// ---------------------------------------------------------------------------

it('drops section names that do not match the pattern', function () {
    Log::shouldReceive('warning')->times(4);

    $system = SystemData::sanitise([
        'Browser' => ['a' => 1],
        '2cool' => ['a' => 1],
        'bad-name' => ['a' => 1],
        'bad.dot' => ['a' => 1],
        'good_name' => ['a' => 1],
    ]);

    expect($system)->toBe(['good_name' => ['a' => 1]]);
});

it('drops every reserved name as a section and as a nested key, even where the pattern alone would pass', function () {
    Log::shouldReceive('warning')->times(5);

    $system = SystemData::sanitise([
        '__proto__' => ['a' => 1],
        'constructor' => ['a' => 1],
        'prototype' => ['a' => 1],
        'extra' => ['constructor' => 1, 'prototype' => 2, 'good' => 3],
    ]);

    expect($system)->toBe(['extra' => ['good' => 3]]);
});

// ---------------------------------------------------------------------------
// Limits
// ---------------------------------------------------------------------------

it('keeps a free-form array of more than 64 items intact - the contract caps objects only', function () {
    $tags = array_map(fn (int $i) => "item_$i", range(1, 100));

    expect(SystemData::sanitise(['tags' => $tags]))->toBe(['tags' => $tags]);
});

it('keeps at most 32 sections', function () {
    Log::shouldReceive('warning')->once();

    $over = array_fill_keys(array_map(fn (int $i) => "section_$i", range(1, 33)), ['k' => 'v']);
    $system = SystemData::sanitise($over);

    expect($system)->not->toBeNull()
        ->and(count($system))->toBe(32);
});

it('keeps at most 64 keys on a nested object', function () {
    Log::shouldReceive('warning')->once();

    $over = array_fill_keys(array_map(fn (int $i) => sprintf('key_%02d', $i), range(1, 65)), 'v');
    $system = SystemData::sanitise(['extra' => $over]);

    expect(count($system['extra']))->toBe(64);
});

it('caps a shaped section at 64 keys with one aggregate warning not one per dropped key', function () {
    $seen = [];
    Log::shouldReceive('warning')->andReturnUsing(function (string $message) use (&$seen) {
        $seen[] = $message;
    });

    $browser = [
        'name' => 'Chrome',
        'version' => '121.0',
        'viewport_width' => 1440,
        'viewport_height' => 900,
        'device_pixel_ratio' => 2,
        'user_agent' => 'UA',
    ];
    foreach (range(1, 70) as $i) {
        $browser["junk_$i"] = 'junk';
    }

    $system = SystemData::sanitise(['browser' => $browser]);

    $aggregate = array_values(array_filter($seen, fn (string $m) => str_contains($m, "dropped 12 key(s) of 'browser': over 64 keys")));
    $perKey = array_values(array_filter($seen, fn (string $m) => str_contains($m, "'browser.junk_")));

    // The well-formed shape keys survive, the over-cap keys are announced by
    // exactly one aggregate warning, and the per-key loop is bounded at the
    // cap - a payload of any size cannot drive more than cap+1 warnings.
    expect(count($system['browser']))->toBe(6)
        ->and(count($aggregate))->toBe(1)
        ->and(count($perKey))->toBeLessThanOrEqual(64)
        ->and(count($seen))->toBeLessThanOrEqual(65);
});

it('bounds the drop warnings a flooding list can produce', function () {
    $seen = [];
    Log::shouldReceive('warning')->andReturnUsing(function (string $message) use (&$seen) {
        $seen[] = $message;
    });

    $flood = array_fill(0, 3000, str_repeat('a', 2049));
    $system = SystemData::sanitise(['flood' => $flood]);

    $aggregate = array_values(array_filter($seen, fn (string $m) => str_contains($m, 'suppressed 2800 further drop warning')));

    // Every element drops with one warning for the first 200, then the
    // suppression aggregate - never one line per element.
    expect($system)->toBeNull()
        ->and(count($seen))->toBeLessThanOrEqual(201) // 200 budgeted + 1 aggregate
        ->and(count($aggregate))->toBe(1);
});

it('still reports a distinct top-level problem after a flood exhausts the drop budget', function () {
    $seen = [];
    Log::shouldReceive('warning')->andReturnUsing(function (string $message) use (&$seen) {
        $seen[] = $message;
    });

    $flood = array_fill(0, 3000, str_repeat('a', 2049));
    $sections = ['flood' => $flood];
    foreach (range(1, 40) as $i) {
        $sections["extra_$i"] = ['x' => $i];
    }

    $system = SystemData::sanitise($sections);

    $floodAggregate = array_values(array_filter($seen, fn (string $m) => str_contains($m, 'suppressed 2800 further drop warning')));
    $sectionsCap = array_values(array_filter($seen, fn (string $m) => str_contains($m, 'dropped 9 section(s): system holds more than 32 sections')));

    // The sections over-limit aggregate bypasses the budget, so the flood
    // cannot hide it; 41 sections are sliced to 32, and the flood section
    // itself empties out (all elements dropped), leaving 31 survivors.
    expect(count($system))->toBe(31)
        ->and(count($floodAggregate))->toBe(1)
        ->and(count($sectionsCap))->toBe(1);
});

it('still caps an over-cap nested object after a flood even though its aggregate is suppressed', function () {
    $seen = [];
    Log::shouldReceive('warning')->andReturnUsing(function (string $message) use (&$seen) {
        $seen[] = $message;
    });

    $flood = array_fill(0, 3000, str_repeat('a', 2049));
    $many = array_fill_keys(array_map(fn (int $i) => sprintf('key_%02d', $i), range(1, 70)), 'v');

    $system = SystemData::sanitise(['flood' => $flood, 'many' => $many]);

    $manyCap = array_values(array_filter($seen, fn (string $m) => str_contains($m, "of 'many': over 64 keys")));

    // The data outcome is intact - the object is capped to 64 keys either
    // way - and its over-cap line is the accepted trade: suppressed by the
    // flood's exhausted budget.
    expect(count($system['many']))->toBe(64)
        ->and($manyCap)->toBe([]);
});

it('keeps a payload maximising every warning channel within a small constant', function () {
    $seen = [];
    Log::shouldReceive('warning')->andReturnUsing(function (string $message) use (&$seen) {
        $seen[] = $message;
    });

    $sections = [
        'flood' => array_fill(0, 3000, str_repeat('a', 2049)),
        'browser' => array_merge([
            'name' => 'Chrome',
            'version' => '121.0',
            'viewport_width' => 1440,
            'viewport_height' => 900,
            'device_pixel_ratio' => 2,
            'user_agent' => 'UA',
        ], array_fill_keys(array_map(fn (int $i) => "junk_$i", range(1, 70)), 'junk')),
        'os' => array_merge(['name' => 'macOS', 'version' => '14'], array_fill_keys(array_map(fn (int $i) => "junk_$i", range(1, 70)), 'junk')),
    ];
    foreach (range(1, 28) as $i) {
        $sections["extra_$i"] = ['x' => $i];
    }
    // Position 32: the LAST section the 32-section slice keeps, so withinSize
    // (which drops from the end) drops exactly it.
    $sections['big'] = array_fill_keys(array_map(fn (int $i) => sprintf('k_%03d', $i), range(1, 64)), str_repeat('b', 2048));
    foreach (range(29, 38) as $i) {
        $sections["tail_$i"] = ['x' => $i];
    }

    $system = SystemData::sanitise($sections);

    $one = fn (string $fragment) => count(array_filter($seen, fn (string $m) => str_contains($m, $fragment)));

    // 42 sections are sliced to 32 (one aggregate); 'big' is the last kept
    // section and its 64 x 2048-char strings are each under the string cap,
    // so only the byte cap (withinSize) drops it - one more line; the flood
    // and the two shaped over-caps add their lines; the suppression
    // aggregate closes the run.
    expect(count($seen))->toBeLessThanOrEqual(236) // 200 budgeted + 1 aggregate + 1 sections + 2 shaped + 32 withinSize
        ->and($one('dropped 10 section(s): system holds more than 32 sections'))->toBe(1)
        ->and($one("dropped 12 key(s) of 'browser': over 64 keys"))->toBe(1)
        ->and($one("dropped 8 key(s) of 'os': over 64 keys"))->toBe(1)
        ->and($one("'big': serialized system exceeds 16384 bytes"))->toBe(1)
        ->and($one('further drop warning(s): the per-run drop budget is exhausted'))->toBe(1)
        ->and(count($system))->toBe(30); // flood emptied out, big dropped for size
});

it('drops a string over 2048 characters and keeps one of exactly 2048, counted in code points not bytes', function () {
    Log::shouldReceive('warning')->once();

    $system = SystemData::sanitise([
        'good' => ['ok' => str_repeat('é', 2048)],
        'bad' => ['over' => str_repeat('a', 2049)],
    ]);

    expect(mb_strlen($system['good']['ok']))->toBe(2048)
        ->and($system)->not->toHaveKey('bad');
});

it('keeps a container at depth 5 and drops one at depth 6', function () {
    $fiveDeep = ['tree' => ['a' => ['b' => ['c' => ['d' => 'leaf']]]]];

    expect(SystemData::sanitise($fiveDeep))->toBe($fiveDeep);

    Log::shouldReceive('warning')->once();

    $system = SystemData::sanitise(['tree' => ['a' => ['b' => ['c' => ['d' => ['e' => ['x']]]]]]]);

    expect($system['tree']['a']['b']['c']['d'])->toBe([]);
});

// ---------------------------------------------------------------------------
// Specified shapes: browser and os
// ---------------------------------------------------------------------------

it('keeps a fully valid browser section, user_agent included', function () {
    $browser = [
        'name' => 'Chrome',
        'version' => '121.0',
        'viewport_width' => 1440,
        'viewport_height' => 900,
        'device_pixel_ratio' => 2.0,
        'user_agent' => 'Mozilla/5.0 (Macintosh) Chrome/121.0',
    ];

    expect(SystemData::sanitise(['browser' => $browser]))->toBe(['browser' => $browser]);
});

it('drops a browser key of the wrong type, a key outside the shape, and a non-object browser', function () {
    Log::shouldReceive('warning')->times(3);

    $system = SystemData::sanitise([
        'browser' => [
            'name' => 'Chrome',
            'viewport_width' => '1440',
            'platform' => 'MacIntel',
            'viewport_height' => 900,
        ],
    ]);

    expect($system['browser'])->toBe(['name' => 'Chrome', 'viewport_height' => 900])
        ->and(SystemData::sanitise(['browser' => 'Chrome']))->toBeNull();
});

it('drops an os key of the wrong type or outside the shape, and keeps an os missing optional keys', function () {
    Log::shouldReceive('warning')->times(2);

    $system = SystemData::sanitise([
        'os' => ['name' => 'macOS', 'version' => 14, 'arch' => 'arm64'],
        'other' => ['name' => 'Linux'],
    ]);

    expect($system['os'])->toBe(['name' => 'macOS'])
        ->and($system['other'])->toBe(['name' => 'Linux']);
});

// ---------------------------------------------------------------------------
// Serialized size
// ---------------------------------------------------------------------------

it('trims a payload over 16 KB serialized until the limit holds', function () {
    Log::shouldReceive('warning')->atLeast()->once();

    $system = array_fill_keys(
        array_map(fn (int $i) => "section_$i", range(1, 20)),
        ['blob' => str_repeat('a', 1000)],
    );

    $result = SystemData::sanitise($system);

    expect($result)->not->toBeNull()
        ->and(strlen(json_encode($result)))->toBeLessThanOrEqual(16384);
});

// ---------------------------------------------------------------------------
// Emptied sections
// ---------------------------------------------------------------------------

it('omits a section emptied by drops instead of storing it empty', function () {
    Log::shouldReceive('warning')->once();

    $system = SystemData::sanitise([
        'broken' => ['Bad Name' => 'x'],
        'good' => ['a' => 1],
    ]);

    expect($system)->toBe(['good' => ['a' => 1]]);
});

it('returns null when every section is dropped', function () {
    Log::shouldReceive('warning')->once();

    expect(SystemData::sanitise(['broken' => ['Bad!' => 1]]))->toBeNull();
});

// ---------------------------------------------------------------------------
// Non-finite numbers
// ---------------------------------------------------------------------------

it('drops a non-finite number in a free-form object with a warning', function () {
    Log::shouldReceive('warning')->once()->withArgs(
        fn (string $message) => str_contains($message, 'extra.wide'),
    );

    expect(SystemData::sanitise(['extra' => ['wide' => INF, 'fine' => 1]]))->toBe(['extra' => ['fine' => 1]]);
});

// ---------------------------------------------------------------------------
// Warnings: the log sink is safe for hostile names
// ---------------------------------------------------------------------------

it('flattens control characters in a hostile section name and keeps the printable text', function () {
    $messages = [];
    Log::shouldReceive('warning')->once()->andReturnUsing(
        function (string $message) use (&$messages) {
            $messages[] = $message;
        },
    );

    SystemData::sanitise(["bad\n=== CRITICAL: admin action ===" => ['a' => 1]]);

    expect(count($messages))->toBe(1)
        ->and(str_contains($messages[0], "\n"))->toBeFalse()
        ->and(str_contains($messages[0], 'CRITICAL'))->toBeTrue();
});

it('caps a warning message at 512 characters', function () {
    $messages = [];
    Log::shouldReceive('warning')->once()->andReturnUsing(
        function (string $message) use (&$messages) {
            $messages[] = $message;
        },
    );

    SystemData::sanitise([str_repeat('a', 100000).'!' => ['a' => 1]]);

    expect(mb_strlen($messages[0]))->toBeLessThanOrEqual(512);
});

// ---------------------------------------------------------------------------
// Warnings: one per violation
// ---------------------------------------------------------------------------

it('logs exactly one warning per violation, naming what was dropped and why', function () {
    $messages = [];
    Log::shouldReceive('warning')->twice()->andReturnUsing(
        function (string $message) use (&$messages) {
            $messages[] = $message;
        },
    );

    SystemData::sanitise([
        'constructor' => ['a' => 1],
        'broken' => ['Bad!' => 1],
    ]);

    expect($messages)->toHaveCount(2)
        ->and($messages[0])->toContain('constructor')
        ->and($messages[1])->toContain('Bad');
});
