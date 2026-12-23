<?php

declare(strict_types=1);

use App\Sources\GitHub\GitHubClient;
use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use Illuminate\Http\Client\Request;
use Illuminate\Validation\ValidationException;

beforeEach(function (): void {
    Http::preventStrayRequests();

    $key = openssl_pkey_new(['private_key_bits' => 2048]);
    openssl_pkey_export($key, $privateKey);
    config()->set('services.github.app', ['id' => '123', 'private_key' => base64_encode($privateKey)]);
    $this->publicKey = openssl_pkey_get_details($key)['key'];

    $this->github = app(GitHubClient::class)->withOptions(
        token: '',
        url: 'https://api.github.com',
        metadata: ['installation_id' => '456'],
    );
});

function fakeInstallationToken(string $token = 'ghs_installation', array $permissions = ['contents' => 'read', 'repository_hooks' => 'write']): void
{
    Http::fake([
        'https://api.github.com/app/installations/456/access_tokens' => Http::response([
            'token' => $token,
            'permissions' => $permissions,
        ], 201),
    ]);
}

it('signs in as the app to get an installation token', function (): void {
    fakeInstallationToken();

    expect($this->github->http()->getOptions())
        ->toHaveKey('headers.Authorization', 'Bearer ghs_installation');

    Http::assertSent(function (Request $request): bool {
        $jwt = str_replace('Bearer ', '', $request->header('Authorization')[0]);
        $claims = JWT::decode($jwt, new Key($this->publicKey, 'RS256'));

        return $request->method() === 'POST'
            && $claims->iss === '123'
            && $claims->iat < now()->timestamp
            && $claims->exp - $claims->iat <= 600;
    });
});

it('reuses the installation token until shortly before it expires', function (): void {
    fakeInstallationToken();

    $this->github->http();
    $this->travel(49)->minutes();
    $this->github->http();
    Http::assertSentCount(1);

    $this->travel(2)->minutes();
    $this->github->http();
    Http::assertSentCount(2);
});

it('does not reuse an installation token after the private key changes', function (): void {
    fakeInstallationToken();
    $this->github->http();

    openssl_pkey_export(openssl_pkey_new(['private_key_bits' => 2048]), $rotatedKey);
    config()->set('services.github.app.private_key', base64_encode($rotatedKey));
    $this->github->http();

    Http::assertSentCount(2);
});

it('does not store the installation token in plain text', function (): void {
    fakeInstallationToken();
    Cache::spy();

    $this->github->http();

    Cache::shouldHaveReceived('put')->once()->withArgs(
        fn (string $key, string $value): bool => ! str_contains($value, 'ghs_installation') && decrypt($value) === 'ghs_installation'
    );
});

it('accepts an installation that can read contents and manage webhooks', function (string $contents): void {
    fakeInstallationToken(permissions: ['contents' => $contents, 'repository_hooks' => 'write']);

    $this->github->validateToken();
})->with(['read', 'write'])->throwsNoExceptions();

it('names the permissions an installation is missing', function (array $permissions, string $missing): void {
    fakeInstallationToken(permissions: $permissions);

    expect(fn () => $this->github->validateToken())->toThrow(ValidationException::class, $missing);
})->with([
    'webhooks' => [['contents' => 'read', 'repository_hooks' => 'read'], 'missing permissions: webhooks read and write'],
    'contents' => [['repository_hooks' => 'write'], 'missing permissions: contents read-only'],
]);

it('checks current permissions instead of a cached token', function (): void {
    fakeInstallationToken();
    $this->github->http();

    $this->github->validateToken();

    Http::assertSentCount(2);
});

it('rejects an installation that GitHub does not accept', function (): void {
    Http::fake(['https://api.github.com/app/installations/456/access_tokens' => Http::response([], 404)]);

    $this->github->validateToken();
})->throws(ValidationException::class, 'could not sign in');

it('rejects an installation when the app is not configured correctly', function (?string $id, ?string $privateKey): void {
    config()->set('services.github.app', ['id' => $id, 'private_key' => $privateKey]);

    expect(fn () => $this->github->validateToken())->toThrow(ValidationException::class, 'could not sign in');
    Http::assertNothingSent();
})->with([
    'missing' => [null, null],
    'malformed key' => ['123', 'not-a-key'],
]);
