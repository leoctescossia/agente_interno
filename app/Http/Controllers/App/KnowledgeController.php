<?php

namespace App\Http\Controllers\App;

use App\Domain\Ai\Providers\Models\ProviderModel;
use App\Domain\Knowledge\KnowledgeBase;
use App\Domain\Knowledge\KnowledgeFileReader;
use App\Domain\Knowledge\Models\KnowledgeDocument;
use App\Domain\Knowledge\Models\KnowledgeDocumentVersion;
use App\Domain\Media\FileTypeDetector;
use App\Domain\Media\Image\HeicConverter;
use App\Domain\Media\Image\ImageToolkit;
use App\Domain\Media\MediaProblem;
use App\Domain\Panel\AuditLogger;
use App\Http\Controllers\App\Concerns\PanelContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;
use InvalidArgumentException;

/** Base de conhecimento (fase F): documentos, versões (indexadas), aprovação e aposentadoria. */
final class KnowledgeController
{
    use PanelContext;

    public function __construct(
        private readonly KnowledgeBase $base,
        private readonly AuditLogger $audit,
        private readonly KnowledgeFileReader $reader,
        private readonly ImageToolkit $images,
        private readonly HeicConverter $heic,
    ) {}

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
                    'source' => $v->source_path !== null ? ['name' => $v->source_name, 'mime' => $v->source_mime, 'meta' => $v->source_meta] : null,
                ])->values(),
            ] : null,
            'maxChars' => (int) config('ane.knowledge.max_document_chars'),
            'maxFileMb' => (int) floor((int) config('ane.knowledge.max_file_bytes') / 1024 / 1024),
            'maxFilePages' => (int) config('ane.knowledge.max_file_pages'),
            'maxBatchFiles' => (int) config('ane.knowledge.max_batch_files'),
            'readerModels' => ProviderModel::query()->where('enabled', true)->orderBy('label')->get()
                ->filter(fn (ProviderModel $m) => $m->caps()->vision)->map(fn (ProviderModel $m) => ['id' => $m->id, 'label' => $m->label])->values(),
            'readerModelId' => $this->tenant()->setting('conhecimento.modelo_leitura'),
            'canEdit' => $this->user($request)->isAdmin(),
        ]);
    }

    /** Novo documento ou nova versão de um existente (`document_id`). */
    public function store(Request $request): RedirectResponse
    {
        $this->ensureAdmin($request);
        $request->merge(['category' => self::normalizeCategory((string) $request->input('category', ''))]);
        $data = $request->validate([
            'document_id' => ['nullable', 'uuid'],
            'title' => ['required', 'string', 'max:200'],
            'category' => ['required', 'string', 'max:60', 'regex:/^[a-z0-9_]+(:[a-z0-9_]+)?$/'],
            'content' => ['nullable', 'required_without:file', 'string', 'max:'.(int) config('ane.knowledge.max_document_chars')],
            'file' => ['nullable', 'file', 'max:'.(int) floor((int) config('ane.knowledge.max_file_bytes') / 1024)],
            'reader_model_id' => ['nullable', 'uuid'],
            'mask' => ['nullable', 'boolean'],
        ], self::MESSAGES);
        $document = ($data['document_id'] ?? null) !== null ? KnowledgeDocument::query()->whereKey($data['document_id'])->firstOrFail() : null;
        $file = $request->file('file');
        $actor = AuditLogger::actor($this->user($request));
        try {
            if ($file instanceof UploadedFile) {
                $version = $this->storeFile($file, $data, $actor, $document);
            } else {
                $version = $this->base->addVersion($data['title'], $data['category'], (string) $data['content'], $actor, $document);
            }
        } catch (InvalidArgumentException $e) {
            return back()->with('error', $e->getMessage());
        }
        $this->audit->log(AuditLogger::KNOWLEDGE, $version, null, ['acao' => 'nova_versao', 'documento' => $data['title'], 'versao' => $version->version,
            'arquivo' => $version->source_name]);

        return redirect($this->panelUrl('conhecimento/'.$version->document_id))->with('status', $version->status === KnowledgeDocumentVersion::EXTRACTING
            ? "Versão {$version->version} cadastrada: lendo o arquivo. Depois da leitura e da indexação, confira o texto e aprove."
            : "Versão {$version->version} cadastrada ({$version->status}). Aprove depois que a indexação terminar.");
    }

    /**
     * Envio em lote (D-129): a tela manda um arquivo por requisição (cada um vira um documento novo,
     * com o título tirado do nome do arquivo) e mostra o andamento de cada um.
     */
    public function storeBatchFile(Request $request): JsonResponse
    {
        $this->ensureAdmin($request);
        $request->merge(['category' => self::normalizeCategory((string) $request->input('category', ''))]);
        $data = $request->validate([
            'title' => ['nullable', 'string', 'max:200'],
            'category' => ['required', 'string', 'max:60', 'regex:/^[a-z0-9_]+(:[a-z0-9_]+)?$/'],
            'file' => ['required', 'file', 'max:'.(int) floor((int) config('ane.knowledge.max_file_bytes') / 1024)],
            'reader_model_id' => ['nullable', 'uuid'],
            'mask' => ['nullable', 'boolean'],
        ], self::MESSAGES);
        $file = $request->file('file');
        abort_unless($file instanceof UploadedFile, 422);
        $data['title'] = filled($data['title'] ?? null) ? (string) $data['title'] : self::titleFromFilename($file->getClientOriginalName());
        try {
            $version = $this->storeFile($file, $data, AuditLogger::actor($this->user($request)), null);
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
        $this->audit->log(AuditLogger::KNOWLEDGE, $version, null, ['acao' => 'nova_versao', 'documento' => $data['title'], 'versao' => $version->version,
            'arquivo' => $version->source_name, 'lote' => true]);

        return response()->json(['documentId' => $version->document_id, 'title' => $data['title'], 'status' => $version->status]);
    }

    private const MESSAGES = [
        'category.required' => 'Informe a categoria (ex.: informativo, prompt, fatura_energia).',
        'category.regex' => 'Categoria inválida: use letras, números e _ (ex.: informativo, prompt, fatura_energia).',
        'file.max' => 'Arquivo grande demais.',
        'file.uploaded' => 'O arquivo não chegou ao servidor (grande demais para o limite do PHP?).',
    ];

    /** "Prompts da Ane" → "prompts_da_ane"; "Playbook: Objeções" → "playbook:objecoes". */
    public static function normalizeCategory(string $category): string
    {
        $parts = explode(':', Str::lower(Str::ascii(trim($category))), 2);
        $parts = array_map(fn (string $p) => trim((string) preg_replace('/[^a-z0-9]+/', '_', $p), '_'), $parts);

        return implode(':', array_filter($parts, fn (string $p) => $p !== ''));
    }

    /** "fatura_cemig-2026 (1).pdf" → "fatura cemig-2026 (1)". */
    public static function titleFromFilename(string $name): string
    {
        $title = trim((string) preg_replace('/[_\s]+/u', ' ', pathinfo($name, PATHINFO_FILENAME)));

        return mb_substr($title !== '' ? $title : 'Arquivo', 0, 200);
    }

    /** @param array<string, mixed> $data */
    private function storeFile(UploadedFile $file, array $data, string $actor, ?KnowledgeDocument $document): KnowledgeDocumentVersion
    {
        $bytes = (string) file_get_contents((string) $file->getRealPath());
        $mime = $this->reader->kind($bytes) ?? throw new InvalidArgumentException('Envie um PDF ou uma imagem (JPG, PNG, WEBP, HEIC).');
        $modelId = is_string($data['reader_model_id'] ?? null) ? $data['reader_model_id'] : null;
        $model = $modelId !== null ? ProviderModel::query()->where('enabled', true)->find($modelId) : null;
        if ($modelId !== null && ($model === null || ! $model->caps()->vision)) {
            throw new InvalidArgumentException('O modelo de leitura precisa estar habilitado e ler imagens.');
        }
        if ($mime !== FileTypeDetector::PDF) {
            // Imagem: guarda um JPEG sem metadados (EXIF/GPS), que é também o que o modelo lê.
            try {
                $bytes = $this->images->jpeg($this->images->load($mime === FileTypeDetector::HEIC ? $this->heic->toJpeg($bytes) : $bytes), 2400, 90);
            } catch (MediaProblem $e) {
                throw new InvalidArgumentException('Não consegui abrir a imagem ('.$e->getMessage().').');
            }
            if ($model === null) {
                throw new InvalidArgumentException('Escolha um modelo que leia imagens para ler a imagem.');
            }
        }
        if ($model !== null) {
            $tenant = $this->tenant();
            $settings = $tenant->settings;
            data_set($settings, 'conhecimento.modelo_leitura', $model->id);
            $tenant->forceFill(['settings' => $settings])->save();
        }

        return $this->base->addFile($data['title'], $data['category'], $bytes, $mime, $file->getClientOriginalName(),
            ['mascarar' => (bool) ($data['mask'] ?? false), 'modelo_id' => $model?->id], $actor, $document);
    }

    /** Arquivo de origem de uma versão (só admin: pode ter documentos pessoais). */
    public function file(Request $request, string $version): HttpResponse
    {
        $this->ensureAdmin($request);
        $model = KnowledgeDocumentVersion::query()->findOrFail($version);
        abort_if($model->source_path === null || ! Storage::disk((string) $model->source_disk)->exists($model->source_path), 404);
        $this->audit->log(AuditLogger::PREVIEW_FILE, $model, null, ['arquivo' => $model->source_name]);

        return response((string) Storage::disk((string) $model->source_disk)->get($model->source_path), 200, [
            'Content-Type' => (string) $model->source_mime, 'Content-Disposition' => 'inline; filename="'.addcslashes((string) $model->source_name, '"\\').'"',
            'X-Content-Type-Options' => 'nosniff', 'Cache-Control' => 'private, no-store', 'Content-Security-Policy' => "default-src 'none'; sandbox",
        ]);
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
