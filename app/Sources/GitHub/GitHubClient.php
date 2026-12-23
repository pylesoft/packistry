<?php

declare(strict_types=1);

namespace App\Sources\GitHub;

use App\Exceptions\InvalidTokenException;
use App\Models\Repository;
use App\Models\Source;
use App\Normalizer;
use App\Sources\Branch;
use App\Sources\Client;
use App\Sources\Project;
use App\Sources\Tag;
use App\Sources\Traits\BearerToken;
use Exception;
use Firebase\JWT\JWT;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\LazyCollection;
use Illuminate\Validation\ValidationException;
use UnexpectedValueException;

class GitHubClient extends Client
{
    use BearerToken;

    public function http(): PendingRequest
    {
        return Http::baseUrl($this->url)
            ->withHeader('Authorization', 'Bearer '.$this->accessToken());
    }

    private function installationId(): string
    {
        return trim((string) ($this->metadata['installation_id'] ?? ''));
    }

    /**
     * @throws ConnectionException|RequestException
     */
    private function accessToken(): string
    {
        if ($this->installationId() === '') {
            return $this->token;
        }

        $cached = Cache::get($this->installationTokenKey());

        return is_string($cached) ? decrypt($cached) : $this->createInstallationToken()['token'];
    }

    /**
     * @return array{token: string, permissions: array<string, string>}
     *
     * @throws ConnectionException|RequestException
     */
    private function createInstallationToken(): array
    {
        $now = now()->getTimestamp();
        $jwt = JWT::encode([
            'iss' => config()->string('services.github.app.id'),
            'iat' => $now - 60,
            'exp' => $now + 540,
        ], (string) base64_decode(config()->string('services.github.app.private_key'), true), 'RS256');

        /** @var array{token: string, permissions: array<string, string>} $installation */
        $installation = Http::baseUrl($this->url)
            ->withToken($jwt)
            ->post("/app/installations/{$this->installationId()}/access_tokens")
            ->throw()
            ->json();

        // GitHub expires installation tokens after one hour.
        Cache::put($this->installationTokenKey(), encrypt($installation['token']), now()->addMinutes(50));

        return $installation;
    }

    private function installationTokenKey(): string
    {
        return 'github-installation-token:'.hash('sha256', implode('|', [
            $this->url,
            $this->installationId(),
            config()->string('services.github.app.id'),
            config()->string('services.github.app.private_key'),
        ]));
    }

    /**
     * @throws ConnectionException|RequestException
     */
    public function projects(?string $search = null): array
    {
        $response = $this->http()->get('/search/repositories', [
            'q' => $search,
        ])->throw();

        $data = $response->json()['items'];

        return array_map(fn (array $item): Project => new Project(
            id: $item['id'],
            fullName: $item['full_name'],
            name: $item['name'],
            url: $item['url'],
            webUrl: $item['html_url'],
            readOnly: $item['archived'] || $item['disabled'],
        ), $data);
    }

    /**
     * @throws ConnectionException|RequestException
     */
    public function reference(Project $project, string $name, bool $isTag): Branch|Tag|null
    {
        $namespace = $isTag ? 'tags' : 'heads';
        $path = implode('/', array_map('rawurlencode', explode('/', $name)));
        $response = $this->http()->get("$project->url/git/matching-refs/$namespace/$path")->throw();
        $refs = $response->json();

        // GitHub also returns longer names with the requested prefix. Only a complete list can prove deletion.
        if (! $response->ok() || filled($response->header('Link'))) {
            throw new UnexpectedValueException('Incomplete GitHub reference response.');
        }

        // Decoding to associative arrays otherwise makes an empty object indistinguishable from [].
        if (! is_array($refs) || ! str_starts_with(ltrim($response->body()), '[')) {
            throw new UnexpectedValueException('Invalid GitHub reference list.');
        }

        foreach ($refs as $ref) {
            if (! is_string($ref['ref'] ?? null) || ! str_starts_with($ref['ref'], "refs/$namespace/$name")) {
                throw new UnexpectedValueException('Unexpected GitHub reference.');
            }

            if ($ref['ref'] === "refs/$namespace/$name") {
                $sha = $this->commitSha($project, $ref['object'] ?? [], $isTag);
                $class = $isTag ? Tag::class : Branch::class;

                return new $class(
                    id: (string) $project->id,
                    name: $name,
                    url: Normalizer::url($project->webUrl),
                    zipUrl: "$project->url/zipball/$sha",
                    sourceUrl: $project->webUrl,
                    reference: $sha,
                );
            }
        }

        return null;
    }

    /** @param array<string, mixed> $object */
    private function commitSha(Project $project, array $object, bool $isTag): string
    {
        // Peel annotated tags to the commit Composer stores, bounding nested tag requests.
        for ($depth = 0; $depth < 10; $depth++) {
            $sha = $object['sha'] ?? null;
            if (! is_string($sha) || preg_match('/^[a-f0-9]{40}$/D', $sha) !== 1) {
                break;
            }

            if (($object['type'] ?? null) === 'commit') {
                return $sha;
            }

            if (! $isTag || ($object['type'] ?? null) !== 'tag') {
                break;
            }

            $object = $this->http()->get("$project->url/git/tags/$sha")->throw()->json('object');
        }

        throw new UnexpectedValueException('GitHub reference did not resolve to a commit.');
    }

