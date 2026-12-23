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

use function Pest\Laravel\patchJson;

it('updates', function (?User $user, int $status): void {
    $source = Source::factory()->create();
    $clientClassString = $source->provider->clientClassString();

    app()->singleton($source->provider->clientClassString(), function () use ($clientClassString) {
        /** @var Client $client */
        $client = new $clientClassString(app(Import::class));

        $mock = Mockery::mock($client)->shouldIgnoreMissing(false);
        $mock->shouldReceive('withOptions')->withAnyArgs()->andReturn($mock);
        $mock->shouldReceive('validateToken')->withAnyArgs()->andReturn();

        return $mock;
    });

    $response = patchJson("/api/sources/$source->id", [
        'name' => $name = fake()->name,
        'url' => $url = fake()->url,
        'token' => $token = Str::random(),
    ])
        ->assertStatus($status);

    if ($status !== 200) {
        return;
    }

    $response->assertExactJson(
        resourceAsJson(
            new SourceResource(Source::query()->first()),
        )
    );

    /** @var Source $source */
    $source = $source->fresh();

    expect($source)
        ->url->toBe(Normalizer::url($url))
        ->name->toBe($name)
        ->and(decrypt($source->token))->toBe($token);
})->with(guestAndUsers(Permission::SOURCE_UPDATE));

it('does not update token when not given', function (?User $user, int $status): void {
    $source = Source::factory()
        ->state([
            'token' => encrypt($token = Str::random()),
        ])
        ->create();

    patchJson("/api/sources/$source->id", [
        'name' => $name = fake()->name,
        'url' => $url = fake()->url,
    ])
        ->assertStatus($status);

    /** @var Source $source */
    $source = $source->fresh();

    expect($source)
        ->url->toBe(Normalizer::url($url))
        ->name->toBe($name)
        ->and(decrypt($source->token))->toBe($token);
})->with(unscopedUser(Permission::SOURCE_UPDATE));

it('switches a GitHub source to an app installation and back to its token', function (): void {
    user(Permission::SOURCE_UPDATE);
    openssl_pkey_export(openssl_pkey_new(['private_key_bits' => 2048]), $privateKey);
    config()->set('services.github.app', ['id' => '123', 'private_key' => base64_encode($privateKey)]);
    Http::preventStrayRequests();
    Http::fake([
        'https://api.github.com/app/installations/456/access_tokens' => Http::response([
            'token' => 'ghs_installation',
            'permissions' => ['contents' => 'read', 'repository_hooks' => 'write'],
        ], 201),
        'https://api.github.com/' => Http::response(headers: ['X-OAuth-Scopes' => 'repo']),
    ]);
    $source = Source::factory()->provider(SourceProvider::GITHUB)->create([
        'url' => 'https://api.github.com',
        'token' => encrypt('classic-token'),
    ]);
    $secret = $source->secret;

    patchJson("/api/sources/$source->id", ['metadata' => ['installation_id' => '456']])->assertOk();

    expect($source->refresh()->secret)->toBe($secret)
        ->and($source->vcsClient()->http()->getOptions())->toHaveKey('headers.Authorization', 'Bearer ghs_installation');

    patchJson("/api/sources/$source->id", ['metadata' => ['installation_id' => '']])->assertOk();

    expect($source->refresh()->vcsClient()->http()->getOptions())
        ->toHaveKey('headers.Authorization', 'Bearer classic-token');
});
