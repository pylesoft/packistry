<?php

declare(strict_types=1);

use App\Exceptions\InvalidTokenException;
use App\Models\Repository;
use App\Models\Source;
use App\Normalizer;
use App\Sources\Branch;
use App\Sources\GitHub\GitHubClient;
use App\Sources\Project;
use App\Sources\Tag;
use Illuminate\Support\LazyCollection;

beforeEach(function () {
    $this->github = app(GitHubClient::class)->withOptions(
        token: $this->token = 'secret-token',
        url: 'https://api.github.com',
    );

    $this->project = new Project(
        id: 867865331,
        fullName: 'packistry/packistry',
        name: 'packistry',
        url: 'https://api.github.com/repos/packistry/packistry',
        webUrl: 'https://github.com/packistry/packistry'
    );
});

it('has token on client', function () {
    expect($this->github->http()->getOptions())
        ->toHaveKey('headers.Authorization', "Bearer {$this->token}");
});

it('accepts token with api scope', function () {
    Http::fake([
        'https://api.github.com/' => Http::response(
            headers: [
                'X-OAuth-Scopes' => 'foo,bar,repo',
            ],
        ),
    ]);

    $this->github->validateToken();
})->throwsNoExceptions();

it('rejects token without api scope', function () {
    Http::fake([
        'https://api.github.com/' => Http::response(
            headers: [
                'X-OAuth-Scopes' => 'foo,bar',
            ],
        ),
    ]);

    $this->github->validateToken();
})->throws(InvalidTokenException::class);

it('skips archived and disabled repositories when validating a fine-grained token', function () {
    $project = File::json(__DIR__.'/../Fixtures/Github/projects.json')['items'][0];
    $project['private'] = true;

    Http::preventStrayRequests();
    Http::fake([
        'https://api.github.com/search/repositories?q=*' => Http::response(['items' => [
            ['archived' => true, 'url' => 'https://api.github.com/repos/example/archived'] + $project,
            ['disabled' => true, 'url' => 'https://api.github.com/repos/example/disabled'] + $project,
            $project,
        ]]),
        "{$project['url']}/hooks" => Http::response([], 422),
    ]);

    $this->github->withOptions('github_pat_test', 'https://api.github.com')->validateToken();

    Http::assertSentCount(2);
    Http::assertSent(fn ($request) => $request->method() === 'POST' && $request->url() === "{$project['url']}/hooks");
});

it('rejects a fine-grained token without probing hooks when all repositories are read-only', function () {
    $project = File::json(__DIR__.'/../Fixtures/Github/projects.json')['items'][0];

    Http::preventStrayRequests();
    Http::fake([
        'https://api.github.com/search/repositories?q=*' => Http::response(['items' => [
            ['private' => true, 'archived' => true] + $project,
            ['private' => true, 'disabled' => true] + $project,
        ]]),
    ]);

    expect(fn () => $this->github->withOptions('github_pat_test', 'https://api.github.com')->validateToken())
        ->toThrow(InvalidTokenException::class);

    Http::assertSentCount(1);
});

it('matches only the requested branch even on archived repositories', function (): void {
    $this->project->readOnly = true;
    $sha = str_repeat('a', 40);
    Http::preventStrayRequests();
    Http::fake([
        "{$this->project->url}/git/matching-refs/heads/feature/a%23b" => Http::response([
            ['ref' => 'refs/heads/feature/a#b-renamed'],
            ['ref' => 'refs/heads/feature/a#b', 'object' => ['type' => 'commit', 'sha' => $sha]],
        ]),
    ]);

    $branch = $this->github->reference($this->project, 'feature/a#b', false);

    expect($branch)->toBeInstanceOf(Branch::class)
        ->and($branch->reference())->toBe($sha)
        ->and($branch->zipUrl())->toBe("{$this->project->url}/zipball/$sha");
    Http::assertSentCount(1);
});

it('does not substitute a renamed branch for its old name', function (): void {
    Http::preventStrayRequests();
    Http::fake([
        "{$this->project->url}/git/matching-refs/heads/old" => Http::response([['ref' => 'refs/heads/old-renamed']]),
    ]);

    expect($this->github->reference($this->project, 'old', false))->toBeNull();
});

it('resolves lightweight and annotated tags to the commit', function (bool $annotated): void {
    $sha = str_repeat('a', 40);
    $tag = str_repeat('b', 40);
    Http::preventStrayRequests();
    Http::fake([
        "{$this->project->url}/git/matching-refs/tags/v1.0" => Http::response([[
            'ref' => 'refs/tags/v1.0',
            'object' => ['type' => $annotated ? 'tag' : 'commit', 'sha' => $annotated ? $tag : $sha],
        ]]),
        "{$this->project->url}/git/tags/$tag" => Http::response(['object' => ['type' => 'commit', 'sha' => $sha]]),
    ]);

    $ref = $this->github->reference($this->project, 'v1.0', true);
    expect($ref)->toBeInstanceOf(Tag::class)
        ->and($ref->reference())->toBe($sha);
    Http::assertSentCount($annotated ? 2 : 1);
})->with([true, false]);