    public function branches(Project $project): LazyCollection
    {
        return $this->lazy("$project->url/branches")
            ->map(fn (array $item): Branch => new Branch(
                id: (string) $project->id,
                name: $item['name'],
                url: Normalizer::url($project->webUrl),
                zipUrl: "$project->url/zipball/{$item['commit']['sha']}",
                sourceUrl: $project->webUrl,
                reference: $item['commit']['sha'] ?? null,
            ));
    }

    /**
     * @throws ConnectionException|RequestException
     */
    public function tags(Project $project): LazyCollection
    {
        return $this->lazy("$project->url/tags")
            ->map(fn (array $item): Tag => new Tag(
                id: (string) $project->id,
                name: $item['name'],
                url: Normalizer::url($project->webUrl),
                zipUrl: "$project->url/zipball/{$item['commit']['sha']}",
                sourceUrl: $project->webUrl,
                reference: $item['commit']['sha'] ?? null,
            ));
    }

    /**
     * @throws ConnectionException|RequestException
     */
    public function createWebhook(Repository $repository, Project $project, Source $source): void
    {
        $this->http()->post("$project->url/hooks", [
            'config' => [
                'url' => $repository->url("/incoming/github/$source->id"),
                'secret' => decrypt($source->secret),
                'content_type' => 'json',
            ],
            'events' => ['push', 'delete'],
            'active' => true,
        ])->throw();
    }

    /**
     * @throws RequestException|ConnectionException
     */
    public function project(string $id): Project
    {
        $response = $this->http()->get("/repositories/$id")->throw();

        /** @var array<string, mixed> $item */
        $item = $response->json();

        return new Project(
            id: $item['id'],
            fullName: $item['full_name'],
            name: $item['name'],
            url: $item['url'],
            webUrl: $item['html_url'],
            readOnly: ((bool) $item['archived']) || ((bool) $item['disabled']),
        );
    }

    /**
     * @throws InvalidTokenException|ConnectionException
     */
    public function validateToken(): void
    {
        if ($this->installationId() !== '') {
            $this->validateInstallation();

            return;
        }

        // Fine-grained personal access tokens do not respond with scopes in the header
        // let's try and manual check
        if (str_starts_with($this->token, 'github_pat_')) {
            $this->validateTokenManually();

            return;
        }

        $response = $this->http()
            ->get('/');

        $scopes = $response->header('X-OAuth-Scopes');
        $scopes = array_map(fn (string $value): string => trim($value), explode(',', $scopes));

        if (in_array('repo', $scopes, true)) {
            return;
        }

        throw new InvalidTokenException(
            missingScopes: ['repo']
        );
    }

    /**
     * @throws ValidationException
     */
    private function validateInstallation(): void
    {
        try {
            $permissions = $this->createInstallationToken()['permissions'];
        } catch (Exception) {
            throw ValidationException::withMessages([
                'metadata.installation_id' => 'Packistry could not sign in to this installation. Check the ID, and the GitHub App ID and private key in the server environment.',
            ]);
        }

        $missing = array_keys(array_filter([
            'contents read-only' => ! in_array($permissions['contents'] ?? null, ['read', 'write'], true),
            'webhooks read and write' => ($permissions['repository_hooks'] ?? null) !== 'write',
        ]));

        if ($missing !== []) {
            throw ValidationException::withMessages([
                'metadata.installation_id' => 'The installation has missing permissions: '.implode(', ', $missing),
            ]);
        }
    }

    /**
     * @throws InvalidTokenException|ConnectionException
     */
    private function validateTokenManually(): void
    {
        try {
            $projects = $this->projects('is:private archived:false');
        } catch (Exception) {
            throw new InvalidTokenException(missingScopes: ['contents read-only']);
        }

        $project = array_find($projects, fn (Project $project): bool => ! $project->readOnly);

        if ($project === null) {
            throw new InvalidTokenException(missingScopes: ['contents read-only']);
        }

        $response = $this->http()->post("$project->url/hooks");

        if ($response->status() === 422) {
            return;
        }

        throw new InvalidTokenException(missingScopes: ['webhooks read and write']);
    }

    /**
     * @noinspection PhpDocRedundantThrowsInspection
     *
     * @return LazyCollection<array-key, array<string, mixed>>
     *
     * @throws ConnectionException|RequestException
     */
    private function lazy(string $uri): LazyCollection
    {
        return LazyCollection::make(function () use ($uri) {
            $nextUri = $uri;

            while ($nextUri) {
                $response = $this->http()->get($nextUri)
                    ->throw();

                $data = $response->json();

                foreach ($data as $item) {
                    yield $item;
                }

                $link = $response->header('link');

                if (blank($link)) {
                    break;
                }

                $matches = [];
                preg_match('/<([^>]+?)>; rel="next"/', $link, $matches);

                $nextUri = $matches[1] ?? null;
            }
        });
    }
}
