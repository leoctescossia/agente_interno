<?php

namespace App\Http\Api;

use App\Domain\Conversation\Exceptions\IdempotencyConflict;
use App\Domain\Conversation\Exceptions\InvalidConversationTransition;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Exceptions\PostTooLargeException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Throwable;

/** Converte qualquer exceção numa resposta problem+json para as rotas /api/*. */
final class ProblemRenderer
{
    public static function render(Throwable $e, Request $request): ?JsonResponse
    {
        if (! $request->is('api/*')) {
            return null;
        }

        $problem = match (true) {
            $e instanceof Problem => $e,
            $e instanceof ValidationException => self::validation($e),
            $e instanceof IdempotencyConflict => new Problem(409, 'idempotency_conflict', 'message_id já usado com conteúdo diferente.', $e->getMessage()),
            $e instanceof InvalidConversationTransition => new Problem(409, 'invalid_transition', 'Transição de status inválida.', $e->getMessage()),
            $e instanceof ModelNotFoundException, $e instanceof NotFoundHttpException => Problem::notFound(),
            $e instanceof PostTooLargeException => new Problem(413, 'payload_too_large', 'Payload acima do limite.'),
            $e instanceof HttpExceptionInterface => new Problem($e->getStatusCode(), 'http_'.$e->getStatusCode(), $e->getMessage() !== '' ? $e->getMessage() : 'Erro HTTP.'),
            default => new Problem(500, 'internal_error', 'Erro interno.', config('app.debug') ? $e->getMessage() : null),
        };

        return $problem->toResponse();
    }

    private static function validation(ValidationException $e): Problem
    {
        $failed = $e->validator->failed();
        $errors = [];

        foreach ($e->errors() as $field => $messages) {
            $rules = array_keys($failed[$field] ?? []);
            foreach (array_values($messages) as $i => $message) {
                $errors[] = [
                    'field' => $field,
                    'code' => isset($rules[$i]) && is_string($rules[$i]) ? self::ruleCode($rules[$i]) : 'invalid',
                    'message' => $message,
                ];
            }
        }

        return new Problem(422, 'validation_failed', 'Dados inválidos.', errors: $errors);
    }

    private static function ruleCode(string $rule): string
    {
        $short = str_contains($rule, '\\') ? class_basename($rule) : $rule;

        return strtolower((string) preg_replace('/(?<!^)[A-Z]/', '_$0', $short));
    }
}
