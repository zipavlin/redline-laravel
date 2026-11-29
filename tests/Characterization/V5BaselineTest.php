<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Zipavlin\Redline\Enums\Role;
use Zipavlin\Redline\Mcp\Tools\CommentCreateTool;
use Zipavlin\Redline\Mcp\Tools\ReportGetTool;
use Zipavlin\Redline\Mcp\Tools\ReportUpdateStatusTool;
use Zipavlin\Redline\Mcp\Tools\UserListTool;
use Zipavlin\Redline\Models\Report;
use Zipavlin\Redline\Models\User;

pest()->group('characterization');

beforeEach(function () {
    ensureRedlineDirectories();
});

// ---------------------------------------------------------------------------
// Helpers - names are global across the Pest process, keep them unique.
// ---------------------------------------------------------------------------

function v5User(string $role = 'reporter', array $overrides = []): User
{
    static $counter = 0;
    $counter++;

    return app(User::class)->create(array_merge([
        'name' => "V5 User {$counter}",
        'email' => "v5-user{$counter}@example.com",
        'role' => $role,
    ], $overrides));
}

function v5PendingUser(): User
{
    return v5User('reporter', ['status' => 'pending']);
}

function v5Guest(): User
{
    return app(User::class)->firstOrCreate(
        ['email' => 'guest@redline.local'],
        ['name' => 'Guest', 'role' => Role::GUEST],
    );
}

function v5Report(array|User|null $author = null, array $overrides = []): Report
{
    return app(Report::class)->create(array_merge([
        'author_id' => $author instanceof User ? $author->id : ($author['id'] ?? null),
        'url' => 'https://staging.example.com/v5',
        'location' => '/v5',
        'body' => 'Characterization baseline.',
        'status' => 'new',
    ], $overrides));
}

function v5Headers(array|User $user): array
{
    return ['Authorization' => 'Bearer '.makeAuthToken($user instanceof User ? $user->toArray() : $user)];
}

// ---------------------------------------------------------------------------
// A. HTTP 403 envelope texts
// ---------------------------------------------------------------------------

it('renders the policy refusal as the plain Forbidden. envelope', function () {
    $report = v5Report(makeUser('reporter'));

    $response = $this->patchJson("/redline/api/report/{$report->id}", ['body' => 'hijack'], authHeaders('developer'));

    $response->assertStatus(403)->assertJson(['message' => 'Forbidden.'])->assertJsonMissingPath('error');

    expect($response->json('message'))->toBe('Forbidden.');
});

it('renders the admin refusal and keeps the user LIST open to any authenticated caller', function () {
    $target = makeUser('reporter');

    $denied = $this->getJson("/redline/api/user/{$target['id']}", authHeaders('reporter'));

    $denied->assertStatus(403)->assertJson(['message' => 'Admin access required.'])->assertJsonMissingPath('error');

    expect($denied->json('message'))->toBe('Admin access required.');

    $this->getJson('/redline/api/user?include[]=name', authHeaders('reporter'))
        ->assertStatus(200)
        ->assertJsonStructure(['data', 'meta']);
});

it('renders a disabled feature as the plain Feature disabled. envelope', function () {
    config(['redline.features' => ['screenshots']]);

    $report = v5Report(makeUser('reporter'));

    $response = $this->postJson("/redline/api/report/{$report->id}/comment", ['body' => 'text'], authHeaders('developer'));

    $response->assertStatus(403)->assertJson(['message' => 'Feature disabled.'])->assertJsonMissingPath('error');

    expect($response->json('message'))->toBe('Feature disabled.');
});

it('renders an illegal status move as the plain terse Invalid status transition. envelope', function () {
    $report = v5Report(makeUser('reporter'));

    $response = $this->patchJson(
        "/redline/api/report/{$report->id}/status",
        ['status' => 'progress'],
        authHeaders('developer'),
    );

    $response->assertStatus(403)->assertJson(['message' => 'Invalid status transition.'])->assertJsonMissingPath('error');

    expect($response->json('message'))->toBe('Invalid status transition.');
});

