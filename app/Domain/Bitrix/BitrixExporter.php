<?php

namespace App\Domain\Bitrix;

use App\Domain\Ai\Runtime\ConditionEvaluator;
use App\Domain\Bitrix\Models\BitrixExport;
use App\Domain\Bitrix\Models\BitrixSettings;
use App\Domain\Conversation\Models\Conversation;
use App\Domain\Memory\StateRepository;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Envia uma adesão ao Bitrix24: contato → deal → arquivos → vínculo → aviso. Cada passo feito fica gravado
 * no BitrixExport, e a nova tentativa continua dali. O aviso é o último para o link já abrir o card completo;
 * se um passo posterior ao deal falhar de vez, o aviso sai assim mesmo e diz o que ficou faltando.
 */
final class BitrixExporter
{
    /** Marca do sistema no contato e no deal: acha o que foi criado quando a resposta do Bitrix se perdeu. */
    private const ORIGIN = 'ANE';

    /** @var list<string> passos que falharam de vez depois de o deal existir */
    private array $failures = [];

    public function __construct(
        private readonly DealMapper $mapper,
        private readonly DealFiles $files,
        private readonly StateRepository $states,
        private readonly BitrixExports $exports,
    ) {}

    public function run(BitrixExport $export): void
    {
        if ($export->status !== BitrixExport::PENDING) {
            return;
        }
        $settings = BitrixSettings::query()->first();
        if ($settings === null || ! $settings->ready()) {
            $error = 'Integração desligada em Configurações ou sem webhook no .env.';
            $export->update(['status' => BitrixExport::FAILED, 'error' => $error, 'next_attempt_at' => null]);
            $export->record('envio', false, $error);

            return;
        }
        $export->update(['attempts' => $export->attempts + 1, 'next_attempt_at' => now()]);
        $this->failures = [];

        try {
            $this->send($export, $settings);
            $export->update(['status' => $this->failures === [] ? BitrixExport::DONE : BitrixExport::FAILED, 'next_attempt_at' => null,
                'error' => $this->failures === [] ? null : mb_substr(implode(' | ', $this->failures), 0, 500)]);
        } catch (Throwable $e) {
            $this->failed($export, $e);
        }
    }

    /** @throws BitrixException */
    private function send(BitrixExport $export, BitrixSettings $settings): void
    {
        $client = BitrixClient::make();
        $conversation = Conversation::query()->findOrFail($export->conversation_id);
        $last = $this->isLastAttempt($export);

        $data = array_map(fn (array $envelope) => $envelope['valor'] ?? null, $this->states->load($conversation)->dados);
        $mapped = $this->mapper->map($data, $conversation->wa_contact, (array) $client->call('crm.deal.fields'), $settings);
        $pending = $mapped['pending'];
        if ($export->deal_id === null) {
            $export->update(['summary' => $mapped['summary']]);
        }

        if ($export->contact_id === null) {
            [$id, $reused] = $this->contact($client, $export, $mapped);
            $export->update(['contact_id' => $id, 'contact_reused' => $reused]);
            $export->record('contato', true, $reused ? "Contato $id já existia e foi reaproveitado" : "Contato $id criado");
        }
        if ($export->deal_id === null) {
            $id = $this->alreadyCreated($client, $export, 'crm.deal.list')
                ?? self::id($client->call('crm.deal.add', ['fields' => [...$mapped['deal'], ...$this->origin($export)]]), 'crm.deal.add');
            $export->update(['deal_id' => $id]);
            $export->record('deal', true, "Deal $id criado");
        }

        // Daqui em diante o deal existe: uma falha definitiva vira pendência, e a equipe é avisada.
        $files = $export->files_sent_at === null ? $this->files->build($conversation->id, $mapped['name']) : ['fields' => [], 'pending' => []];
        $pending = [...$pending, ...$files['pending']];
        if ($export->files_sent_at === null && $files['fields'] !== []) {
            if ($this->step($export, 'arquivos', $last, 'Arquivos', $pending, fn () => $client->call('crm.item.update', ['entityTypeId' => 2, 'id' => $export->deal_id, 'fields' => $files['fields']], 60))) {
                $export->update(['files_sent_at' => now(), 'pending' => $files['pending']]);
                $export->record('arquivos', true, 'Enviados: '.implode(', ', array_map(fn (array $f) => $f[0], array_merge(...array_values($files['fields'])))));
            }
        }
        if ($export->linked_at === null) {
            // `false` quer dizer que o contato já estava ligado ao deal.
            if ($this->step($export, 'vinculo', $last, 'Vínculo do contato', $pending, fn () => $client->call('crm.deal.contact.add', ['id' => $export->deal_id, 'fields' => ['CONTACT_ID' => $export->contact_id, 'SORT' => 10, 'IS_PRIMARY' => 'Y']]))) {
                $export->update(['linked_at' => now()]);
                $export->record('vinculo', true, "Contato {$export->contact_id} ligado ao deal {$export->deal_id}");
            }
        }
        $export->update(['pending' => array_values(array_unique([...$export->files_sent_at !== null ? self::filePending($export->pending) : [], ...$pending]))]);

        $this->notify($client, $export, $settings, $last);
    }

