<?php

declare(strict_types=1);

use App\Enums\Permission;
use App\Enums\SourceProvider;
use App\Http\Resources\SourceResource;
use App\Import;
use App\Models\Source;
use App\Models\User;
use App\Normalizer;
use App\Sources\Client;

use function Pest\Laravel\postJson;

it('stores', function (?User $user, int $status, SourceProvider $provider): void {
    $clientClassString = $provider->clientClassString();
    app()->singleton($clientClassString, function () use ($clientClassString) {
        /** @var Client $client */
        $client = new $clientClassString(app(Import::class));

        $mock = Mockery::mock($client)->shouldIgnoreMissing(false);
        $mock->shouldReceive('withOptions')->withAnyArgs()->andReturn($mock);
        $mock->shouldReceive('validateToken')->withAnyArgs()->andReturn();

        return $mock;
    });

    $response = postJson('/api/sources', [
        'name' => $name = fake()->name,
        'provider' => $provider,
        'url' => $url = fake()->url,
        'token' => $token = Str::random(),
    ])->assertStatus($status);

    if ($status !== 201) {
        return;
    }

    $response->assertExactJson(
        resourceAsJson(
            new SourceResource(Source::query()->first()),
        )
    );

    /** @var Source $source */
    $source = Source::query()->first();

    expect($source)
        ->url->toBe(Normalizer::url($url))
        ->name->toBe($name)
        ->provider->toBe($provider)
        ->and(decrypt($source->token))->toBe($token);
})
    ->with(guestAndUsers(Permission::SOURCE_CREATE, userWithPermission: 201))
    ->with(SourceProvider::vcsCases());

it('stores a GitHub app installation without a token', function (): void {
    user(Permission::SOURCE_CREATE);
    openssl_pkey_export(openssl_pkey_new(['private_key_bits' => 2048]), $privateKey);
    config()->set('services.github.app', ['id' => '123', 'private_key' => base64_encode($privateKey)]);
    Http::preventStrayRequests();
    Http::fake([
        'https://api.github.com/app/installations/456/access_tokens' => Http::response([
            'token' => 'ghs_installation',
            'permissions' => ['contents' => 'read', 'repository_hooks' => 'write'],
        ], 201),
    ]);

    postJson('/api/sources', [
        'name' => 'GitHub',
        'provider' => SourceProvider::GITHUB,
        'url' => 'https://api.github.com',
        'metadata' => ['installation_id' => '456'],
    ])->assertCreated();
});

it('requires a token without a GitHub app installation', function (): void {
    user(Permission::SOURCE_CREATE);

    postJson('/api/sources', [
        'name' => 'GitHub',
        'provider' => SourceProvider::GITHUB,
        'url' => 'https://api.github.com',
        'metadata' => ['installation_id' => ''],
    ])->assertJsonValidationErrorFor('token');
});