// ---------------------------------------------------------------------------
// B. Grammar include 422 vs the system include's silent omission
// ---------------------------------------------------------------------------

it('rejects a non-developer email include with the named 422 and allows a developer', function () {
    $denied = $this->getJson('/redline/api/user?include[]=name&include[]=email', authHeaders('reporter'));

    $denied->assertStatus(422)->assertJsonValidationErrors(['include.email']);

    expect($denied->json('errors')['include.email'])->toBe(['Include target [email] is not available to you.']);

    $developer = v5User('developer');
    $rows = $this->getJson('/redline/api/user?include[]=name&include[]=email', v5Headers($developer))
        ->assertStatus(200)
        ->json('data');

    $row = collect($rows)->firstWhere('id', $developer->id);

    expect($row['email'])->toBe($developer->email);
});

it('silently omits the system include for a non-developer while a developer sees it sanitised', function () {
    $report = v5Report(makeUser('reporter'), [
        'system' => ['browser' => ['name' => 'Chrome', 'user_agent' => 'UA-MUST-NOT-LEAK']],
    ]);

    $seen = $this->getJson("/redline/api/report/{$report->id}?include[]=system", authHeaders('reporter'))
        ->assertStatus(200)
        ->json();

    expect($seen)->not->toHaveKey('system');

    $broad = $this->getJson("/redline/api/report/{$report->id}?include[]=system", authHeaders('developer'))
        ->assertStatus(200)
        ->json();

    expect($broad['system']['browser']['name'])->toBe('Chrome')
        ->and($broad['system']['browser'])->not->toHaveKey('user_agent')
        ->and(json_encode($broad))->not->toContain('UA-MUST-NOT-LEAK');
});

// ---------------------------------------------------------------------------
// C. Guest and pending admission
// ---------------------------------------------------------------------------

it('refuses a tokenless report with the auth-denied envelope', function () {
    $response = $this->postJson('/redline/api/report', makeReportData());

    $response->assertStatus(403)->assertExactJson([
        'message' => 'Unauthenticated.',
        'error' => 'unauthenticated',
    ]);

    expect(app(Report::class)->count())->toBe(0);
});

it('refuses a tokenless report even with the retired guest keys set', function () {
    config([
        'redline.auth.guest' => true,
        'redline.auth.guest_origins' => 'https://staging.example.com',
        'redline.auth.guest_throttle' => 1,
    ]);

    $this->postJson('/redline/api/report', makeReportData(), ['Origin' => 'https://staging.example.com'])
        ->assertStatus(403)
        ->assertExactJson([
            'message' => 'Unauthenticated.',
            'error' => 'unauthenticated',
        ]);

    expect(app(Report::class)->count())->toBe(0);
});

it('refuses a pending account at admission with the auth-denied envelope', function () {
    $pending = v5PendingUser();

    $response = $this->getJson('/redline/api/report', v5Headers($pending));

    $response->assertStatus(403)->assertExactJson([
        'message' => 'Unauthenticated.',
        'error' => 'unauthenticated',
    ]);
});

// ---------------------------------------------------------------------------
// D. MCP tool errors and per-surface shapes
// ---------------------------------------------------------------------------

it('answers an illegal MCP status move with the role allowed-targets list', function () {
    $report = v5Report(makeUser('reporter'));

    $response = mcpToolRun(
        ReportUpdateStatusTool::class,
        ['report' => $report->id, 'status' => 'progress'],
        makeMcpCallerUser('developer'),
    );

    expect($response->isError())->toBeTrue()
        ->and(mcpToolText($response))->toBe('Invalid status transition: a new report cannot move to [progress]. Allowed targets for your role: [noticed].')
        ->and($report->fresh()->status)->toBe('new');
});

