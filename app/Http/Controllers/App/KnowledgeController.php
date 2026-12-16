<?php

namespace App\Http\Controllers\App;

use App\Domain\Knowledge\KnowledgeBase;
use App\Domain\Knowledge\Models\KnowledgeDocument;
use App\Domain\Knowledge\Models\KnowledgeDocumentVersion;
use App\Domain\Panel\AuditLogger;
use App\Http\Controllers\App\Concerns\PanelContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use InvalidArgumentException;

/** Base de conhecimento (fase F): documentos, versões (indexadas), aprovação e aposentadoria. */
final class KnowledgeController
{
    use PanelContext;

    public function __construct(private readonly KnowledgeBase $base, private readonly AuditLogger $audit) {}

    public function index(Request $request, ?string $document = null): Response
    {
        $list = KnowledgeDocument::query()->withCount('versions')->orderByDesc('updated_at')->get();
        $selected = $document !== null ? KnowledgeDocument::query()->findOrFail($document) : null;
        $versions = $selected !== null
            ? KnowledgeDocumentVersion::query()->where('document_id', $selected->id)->orderByDesc('version')->get()
            : collect();

        return Inertia::render('Knowledge/Index', [
            'documents' => $list->map(fn (KnowledgeDocument $d) => [
                'id' => $d->id, 'title' => $d->title, 'category' => $d->category, 'status' => $d->status,
                'versions' => (int) $d->getAttribute('versions_count'), 'updatedAt' => $d->updated_at?->toIso8601String(),
            ])->values(),
            'selected' => $selected !== null ? [
                'id' => $selected->id,
                'title' => $selected->title,
                'category' => $selected->category,
                'status' => $selected->status,
                'versions' => $versions->map(fn (KnowledgeDocumentVersion $v) => [
                    'id' => $v->id, 'version' => $v->version, 'status' => $v->status, 'chunks' => $v->chunk_count,
                    'embeddingModel' => $v->embedding_model, 'createdBy' => $v->getAttribute('created_by'), 'approvedBy' => $v->getAttribute('approved_by'),
                    'approvedAt' => $v->approved_at?->toIso8601String(), 'error' => $v->error, 'content' => $v->content,
                    'createdAt' => $v->created_at?->toIso8601String(),
                ])->values(),
            ] : null,
            'maxChars' => (int) config('ane.knowledge.max_document_chars'),
            'canEdit' => $this->user($request)->isAdmin(),
        ]);
    }

    /** Novo documento ou nova versão de um existente (`document_id`). */
    public function store(Request $request): RedirectResponse
    {
        $this->ensureAdmin($request);
        $data = $request->validate([
            'document_id' => ['nullable', 'uuid'],
            'title' => ['required', 'string', 'max:200'],
            'category' => ['required', 'string', 'max:60', 'regex:/^[a-z0-9_]+(:[a-z0-9_]+)?$/'],
            'content' => ['required', 'string', 'max:'.(int) config('ane.knowledge.max_document_chars')],
        ]);
        $document = ($data['document_id'] ?? null) !== null ? KnowledgeDocument::query()->whereKey($data['document_id'])->firstOrFail() : null;
        try {
            $version = $this->base->addVersion($data['title'], $data['category'], $data['content'], AuditLogger::actor($this->user($request)), $document);
        } catch (InvalidArgumentException $e) {
            return back()->with('error', $e->getMessage());
        }
        $this->audit->log(AuditLogger::KNOWLEDGE, $version, null, ['acao' => 'nova_versao', 'documento' => $data['title'], 'versao' => $version->version]);

        return redirect($this->panelUrl('conhecimento/'.$version->document_id))
            ->with('status', "Versão {$version->version} cadastrada ({$version->status}). Aprove depois que a indexação terminar.");
    }

    public function approve(Request $request, string $version): RedirectResponse
    {
        $this->ensureAdmin($request);
        $model = KnowledgeDocumentVersion::query()->findOrFail($version);
        try {
            $this->base->approve($model, AuditLogger::actor($this->user($request)));
        } catch (InvalidArgumentException $e) {
            return back()->with('error', $e->getMessage());
        }
        $this->audit->log(AuditLogger::KNOWLEDGE, $model, null, ['acao' => 'aprovar', 'versao' => $model->version]);

        return back()->with('status', "v{$model->version} aprovada: passa a ser consultada pelos agentes.");
    }

    public function retire(Request $request, string $version): RedirectResponse
    {
        $this->ensureAdmin($request);
        $model = KnowledgeDocumentVersion::query()->findOrFail($version);
        $this->base->retire($model);
        $this->audit->log(AuditLogger::KNOWLEDGE, $model, null, ['acao' => 'aposentar', 'versao' => $model->version]);

        return back()->with('status', "v{$model->version} aposentada.");
    }
}
