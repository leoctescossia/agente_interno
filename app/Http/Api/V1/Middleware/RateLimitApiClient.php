<?php

namespace App\Http\Api\V1\Middleware;

use App\Domain\Tenancy\Models\ApiClient;
use App\Http\Api\Problem;
use Closure;
use Illuminate\Cache\RateLimiter;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Rate limit por chave (janela de 1 minuto) com cabeçalhos RateLimit-*.
 * Se o Redis estiver fora, o limite fica suspenso (fail-open) e isso é registrado:
 * a ingestão continua funcionando só com o PostgreSQL.
 */
final class RateLimitApiClient
{
    public function __construct(private readonly RateLimiter $limiter) {}

    public function handle(Request $request, Closure $next): Response
    {
        /** @var ApiClient $client */
        $client = $request->attributes->get('api_client');
        $limit = $client->rateLimitPerMinute();
        $key = 'ane:rl:'.$client->id;

        try {
            if ($this->limiter->tooManyAttempts($key, $limit)) {
                $retryAfter = $this->limiter->availableIn($key);
                throw new Problem(429, 'rate_limited', 'Limite de requisições excedido.', headers: [
                    'Retry-After' => (string) $retryAfter,
                    'RateLimit-Limit' => (string) $limit,
                    'RateLimit-Remaining' => '0',
                    'RateLimit-Reset' => (string) $retryAfter,
                ]);
            }
            $this->limiter->hit($key, 60);
            $remaining = max(0, $limit - $this->limiter->attempts($key));
            $reset = $this->limiter->availableIn($key);
        } catch (Problem $e) {
            throw $e;
        } catch (Throwable $e) {
            Log::warning('rate_limit.indisponivel', ['erro' => $e->getMessage()]);

            return $next($request);
        }

        $response = $next($request);
        $response->headers->add([
            'RateLimit-Limit' => (string) $limit,
            'RateLimit-Remaining' => (string) $remaining,
            'RateLimit-Reset' => (string) $reset,
        ]);

        return $response;
    }
}
