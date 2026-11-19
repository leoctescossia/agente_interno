<?php

namespace App\Http\Middleware;

use Illuminate\Http\Middleware\TrustProxies;

/**
 * Proxies confiáveis lidos da configuração (ANE_TRUSTED_PROXIES: `*` ou lista de IPs/CIDRs separados por vírgula).
 * Atrás de balanceador, sem isso o IP da auditoria, o rate limit e o HTTPS ficam errados.
 */
final class TrustConfiguredProxies extends TrustProxies
{
    /** @return array<int, string>|string|null */
    protected function proxies()
    {
        $value = config('ane.trusted_proxies');
        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        return trim($value) === '*' ? '*' : array_values(array_filter(array_map('trim', explode(',', $value))));
    }
}
