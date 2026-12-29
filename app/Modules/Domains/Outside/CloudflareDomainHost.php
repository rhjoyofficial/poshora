<?php

namespace App\Modules\Domains\Outside;

use App\Modules\Domains\Contracts\DomainHost;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/** Cloudflare for SaaS, custom hostnames. */
final class CloudflareDomainHost implements DomainHost
{
    private const PATH = 'custom_hostnames';

    public function __construct(
        #[\SensitiveParameter] private readonly string $token,
        private readonly string $zone,
    ) {}

    public function open(string $host): string
    {
        $answer = $this->http()->post(self::PATH, [
            'hostname' => $host,
            'ssl' => ['method' => 'http', 'type' => 'dv', 'settings' => ['min_tls_version' => '1.2']],
        ]);

        // 409: this name is already in our zone, for example after a lost answer.
        $id = $answer->status() === 409 ? $this->find($host) : $answer->throw()->json('result.id');

        return is_string($id) ? $id : throw new RuntimeException("No id came back for $host");
    }

    public function isReady(string $id): ?bool
    {
        $answer = $this->http()->get(self::PATH."/$id");

        if ($answer->status() === 404) {
            return null;
        }
        $answer->throw();

        return $answer->json('result.status') === 'active' && $answer->json('result.ssl.status') === 'active';
    }

    public function close(string $id): void
    {
        $answer = $this->http()->delete(self::PATH."/$id");

        if ($answer->status() !== 404) {
            $answer->throw();
        }
    }

    /** @throws RequestException */
    private function find(string $host): mixed
    {
        $rows = $this->http()->get(self::PATH, ['hostname' => $host])->throw()->json('result');

        return collect(is_array($rows) ? $rows : [])->firstWhere('hostname', $host)['id'] ?? null;
    }

    private function http(): PendingRequest
    {
        return Http::baseUrl("https://api.cloudflare.com/client/v4/zones/{$this->zone}")
            ->withToken($this->token)->acceptJson()->asJson()->connectTimeout(3)->timeout(8);
    }
}
