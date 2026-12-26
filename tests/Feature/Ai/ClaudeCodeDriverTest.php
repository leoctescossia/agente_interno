<?php

use App\Domain\Ai\Chat\ChatEvent;
use App\Domain\Ai\Chat\ChatMessage;
use App\Domain\Ai\Chat\ChatRequest;
use App\Domain\Ai\Chat\ChatResult;
use App\Domain\Ai\Chat\ChatTool;
use App\Domain\Ai\Chat\ToolCall;
use App\Domain\Ai\Providers\Capabilities;
use App\Domain\Ai\Providers\Drivers\ClaudeCodeDriver;
use App\Domain\Ai\Providers\Models\ProviderConnection;
use App\Domain\Ai\Providers\ProviderType;
use App\Domain\Llm\LlmException;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Process;

function ccEnvelope(array $over = []): string
{
    return json_encode(array_merge([
        'type' => 'result', 'subtype' => 'success', 'is_error' => false, 'result' => '', 'session_id' => 'sess-1',
        'usage' => ['input_tokens' => 10, 'cache_read_input_tokens' => 5, 'cache_creation_input_tokens' => 100, 'output_tokens' => 20],
        'modelUsage' => ['claude-sonnet-5-5' => []], 'total_cost_usd' => 0.01,
    ], $over));
}

function ccConnection(): ProviderConnection
{
    return new ProviderConnection(['name' => 'cc', 'type' => ProviderType::ClaudeCode]);
}

function ccRequest(): ChatRequest
{
    return new ChatRequest(
        system: 'Você é um agente.',
        messages: [
            ChatMessage::user('Qual o saldo?'),
            ChatMessage::assistant('', [new ToolCall('call_0', 'saldo', ['conta' => '1'])]),
            ChatMessage::toolResult('call_0', '{"saldo": 10}'),
        ],
        tools: [new ChatTool('saldo', 'Consulta o saldo', ['type' => 'object', 'properties' => ['conta' => ['type' => 'string']]])],
        outputSchema: ['type' => 'object', 'properties' => ['x' => ['type' => 'string']], 'required' => ['x']],
    );
}

beforeEach(fn () => config(['ane.claude_code.enabled' => true, 'ane.claude_code.command' => 'claude']));

it('roda o claude -p isolado, sem chave de API, e devolve a resposta final do protocolo', function () {
    putenv('ANTHROPIC_API_KEY=sk-nao-usar');
    Process::fake(['*' => Process::result(ccEnvelope(['structured_output' => ['passo' => 'responder', 'resposta' => ['x' => 'ok']]]))]);
    $events = [];

    $result = (new ClaudeCodeDriver)->chat(ccConnection(), 'sonnet', ccRequest(), new Capabilities, function (ChatEvent $e) use (&$events) {
        $events[] = $e;
    });
    putenv('ANTHROPIC_API_KEY');

    expect($result->text)->toBe('{"x":"ok"}')
        ->and($result->json())->toBe(['x' => 'ok'])
        ->and($result->toolCalls)->toBe([])
        ->and($result->stopReason)->toBe(ChatResult::STOP_END)
        ->and($result->model)->toBe('claude-sonnet-5-5')
        ->and($result->costMicros)->toBe(0)
        ->and($result->usage->input)->toBe(115)
        ->and($result->usage->cacheWrite)->toBe(100)
        ->and($events)->toHaveCount(1);

    Process::assertRan(function (PendingProcess $p) {
        $cmd = $p->command;
        $schema = json_decode($cmd[array_search('--json-schema', $cmd) + 1], true);

        return $cmd[0] === 'claude' && in_array('-p', $cmd) && in_array('--tools=', $cmd) && in_array('--strict-mcp-config', $cmd)
            && $cmd[array_search('--setting-sources', $cmd) + 1] === ''
            && $cmd[array_search('--model', $cmd) + 1] === 'sonnet'
            && $schema['properties']['ferramenta']['enum'] === ['saldo']
            && $schema['properties']['resposta']['required'] === ['x']
            && $p->environment['ANTHROPIC_API_KEY'] === false
            && $p->environment['ANTHROPIC_AUTH_TOKEN'] === false
            && str_contains($p->path, 'ane-claude-code')
            && str_contains($p->input, '[usuário]')
            && str_contains($p->input, 'você chamou a ferramenta saldo (call_0)')
            && str_contains($p->input, '{"saldo": 10}');
    });
});

