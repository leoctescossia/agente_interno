<?php

namespace App\Http\Api\V1\Middleware;

use App\Domain\Tenancy\ApiKeys;
use App\Domain\Tenancy\TenantContext;
use App\Http\Api\Problem;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Context;
use Symfony\Component\HttpFoundation\Response;

/** Autentica a chave de API e fixa o tenant da requisição. */
final class AuthenticateApiClient
{
    public function __construct(private readonly ApiKeys $keys, private readonly TenantContext $tenants) {}

    public function handle(Request $request, Closure $next): Response
    {
        $token = $request->bearerToken();
        $client = $token !== null ? $this->keys->verify($token) : null;

        if ($client === null) {
            throw Problem::unauthorized();
        }

        $this->tenants->set($client->tenant);
        $request->attributes->set('api_client', $client);
        Context::add(['tenant_id' => $client->tenant_id, 'api_client_id' => $client->id]);

        if ($client->last_used_at === null || $client->last_used_at->lt(now()->subMinute())) {
            $client->forceFill(['last_used_at' => now()])->saveQuietly();
        }

        return $next($request);
    }

    /** Fim da requisição: o tenant não pode sobreviver para a próxima (workers persistentes, testes). */
    public function terminate(Request $request, Response $response): void
    {
        $this->tenants->clear();
    }
}
