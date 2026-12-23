<?php

use App\Domain\Ai\Assistant\AssistantTools;
use App\Domain\Ai\Assistant\Models\AssistantThread;
use App\Domain\Ai\Assistant\SensitiveData;
use App\Domain\Conversation\Models\Conversation;
use App\Domain\Conversation\Models\Message;
use App\Domain\Conversation\Models\MessageAttachment;
use App\Domain\Media\Models\MediaAnalysis;
use App\Domain\Memory\Models\ConversationStateRecord;
use App\Domain\Panel\Models\AuditLog;
use App\Domain\Panel\Role;
use App\Domain\Tenancy\TenantContext;
use Tests\Support\Panel;

it('mascara documentos e telefones e deixa nome, valores e datas', function () {
    $masked = SensitiveData::text('CPF 346.240.728-71, rg 12.345.678-9, CNH 04512345678, zap (11) 98765-4321, ana@x.com');

    expect($masked)->toBe('CPF •••71, rg •••89, CNH •••78, zap •••21, •••')
        ->and(SensitiveData::text('Ana, total 236,46, venc. 15/01/2027, CEP 08715-400'))->toBe('Ana, total 236,46, venc. 15/01/2027, CEP 08715-400')
        ->and(SensitiveData::field('titular_documento', '12345678'))->toBe('•••78');
});

it('busca e lê a conversa com a extração, sem vazar documento, e registra na auditoria', function () {
    ['tenant' => $tenant, 'client' => $client] = $this->makeClient();
    ['tenant' => $other, 'client' => $otherClient] = $this->makeClient(slug: 'outra');
    $make = function (object $api, string $phone, string $name) {
        $c = Conversation::create(['conversation_key' => "wh-x:8-$phone", 'api_client_id' => $api->id]);
        ConversationStateRecord::create(['conversation_id' => $c->id, 'etapa' => 'fatura', 'version' => 1, 'core' => [],
            'dados' => ['nome_cliente' => ['valor' => $name, 'fonte' => 'declarado'], 'cpf' => ['valor' => '34624072871', 'fonte' => 'extraido']]]);
        $m = Message::create(['conversation_id' => $c->id, 'seq' => 1, 'direction' => 'in', 'role' => 'cliente', 'content' => 'meu cpf é 346.240.728-71', 'received_at' => now()]);
        $a = MessageAttachment::create(['conversation_id' => $c->id, 'message_id' => $m->id, 'external_id' => 'a1', 'kind' => 'document', 'filename' => 'fatura.pdf', 'status' => 'analyzed']);
        MediaAnalysis::create(['conversation_id' => $c->id, 'attachment_id' => $a->id, 'page' => 1, 'pipeline_version' => '6', 'status' => 'analyzed', 'classification' => 'fatura_energia',
            'fields' => ['baixa_renda' => ['valor' => 'Tarifa Social', 'confianca' => 0.9]], 'signals' => ['impedimentos' => ['baixa_renda']]]);

        return $c;
    };
    $ana = $this->asTenant($tenant, fn () => $make($client, '5511999990001', 'Ana Souza'));
    $foreign = $this->asTenant($other, fn () => $make($otherClient, '5511999990002', 'Ana de Outra Empresa'));

    app(TenantContext::class)->set($tenant);
    $admin = Panel::user(Role::Admin, [], $tenant);
    $run = fn (string $tool, array $input) => app(AssistantTools::class)->run($tool, $input, new AssistantThread, $admin);

    $list = $run('buscar_conversas', ['busca' => 'ana', 'dias' => null, 'somente_recusados' => true]);
    expect($list['encontradas'])->toBe(1)
        ->and($list['conversas'][0])->toMatchArray(['id' => $ana->id, 'nome' => 'Ana Souza', 'telefone_final' => '0001', 'recusas' => ['Tarifa Social (baixa renda)']]);

    $view = $run('ver_conversa', ['conversa_id' => $ana->id]);
    expect($view['arquivos'][0]['paginas'][0]['campos_extraidos']['baixa_renda']['valor'])->toBe('Tarifa Social')
        ->and($view['dados_guardados']['cpf']['valor'])->toBe('•••71')
        ->and(json_encode($view))->not->toContain('34624072871')->not->toContain('346.240.728')->not->toContain('5511999990001')
        ->and($run('ver_conversa', ['conversa_id' => $foreign->id]))->toHaveKey('erro')
        ->and(AuditLog::query()->where('action', 'assistant_read')->count())->toBe(2);
});
