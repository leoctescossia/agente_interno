<?php

namespace Tests\Support;

use App\Domain\Ai\Workflows\Graph;
use App\Domain\Ai\Workflows\Models\Workflow;
use App\Domain\Ai\Workflows\Models\WorkflowVersion;
use App\Domain\Conversation\Models\MessageAttachment;
use App\Domain\Media\MediaPipeline;
use App\Domain\Media\Models\MediaAnalysis;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\TenantContext;
use App\Jobs\AnalyzeAttachmentJob;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Cenário de mídia para os testes: tenant com o fluxo fixture publicado, envio e análise de anexos. */
final class MediaScenario
{
    public function __construct(public readonly TestCase $test, public readonly Tenant $tenant, public readonly string $key) {}

    /**
     * @param  array<string, mixed>|null  $documents  configuração `documentos` do nó Mídia do fluxo ativo
     * @param  array<string, mixed>  $params  parâmetros do fluxo ativo
     */
    public static function make(TestCase $test, array $client, ?array $documents = null, array $params = []): self
    {
        $scenario = new self($test, $client['tenant'], $client['key']);
        if ($documents !== null || $params !== []) {
            $scenario->as(function () use ($documents, $params) {
                $graph = Graph::starter();
                $graph['nodes'][] = ['id' => 'midia', 'type' => 'midia', 'position' => ['x' => 300, 'y' => 120], 'data' => ['documentos' => $documents ?? []]];
                $graph['params'] = $params;
                $workflow = Workflow::create(['name' => 'Mídia', 'graph' => $graph]);
                $version = WorkflowVersion::create(['workflow_id' => $workflow->id, 'version' => 1, 'graph' => $graph, 'published_by' => 'teste']);
                $workflow->forceFill(['published_version_id' => $version->id, 'active' => true])->save();
            });
        }

        return $scenario;
    }

    public function as(\Closure $fn): mixed
    {
        return app(TenantContext::class)->runAs($this->tenant, $fn);
    }

    /** Envia uma mensagem com o arquivo (multipart). Devolve [mensagem, anexo]. */
    public function upload(string $bytes, string $filename = 'doc.jpg', string $kind = 'image', ?string $text = null, ?string $mime = null): array
    {
        $payload = ['message_id' => 'm-'.Str::random(8), 'conversation_key' => 'conta1:+5584999990000', 'timestamp' => '2026-11-16T10:00:00-03:00',
            'text' => $text, 'attachments' => [['id' => 'a1', 'kind' => $kind, 'filename' => $filename, 'mime' => $mime]]];
        $message = $this->test->withToken($this->key)->post('/api/v1/messages', [
            'payload' => json_encode($payload),
            'files' => ['a1' => UploadedFile::fake()->createWithContent($filename, $bytes)],
        ], ['Accept' => 'application/json'])->assertStatus(202)->json();

        return [$message, $this->as(fn () => MessageAttachment::query()->where('message_id', $message['id'])->sole())];
    }

    public function analyze(MessageAttachment $attachment): MessageAttachment
    {
        (new AnalyzeAttachmentJob($this->tenant->id, $attachment->id))->handle(app(TenantContext::class), app(MediaPipeline::class));

        return $this->as(fn () => $attachment->fresh());
    }

    /** @return Collection<int, MediaAnalysis> */
    public function analyses(MessageAttachment $attachment): Collection
    {
        return $this->as(fn () => MediaAnalysis::query()->where('attachment_id', $attachment->id)->orderBy('page')->get());
    }
}
