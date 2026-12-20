<?php

namespace App\Domain\Ai\Team;

use App\Domain\Ai\Agents\Models\Agent;
use App\Domain\Ai\Agents\Models\AgentVersion;
use App\Domain\Ai\Chat\ChatCallContext;
use App\Domain\Ai\Chat\ChatGateway;
use App\Domain\Ai\Chat\ChatMessage;
use App\Domain\Ai\Chat\ChatRequest;
use App\Domain\Ai\Management\Models\ManagementProposal;
use App\Domain\Ai\Management\PromptPatch;
use App\Domain\Ai\Management\ProposalFactory;
use App\Domain\Ai\Providers\Models\ProviderModel;
use App\Domain\Ai\Runtime\Models\ExecutionStep;
use App\Domain\Ai\Supervision\Models\AgentFeedback;
use App\Domain\Ai\Supervision\Models\SupervisionReview;
use App\Domain\Ai\Team\Models\AgentAlert;
use App\Domain\Ai\Workflows\FlowImages;
use App\Domain\Conversation\Models\Message;
use App\Domain\Llm\LlmException;
use App\Jobs\DeliriumAnalysisJob;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Analisa um aviso de delírio (D-152): o supervisor que apontou os erros explica cada caso, diz a causa e
 * propõe a correção. As correções são propostas comuns da Gestão: nada muda sem a aprovação de uma pessoa.
 */
final class DeliriumDoctor
{
    public const MAX_CASES = 8;

    public function __construct(private readonly ChatGateway $gateway) {}

    /** Põe a análise na fila. Uma análise em andamento há pouco não é repetida. */
    public static function request(AgentAlert $alert): bool
    {
        $free = AgentAlert::query()->whereKey($alert->id)->whereNull('closed_at')
            ->where(fn ($q) => $q->whereNull('analysis_status')->orWhere('analysis_status', '!=', AgentAlert::ANALYZING)->orWhere('analysis_at', '<', now()->subMinutes(AgentAlert::ANALYSIS_MINUTES)))
            ->update(['analysis_status' => AgentAlert::ANALYZING, 'analysis_at' => now()]);
        if ($free === 0) {
            return false;
        }
        DeliriumAnalysisJob::dispatch($alert->tenant_id, $alert->id)->afterCommit();

        return true;
    }

    public static function fail(AgentAlert $alert, string $error): void
    {
        $alert->forceFill(['analysis_status' => AgentAlert::FAILED, 'analysis' => [...($alert->analysis ?? []), 'erro' => mb_substr($error, 0, 1000)]])->save();
    }

    /**
     * Os casos do aviso, do mais novo ao mais antigo: o que o cliente escreveu, o que o agente respondeu e o que foi apontado.
     *
     * @return array<string, array{review: SupervisionReview, tipos: list<string>, cliente: list<string>, resposta: list<string>, retornos: list<string>, trocada: bool, versao: int|null}>
     */
    public static function cases(AgentAlert $alert): array
    {
        $reviews = SupervisionReview::query()->whereIn('id', $alert->review_ids ?? [])->with('feedbacks')->orderByDesc('created_at')->orderByDesc('id')->limit(self::MAX_CASES)->get();
        $messages = Message::query()->whereIn('turn_id', $reviews->pluck('turn_id')->filter())->orderBy('created_at')->orderBy('seq')->orderBy('part')->get()->groupBy('turn_id');
        $versions = ExecutionStep::query()->whereIn('execution_id', $reviews->pluck('execution_id')->filter())->where('agent_id', $alert->agent_id)->pluck('agent_version_id', 'execution_id');
        $numbers = AgentVersion::query()->whereIn('id', $versions->filter()->unique())->pluck('version', 'id');
        $out = [];
        foreach ($reviews as $review) {
            $types = $review->deliriumOf($alert->agent_id);
            if ($types === []) {
                continue; // uma pessoa corrigiu a avaliação depois do aviso
            }
            $turn = $messages->get((string) $review->turn_id, collect());
            $texts = fn (string $direction) => array_values($turn->where('direction', $direction)->map(fn (Message $m) => FlowImages::describe((string) $m->content))->filter()->all());
            // A referência é o id da revisão: casos novos não trocam a explicação dos antigos.
            $out[$review->id] = [
                'review' => $review,
                'tipos' => array_map(fn (string $t) => SupervisionReview::ERROR_TYPES[$t], $types),
                'cliente' => $texts(Message::DIRECTION_IN),
                'resposta' => $review->original_reply ?? $texts(Message::DIRECTION_OUT),
                'retornos' => array_values($review->feedbacks->where('agent_id', $alert->agent_id)->whereIn('kind', AgentFeedback::GUIDING)->pluck('text')->all()),
                'trocada' => $review->correction_status === SupervisionReview::CORRECTION_REPLACED,
                'versao' => isset($versions[$review->execution_id]) ? ($numbers[$versions[$review->execution_id]] ?? null) : null,
            ];
        }

        return $out;
    }