    /**
     * Reaproveita o contato com o mesmo telefone ou e-mail, desde que o nome seja da mesma pessoa: numa família,
     * o telefone de quem conversa pode já estar no cadastro de outro parente.
     *
     * @param  array{name: string, phone: string|null, email: string|null, contact: array<string, mixed>, deal: array<string, mixed>, summary: array<string, string>, pending: list<string>}  $mapped
     * @return array{0: int, 1: bool}
     *
     * @throws BitrixException
     */
    private function contact(BitrixClient $client, BitrixExport $export, array $mapped): array
    {
        $created = $this->alreadyCreated($client, $export, 'crm.contact.list');
        if ($created !== null) {
            return [$created, false];
        }
        $ids = [];
        foreach (['PHONE' => $mapped['phone'], 'EMAIL' => $mapped['email']] as $type => $value) {
            if ($value !== null) {
                $found = (array) $client->call('crm.duplicate.findbycomm', ['entity_type' => 'CONTACT', 'type' => $type, 'values' => [$value]]);
                $ids = [...$ids, ...(array) ($found['CONTACT'] ?? [])];
            }
        }
        if ($ids !== []) {
            $contacts = (array) $client->call('crm.contact.list', ['filter' => ['@ID' => array_values(array_unique($ids))], 'select' => ['ID', 'NAME', 'SECOND_NAME', 'LAST_NAME'], 'order' => ['ID' => 'ASC']]);
            foreach ($contacts as $contact) {
                $name = implode(' ', array_filter([$contact['NAME'] ?? null, $contact['SECOND_NAME'] ?? null, $contact['LAST_NAME'] ?? null]));
                if (ConditionEvaluator::similarNames($name, $mapped['name'])) {
                    return [(int) $contact['ID'], true];
                }
            }
        }

        return [self::id($client->call('crm.contact.add', ['fields' => [...$mapped['contact'], ...$this->origin($export)]]), 'crm.contact.add'), false];
    }

    /** O que uma tentativa anterior criou antes de a resposta do Bitrix se perder: criar de novo duplicaria. */
    private function alreadyCreated(BitrixClient $client, BitrixExport $export, string $method): ?int
    {
        $rows = (array) $client->call($method, ['filter' => $this->origin($export), 'select' => ['ID'], 'order' => ['ID' => 'ASC']]);

        return isset($rows[0]['ID']) ? (int) $rows[0]['ID'] : null;
    }

    /** @return array{ORIGINATOR_ID: string, ORIGIN_ID: string} */
    private function origin(BitrixExport $export): array
    {
        return ['ORIGINATOR_ID' => self::ORIGIN, 'ORIGIN_ID' => $export->id];
    }

    /**
     * Passo posterior ao deal. Falha passageira ainda com tentativas: para e tenta de novo depois.
     *
     * @param  list<string>  $pending
     * @param  callable(): mixed  $work
     */
    private function step(BitrixExport $export, string $step, bool $last, string $label, array &$pending, callable $work): bool
    {
        try {
            $work();

            return true;
        } catch (BitrixException $e) {
            if ($e->retryable && ! $last) {
                throw $e;
            }
            Log::warning('bitrix.passo_falhou', ['passo' => $label, 'erro' => $e->getMessage()]);
            $this->failures[] = $e->getMessage();
            $export->record($step, false, $e->getMessage());
            $pending[] = "$label (não enviado)";

            return false;
        }
    }

    private function notify(BitrixClient $client, BitrixExport $export, BitrixSettings $settings, bool $last): void
    {
        $message = '🚨 ATENÇÃO – NOVO DEAL DA ALLP FIT GERADO! Link: '.$settings->dealUrl((int) $export->deal_id);
        if ($export->pending !== []) {
            $message .= "\nPreencha no card: ".implode('; ', $export->pending).'.';
        }
        foreach (array_diff($settings->notify_user_ids, $export->notified) as $userId) {
            $ignored = [];
            $sent = $this->step($export, 'aviso', $last, "Aviso ao usuário $userId", $ignored, function () use ($client, $userId, $message): void {
                if ($client->call('im.notify.system.add', ['USER_ID' => $userId, 'MESSAGE' => $message]) === false) {
                    throw new BitrixException("im.notify.system.add: o usuário $userId não existe ou está inativo no Bitrix24.", false);
                }
            });
            if ($sent) {
                $export->update(['notified' => [...$export->notified, $userId]]);
                $export->record('aviso', true, "Usuário $userId avisado");
            }
        }
    }

    private function failed(BitrixExport $export, Throwable $e): void
    {
        $retry = ! $this->isLastAttempt($export) && (! $e instanceof BitrixException || $e->retryable);
        $delay = BitrixExports::BACKOFF[$export->attempts - 1] ?? 0;
        // Erros que não são do Bitrix podem trazer dados do cliente (ex.: SQL): guarda só o tipo.
        $error = $e instanceof BitrixException ? $e->getMessage() : 'Erro interno: '.class_basename($e);
        $export->update(['error' => $error, 'status' => $retry ? BitrixExport::PENDING : BitrixExport::FAILED, 'next_attempt_at' => $retry ? now()->addSeconds($delay) : null]);
        $export->record('envio', false, $error.($retry ? " — nova tentativa em $delay s" : ' — sem novas tentativas'));
        Log::warning('bitrix.envio_falhou', ['export_id' => $export->id, 'tentativa' => $export->attempts, 'erro' => $error, 'tenta_de_novo' => $retry]);
        if ($retry) {
            $this->exports->dispatch($export, $delay);
        }
    }

    private function isLastAttempt(BitrixExport $export): bool
    {
        return $export->attempts > count(BitrixExports::BACKOFF);
    }

    /**
     * Pendências de arquivo de uma tentativa anterior: com os arquivos já enviados, não são recalculadas.
     *
     * @param  list<string>  $pending
     * @return list<string>
     */
    private static function filePending(array $pending): array
    {
        return array_values(array_filter($pending, fn (string $p) => preg_match('/^(Arquivo d|Verso d)/', $p) === 1));
    }

    /** @throws BitrixException */
    private static function id(mixed $result, string $method): int
    {
        if (! is_numeric($result) || (int) $result <= 0) {
            throw new BitrixException("$method: o Bitrix24 não devolveu o ID.", false);
        }

        return (int) $result;
    }
}
