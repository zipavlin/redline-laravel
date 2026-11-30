<?php

use Firebase\JWT\JWT;
use Illuminate\Console\Command;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\Request as HttpRequest;
use Illuminate\Support\Str;
use Laravel\Mcp\Request as McpRequest;
use Laravel\Mcp\Response as McpResponse;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mime\RawMessage;
use Zipavlin\Redline\Commands\DisableCommand;
use Zipavlin\Redline\Commands\EnableCommand;
use Zipavlin\Redline\Models\Report;
use Zipavlin\Redline\Models\Token;
use Zipavlin\Redline\Models\User;
use Zipavlin\Redline\Tests\TestCase;

uses(TestCase::class)->in(__DIR__);

/**
 * Minimal valid report payload for the flat API format.
 */
function makeReportData(array $overrides = []): array
{
    return array_merge([
        'url' => 'https://staging.example.com/dashboard',
        'location' => '/dashboard',
        'body' => 'Something is broken here.',
        'pin' => ['x' => 34.5, 'y' => 62.1, 'scroll_x' => 0, 'scroll_y' => 0],
        'system' => [
            'browser' => [
                'name' => 'Chrome',
                'version' => '121.0',
                'viewport_width' => 1440,
                'viewport_height' => 900,
            ],
            'os' => ['name' => 'macOS'],
        ],
    ], $overrides);
}

/**
 * Create a user directly in the DB, bypassing the auth provider.
 */
function makeUser(string $role = 'reporter'): array
{
    static $counter = 0;
    $counter++;

    return app(User::class)->create([
        'name' => "Test User {$counter}",
        'email' => "user{$counter}@example.com",
        'role' => $role,
    ])->toArray();
}

/**
 * The editor's mention span filled with the given user; the captured paragraph
 * in tests/Fixtures/mention.html is its only source.
 */
function mentionSpan(string $id, string $name): string
{
    static $fixture = null;
    $fixture ??= (string) file_get_contents(__DIR__.'/Fixtures/mention.html');

    $capturedId = '6f0f9d1e-1e5c-4a4e-9f3b-2f6f1f0b1a2c';
    $capturedLabel = 'Ada Lovelace';

    if (! str_contains($fixture, $capturedId) || ! str_contains($fixture, $capturedLabel)) {
        throw new RuntimeException('The mention fixture no longer carries the captured id and label.');
    }

    $span = str_replace(['<p>', '</p>'], '', $fixture);

    return strtr($span, [$capturedId => $id, $capturedLabel => $name]);
}

/**
 * Issue a JWT for a user array carrying id, role, name and email.
 */
function makeAuthToken(array $user): string
{
    $key = config('app.key', '');

    if (str_starts_with($key, 'base64:')) {
        $key = base64_decode(substr($key, 7));
    }

    $now = time();

    return JWT::encode([
        'sub' => $user['id'],
        'role' => $user['role'],
        'name' => $user['name'],
        'email' => $user['email'],
        'iat' => $now,
        'exp' => $now + 3600,
    ], $key, 'HS256');
}

/**
 * Returns Authorization headers for a user with the given role.
 */
function authHeaders(string $role = 'developer'): array
{
    $user = makeUser($role);

    return ['Authorization' => 'Bearer '.makeAuthToken($user)];
}

/**
 * Create an approved user plus an `rlm_` token whose plaintext is returned for
 * the Authorization header.
 */
function makeApiToken(string $role = 'developer', array $overrides = []): array
{
    static $counter = 0;
    $counter++;

    $user = app(User::class)->create(array_merge([
        'name' => "Token User {$counter}",
        'email' => "token-user{$counter}@example.com",
        'role' => $role,
    ], $overrides));

    $token = tokenFor($user->refresh(), 'test token');

    return ['user' => $user, 'token' => $token];
}

/**
 * Mint an `rlm_` token for an existing user.
 */
function tokenFor(User $user, string $name = 'test token'): string
{
    return Token::issue($user->refresh(), $name);
}

/**
 * A bare approved user usable as an API-token owner.
 */
function makeTokenOwner(): User
{
    static $counter = 0;
    $counter++;

    return app(User::class)->create([
        'name' => "Token Owner {$counter}",
        'email' => "token-owner{$counter}@example.com",
        'role' => 'developer',
    ]);
}

/**
 * A minimal JSON-RPC initialize request that proves the route reached the MCP
 * server machinery.
 */
function initializeMcpBody(): array
{
    return [
        'jsonrpc' => '2.0',
        'id' => 1,
        'method' => 'initialize',
        'params' => ['protocolVersion' => '2025-06-18'],
    ];
}

/**
 * Seed a real screenshot file and return its file name.
 */
function newScreenshotFilePath(): string
{
    ensureRedlineDirectories();
    $file = 'shot-'.Str::uuid().'.png';
    file_put_contents(storage_path('app/redline/screenshots').DIRECTORY_SEPARATOR.$file, 'binary-bytes');

    return $file;
}

/**
 * An approved Redline user usable as the caller behind a synthetic MCP tool
 * request; the counter keeps emails unique without relying on DB increments.
 */
