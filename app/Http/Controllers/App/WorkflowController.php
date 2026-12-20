<?php

namespace App\Http\Controllers\App;

use App\Domain\Ai\Agents\Models\Agent;
use App\Domain\Ai\Runtime\Models\Execution;
use App\Domain\Ai\Workflows\FlowImages;
use App\Domain\Ai\Workflows\Graph;
use App\Domain\Ai\Workflows\GraphValidator;
use App\Domain\Ai\Workflows\Models\Workflow;
use App\Domain\Ai\Workflows\Models\WorkflowVersion;
use App\Domain\Ai\Workflows\WorkflowService;
use App\Domain\Panel\AuditLogger;
use App\Domain\Tenancy\TenantContext;
use App\Domain\Webhooks\Models\TeamWebhook;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Tela "Fluxos" (fase E): lista de fluxos e editor visual do grafo (React Flow), com rascunho salvo
 * automaticamente, problemas do validador ao vivo, publicação, ativação e versões.
 */
final class WorkflowController
{
    public function __construct(
        private readonly WorkflowService $workflows,
        private readonly GraphValidator $validator,
        private readonly AuditLogger $audit,
        private readonly TenantContext $tenants,
    ) {}

    public function index(Request $request): Response
    {
        $list = Workflow::query()->whereNull('archived_at')->with('publishedVersion')->orderByDesc('active')->orderBy('name')->get();
        $runs = Execution::query()->where('started_at', '>=', now()->subDay())->where('dry_run', false)
            ->join('workflow_versions', 'workflow_versions.id', '=', 'executions.workflow_version_id')
            ->selectRaw('workflow_versions.workflow_id as workflow_id, count(*) as total')
            ->groupBy('workflow_versions.workflow_id')->pluck('total', 'workflow_id');
        $last = Execution::query()->join('workflow_versions', 'workflow_versions.id', '=', 'executions.workflow_version_id')
            ->selectRaw('workflow_versions.workflow_id as workflow_id, max(executions.started_at) as last_at')
            ->groupBy('workflow_versions.workflow_id')->pluck('last_at', 'workflow_id');

        return Inertia::render('Workflows/Index', [
            'workflows' => $list->map(fn (Workflow $w) => [
                'id' => $w->id,
                'name' => $w->name,
                'description' => $w->description,
                'active' => $w->active,
                'version' => $w->publishedVersion?->version,
                'draftChanged' => $w->publishedVersion === null || $w->publishedVersion->graph != $w->graph,
                'nodes' => count((array) ($w->graph['nodes'] ?? [])),
                'agents' => count(Graph::fromArray($w->graph)->agentIds()),
                'runs24h' => (int) ($runs[$w->id] ?? 0),
                'lastRunAt' => isset($last[$w->id]) ? Carbon::parse((string) $last[$w->id])->toIso8601String() : null,
                'updatedAt' => $w->updated_at->toIso8601String(),
            ])->values(),
            'canEdit' => $this->user($request)->isAdmin(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $this->ensureAdmin($request);
        $data = $request->validate(['name' => ['required', 'string', 'max:80'], 'description' => ['nullable', 'string', 'max:500']]);
        $workflow = $this->workflows->create($data['name'], $data['description'] ?? '');
        $this->audit->log('create_workflow', $workflow, after: ['name' => $workflow->name]);

        return redirect($this->url($workflow))->with('status', 'Fluxo criado. Arraste agentes e nós para o quadro.');
    }

    public function show(Request $request, string $workflow): Response
    {
        $model = $this->find($workflow);
        $versions = WorkflowVersion::query()->where('workflow_id', $model->id)->orderByDesc('version')->limit(50)->get();
        $view = null;
        if (is_string($request->query('versao'))) {
            $view = $versions->firstWhere('id', $request->query('versao'));
        }

        return Inertia::render('Workflows/Editor', [
            'workflow' => [
                'id' => $model->id,
                'name' => $model->name,
                'description' => $model->description,
                'active' => $model->active,
                'publishedVersionId' => $model->published_version_id,
                'graph' => Graph::fromArray($model->graph)->toArray(),
                'draftChanged' => $model->publishedVersion === null || $model->publishedVersion->graph != $model->graph,
                'updatedAt' => $model->updated_at->toIso8601String(),
            ],
            'viewing' => $view !== null ? ['id' => $view->id, 'version' => $view->version, 'graph' => $view->graph] : null,
            'problems' => $this->validator->problems(Graph::fromArray($model->graph)),
            'versions' => $versions->map(fn (WorkflowVersion $v) => [
                'id' => $v->id,
                'version' => $v->version,
                'notes' => $v->notes,
                'publishedBy' => $v->published_by,
                'createdAt' => $v->created_at->toIso8601String(),
                'current' => $v->id === $model->published_version_id,
            ])->values(),
            'agents' => Agent::query()->active()->where('kind', Agent::KIND_SERVICE)->with('model')->orderBy('name')->get()->map(fn (Agent $a) => [
                'id' => $a->id,
                'key' => $a->key,
                'name' => $a->name,
                'role' => $a->role,
                'shape' => $a->avatar_shape,
                'color' => $a->avatar_color,
                'published' => $a->published_version_id !== null,
                'modelLabel' => $a->model?->label,
                'tools' => $a->tools,
            ])->values(),
            'parameters' => collect((array) config('ane.parameters'))->map(fn ($value, $key) => ['key' => $key, 'default' => $value])->values(),
            'fieldTypes' => Graph::FIELD_TYPES,
            'operators' => Graph::OPERATORS,
            'canEdit' => $this->user($request)->isAdmin(),
            'executions' => Execution::query()->with(['workflowVersion.workflow', 'conversation'])
                ->whereIn('workflow_version_id', WorkflowVersion::query()->where('workflow_id', $model->id)->select('id'))
                ->orderByDesc('started_at')->limit(ExecutionController::PER_WORKFLOW)->get()
                ->map(fn (Execution $e) => ExecutionController::summary($e))->values(),
        ]);
    }

    /** Salva o rascunho (autosave do editor) e devolve os problemas atuais. */
    public function update(Request $request, string $workflow): JsonResponse
    {
        $this->ensureAdmin($request);
        $model = $this->find($workflow);
        $data = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:80'],
            'description' => ['sometimes', 'nullable', 'string', 'max:500'],
            'graph' => ['sometimes', 'array'],
            'graph.nodes' => ['sometimes', 'array', 'max:200'],
            'graph.edges' => ['sometimes', 'array', 'max:600'],
        ]);
        if (array_key_exists('name', $data) || array_key_exists('description', $data)) {
            $model->fill(['name' => $data['name'] ?? $model->name, 'description' => $data['description'] ?? $model->description])->save();
        }
        if (isset($data['graph'])) {
            $this->workflows->saveDraft($model, $request->input('graph'));
        }
        $graph = Graph::fromArray($model->graph);

        return response()->json([
            'problems' => $this->validator->problems($graph),
            'draftChanged' => $model->publishedVersion === null || $model->publishedVersion->graph != $model->graph,
            'updatedAt' => $model->updated_at->toIso8601String(),
        ]);
    }

    public function publish(Request $request, string $workflow): RedirectResponse
    {
        $this->ensureAdmin($request);
        $model = $this->find($workflow);
        $notes = $request->validate(['notes' => ['nullable', 'string', 'max:500']])['notes'] ?? null;
        try {
            $version = $this->workflows->publish($model, AuditLogger::actor($this->user($request)), $notes);
        } catch (ValidationException $e) {
            return back()->with('error', 'O fluxo tem problemas: '.implode(' ', array_slice($e->validator->errors()->all(), 0, 3)));
        }
        $this->audit->log('publish_workflow', $model, after: ['version' => $version->version]);
        $outdated = Agent::query()->active()->where('prompt_outdated', true)->count();

        return back()->with('status', "Versão {$version->version} publicada.".($outdated > 0 ? " {$outdated} agente(s) com prompt desatualizado: gere de novo na tela Agentes." : ''));
    }

    public function activate(Request $request, string $workflow): RedirectResponse
    {
        $this->ensureAdmin($request);
        $model = $this->find($workflow);
        try {
            $this->workflows->activate($model);
        } catch (ValidationException $e) {
            return back()->with('error', $e->validator->errors()->first());
        }
        $this->audit->log('activate_workflow', $model, after: ['name' => $model->name]);

        return back()->with('status', 'Este fluxo passou a atender as conversas.');
    }

    public function restore(Request $request, string $workflow, string $version): RedirectResponse
    {
        $this->ensureAdmin($request);
        $model = $this->find($workflow);
        $source = WorkflowVersion::query()->where('workflow_id', $model->id)->findOrFail($version);
        $this->workflows->restoreToDraft($model, $source);
        $this->audit->log('restore_workflow', $model, after: ['version' => $source->version]);

        return redirect($this->url($model))->with('status', "Versão {$source->version} copiada para o rascunho.");
    }

    public function destroy(Request $request, string $workflow): RedirectResponse
    {
        $this->ensureAdmin($request);
        $model = $this->find($workflow);
        if ($model->active) {
            return back()->with('error', 'Ative outro fluxo antes de arquivar este.');
        }
        if (TeamWebhook::query()->where('workflow_id', $model->id)->where('enabled', true)->exists()) {
            return back()->with('error', 'Este fluxo atende o webhook de uma equipe. Troque o fluxo ou desligue o webhook em Configurações antes de arquivar.');
        }
        $model->forceFill(['archived_at' => now()])->save();
        $this->audit->log('archive_workflow', $model, after: ['name' => $model->name]);

        return redirect('/painel/'.$this->tenants->tenant()->slug.'/fluxos')->with('status', 'Fluxo arquivado.');
    }

    /** Imagem para o fluxo enviar ao cliente (atribuição "imagem" do nó Transformar, D-143). */
    public function uploadImage(Request $request, FlowImages $images): JsonResponse
    {
        $this->ensureAdmin($request);
        $request->validate(['imagem' => ['required', 'file', 'max:'.(FlowImages::MAX_BYTES / 1024)]]);
        $key = $images->store($request->file('imagem'));

        return response()->json(['key' => $key, 'url' => $images->url($key)]);
    }

    public function image(string $key, FlowImages $images): RedirectResponse
    {
        abort_unless($images->exists($key), 404);

        return redirect()->away($images->url($key));
    }

    private function find(string $id): Workflow
    {
        return Workflow::query()->whereNull('archived_at')->with('publishedVersion')->findOrFail($id);
    }

    private function ensureAdmin(Request $request): void
    {
        abort_unless($this->user($request)->isAdmin(), 403);
    }

    private function user(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, 403);

        return $user;
    }

    private function url(Workflow $workflow): string
    {
        return '/painel/'.$this->tenants->tenant()->slug.'/fluxos/'.$workflow->id;
    }
}
