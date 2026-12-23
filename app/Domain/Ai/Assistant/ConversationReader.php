<?php

namespace App\Domain\Ai\Assistant;

use App\Domain\Conversation\Models\Conversation;
use App\Domain\Conversation\Models\Message;
use App\Domain\Conversation\Models\MessageAttachment;
use App\Domain\Media\DocumentImpediments;
use App\Domain\Media\Models\MediaAnalysis;
use App\Domain\Memory\Models\ConversationStateRecord;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Leitura das conversas e extrações para o assistente do painel (D-167). Só consulta, e tudo que sai
 * passa por SensitiveData. Nomes e dados são criptografados no banco: a busca confere em memória.
 */
final class ConversationReader
{
    private const SCAN = 500;

    private const RESULTS = 20;

    private const MESSAGES = 60;

    private const TEXT = 1500;

    /**
     * @param  string|null  $query  nome ou telefone
     * @return array<string, mixed>
     */
    public function search(?string $query, int $days, bool $onlyRefused): array
    {
        $days = max(1, min(365, $days));
        $scan = Conversation::query()->where('shadow', false)->where('updated_at', '>=', now()->subDays($days));
        if ($onlyRefused) {
            $scan->whereIn('id', MediaAnalysis::query()->whereRaw("jsonb_array_length(coalesce(signals::jsonb -> 'impedimentos', '[]'::jsonb)) > 0")->select('conversation_id'));
        }
        $conversations = $scan->orderByDesc('updated_at')->limit(self::SCAN)->get();
        $ids = $conversations->pluck('id')->all();
        $states = ConversationStateRecord::query()->whereIn('conversation_id', $ids)->get()->keyBy('conversation_id');
        $contacts = $this->contacts($ids);

        $needle = Str::of((string) $query)->ascii()->lower()->trim()->toString();
        $digits = preg_replace('/\D+/', '', $needle) ?? '';
        $found = $conversations->filter(function (Conversation $c) use ($needle, $digits, $states, $contacts): bool {
            if ($needle === '') {
                return true;
            }
            $values = array_map(fn (array $e) => is_scalar($e['valor'] ?? null) ? (string) $e['valor'] : '', array_values($states->get($c->id)->dados ?? []));
            $text = Str::of(implode(' ', [$c->conversation_key, $contacts[$c->id] ?? '', ...$values]))->ascii()->lower()->toString();

            return str_contains($text, $needle) || (strlen($digits) >= 4 && str_contains(preg_replace('/\D+/', '', $text) ?? '', $digits));
        })->values();

        $shown = $found->take(self::RESULTS);
        $refusals = $this->refusals(MediaAnalysis::query()->whereIn('conversation_id', $shown->pluck('id')->all())->get());

        return [
            'encontradas' => $found->count(),
            'conversas' => $shown->map(fn (Conversation $c) => [
                'id' => $c->id,
                ...$this->summary($c, $states->get($c->id), $contacts[$c->id] ?? null),
                'recusas' => $refusals[$c->id] ?? [],
            ])->all(),
            ...($found->count() > self::RESULTS || $conversations->count() === self::SCAN
                ? ['aviso' => 'Há mais conversas do que as mostradas: refine a busca ou o período.'] : []),
        ];
    }