function makeMcpCallerUser(string $role = 'developer'): User
{
    static $counter = 0;
    $counter++;

    return app(User::class)->create([
        'name' => "MCP Caller {$counter}",
        'email' => "mcp-caller{$counter}@example.com",
        'role' => $role,
    ]);
}

/**
 * A report created from the standard payload, authored by `$author` when
 * given (NULL otherwise).
 */
function createMcpReport(?User $author = null, array $overrides = []): Report
{
    $payload = $author instanceof User
        ? ['author_id' => $author->id, ...makeReportData($overrides)]
        : makeReportData($overrides);

    return app(Report::class)->create($payload);
}

/**
 * Run an MCP tool's handle() the way the MCP invoker does, with the
 * authenticated caller as the request's user resolver ($user = null covers the
 * no-auth path the wire can never reach).
 */
function mcpToolRun(string $toolClass, array $arguments = [], ?User $user = null): McpResponse
{
    $incoming = HttpRequest::create('/', 'POST', $arguments);
    $incoming->setUserResolver(static fn (?string $guard = null) => $user);

    return app($toolClass)->handle(new McpRequest($arguments), $incoming);
}

/**
 * The tool response's text content - the JSON payload for a result, or the
 * human-readable message for an error.
 */
function mcpToolText(McpResponse $response): string
{
    return (string) $response->content();
}

/**
 * Decode a JSON tool result payload (Response::json ships the listing as
 * text content).
 */
function mcpToolPayload(McpResponse $response): array
{
    return json_decode(mcpToolText($response), true, 512, JSON_THROW_ON_ERROR);
}

/**
 * One POST of tools/list against the real MCP endpoint, reading the current
 * config live - proving the merge happens at serve time, not at boot.
 *
 * @return array<int, string>
 */
function mcpToolsListed(): array
{
    $token = makeApiToken();

    $response = test()->postJson('/redline/api/mcp', [
        'jsonrpc' => '2.0',
        'id' => 1,
        'method' => 'tools/list',
        'params' => [],
    ], ['Authorization' => 'Bearer '.$token['token']]);

    expect($response->status())->toBe(200);

    return array_map(
        fn (array $entry) => $entry['name'],
        (array) ($response->json('result.tools') ?? []),
    );
}

/**
 * Delete all report and user records.
 */
function cleanDatabaseStorage(): void
{
    try {
        app(Report::class)->query()->delete();
        app(User::class)->query()->delete();
    } catch (Throwable) {
        // Swallow - storage may not be initialized yet in some test contexts.
    }
}

/**
 * Ensure the storage directory tree exists for tests.
 */
function ensureRedlineDirectories(): void
{
    $base = storage_path('app/redline');

    foreach ([$base, $base.'/screenshots', $base.'/videos'] as $dir) {
        if (! is_dir($dir)) {
            mkdir($dir, 0755, true);
        }
    }
}

/**
 * Write a throwaway composer.json under storage/app and return its path, so
 * command tests never rewrite the skeleton's own composer.json.
 */
function composerJsonFixture(string $contents = '{}'): string
{
    $path = storage_path('app/composer-json-'.uniqid().'.json');
    file_put_contents($path, $contents);

    return $path;
}

/**
 * Delete every composer.json fixture a test left behind.
 */
function cleanComposerJsonFixtures(): void
{
    foreach (glob(storage_path('app/composer-json-*')) ?: [] as $file) {
        @unlink($file);
    }
}

/**
 * Send a feature command's .env writes to a fixture instead of the host file.
 */
trait WritesEnvFixture
{
    public function __construct(public string $envFixturePath)
    {
        parent::__construct();
    }

    protected function envFilePath(): string
    {
        return $this->envFixturePath;
    }
}

class EnvFixtureEnableCommand extends EnableCommand
{
    use WritesEnvFixture;
}

class EnvFixtureDisableCommand extends DisableCommand
{
    use WritesEnvFixture;
}

/**
 * Bind a feature command fixture writing to `$envPath` under its real command
 * class name, then rebuild the console app, which was built during boot with
 * the real command instances.
 */
function fakeFeatureCommand(string $fixtureClass, string $envPath): Command
{
    $command = new $fixtureClass($envPath);

    app()->instance(get_parent_class($command), $command);
    app(Kernel::class)->setArtisan(null);

    return $command;
}

/**
 * Write a fixture .env with unrelated lines plus an optional feature list.
 */
function writeEnvFixture(string $envPath, string $redlineFeatures = ''): void
{
    file_put_contents($envPath, implode("\n", array_filter([
        'APP_NAME=Laravel',
        'APP_DEBUG=true',
        $redlineFeatures !== '' ? "REDLINE_FEATURES=$redlineFeatures" : null,
    ]))."\n");
}

/**
 * Swap the default mailer's transport for one that always throws, so mail
 * flows can be exercised through their failure path without a real SMTP
 * connection.
 */
function failingMailer(): void
{
    app('mail.manager')->mailer()->setSymfonyTransport(new class implements TransportInterface
    {
        public function send(RawMessage $message, ?Envelope $envelope = null): ?SentMessage
        {
            throw new TransportException('Simulated transport failure.');
        }

        public function __toString(): string
        {
            return 'failing';
        }
    });
}
