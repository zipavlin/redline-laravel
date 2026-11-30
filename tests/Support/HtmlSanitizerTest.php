<?php

use Zipavlin\Redline\Support\HtmlSanitizer;
use Zipavlin\Redline\Support\Mentions;

it('drops a mention label that could read as another attribute', function () {
    $span = '<span data-type="mention" data-id="u1" data-label="@Bob data-id=\'OTHER-ID\'">@Bob</span>';

    $cleaned = HtmlSanitizer::clean('<p>'.$span.'</p>');

    expect($cleaned)->toContain('data-id="u1"')
        ->and($cleaned)->not->toContain('data-label')
        ->and($cleaned)->not->toContain('OTHER-ID')
        ->and($cleaned)->toContain('@Bob')
        ->and(Mentions::from($cleaned))->toBe(['u1']);
});

it('keeps a display label with an apostrophe', function () {
    $span = '<span data-type="mention" data-id="u2" data-label="@O\'Brien">@O\'Brien</span>';

    $cleaned = HtmlSanitizer::clean('<p>'.$span.'</p>');

    expect($cleaned)->toContain('data-label="@O\'Brien"')
        ->and(Mentions::from($cleaned))->toBe(['u2']);
});

it('keeps a mention span that carries no id', function () {
    $cleaned = HtmlSanitizer::clean('<p><span data-type="mention" data-label="@Ann">@Ann</span></p>');

    expect($cleaned)->toContain('data-type="mention"')
        ->and(Mentions::from($cleaned))->toBe([]);
});

it('drops an unknown attribute from a mention span', function () {
    $span = '<span data-type="mention" data-id="u3" data-evil="data-id=\'OTHER-ID\'" data-label="@Ann">@Ann</span>';

    $cleaned = HtmlSanitizer::clean('<p>'.$span.'</p>');

    expect($cleaned)->not->toContain('data-evil')
        ->and($cleaned)->not->toContain('OTHER-ID')
        ->and(Mentions::from($cleaned))->toBe(['u3']);
});

it('drops class tokens that could read as attributes', function () {
    $span = '<span data-type="mention" class="mention data-id=OTHER-ID" data-id="u4" data-label="@Ann">@Ann</span>';

    $cleaned = HtmlSanitizer::clean('<p>'.$span.'</p>');

    expect($cleaned)->toContain('class="mention"')
        ->and($cleaned)->not->toContain('data-id=OTHER-ID')
        ->and(Mentions::from($cleaned))->toBe(['u4']);
});

it('drops a suggestion char that could read as an attribute', function () {
    $span = '<span data-type="mention" data-id="u5" data-mention-suggestion-char="data-id=OTHER-ID">@Ann</span>';

    $cleaned = HtmlSanitizer::clean('<p>'.$span.'</p>');

    expect($cleaned)->not->toContain('data-mention-suggestion-char')
        ->and($cleaned)->not->toContain('OTHER-ID')
        ->and(Mentions::from($cleaned))->toBe(['u5']);
});

it('keeps a class value well formed when it carried a quote', function () {
    $span = '<span data-type="mention" class="a&quot;b" data-id="u6">@Ann</span>';

    $cleaned = HtmlSanitizer::clean('<p>'.$span.'</p>');

    expect($cleaned)->toContain('class="a&quot;b"')
        ->and($cleaned)->not->toContain('class="a"b"');
});

it('drops a label that hides an attribute behind a non-breaking space', function () {
    $span = '<span data-type="mention" data-id="u7" data-label="@Bob&#160;data-id=OTHER-ID">@Bob</span>';

    $cleaned = HtmlSanitizer::clean('<p>'.$span.'</p>');

    expect($cleaned)->not->toContain('data-label')
        ->and($cleaned)->not->toContain('OTHER-ID')
        ->and(Mentions::from($cleaned))->toBe(['u7']);
});

it('drops a label that hides an attribute behind unicode whitespace', function (string $separator) {
    $span = '<span data-type="mention" data-id="u8" data-label="@Bob'.$separator.'data-id=OTHER-ID">@Bob</span>';

    $cleaned = HtmlSanitizer::clean('<p>'.$span.'</p>');

    expect($cleaned)->not->toContain('data-label')
        ->and($cleaned)->not->toContain('OTHER-ID')
        ->and(Mentions::from($cleaned))->toBe(['u8']);
})->with([
    'em space' => '&#8195;',
    'narrow no-break space' => '&#8239;',
    'zero-width non-joiner' => '&#8204;',
    'zero-width joiner' => '&#8205;',
    'word joiner' => '&#8288;',
]);