    /** @return array<string, mixed>|null */
    public function view(string $id): ?array
    {
        $conversation = Str::isUuid($id) ? Conversation::query()->find($id) : null;
        if ($conversation === null) {
            return null;
        }
        $state = ConversationStateRecord::query()->where('conversation_id', $conversation->id)->first();
        $messages = Message::query()->where('conversation_id', $conversation->id)->orderByDesc('created_at')->orderByDesc('seq')->orderByDesc('part')->limit(self::MESSAGES)->get()->reverse();
        $attachments = MessageAttachment::query()->where('conversation_id', $conversation->id)->orderBy('created_at')->get();
        $analyses = MediaAnalysis::query()->where('conversation_id', $conversation->id)->orderBy('created_at')->orderBy('page')->get();
        $byMessage = $attachments->groupBy('message_id');

        return [
            'id' => $conversation->id,
            ...$this->summary($conversation, $state, $this->contacts([$conversation->id])[$conversation->id] ?? null),
            'dados_guardados' => collect($state->dados ?? [])->map(fn (array $e, string $field) => [
                'valor' => SensitiveData::field($field, $e['valor'] ?? null), 'fonte' => $e['fonte'] ?? null,
            ])->all(),
            'mensagens' => $messages->map(fn (Message $m) => [
                'quando' => $m->created_at->format('d/m H:i'),
                'de' => $m->direction === Message::DIRECTION_IN ? 'cliente' : 'agente',
                'texto' => Str::limit(SensitiveData::text((string) $m->content), self::TEXT),
                ...($byMessage->has($m->id) ? ['arquivos' => $byMessage[$m->id]->pluck('id')->all()] : []),
            ])->values()->all(),
            'arquivos' => $attachments->map(fn (MessageAttachment $a) => [
                'id' => $a->id,
                'tipo' => $a->kind,
                'nome' => SensitiveData::text((string) $a->filename),
                'situacao' => $a->status,
                'problema' => $a->problem,
                // Uma página pode ter sido lida de novo: vale a última leitura dela.
                'paginas' => $analyses->where('attachment_id', $a->id)->keyBy('page')->sortKeys()->map(fn (MediaAnalysis $p) => [
                    'pagina' => $p->page,
                    'classificacao' => $p->classification,
                    'situacao' => $p->status,
                    'campos_extraidos' => collect($p->fields ?? [])->map(fn (mixed $f, string $name) => [
                        'valor' => SensitiveData::field($name, is_array($f) ? ($f['valor'] ?? null) : $f),
                        'confianca' => is_array($f) ? ($f['confianca'] ?? null) : null,
                    ])->all(),
                    'impedimentos' => array_values((array) ($p->signals['impedimentos'] ?? [])),
                    'problemas' => SensitiveData::deep($p->problems),
                ])->values()->all(),
            ])->all(),
        ];
    }

    /** @return array<string, mixed> */
    private function summary(Conversation $c, ?ConversationStateRecord $state, ?string $contact): array
    {
        $name = null;
        foreach (['nome_cliente', 'nome', 'nome_completo', 'titular', 'titular_nome', 'razao_social'] as $key) {
            $value = $state->dados[$key]['valor'] ?? null;
            if (is_string($value) && trim($value) !== '') {
                $name = trim($value);

                break;
            }
        }
        $phone = preg_match('/(\d{8,15})$/', $c->conversation_key, $m) === 1 ? $m[1] : null;

        return [
            'nome' => $name !== null ? SensitiveData::text($name) : null,
            'nome_no_chat' => $contact !== null ? SensitiveData::text($contact) : null,
            'telefone_final' => $phone !== null ? substr($phone, -4) : null,
            'status' => $c->status->value,
            'etapa' => $state?->etapa,
            'simulador' => str_starts_with($c->conversation_key, 'simulador:'),
            'ultima_mensagem_do_cliente' => $c->last_inbound_at?->format('d/m/Y H:i'),
        ];
    }

    /**
     * @param  list<string>  $ids
     * @return array<string, string> nome do contato no chat, por conversa
     */
    private function contacts(array $ids): array
    {
        $out = [];
        foreach (Message::query()->whereIn('conversation_id', $ids)->where('direction', Message::DIRECTION_IN)->whereNotNull('caller_context')->orderBy('seq')->get(['conversation_id', 'caller_context']) as $m) {
            $name = $m->caller_context['nome_contato'] ?? null;
            if (is_string($name)) {
                $out[$m->conversation_id] ??= $name;
            }
        }

        return $out;
    }

    /**
     * @param  Collection<int, MediaAnalysis>  $analyses
     * @return array<string, list<string>>
     */
    private function refusals(Collection $analyses): array
    {
        return $analyses->groupBy('conversation_id')->map(fn (Collection $pages) => array_values(array_unique($pages
            ->flatMap(fn (MediaAnalysis $p) => (array) ($p->signals['impedimentos'] ?? []))
            ->map(fn (mixed $m) => $m === DocumentImpediments::BAIXA_RENDA ? 'Tarifa Social (baixa renda)' : 'energia injetada')->all())))->all();
    }
}