    public function diagnose(AgentAlert $alert): void
    {
        $agent = Agent::query()->active()->with('publishedVersion')->find($alert->agent_id);
        $supervisor = Agent::query()->active()->with('publishedVersion')->whereKey((string) SupervisionReview::query()->whereKey((string) $alert->review_id)->value('supervisor_id'))->first();
        $target = $agent?->publishedVersion;
        $version = $supervisor?->publishedVersion;
        if ($agent === null || $supervisor === null || $target === null || $version === null) {
            self::fail($alert, 'O agente ou o supervisor não está mais publicado.');

            return;
        }
        $cases = self::cases($alert);
        if ($cases === []) {
            self::fail($alert, 'Não há mais casos de delírio neste aviso: as avaliações foram corrigidas.');

            return;
        }
        $refs = [];
        foreach (array_keys($cases) as $i => $id) {
            $refs['c'.($i + 1)] = $id;
        }

        $kinds = ($version->settings['sugerir_modelo'] ?? false) ? DeliriumContract::KINDS : array_values(array_diff(DeliriumContract::KINDS, [ManagementProposal::MODEL]));
        $models = [];
        if (in_array(ManagementProposal::MODEL, $kinds, true)) {
            foreach (ProviderModel::query()->with('connection')->where('enabled', true)->orderBy('label')->get()->values() as $i => $model) {
                $models['m'.($i + 1)] = $model;
            }
        }

        $guidance = [];
        foreach (AgentFeedback::query()->where('agent_id', $agent->id)->where('active', true)->whereIn('kind', AgentFeedback::GUIDING)->latest()->limit(AgentFeedback::IN_CONTEXT)->get() as $i => $feedback) {
            $guidance['o'.($i + 1)] = $feedback;
        }

        try {
            $output = $this->ask($alert, $supervisor, $version, DeliriumContract::instructions($kinds), self::brief($alert, $agent, $target, $cases, $refs, $models, $guidance),
                DeliriumContract::schema(array_keys($refs), $kinds, array_keys($models), array_keys($guidance)), array_keys($refs), $target->prompt);
        } catch (LlmException $e) {
            self::fail($alert, $e->getMessage());

            return;
        }

        DB::transaction(function () use ($alert, $agent, $supervisor, $target, $output, $refs, $kinds, $models, $guidance): void {
            $alert = AgentAlert::query()->lockForUpdate()->findOrFail($alert->id);
            if ($alert->closed_at !== null) {
                $alert->update(['analysis_status' => AgentAlert::READY]); // dispensado durante a análise: não cria pendência

                return;
            }
            // A análise mais nova toma o lugar das correções ainda não decididas de avisos deste agente.
            ManagementProposal::query()->where('status', ManagementProposal::PENDING)->where('target_agent_id', $agent->id)->whereNotNull('alert_id')->whereNull('meeting_id')
                ->update(['status' => ManagementProposal::STALE, 'result' => json_encode(['mensagem' => 'Substituída por uma análise mais nova.'], JSON_UNESCAPED_UNICODE), 'decided_at' => now()]);

            $discarded = [];
            foreach ($output['correcoes'] as $item) {
                $made = self::proposal($item, $agent, $target, $kinds, $models, $guidance, $supervisor->id);
                if (is_string($made)) {
                    $discarded[] = ['titulo' => mb_substr((string) ($item['titulo'] ?? ''), 0, 200), 'motivo' => $made];

                    continue;
                }
                // A mesma troca de modelo já proposta numa reunião: o aviso aponta para ela, sem repetir.
                $same = $made['kind'] !== ManagementProposal::MODEL ? null : ManagementProposal::query()->where('status', ManagementProposal::PENDING)->where('kind', $made['kind'])
                    ->where('target_agent_id', $agent->id)->where('payload->provider_model_id', $made['payload']['provider_model_id'])->first();
                $same !== null ? $same->update(['alert_id' => $alert->id]) : ManagementProposal::create([...$made, 'manager_id' => $supervisor->id, 'alert_id' => $alert->id]);
            }
            $explained = [];
            foreach ($output['casos'] as $ref => $case) {
                $explained[$refs[$ref]] = $case;
            }
            $alert->update(['analysis_status' => AgentAlert::READY, 'analysis' => ['diagnostico' => $output['diagnostico'], 'causa' => $output['causa'], 'casos' => $explained,
                'versao' => $target->version, 'supervisor' => $supervisor->name, 'descartadas' => $discarded]]);
        });
    }