it('rejects ambiguous responses instead of treating them as a deletion', function (string $body, array $headers): void {
    Http::preventStrayRequests();
    Http::fake([
        "{$this->project->url}/git/matching-refs/heads/main" => Http::response($body, 200, $headers),
    ]);

    $this->github->reference($this->project, 'main', false);
})->with([
    ['{}', []],
    ['[{"ref":"refs/heads/main"}]', []],
    ['[]', ['Link' => '<https://api.github.com/next>; rel="next"']],
])->throws(UnexpectedValueException::class);

it('fetches projects', function () {
    Http::fake([
        'https://api.github.com/search/repositories?q=*' => Http::response(File::get(__DIR__.'/../Fixtures/Github/projects.json')),
    ]);

    $projects = $this->github->projects('packistry');

    expect($projects)
        ->toHaveCount(1)
        ->and($projects[0])
        ->id->toBe($this->project->id)
        ->fullName->toBe($this->project->fullName)
        ->name->toBe($this->project->name)
        ->url->toBe($this->project->url)
        ->webUrl->toBe($this->project->webUrl);
});

it('fetches project', function () {
    Http::fake([
        "https://api.github.com/repositories/{$this->project->id}" => Http::response(File::get(__DIR__.'/../Fixtures/Github/project.json')),
    ]);

    $project = $this->github->project("{$this->project->id}");

    expect($project)
        ->id->toBe($this->project->id)
        ->fullName->toBe($this->project->fullName)
        ->name->toBe($this->project->name)
        ->url->toBe($this->project->url)
        ->webUrl->toBe($this->project->webUrl)
        ->readOnly->toBeFalse();
});

it('fetches project tags', function () {
    Http::fake([
        "{$this->project->url}/tags" => Http::response(
            File::get(__DIR__.'/../Fixtures/Github/tags-1.json'),
            headers: [
                'Link' => '<https://api.github.com/repositories/867865331/tags?page=2>; rel="next", <https://api.github.com/repositories/867865331/tags?page=2>; rel="last"',
            ],
        ),
        'https://api.github.com/repositories/867865331/tags?page=2' => Http::response(
            File::get(__DIR__.'/../Fixtures/Github/tags-2.json'),
            headers: [
                'Link' => '<https://api.github.com/repositories/867865331/tags?page=1>; rel="prev", <https://api.github.com/repositories/867865331/tags?page=1>; rel="first"',
            ],
        ),
    ]);

    $collection = $this->github->tags($this->project);

    expect($collection)
        ->toBeInstanceOf(LazyCollection::class);

    $tags = $collection->collect();

    expect($tags)
        ->toHaveCount(36)
        ->and($tags[0])
        ->toBeInstanceOf(Tag::class)
        ->id->toBe("{$this->project->id}")
        ->name->toBe('v0.11.0')
        ->url->toBe(Normalizer::url($this->project->webUrl))
        ->zipUrl->toBe('https://api.github.com/repos/packistry/packistry/zipball/12fbdacf217db460ea8f1f8a1ba703bced1d53f0')
        ->reference->toBe('12fbdacf217db460ea8f1f8a1ba703bced1d53f0');
});

it('fetches project branches', function () {
    Http::fake([
        "{$this->project->url}/branches" => Http::response(
            File::get(__DIR__.'/../Fixtures/Github/branches-1.json'),
            headers: [
                'Link' => '<https://api.github.com/repositories/867865331/branches?page=2>; rel="next", <https://api.github.com/repositories/867865331/branches?page=2>; rel="last"',
            ]
        ),
        'https://api.github.com/repositories/867865331/branches?page=2' => Http::response(File::get(__DIR__.'/../Fixtures/Github/branches-2.json')),
    ]);

    $collection = $this->github->branches($this->project);

    expect($collection)
        ->toBeInstanceOf(LazyCollection::class);

    $branches = $collection->collect();

    expect($branches)
        ->toHaveCount(5)
        ->and($branches[0])
        ->toBeInstanceOf(Branch::class)
        ->id->toBe("{$this->project->id}")
        ->name->toBe('favicon')
        ->url->toBe(Normalizer::url($this->project->webUrl))
        ->zipUrl->toBe("{$this->project->url}/zipball/18513692e6f610369a3339fb7fb9c7c4b3491b85")
        ->reference->toBe('18513692e6f610369a3339fb7fb9c7c4b3491b85');
});

it('creates webhook', function () {
    Http::fake([
        "{$this->project->url}/hooks" => Http::response(),
    ]);

    /** @var Repository $repository */
    $repository = Repository::factory()->make();
    $source = Source::factory()->make();

    $this->github->createWebhook($repository, $this->project, $source);
})->throwsNoExceptions();