it('answers an unknown or unparseable MCP address with an actionable not-found error', function () {
    $unknownId = (string) Str::uuid();
    $developer = makeMcpCallerUser('developer');

    $unknown = mcpToolRun(ReportGetTool::class, ['report' => $unknownId], $developer);
    $unparseable = mcpToolRun(ReportGetTool::class, ['url' => 'https://app.example.com/nowhere'], $developer);

    expect($unknown->isError())->toBeTrue()
        ->and(mcpToolText($unknown))->toBe("No report found for [{$unknownId}].")
        ->and($unparseable->isError())->toBeTrue()
        ->and(mcpToolText($unparseable))->toContain('does not address a report');
});

it('carries the HTTP Feature disabled. vocabulary into an MCP tool error', function () {
    config(['redline.features' => ['screenshots']]);

    $report = v5Report(makeUser('reporter'));

    $response = mcpToolRun(
        CommentCreateTool::class,
        ['report' => $report->id, 'body' => 'text'],
        makeMcpCallerUser('developer'),
    );

    expect($response->isError())->toBeTrue()
        ->and(mcpToolText($response))->toBe('Feature disabled.');
});

it('carries the HTTP Forbidden. vocabulary into an MCP policy refusal', function () {
    $report = v5Report(makeMcpCallerUser('reporter'), ['status' => 'noticed']);

    $response = mcpToolRun(
        ReportUpdateStatusTool::class,
        ['report' => $report->id, 'status' => 'progress'],
        makeMcpCallerUser('reporter'),
    );

    expect($response->isError())->toBeTrue()
        ->and(mcpToolText($response))->toBe('Forbidden.')
        ->and($report->fresh()->status)->toBe('noticed');
});

it('keeps the members list HTTP-only on a status change', function () {
    $author = makeUser('reporter');

    $httpReport = v5Report($author, ['status' => 'noticed']);
    $httpBody = $this->patchJson(
        "/redline/api/report/{$httpReport->id}/status",
        ['status' => 'progress'],
        authHeaders('developer'),
    )->assertStatus(200)->json();

    expect($httpBody)->toHaveKey('members')
        ->and($httpBody['members'])->toBeArray();

    $mcpReport = v5Report($author, ['status' => 'noticed']);
    $mcpBody = mcpToolPayload(mcpToolRun(
        ReportUpdateStatusTool::class,
        ['report' => $mcpReport->id, 'status' => 'progress'],
        makeMcpCallerUser('developer'),
    ));

    expect($mcpBody['status'])->toBe('progress')
        ->and($mcpBody)->not->toHaveKey('members');
});

// ---------------------------------------------------------------------------
// E. Auto-acknowledge vs explicit mark_noticed
// ---------------------------------------------------------------------------

it('auto-acknowledges a new report on HTTP show for a developer only', function () {
    $author = makeUser('reporter');

    $developerReport = v5Report($author);
    $acknowledged = $this->getJson("/redline/api/report/{$developerReport->id}", authHeaders('developer'))
        ->assertStatus(200)
        ->json();

    expect($acknowledged['status'])->toBe('noticed')
        ->and($developerReport->fresh()->status)->toBe('noticed');

    $reporterReport = v5Report($author);
    $plainRead = $this->getJson("/redline/api/report/{$reporterReport->id}", authHeaders('reporter'))
        ->assertStatus(200)
        ->json();

    expect($plainRead['status'])->toBe('new')
        ->and($reporterReport->fresh()->status)->toBe('new');
});

it('keeps the MCP read pure, acknowledges explicitly and treats a repeat as a silent no-op', function () {
    $developer = makeMcpCallerUser('developer');
    $report = v5Report($developer);

    mcpToolRun(ReportGetTool::class, ['report' => $report->id], $developer);

    expect($report->fresh()->status)->toBe('new');

    $first = mcpToolRun(ReportGetTool::class, ['report' => $report->id, 'mark_noticed' => true], $developer);

    expect($first->isError())->toBeFalse()
        ->and($report->fresh()->status)->toBe('noticed');

    $repeat = mcpToolRun(ReportGetTool::class, ['report' => $report->id, 'mark_noticed' => true], $developer);

    expect($repeat->isError())->toBeFalse()
        ->and($report->fresh()->status)->toBe('noticed');
});