it('vira chamada de ferramenta quando o modelo pede uma', function () {
    Process::fake(['*' => Process::result(ccEnvelope(['structured_output' => ['passo' => 'ferramenta', 'ferramenta' => 'saldo', 'argumentos' => ['conta' => '2']]]))]);

    $result = (new ClaudeCodeDriver)->chat(ccConnection(), 'sonnet', ccRequest(), new Capabilities);

    expect($result->stopReason)->toBe(ChatResult::STOP_TOOL_USE)
        ->and($result->toolCalls)->toHaveCount(1)
        ->and($result->toolCalls[0]->name)->toBe('saldo')
        ->and($result->toolCalls[0]->arguments)->toBe(['conta' => '2'])
        ->and($result->text)->toBe('');
});

it('recupera a resposta final quando o modelo não a põe em "resposta"', function (array $over) {
    Process::fake(['*' => Process::result(ccEnvelope($over))]);

    $result = (new ClaudeCodeDriver)->chat(ccConnection(), 'sonnet', ccRequest(), new Capabilities);

    expect($result->json())->toBe(['x' => 'ok']);
})->with([
    'campos fora de resposta' => [['structured_output' => ['passo' => 'responder', 'x' => 'ok']]],
    'objeto como texto cercado' => [['structured_output' => ['passo' => 'responder', 'resposta' => "Segue:\n```json\n{\"x\":\"ok\"}\n```"]]],
    'objeto só no texto do CLI' => [['structured_output' => ['passo' => 'responder'], 'result' => '{"x":"ok"}']],
]);

it('não confunde o campo "acao" da saída do agente com o protocolo', function () {
    Process::fake(['*' => Process::result(ccEnvelope(['structured_output' => ['passo' => 'responder'], 'result' => '{"acao":"concluir","x":"ok"}']))]);

    $result = (new ClaudeCodeDriver)->chat(ccConnection(), 'sonnet', ccRequest(), new Capabilities);

    expect($result->json())->toBe(['acao' => 'concluir', 'x' => 'ok']);
});

it('sem ferramentas usa o schema do agente direto', function () {
    Process::fake(['*' => Process::result(ccEnvelope(['structured_output' => ['x' => 'y']]))]);
    $request = new ChatRequest(system: 's', messages: [ChatMessage::user('oi')], outputSchema: ['type' => 'object', 'properties' => ['x' => ['type' => 'string']]]);

    $result = (new ClaudeCodeDriver)->chat(ccConnection(), 'haiku', $request, new Capabilities);

    expect($result->json())->toBe(['x' => 'y']);
    Process::assertRan(fn (PendingProcess $p) => json_decode($p->command[array_search('--json-schema', $p->command) + 1], true) === ['type' => 'object', 'properties' => ['x' => ['type' => 'string']]]);
});

it('erros do CLI viram LlmException com dica de login ou de limite', function (string $output, int $exit, string $hint) {
    Process::fake(['*' => Process::result($output, '', $exit)]);

    expect(fn () => (new ClaudeCodeDriver)->chat(ccConnection(), 'sonnet', ccRequest(), new Capabilities))
        ->toThrow(LlmException::class, $hint);
})->with([
    'sem login' => ['Not logged in · Please run /login', 1, 'faça login'],
    'limite' => [ccEnvelope(['is_error' => true, 'subtype' => 'success', 'result' => 'Claude usage limit reached']), 1, 'limite de uso do plano'],
]);

it('fica desligado sem ANE_CLAUDE_CODE_ENABLED e nunca roda em produção', function () {
    Process::fake();
    config(['ane.claude_code.enabled' => false]);
    expect(fn () => (new ClaudeCodeDriver)->chat(ccConnection(), 'sonnet', ccRequest(), new Capabilities))->toThrow(LlmException::class, 'ANE_CLAUDE_CODE_ENABLED');

    config(['ane.claude_code.enabled' => true]);
    app()->detectEnvironment(fn () => 'production');
    expect(fn () => (new ClaudeCodeDriver)->models(ccConnection()))->toThrow(LlmException::class, 'produção')
        ->and(ProviderType::ClaudeCode->isAvailable())->toBeFalse();
    app()->detectEnvironment(fn () => 'testing');

    Process::assertNothingRan();
});