    /**
     * @param  array<string, mixed>  $item
     * @param  list<string>  $kinds
     * @param  array<string, ProviderModel>  $models
     * @param  array<string, AgentFeedback>  $guidance
     * @return array{kind: string, target_agent_id: string|null, title: string, rationale: string, payload: array<string, mixed>, before: array<string, mixed>|null}|string
     */
    private static function proposal(array $item, Agent $agent, AgentVersion $target, array $kinds, array $models, array $guidance, string $supervisorId): array|string
    {
        if (($item['tipo'] ?? null) === ManagementProposal::GUIDANCE) {
            $chosen = array_intersect_key($guidance, array_flip(array_filter((array) ($item['orientacoes'] ?? []), 'is_string')));
            $title = mb_substr(trim((string) ($item['titulo'] ?? '')), 0, 200);
            $reason = mb_substr(trim((string) ($item['motivo'] ?? '')), 0, 4000);

            return $chosen === [] || $title === '' || $reason === '' ? 'orientação inexistente, ou sem título ou motivo' : [
                'kind' => ManagementProposal::GUIDANCE, 'target_agent_id' => $agent->id, 'title' => $title, 'rationale' => $reason, 'before' => null,
                'payload' => ['orientacoes' => array_values(array_map(fn (AgentFeedback $f) => ['id' => $f->id, 'texto' => $f->text, 'em' => $f->created_at->toIso8601String()], $chosen))],
            ];
        }
        $edits = $item['trechos'];
        if (($item['tipo'] ?? null) === ManagementProposal::PROMPT) {
            if ($edits === []) {
                return 'ajuste de prompt sem trechos';
            }
            try {
                $item['novo_prompt'] = PromptPatch::apply($target->prompt, $edits);
            } catch (InvalidArgumentException $e) {
                return $e->getMessage();
            }
            if (mb_strlen($item['novo_prompt']) > 60000) {
                return 'o prompt passaria do tamanho máximo';
            }
        }
        $made = ProposalFactory::make([...$item, 'agente' => $agent->key], $kinds, collect([$agent->key => $agent]), $models, [], $supervisorId);
        if (is_array($made) && $made['kind'] === ManagementProposal::PROMPT) {
            $made['payload'] += ['trechos' => $edits, 'mexe_em_fixo' => PromptPatch::touchesLocked($target->prompt, $edits)];
        }

        return $made;
    }

    /**
     * @param  array<string, mixed>  $schema
     * @param  list<string>  $cases
     * @return array{diagnostico: string, causa: string, casos: array<string, array{disse: string, correto: string}>, correcoes: list<array<string, mixed>>}
     *
     * @throws LlmException
     */
    private function ask(AgentAlert $alert, Agent $supervisor, AgentVersion $version, string $instructions, string $brief, array $schema, array $cases, string $prompt): array
    {
        $models = ProviderModel::query()->with('connection')->where('enabled', true)->whereIn('id', array_filter([$version->provider_model_id, $version->fallback_model_id]))->get()
            ->sortBy(fn (ProviderModel $m) => $m->id === $version->provider_model_id ? 0 : 1)->values();
        $error = new LlmException("O modelo de {$supervisor->name} não está habilitado.", retryable: false);
        $cost = 0;
        foreach ($models as $model) {
            $request = new ChatRequest(
                system: trim($version->prompt)."\n\n".$instructions,
                messages: [ChatMessage::user($brief)],
                outputSchema: $schema,
                schemaName: 'aviso_delirio',
                effort: ! $model->caps()->effort ? null : match ($version->effort) {
                    'low' => 'low', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max', default => 'medium',
                },
                showReasoning: false,
                maxOutputTokens: max(8000, $version->max_output_tokens),
                cacheKey: 'alerta:'.$version->id,
            );
            try {
                for ($attempt = 0; $attempt < 2; $attempt++) {
                    $result = $this->gateway->chat($model, $request, new ChatCallContext('supervisao:'.$supervisor->key, 'alerta'));
                    $cost += (int) $result->costMicros;
                    $alert->update(['cost_micros' => $cost, 'model_label' => $model->label]);
                    $parsed = DeliriumContract::parse($result->json(), $cases);
                    // Um trecho que não existe no prompt ganha uma segunda chance; depois, só ele é descartado.
                    $problem = is_string($parsed) ? $parsed : ($attempt === 0 ? self::badEdit($parsed['correcoes'], $prompt) : null);
                    if (is_array($parsed) && $problem === null) {
                        return $parsed;
                    }
                    $error = new LlmException("{$supervisor->name} não seguiu o formato: $problem", retryable: false, invalidOutput: true);
                    $request = $request->withMessages([...$request->messages, $result->asMessage(), ChatMessage::user("Corrija: $problem Responda de novo com o objeto JSON completo.")]);
                }
            } catch (LlmException $e) {
                $error = $e; // tenta a contingência do supervisor, se houver
            }
        }

        throw $error;
    }

