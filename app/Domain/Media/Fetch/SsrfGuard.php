<?php

namespace App\Domain\Media\Fetch;

use App\Domain\Media\MediaProblem;

/**
 * Proteção contra SSRF no download de anexos: só https (configurável), porta padrão, e
 * TODOS os IPs do host precisam ser públicos (bloqueia privados, loopback, link-local,
 * CGNAT, metadados de nuvem, multicast e reservados). Devolve o IP para fixar a conexão.
 */
final class SsrfGuard
{
    public function __construct(private readonly HostResolver $resolver) {}

    /** @return array{host: string, port: int, ip: string} */
    public function check(string $url): array
    {
        $parts = parse_url($url);
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $allowed = config('ane.media.require_https') ? ['https'] : ['https', 'http'];
        $host = (string) ($parts['host'] ?? '');

        if (! in_array($scheme, $allowed, true) || $host === '' || isset($parts['user']) || isset($parts['pass'])) {
            throw new MediaProblem(MediaProblem::CORROMPIDO, 'url_recusada');
        }

        $port = (int) ($parts['port'] ?? ($scheme === 'https' ? 443 : 80));
        if (! in_array($port, [80, 443], true)) {
            throw new MediaProblem(MediaProblem::CORROMPIDO, 'porta_recusada');
        }

        $ips = $this->resolver->resolve(trim($host, '[]'));
        if ($ips === []) {
            throw new MediaProblem(MediaProblem::CORROMPIDO, 'host_nao_resolvido');
        }
        foreach ($ips as $ip) {
            if (! self::isPublic($ip)) {
                throw new MediaProblem(MediaProblem::CORROMPIDO, 'destino_interno_recusado');
            }
        }

        return ['host' => $host, 'port' => $port, 'ip' => $ips[0]];
    }

    public static function isPublic(string $ip): bool
    {
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
            return false;
        }

        // IPv4 mapeado em IPv6 (::ffff:10.0.0.1)
        if (preg_match('/^::ffff:(\d+\.\d+\.\d+\.\d+)$/i', $ip, $m) === 1) {
            return self::isPublic($m[1]);
        }

        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            $long = (int) ip2long($ip);
            $blocked = [['100.64.0.0', 10], ['192.0.0.0', 24], ['198.18.0.0', 15], ['224.0.0.0', 4], ['169.254.0.0', 16], ['0.0.0.0', 8]];
            foreach ($blocked as [$net, $bits]) {
                $mask = -1 << (32 - $bits);
                if (($long & $mask) === ((int) ip2long($net) & $mask)) {
                    return false;
                }
            }
        } elseif (preg_match('/^(fe80|ff)/i', $ip) === 1) {
            return false;
        }

        return true;
    }
}