it('refuses the explicit MCP acknowledge for a non-developer', function () {
    $reporter = makeMcpCallerUser('reporter');
    $report = v5Report($reporter);

    $response = mcpToolRun(ReportGetTool::class, ['report' => $report->id, 'mark_noticed' => true], $reporter);

    expect($response->isError())->toBeTrue()
        ->and(mcpToolText($response))->toBe('Only developers may mark a report noticed.')
        ->and($report->fresh()->status)->toBe('new');
});

// ---------------------------------------------------------------------------
// F. Members
// ---------------------------------------------------------------------------

it('lets an eligible non-author reporter remove exactly themselves', function () {
    $author = v5User('reporter');
    $report = v5Report($author);
    $self = v5User('reporter');
    $other = v5User('developer');
    $report->members()->attach([$self->id, $other->id]);

    $body = $this->deleteJson(
        "/redline/api/report/{$report->id}/member",
        ['user_ids' => [$self->id]],
        v5Headers($self),
    )->assertStatus(200)->json();

    expect(array_column($body['members'], 'id'))->toBe([$other->id])
        ->and($body['members'][0])->toBe([
            'id' => $other->id,
            'name' => $other->name,
            'initials' => $other->initials,
        ])
        ->and(DB::connection('redline')->table('redline_members')->where('report_id', $report->id)->count())->toBe(1);
});

it('refuses self-removal by a guest and a self-plus-other list by a reporter', function () {
    $author = v5User('reporter');
    $report = v5Report($author);

    $guest = v5Guest();
    $report->members()->attach($guest->id);

    $guestDenied = $this->deleteJson(
        "/redline/api/report/{$report->id}/member",
        ['user_ids' => [$guest->id]],
        v5Headers($guest),
    );

    $guestDenied->assertStatus(403)->assertJson(['message' => 'Forbidden.'])->assertJsonMissingPath('error');

    $reporter = v5User('reporter');
    $other = v5User('developer');
    $report->members()->attach([$reporter->id, $other->id]);

    $mixedDenied = $this->deleteJson(
        "/redline/api/report/{$report->id}/member",
        ['user_ids' => [$reporter->id, $other->id]],
        v5Headers($reporter),
    );

    $mixedDenied->assertStatus(403)->assertJson(['message' => 'Forbidden.']);

    expect(DB::connection('redline')->table('redline_members')->where('report_id', $report->id)->count())->toBe(3);
});

it('adds members additively, idempotently, name-sorted and with the author excluded', function () {
    $author = v5User('reporter');
    $report = v5Report($author);
    $amy = v5User('developer', ['name' => 'Amy Alpha']);
    $zoe = v5User('developer', ['name' => 'Zoe Zulu']);
    $headers = v5Headers(v5User('developer'));
    $url = "/redline/api/report/{$report->id}/member";

    $first = $this->postJson($url, ['user_ids' => [$author->id, $zoe->id, $amy->id]], $headers)
        ->assertStatus(200)
        ->json();

    $second = $this->postJson($url, ['user_ids' => [$amy->id, $zoe->id]], $headers)
        ->assertStatus(200)
        ->json();

    $expected = [
        ['id' => $amy->id, 'name' => 'Amy Alpha', 'initials' => 'AA'],
        ['id' => $zoe->id, 'name' => 'Zoe Zulu', 'initials' => 'ZZ'],
    ];

    expect($first['members'])->toBe($expected)
        ->and($second['members'])->toBe($expected)
        ->and(DB::connection('redline')->table('redline_members')->where('report_id', $report->id)->count())->toBe(2);
});