    /** @param list<array<string, mixed>> $fixes */
    private static function badEdit(array $fixes, string $prompt): ?string
    {
        foreach ($fixes as $fix) {
            if (($fix['tipo'] ?? null) !== ManagementProposal::PROMPT) {
                continue;
            }
            try {
                PromptPatch::apply($prompt, $fix['trechos']);
            } catch (InvalidArgumentException $e) {
                return "na correção \"{$fix['titulo']}\": {$e->getMessage()}";
            }
        }

        return null;
    }

    /**
     * @param  array<string, array{review: SupervisionReview, tipos: list<string>, cliente: list<string>, resposta: list<string>, retornos: list<string>, trocada: bool, versao: int|null}>  $cases
     * @param  array<string, string>  $refs
     * @param  array<string, ProviderModel>  $models
     * @param  array<string, AgentFeedback>  $guidance
     */
    private static function brief(AgentAlert $alert, Agent $agent, AgentVersion $target, array $cases, array $refs, array $models, array $guidance): string
    {
        $out = ["# Agente: {$agent->name} (`{$agent->key}`), {$agent->role}", "Aviso: {$alert->text}", '', '# Casos'];
        foreach ($refs as $ref => $id) {
            $case = $cases[$id];
            $out[] = "## `$ref`: ".implode(', ', $case['tipos']).($case['versao'] !== null ? " (prompt na versão {$case['versao']})" : '');
            foreach ($case['cliente'] as $text) {
                $out[] = 'Cliente: '.mb_substr($text, 0, 1500);
            }
            foreach ($case['resposta'] as $text) {
                $out[] = 'Agente respondeu: '.mb_substr($text, 0, 2000);
            }
            $out[] = 'Sua avaliação: '.mb_substr((string) $case['review']->summary, 0, 800);
            foreach ($case['retornos'] as $text) {
                $out[] = 'Seu retorno ao agente: '.mb_substr($text, 0, 1000);
            }
        }
        $out = [...$out, '', '# Orientações que o agente já lê além do prompt', ...(array_map(fn (string $ref, AgentFeedback $f) => "- `$ref`: ".mb_substr($f->text, 0, 800), array_keys($guidance), $guidance) ?: ['(nenhuma)'])];

        $refused = ManagementProposal::query()->where('status', ManagementProposal::REJECTED)->where('target_agent_id', $agent->id)->where('created_at', '>=', now()->subDays(30))->latest()->limit(8)->get();
        if ($refused->isNotEmpty()) {
            $out = [...$out, '', '# Correções que uma pessoa já recusou (não repita)', ...$refused->map(fn (ManagementProposal $p) => "- {$p->title}".($p->decision_note !== null ? ": {$p->decision_note}" : ''))->all()];
        }
        if ($models !== []) {
            $out = [...$out, '', '# Modelos disponíveis'];
            foreach ($models as $ref => $model) {
                $price = $model->hasPrice() ? sprintf('US$ %.2f / %.2f por milhão (entrada/saída)', $model->input_per_mtok_micros / 1e6, $model->output_per_mtok_micros / 1e6) : 'sem preço';
                $out[] = "- `$ref`: {$model->label} ({$model->connection->name}), $price".($model->id === $target->provider_model_id ? ' — usado hoje pelo agente' : '');
            }
        }

        return implode("\n", [...$out, '', "# Prompt atual do agente, versão {$target->version}", '<<<PROMPT', $target->prompt, 'PROMPT>>>']);
    }
}
