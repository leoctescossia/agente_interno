<?php

namespace App\Domain\Ai\Supervision;

use App\Domain\Ai\Agents\AgentService;
use App\Domain\Ai\Agents\Models\Agent;
use App\Domain\Ai\Agents\Models\AgentVersion;
use App\Domain\Ai\Supervision\Models\AgentFeedback;
use App\Domain\Ai\Supervision\Models\PromptEdit;
use App\Domain\Ai\Supervision\Models\SupervisionReview;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * O supervisor ajusta o prompt do atendente (D-138): troca de um trecho, publicada sem aprovação,
 * só quando o mesmo problema já tinha retorno dele em OUTRA conversa. As travas são todas daqui,
 * do servidor: o modelo propõe, mas não decide se a troca entra.
 */
final class PromptEditor
{
    public const MIN_BEFORE = 15;

    public const MAX_BEFORE = 1500;

    public const MAX_AFTER = 2000;

    /** Quanto um ajuste pode crescer o prompt, em caracteres. */
    public const MAX_GROWTH = 800;

    /** Prazo em que um trecho escrito pela supervisão não pode ser trocado de novo (evita vai e volta). */
    public const SETTLE_DAYS = 7;

    public function __construct(private readonly AgentService $agents) {}

    /**
     * @param  array{trecho_atual: string, trecho_novo: string}  $edit
     * @param  array<string, mixed>  $settings  configuração de supervisão do supervisor
     */
    public function apply(Agent $supervisor, array $settings, SupervisionReview $review, AgentFeedback $feedback,
        ?AgentFeedback $repeated, AgentVersion $supervised, array $edit): PromptEdit
    {
        $before = trim($edit['trecho_atual']);
        $after = trim($edit['trecho_novo']);
        $record = fn (string $status, ?string $reason, array $extra = []) => PromptEdit::create([
            'agent_id' => $supervised->agent_id, 'supervisor_id' => $supervisor->id, 'review_id' => $review->id,
            'feedback_id' => $feedback->id, 'repeated_feedback_id' => $repeated?->id, 'status' => $status, 'reason' => $reason,
            'before_text' => mb_substr($before, 0, 4000), 'after_text' => mb_substr($after, 0, 4000), ...$extra,
        ]);

        return DB::transaction(function () use ($supervisor, $settings, $review, $feedback, $repeated, $supervised, $before, $after, $record): PromptEdit {
            $agent = Agent::query()->active()->lockForUpdate()->find($supervised->agent_id);
            $refusal = $this->refusal($supervisor, $settings, $review, $feedback, $repeated, $supervised, $agent, $before, $after);
            if ($refusal !== null || $agent === null) {
                return $record(PromptEdit::REFUSED, $refusal ?? 'O agente foi arquivado.');
            }

            $fromVersionId = $agent->published_version_id;
            $original = $agent->only(['prompt', 'prompt_mode']);
            $agent->prompt = str_replace($before, $after, $agent->prompt);
            $agent->prompt_mode = Agent::MODE_MANUAL; // gerar de novo pelas instruções perderia o ajuste
            $agent->save();
            try {
                $version = $this->agents->publish($agent, 'supervisao:'.$supervisor->key, mb_substr("Ajuste de {$supervisor->name}: {$feedback->text}", 0, 500));
            } catch (ValidationException $e) {
                $agent->forceFill($original)->save();

                return $record(PromptEdit::REFUSED, 'Não foi possível publicar: '.implode(' ', $e->validator->errors()->all()));
            }

            // O que virou regra do prompt sai das orientações temporárias (não ocupa nem repete o contexto).
            AgentFeedback::query()->whereIn('id', array_filter([$feedback->id, $repeated?->id]))
                ->update(['active' => false, 'archived_by' => 'supervisao:ajuste_no_prompt']);

            return $record(PromptEdit::APPLIED, null, ['from_version_id' => $fromVersionId, 'to_version_id' => $version->id]);
        });
    }