it('removes members idempotently and never validates an unknown id on remove', function () {
    $report = v5Report(v5User('reporter'));
    $member = v5User('developer');
    $headers = v5Headers(v5User('developer'));
    $url = "/redline/api/report/{$report->id}/member";

    $this->postJson($url, ['user_ids' => [$member->id]], $headers)->assertStatus(200);

    $unknown = $this->deleteJson($url, ['user_ids' => [(string) Str::uuid()]], $headers)
        ->assertStatus(200)
        ->json();

    expect(array_column($unknown['members'], 'id'))->toBe([$member->id]);

    $removed = $this->deleteJson($url, ['user_ids' => [$member->id]], $headers)
        ->assertStatus(200)
        ->json();

    expect($removed['members'])->toBe([])
        ->and(DB::connection('redline')->table('redline_members')->where('report_id', $report->id)->count())->toBe(0);
});

// ---------------------------------------------------------------------------
// G. Last-admin guards
// ---------------------------------------------------------------------------

it('refuses to demote the last remaining admin', function () {
    $admin = v5User('admin');

    $response = $this->patchJson("/redline/api/user/{$admin->id}", ['role' => 'developer'], v5Headers($admin));

    $response->assertStatus(422)->assertJson([
        'message' => 'Cannot demote or deactivate the last remaining admin.',
    ]);

    expect(app(User::class)->find($admin->id)->role)->toBe(Role::ADMIN);
});

it('refuses to delete the last remaining admin', function () {
    $admin = v5User('admin');

    $response = $this->deleteJson("/redline/api/user/{$admin->id}", [], v5Headers($admin));

    $response->assertStatus(422)->assertJson([
        'message' => 'Cannot delete the last remaining admin.',
    ]);

    expect(app(User::class)->find($admin->id))->not->toBeNull();
});

// ---------------------------------------------------------------------------
// H. Per-surface email rules
// ---------------------------------------------------------------------------

it('keeps the report author email out of the default projection but available on request', function () {
    $author = v5User('reporter');
    $report = v5Report($author);

    $bare = $this->getJson("/redline/api/report/{$report->id}?include[author]", authHeaders('reporter'))
        ->assertStatus(200)
        ->json();

    expect($bare['author'])->toBe(['id' => $author->id, 'name' => $author->name]);

    $explicit = $this->getJson(
        "/redline/api/report/{$report->id}?include[author]=id,name,email",
        authHeaders('reporter'),
    )->assertStatus(200)->json();

    expect($explicit['author'])->toBe([
        'id' => $author->id,
        'name' => $author->name,
        'email' => $author->email,
    ]);
});

it('adds the report author email for developer MCP tokens only', function () {
    $developer = makeMcpCallerUser('developer');
    $reporter = makeMcpCallerUser('reporter');
    $report = v5Report($developer);

    $broad = mcpToolPayload(mcpToolRun(ReportGetTool::class, ['report' => $report->id], $developer));
    $seen = mcpToolPayload(mcpToolRun(ReportGetTool::class, ['report' => $report->id], $reporter));

    expect($broad['author'])->toBe([
        'id' => $developer->id,
        'name' => $developer->name,
        'email' => $developer->email,
    ])->and($seen['author'])->toBe([
        'id' => $developer->id,
        'name' => $developer->name,
    ]);
});

it('adds the user_list email column for developer MCP tokens only', function () {
    $developer = makeMcpCallerUser('developer');
    $reporter = makeMcpCallerUser('reporter');

    $developerRow = collect(mcpToolPayload(mcpToolRun(UserListTool::class, [], $developer))['data'])
        ->firstWhere('id', $developer->id);
    $reporterRow = collect(mcpToolPayload(mcpToolRun(UserListTool::class, [], $reporter))['data'])
        ->firstWhere('id', $developer->id);

    expect($developerRow['email'])->toBe($developer->email)
        ->and($reporterRow)->not->toHaveKey('email')
        ->and($reporterRow['id'])->toBe($developer->id)
        ->and($reporterRow['role'])->toBe('developer');
});
