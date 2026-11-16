<?php

namespace App\Http\Api;

use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Context;
use RuntimeException;

/**
 * Erro da API no formato application/problem+json (RFC 9457) com um `code` estável.
 */
final class Problem extends RuntimeException
{
    /**
     * @param  list<array{field: string, code: string, message: string}>  $errors
     * @param  array<string, string>  $headers
     */
    public function __construct(
        public readonly int $status,
        public readonly string $problemCode,
        public readonly string $title,
        public readonly ?string $detail = null,
        public readonly array $errors = [],
        public readonly array $headers = [],
    ) {
        parent::__construct($detail ?? $title);
    }

    public function toResponse(): JsonResponse
    {
        $body = [
            'type' => url('/problems/'.$this->problemCode),
            'title' => $this->title,
            'status' => $this->status,
            'code' => $this->problemCode,
        ];
        if ($this->detail !== null) {
            $body['detail'] = $this->detail;
        }
        if (($requestId = Context::get('request_id')) !== null) {
            $body['request_id'] = $requestId;
        }
        if ($this->errors !== []) {
            $body['errors'] = $this->errors;
        }

        return new JsonResponse($body, $this->status, ['Content-Type' => 'application/problem+json', ...$this->headers], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    public static function unauthorized(): self
    {
        return new self(401, 'unauthorized', 'Chave de API ausente, inválida ou revogada.', headers: ['WWW-Authenticate' => 'Bearer']);
    }

    public static function notFound(string $what = 'Recurso'): self
    {
        return new self(404, 'not_found', $what.' não encontrado.');
    }

    public static function badRequest(string $detail, string $code = 'bad_request'): self
    {
        return new self(400, $code, 'Requisição inválida.', $detail);
    }
}
