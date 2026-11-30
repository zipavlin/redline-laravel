<?php

use Zipavlin\Redline\Support\Mentions;

it('reads mention ids whichever order the attributes appear in', function () {
    $reordered = strtr(mentionSpan('u2', 'Two'), [
        'data-type="mention"' => 'data-id="u2"',
        'data-id="u2"' => 'data-type="mention"',
    ]);

    expect($reordered)->not->toBe(mentionSpan('u2', 'Two'));

    $html = '<p>A '.mentionSpan('u1', 'One').' and '.$reordered.' and '
        .mentionSpan('u1', 'One again').'.</p>';

    expect(Mentions::from($html))->toBe(['u1', 'u2']);
});

it('reads no ids from a body without mention spans', function () {
    expect(Mentions::from('<p>Plain <strong>text</strong>.</p>'))->toBe([])
        ->and(Mentions::from(''))->toBe([]);
});

it('ignores a fake data-id carried inside another attribute', function () {
    $html = '<span data-type="mention" data-label="@Bob data-id=\'OTHER-ID\'">@Bob</span>';

    expect(Mentions::from($html))->toBe([]);
});

it('ignores a span that is not a mention', function () {
    expect(Mentions::from('<p><span data-type="highlight" data-id="u1">x</span></p>'))->toBe([]);
});
