<?php

beforeEach(function () {
    ensureRedlineDirectories();
});

// HTMLPurifier normalises the valueless highlight flag to `=""`; this is the
// exact wire form the app's highlight node must emit.
function highlightBlock(): string
{
    return '<blockquote data-redline-highlight="" data-occurrence="2">quoted page text</blockquote>';
}

it('preserves the highlight block through create', function () {
    $body = '<p>Intro prose.</p>'.highlightBlock().'<p>Proposed replacement.</p>';

    $created = $this->postJson('/redline/api/report', makeReportData(['body' => $body]), authHeaders('reporter'))
        ->assertStatus(201)
        ->json();

    expect($created['body'])->toBe($body)
        ->and($created)->not->toHaveKey('data');
});

it('preserves the highlight block through a body patch', function () {
    $headers = authHeaders('reporter');

    $report = $this->postJson('/redline/api/report', makeReportData(), $headers)
        ->assertStatus(201)
        ->json();

    $body = '<p>Edit.</p>'.highlightBlock();

    $updated = $this->patchJson("/redline/api/report/{$report['id']}", ['body' => $body], $headers)
        ->assertStatus(200)
        ->json();

    expect($updated['body'])->toBe($body)
        ->and($updated)->not->toHaveKey('data');

    $fetched = $this->getJson("/redline/api/report/{$report['id']}?include[]=body", $headers)
        ->assertStatus(200)
        ->json();

    expect($fetched['body'])->toBe($body);
});

it('keeps hostile text escaped inside the highlight attribute', function () {
    // A DOM serializer escapes `"` and `&` but leaves a raw `<` and newline in
    // the attribute; the server re-escapes and normalises the newline to a space.
    $body = '<p>Intro</p><blockquote data-redline-highlight="He said &quot;a<b&quot; &amp; left'."\n"
        .'now" data-occurrence="3">quoted page text</blockquote>';

    $created = $this->postJson('/redline/api/report', makeReportData(['body' => $body]), authHeaders('reporter'))
        ->assertStatus(201)
        ->json();

    $stored = $created['body'];

    expect($stored)->toBe(
        '<p>Intro</p><blockquote data-redline-highlight="He said &quot;a&lt;b&quot; &amp; left now" '
        .'data-occurrence="3">quoted page text</blockquote>'
    )
        ->and(substr_count($stored, '<blockquote'))->toBe(1)
        ->and(substr_count($stored, 'data-redline-highlight='))->toBe(1)
        ->and($stored)->toContain('data-occurrence="3"')
        ->and($stored)->toContain('quoted page text</blockquote>')
        ->and(substr_count($stored, '<'))->toBe(4); // only <p> </p> <blockquote> </blockquote>
});

it('keeps a highlight-free body byte-identical', function () {
    $body = '<p>Plain <strong>body</strong>.</p>';

    $created = $this->postJson('/redline/api/report', makeReportData(['body' => $body]), authHeaders('reporter'))
        ->assertStatus(201)
        ->json();

    expect($created['body'])->toBe($body);
});
