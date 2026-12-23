<?php

declare(strict_types=1);

use App\Sources\Branch;
use App\Sources\GitHub\GitHubClient;
use App\Sources\Project;
use App\Sources\Tag;
use Illuminate\Support\Facades\Http;

beforeEach(function (): void {
    Http::preventStrayRequests();
    $this->github = app(GitHubClient::class)->withOptions('test-token', 'https://api.github.com');
    $this->project = new Project(
        id: 1,
        fullName: 'example/package',
        name: 'package',
        url: 'https://api.github.com/repos/example/package',
        webUrl: 'https://github.com/example/package',
    );
});

it('matches only the requested branch even on archived repositories', function (): void {
    $this->project->readOnly = true;
    $sha = str_repeat('a', 40);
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
    Http::fake([
        "{$this->project->url}/git/matching-refs/heads/old" => Http::response([['ref' => 'refs/heads/old-renamed']]),
    ]);

    expect($this->github->reference($this->project, 'old', false))->toBeNull();
});

it('resolves lightweight and annotated tags to the commit', function (bool $annotated): void {
    $sha = str_repeat('a', 40);
    $tag = str_repeat('b', 40);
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
    Http::fake([
        "{$this->project->url}/git/matching-refs/heads/main" => Http::response($body, 200, $headers),
    ]);

    $this->github->reference($this->project, 'main', false);
})->with([
    ['{}', []],
    ['[{"ref":"refs/heads/main"}]', []],
    ['[]', ['Link' => '<https://api.github.com/next>; rel="next"']],
])->throws(UnexpectedValueException::class);