it('passa o token da conexão ao CLI', function () {
    Process::fake(['*' => Process::result('2.1.355 (Claude Code)')]);
    $connection = ccConnection();
    $connection->api_key = 'tok-teste';

    (new ClaudeCodeDriver)->models($connection);

    Process::assertRan(fn (PendingProcess $p) => ($p->environment['CLAUDE_CODE_OAUTH_TOKEN'] ?? null) === 'tok-teste');
});

it('lista os modelos do plano quando o CLI existe', function () {
    Process::fake(['*' => Process::result('2.1.351 (Claude Code)')]);

    $models = (new ClaudeCodeDriver)->models(ccConnection());

    expect(array_map(fn ($m) => $m->id, $models))->toBe(['sonnet', 'opus', 'haiku'])
        ->and($models[0]->capabilities['structured_output'])->toBeTrue();
});

it('usa o tempo máximo do pedido (assistente) ou o padrão, e o estouro vira mensagem clara', function () {
    Process::fake(['*' => Process::result(ccEnvelope(['structured_output' => ['x' => 'y']]))]);
    $plain = new ChatRequest(system: 's', messages: [ChatMessage::user('oi')], outputSchema: ['type' => 'object']);
    (new ClaudeCodeDriver)->chat(ccConnection(), 'sonnet', $plain, new Capabilities);
    (new ClaudeCodeDriver)->chat(ccConnection(), 'sonnet', $plain->with(['timeoutS' => 300]), new Capabilities);
    Process::assertRanTimes(fn (PendingProcess $p) => $p->timeout === (int) config('ane.claude_code.timeout_s'), 1);
    Process::assertRanTimes(fn (PendingProcess $p) => $p->timeout === 300, 1);
    expect($plain->withMessages([])->timeoutS)->toBeNull()->and($plain->with(['timeoutS' => 300])->withMessages([])->timeoutS)->toBe(300);
});

it('manda as imagens em blocos (stream-json) e lê o resultado da última linha', function () {
    Process::fake(['*' => Process::result('{"type":"system","subtype":"init"}'."\n".ccEnvelope(['result' => 'vi a imagem']))]);
    $request = new ChatRequest(system: 's', messages: [ChatMessage::user('Leia.', [['data_uri' => 'data:image/jpeg;base64,AAAA']])]);

    $result = (new ClaudeCodeDriver)->chat(ccConnection(), 'haiku', $request, new Capabilities(vision: true));

    expect($result->text)->toBe('vi a imagem');
    Process::assertRan(function (PendingProcess $p) {
        $content = json_decode(trim($p->input), true)['message']['content'];

        return in_array('stream-json', $p->command) && in_array('--verbose', $p->command)
            && str_contains($content[0]['text'], '[imagem anexada: Imagem 1]')
            && $content[2]['source'] === ['type' => 'base64', 'media_type' => 'image/jpeg', 'data' => 'AAAA'];
    });
});

it('parada pedida no painel encerra o processo do CLI no meio da chamada', function () {
    $script = tempnam(sys_get_temp_dir(), 'cc-falso-');
    file_put_contents($script, "#!/bin/sh\necho $$ > $script.pid\nexec sleep 30\n");
    chmod($script, 0700);
    config(['ane.claude_code.command' => $script]);
    $request = ccRequest()->with(['shouldStop' => fn () => is_file("$script.pid") && trim((string) file_get_contents("$script.pid")) !== '']);
    $started = microtime(true);
    try {
        expect(fn () => (new ClaudeCodeDriver)->chat(ccConnection(), 'sonnet', $request, new Capabilities))->toThrow(LlmException::class, 'Parada pedida no painel.');
        expect(microtime(true) - $started)->toBeLessThan(8)
            ->and(posix_kill((int) file_get_contents("$script.pid"), 0))->toBeFalse();
    } finally {
        @unlink($script);
        @unlink("$script.pid");
    }
});
