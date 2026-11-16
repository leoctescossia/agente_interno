<?php

namespace App\Domain\Tenancy;

use App\Domain\Tenancy\Models\ApiClient;
use App\Domain\Tenancy\Models\Tenant;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Emissão e verificação de chaves de API.
 *
 * Formato: ane_live_<prefixo 12>_<segredo 40>. Guardamos só o prefixo (busca) e o HMAC-SHA256
 * do segredo com um pepper do servidor. A chave completa só existe no momento da emissão.
 */
final class ApiKeys
{
    private const PATTERN = '/^ane_live_([a-z0-9]{12})_([A-Za-z0-9]{40})$/';

    public function __construct(private readonly TenantContext $context) {}

    /**
     * @return array{client: ApiClient, key: string, callback_secret: string|null}
     */
    public function issue(Tenant $tenant, string $name, ?string $callbackUrl = null, ?int $rateLimitPerMinute = null): array
    {
        if ($callbackUrl !== null) {
            $this->assertCallbackUrl($callbackUrl);
        }

        $prefix = Str::lower(Str::random(12));
        $secret = Str::random(40);
        $callbackSecret = $callbackUrl !== null ? 'whsec_'.Str::random(40) : null;

        $client = $this->context->runAs($tenant, fn () => ApiClient::create([
            'name' => $name,
            'key_prefix' => $prefix,
            'key_hash' => $this->hash($secret),
            'callback_url' => $callbackUrl,
            'callback_secrets' => $callbackSecret !== null ? [$callbackSecret] : null,
            'rate_limit_per_minute' => $rateLimitPerMinute,
        ]));

        return ['client' => $client, 'key' => config('ane.api_keys.prefix').$prefix.'_'.$secret, 'callback_secret' => $callbackSecret];
    }

    /** Devolve o cliente dono da chave, ou null (chave malformada, inexistente, revogada ou de tenant inativo). */
    public function verify(string $key): ?ApiClient
    {
        if (preg_match(self::PATTERN, $key, $m) !== 1) {
            return null;
        }

        /** @var ApiClient|null $client */
        $client = $this->context->runAsSystem(
            fn () => ApiClient::query()->with('tenant')->where('key_prefix', $m[1])->first()
        );

        if ($client === null || ! hash_equals($client->key_hash, $this->hash($m[2]))) {
            return null;
        }

        if ($client->isRevoked() || ! $client->tenant->isActive()) {
            return null;
        }

        return $client;
    }

    public function assertCallbackUrl(string $url): void
    {
        $scheme = parse_url($url, PHP_URL_SCHEME);
        $allowed = config('ane.delivery.require_https') ? ['https'] : ['https', 'http'];

        if (filter_var($url, FILTER_VALIDATE_URL) === false || ! in_array($scheme, $allowed, true)) {
            throw new InvalidArgumentException('callback_url inválida (exige '.implode(' ou ', $allowed).').');
        }
    }

    private function hash(string $secret): string
    {
        $pepper = (string) (config('ane.api_keys.pepper') ?: config('app.key'));

        return hash_hmac('sha256', $secret, $pepper);
    }
}