    /**
     * Motivo para não aplicar, ou null se pode.
     *
     * @param  array<string, mixed>  $settings
     */
    private function refusal(Agent $supervisor, array $settings, SupervisionReview $review, AgentFeedback $feedback,
        ?AgentFeedback $repeated, AgentVersion $supervised, ?Agent $agent, string $before, string $after): ?string
    {
        if (! ($settings['ajustar_atendente'] ?? false)) {
            return 'O supervisor não tem permissão para ajustar o prompt.';
        }
        if ($review->execution_id === null) {
            return 'Ajustes só a partir de atendimentos reais ou do Simulador, não da conversa de teste do agente.';
        }
        if (! in_array($feedback->kind, AgentFeedback::GUIDING, true)) {
            return 'Elogio não ajusta o prompt.';
        }
        if ($repeated === null) {
            return 'O problema ainda não se repetiu: o ajuste exige um retorno anterior sobre o mesmo erro, de outra conversa.';
        }
        $previousConversation = $repeated->review?->conversation_id;
        if ($repeated->from_agent_id !== $supervisor->id || $repeated->agent_id !== $supervised->agent_id || ! in_array($repeated->kind, AgentFeedback::GUIDING, true)) {
            return 'O retorno anterior citado não é deste supervisor para este agente.';
        }
        if ($previousConversation === null || $previousConversation === $review->conversation_id) {
            return 'O retorno anterior é da mesma conversa: o erro precisa se repetir em outra conversa.';
        }
        if ($agent === null) {
            return 'O agente foi arquivado.';
        }
        if ($agent->published_version_id !== $supervised->id) {
            return 'O atendimento revisado usou outra versão do agente (rascunho ou versão antiga).';
        }
        if ($agent->hasUnpublishedChanges()) {
            return 'O agente tem alterações não publicadas no rascunho: o ajuste as publicaria junto.';
        }
        $today = PromptEdit::query()->where('agent_id', $agent->id)->where('status', PromptEdit::APPLIED)
            ->where('created_at', '>=', now()->subDay())->count();
        $limit = (int) ($settings['ajustes_por_dia'] ?? 0);
        if ($today >= $limit) {
            return "Limite de {$limit} ajuste(s) por dia neste agente atingido.";
        }

        $length = mb_strlen($before);
        if ($length < self::MIN_BEFORE || $length > self::MAX_BEFORE) {
            return 'O trecho a trocar precisa ter entre '.self::MIN_BEFORE.' e '.self::MAX_BEFORE.' caracteres (uma frase ou um parágrafo).';
        }
        if ($after === '' || mb_strlen($after) > self::MAX_AFTER) {
            return 'O trecho novo precisa ter até '.self::MAX_AFTER.' caracteres (para remover, reescreva o parágrafo).';
        }
        if ($after === $before) {
            return 'O trecho novo é igual ao atual.';
        }
        if (PromptLocks::hasMarker($before) || PromptLocks::hasMarker($after)) {
            return 'O ajuste não pode mexer nas marcações de trecho fixo.';
        }
        if (mb_strlen($after) - $length > self::MAX_GROWTH) {
            return 'O ajuste aumentaria o prompt em mais de '.self::MAX_GROWTH.' caracteres.';
        }
        $count = substr_count($agent->prompt, $before);
        if ($count !== 1) {
            return $count === 0
                ? 'O trecho a trocar não existe no prompt publicado (precisa ser copiado literalmente).'
                : 'O trecho a trocar aparece mais de uma vez no prompt: copie um trecho maior.';
        }
        $start = (int) strpos($agent->prompt, $before);
        if (PromptLocks::touches($agent->prompt, $start, $start + strlen($before))) {
            return 'O trecho faz parte de uma parte fixa do prompt, que só uma pessoa pode alterar.';
        }

        // Estabilidade: não desfaz nem reescreve o que a supervisão mudou há pouco, e não repete o que uma pessoa desfez.
        $recent = PromptEdit::query()->where('agent_id', $agent->id)->where('status', PromptEdit::APPLIED)
            ->where('created_at', '>=', now()->subDays(self::SETTLE_DAYS))->get(['before_text', 'after_text']);
        foreach ($recent as $edit) {
            if (self::overlaps($edit->after_text, $before)) {
                return 'Esse trecho foi ajustado pela supervisão há menos de '.self::SETTLE_DAYS.' dias: espere ele assentar.';
            }
        }
        $reverted = PromptEdit::query()->where('agent_id', $agent->id)->where('status', PromptEdit::REVERTED)->get(['before_text', 'after_text']);
        foreach ($reverted as $edit) {
            if (self::similar($edit->after_text, $after) || self::overlaps($edit->before_text, $before)) {
                return 'Uma pessoa já desfez um ajuste neste trecho: só ela pode mudar isso agora.';
            }
        }

        return null;
    }

