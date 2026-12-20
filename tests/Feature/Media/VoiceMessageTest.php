<?php

use App\Domain\Conversation\Models\Message;
use App\Domain\Conversation\Models\Turn;
use App\Domain\Conversation\Turn\TurnOrchestrator;
use App\Domain\Llm\LlmException;
use App\Domain\Llm\Models\LlmCall;
use App\Domain\Llm\Providers\OpenAiProvider;
use App\Domain\Media\Audio\AudioTypeDetector;
use App\Domain\Media\Audio\VoiceMessage;
use App\Domain\Media\Models\MediaAnalysis;
use App\Domain\Panel\ConversationCosts;
use Illuminate\Support\Facades\Http;
use Tests\Support\AgentFlow;
use Tests\Support\MediaScenario;

beforeEach(function () {
    $client = $this->makeClient();
    $this->media = MediaScenario::make($this, $client);
    $this->flow = $this->media->as(fn () => AgentFlow::make(null, ['clara' => ['name' => 'Clara']]));
    $this->content = fn (array $message) => $this->media->as(fn () => Message::query()->findOrFail($message['id'])->content);
});

it('transcreve o áudio na própria mensagem, e o agente responde sabendo que foi falado', function () {
    $this->llm->transcripts = ['minha conta vem uns 480 reais'];
    [$message, $attachment] = $this->media->upload('OggS'.str_repeat('x', 50), 'voz.ogg', 'audio', 'olha o áudio');
    $attachment = $this->media->analyze($attachment);

    expect($attachment->status)->toBe('analyzed')->and($attachment->detected_mime)->toBe('audio/ogg')
        ->and($this->llm->audios)->toBe(['audio.ogg'])
        ->and(($this->content)($message))->toBe("olha o áudio\n[Áudio transcrito] minha conta vem uns 480 reais")
        ->and($this->media->analyses($attachment))->toHaveCount(0);

    $this->flow->driver->push(AgentFlow::out(['mensagens' => ['Certo!']]));
    $this->travel(20)->seconds();
    $this->media->as(function () use ($message) {
        app(TurnOrchestrator::class)->run(Turn::query()->sole()->id);
        $sent = json_encode($this->flow->driver->requests, JSON_UNESCAPED_UNICODE);
        expect($sent)->toContain('uns 480 reais')->toContain('peça para o cliente confirmar');

        // 20 segundos a US$ 0,0045 por minuto, na resposta que o áudio gerou.
        $call = LlmCall::query()->where('purpose', 'midia.transcricao')->sole();
        $costs = ConversationCosts::of(Message::query()->findOrFail($message['id'])->conversation_id);
        expect($call->cost_micros)->toBe(1500)->and($costs['arquivos'])->toBe(1500)
            ->and(array_values($costs['byMessage'])[0]['arquivos'])->toBe(1500);
    });
});

it('áudio sem fala, recusado ou com falha técnica vira um pedido para repetir, não um documento ruim', function (string|Throwable $result, string $status) {
    config(['ane.media.max_attempts' => 1]);
    $this->llm->transcripts = [$result];
    [$message, $attachment] = $this->media->upload('OggS'.str_repeat('x', 50), 'voz.ogg', 'audio');
    $attachment = $this->media->analyze($attachment);

    expect($attachment->status)->toBe($status)->and(($this->content)($message))->toBe('[Áudio não entendido]')
        ->and($this->media->as(fn () => MediaAnalysis::query()->count()))->toBe(0)
        ->and(implode(' ', VoiceMessage::guidance('[Áudio não entendido]')))->toContain('mandar de novo ou escrever');
})->with([
    'sem fala' => ['', 'rejected'],
    'arquivo com defeito' => [fn () => new LlmException('corrompido', false, 400), 'rejected'],
    'provedor fora' => [fn () => new LlmException('fora do ar', true, 503), 'failed'],
]);

it('reconhece os formatos de áudio e não confunde com vídeo, imagem ou PDF', function () {
    $d = new AudioTypeDetector;
    $mp4 = "\x00\x00\x00\x20ftypisom";
    expect($d->detect('OggS', false)['extension'] ?? null)->toBe('ogg')
        ->and($d->detect("\xFF\xFB\x90", false)['extension'] ?? null)->toBe('mp3')
        ->and($d->detect("\x00\x00\x00\x20ftypM4A ", false)['extension'] ?? null)->toBe('m4a')
        ->and($d->detect($mp4, true)['extension'] ?? null)->toBe('m4a')
        ->and($d->detect($mp4, false))->toBeNull()
        ->and($d->detect("\xFF\xD8\xFF\xE0", false))->toBeNull()
        ->and($d->detect('%PDF-1.7', true))->toBeNull();
});

it('envia o arquivo para a OpenAI com o modelo e o idioma configurados', function () {
    config(['ane.llm.openai.api_key' => 'sk-teste']);
    Http::fake(['*/audio/transcriptions' => Http::response(['text' => ' oi ', 'usage' => ['type' => 'duration', 'seconds' => 13]])]);
    $result = (new OpenAiProvider)->transcribe('OggS', 'audio.ogg', 'gpt-transcribe');

    expect($result->text)->toBe('oi')->and($result->seconds)->toBe(13.0);
    Http::assertSent(fn ($r) => $r->isMultipart() && str_contains($r->body(), 'audio.ogg') && str_contains($r->body(), 'gpt-transcribe') && str_contains($r->body(), 'name="languages[0]"'));
});
