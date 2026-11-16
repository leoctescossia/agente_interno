<?php

namespace App\Http\Api\V1\Controllers;

use App\Domain\Conversation\Enums\MessageStatus;
use App\Domain\Conversation\MessageIngestor;
use App\Domain\Conversation\Models\Message;
use App\Domain\Tenancy\Models\ApiClient;
use App\Http\Api\Problem;
use App\Http\Api\V1\Requests\MessageInputValidator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

final class MessageController
{
    public function store(Request $request, MessageInputValidator $validator, MessageIngestor $ingestor): JsonResponse
    {
        /** @var ApiClient $client */
        $client = $request->attributes->get('api_client');
        ['payload' => $payload, 'files' => $files] = $validator->validate($request);

        $result = $ingestor->ingest($client, $payload, $files);

        return new JsonResponse(
            MessagePresenter::present($result->message),
            $result->created ? 202 : 200,
            ['Location' => url('/api/v1/messages/'.$result->message->id)],
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
        );
    }

    /** GET com long-poll opcional (?wait=1..25): responde assim que a mensagem sair de queued/processing. */
    public function show(Request $request, string $id): JsonResponse
    {
        $wait = $request->query('wait');
        if ($wait !== null && (! ctype_digit((string) $wait) || (int) $wait < 1 || (int) $wait > (int) config('ane.wait.max_s'))) {
            throw new Problem(422, 'validation_failed', 'Dados inválidos.', errors: [
                ['field' => 'wait', 'code' => 'between', 'message' => 'wait deve ser um inteiro entre 1 e '.config('ane.wait.max_s').'.'],
            ]);
        }

        $message = Str::isUuid($id)
            ? Message::query()->where('direction', Message::DIRECTION_IN)->find($id)
            : null;
        if ($message === null) {
            throw Problem::notFound('Mensagem');
        }

        if ($wait !== null) {
            $message = $this->waitUntilSettled($message, (int) $wait);
        }

        return new JsonResponse(MessagePresenter::present($message), 200, [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    private function waitUntilSettled(Message $message, int $seconds): Message
    {
        $deadline = microtime(true) + $seconds;
        $pollUs = (int) config('ane.wait.poll_ms') * 1000;

        while (in_array($message->status, [MessageStatus::Queued, MessageStatus::Processing], true) && microtime(true) < $deadline) {
            usleep($pollUs);
            $message->refresh();
        }

        return $message;
    }
}
