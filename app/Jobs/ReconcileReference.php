<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Enums\SourceProvider;
use App\Exceptions\FailedToFetchArchiveException;
use App\Models\Package;
use App\Models\Source;
use App\Normalizer;
use Illuminate\Bus\Batchable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Http\Client\RequestException;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

class ReconcileReference implements ShouldQueue
{
    use Batchable;
    use Queueable;

    public int $tries = 7;

    public int $maxExceptions = 3;

    public int $timeout = 300;

    public bool $failOnTimeout = true;

    public function __construct(
        public readonly Source $source,
        public readonly Package $package,
        public readonly string $reference,
        public readonly bool $isTag,
    ) {}

    /** @return array<int, WithoutOverlapping> */
    public function middleware(): array
    {
        return [
            (new WithoutOverlapping($this->lockKey()))
                ->releaseAfter(60)
                ->expireAfter(330)
                ->shared(),
        ];
    }

    /** @return array<int, int> */
    public function backoff(): array
    {
        return [10, 30, 60];
    }

    public function handle(): void
    {
        try {
            $this->reconcile();
        } catch (RequestException|FailedToFetchArchiveException $error) {
            $http = $error instanceof RequestException ? $error : $error->getPrevious();
            if ($this->job === null || $this->source->provider !== SourceProvider::GITHUB || ! $http instanceof RequestException) {
                throw $error;
            }

            $response = $http->response;
            $reset = $response->header('X-RateLimit-Reset');
            $retry = $response->header('Retry-After');
            $delay = ctype_digit($retry) ? (int) $retry : 0;
            if ($response->header('X-RateLimit-Remaining') === '0' && ctype_digit($reset)) {
                $delay = max($delay, (int) $reset - now()->getTimestamp());
            }

            if (! in_array($response->status(), [403, 429], true) || $delay <= 0 || $this->attempts() >= $this->tries) {
                throw $error;
            }

            Log::warning('GitHub rate limit delayed package reconciliation.', [
                'package' => $this->package->name,
                'reference' => $this->reference,
                'delay' => $delay,
            ]);
            $this->release($delay);
        }
    }

    private function reconcile(): void
    {
        if ($this->package->provider_id === null) {
            throw new RuntimeException("Package {$this->package->name} [{$this->package->id}] has no provider id");
        }

        $client = $this->source->vcsClient();
        $project = $client->project($this->package->provider_id);
        $reference = $client->reference($project, $this->reference, $this->isTag);

        if ($reference !== null) {
            $client->import($this->package, $reference);

            return;
        }

        $version = $this->package->versions()
            ->where('name', $this->version())
            ->first();

        if ($version === null) {
            return;
        }

        Storage::disk()->delete($version->archivePaths()->all());
        $version->delete();
    }

    private function lockKey(): string
    {
        return "package:{$this->package->id}:version:".hash('sha256', $this->version());
    }

    private function version(): string
    {
        return Normalizer::version(
            $this->isTag ? $this->reference : Normalizer::devVersion($this->reference)
        );
    }
}