    private static function overlaps(string $a, string $b): bool
    {
        $a = self::normal($a);
        $b = self::normal($b);

        return $a !== '' && $b !== '' && (str_contains($a, $b) || str_contains($b, $a));
    }

    private static function similar(string $a, string $b): bool
    {
        similar_text(self::normal($a), self::normal($b), $percent);

        return $percent >= 85;
    }

    private static function normal(string $text): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', mb_strtolower($text)));
    }

    /**
     * Uma pessoa edita o trecho que o ajuste escreveu (D-141): troca no prompt publicado e publica
     * nova versão. O "desfazer" continua voltando ao prompt de antes do ajuste.
     *
     * @throws ValidationException
     */
    public function amend(PromptEdit $edit, string $text, string $actor): AgentVersion
    {
        $text = trim($text);

        return DB::transaction(function () use ($edit, $text, $actor): AgentVersion {
            $edit = PromptEdit::query()->lockForUpdate()->findOrFail($edit->id);
            $agent = Agent::query()->active()->lockForUpdate()->find($edit->agent_id);
            $message = match (true) {
                $edit->status !== PromptEdit::APPLIED => 'Só dá para editar um ajuste aplicado.',
                $agent === null => 'O agente foi arquivado.',
                $text === '' || mb_strlen($text) > 4000 => 'Escreva o trecho novo (até 4000 caracteres).',
                $text === trim($edit->after_text) => 'O trecho é igual ao atual.',
                PromptLocks::hasMarker($text) => 'O trecho não pode ter marcações [FIXO].',
                substr_count($agent->prompt, $edit->after_text) !== 1 => 'O trecho do ajuste não está mais no prompt (foi alterado depois). Edite pela aba Instruções e prompt.',
                $agent->hasUnpublishedChanges() => 'O agente tem alterações não publicadas no rascunho. Publique ou descarte antes de editar.',
                default => null,
            };
            if ($message !== null) {
                throw ValidationException::withMessages(['after' => $message]);
            }
            $agent->prompt = str_replace($edit->after_text, $text, $agent->prompt);
            $agent->prompt_mode = Agent::MODE_MANUAL;
            $agent->save();
            $version = $this->agents->publish($agent, $actor, 'Ajuste da supervisão editado por '.str_replace('painel:', '', $actor));
            $edit->forceFill(['after_text' => $text, 'to_version_id' => $version->id, 'edited_by' => $actor, 'edited_at' => now()])->save();

            return $version;
        });
    }

    /**
     * Uma pessoa desfaz o ajuste: volta o prompt da versão anterior, se o agente ainda está na versão
     * que o ajuste publicou e sem rascunho pendente.
     *
     * @throws ValidationException
     */
    public function revert(PromptEdit $edit, string $actor): AgentVersion
    {
        return DB::transaction(function () use ($edit, $actor): AgentVersion {
            $edit = PromptEdit::query()->lockForUpdate()->findOrFail($edit->id);
            $agent = Agent::query()->active()->lockForUpdate()->find($edit->agent_id);
            $previous = $edit->from_version_id !== null ? AgentVersion::query()->find($edit->from_version_id) : null;
            $message = match (true) {
                $edit->status !== PromptEdit::APPLIED => 'Este ajuste não está aplicado.',
                $agent === null || $previous === null => 'O agente ou a versão anterior não existem mais.',
                $agent->published_version_id !== $edit->to_version_id => 'O agente foi publicado de novo depois do ajuste: desfaça pela aba Versões.',
                $agent->hasUnpublishedChanges() => 'O agente tem alterações não publicadas no rascunho. Publique ou descarte antes de desfazer.',
                default => null,
            };
            if ($message !== null) {
                throw ValidationException::withMessages(['edit' => $message]);
            }
            $agent->prompt = $previous->prompt;
            $agent->prompt_mode = $previous->prompt_mode;
            $agent->save();
            $version = $this->agents->publish($agent, $actor, 'Ajuste da supervisão desfeito por '.str_replace('painel:', '', $actor));
            $edit->forceFill(['status' => PromptEdit::REVERTED, 'reverted_by' => $actor, 'reverted_at' => now()])->save();

            return $version;
        });
    }
}
