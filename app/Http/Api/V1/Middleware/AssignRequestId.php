<?php

namespace App\Http\Api\V1\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/** X-Request-Id: aceita o do chamador (se bem formado) ou gera um; vai para os logs e para a resposta. */
final class AssignRequestId
{
    public function handle(Request $request, Closure $next): Response
    {
        $incoming = (string) $request->header('X-Request-Id', '');
        $requestId = preg_match('/^[A-Za-z0-9._:-]{1,128}$/', $incoming) === 1 ? $incoming : 'req_'.Str::ulid();

        Context::add('request_id', $requestId);

        $response = $next($request);
        $response->headers->set('X-Request-Id', $requestId);

        return $response;
    }
}
