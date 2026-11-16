<?php

namespace App\Domain\Media\Fetch;

interface HostResolver
{
    /** @return list<string> endereços IPv4/IPv6 do host */
    public function resolve(string $host): array;
}
