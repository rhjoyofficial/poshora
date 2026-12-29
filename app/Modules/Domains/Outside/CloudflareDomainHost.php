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

    private const CERTIFICATE = ['method' => 'http', 'type' => 'dv', 'settings' => ['min_tls_version' => '1.2']];

    public function __construct(
        #[\SensitiveParameter] private readonly string $token,
        private readonly string $zone,
    ) {}

    public function open(string $host): string
    {
        $answer = $this->http()->post(self::PATH, ['hostname' => $host, 'ssl' => self::CERTIFICATE]);

        // Refused: maybe the name is in our zone already, for example after a
        // lost answer. The documents do not say which number that gives.
        $id = $answer->clientError() ? $this->find($host) : null;
        $id ??= $answer->throw()->json('result.id');

        return is_string($id) ? $id : throw new RuntimeException("No id came back for $host");
    }

    public function isReady(string $id): ?bool
    {
        $answer = $this->http()->get(self::PATH."/$id");

        if ($answer->status() === 404) {
            return null;
        }
        $answer->throw();
        [$name, $certificate] = [$answer->json('result.status'), $answer->json('result.ssl.status')];

        // It stopped trying by itself. Sending the same settings starts it again.
        if ($name === 'moved' || $certificate === 'validation_timed_out') {
            $this->http()->patch(self::PATH."/$id", ['ssl' => self::CERTIFICATE])->throw();
        }

        return $name === 'active' && $certificate === 'active';
    }

    public function close(string $id): void
    {
        $answer = $this->http()->delete(self::PATH."/$id");

        if ($answer->status() !== 404) {
            $answer->throw();
        }
    }

    /** @throws RequestException */
    public function find(string $host): ?string
    {
        $rows = $this->http()->get(self::PATH, ['hostname' => $host])->throw()->json('result');
        $id = collect(is_array($rows) ? $rows : [])->firstWhere('hostname', $host)['id'] ?? null;

        return is_string($id) ? $id : null;
    }

    private function http(): PendingRequest
    {
        return Http::baseUrl("https://api.cloudflare.com/client/v4/zones/{$this->zone}")
            ->withToken($this->token)->acceptJson()->asJson()->connectTimeout(3)->timeout(8);
    }
}
