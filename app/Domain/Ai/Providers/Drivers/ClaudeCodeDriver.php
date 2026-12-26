<?php

namespace App\Domain\Ai\Providers\Drivers;

use App\Domain\Ai\Chat\ChatEvent;
use App\Domain\Ai\Chat\ChatMessage;
use App\Domain\Ai\Chat\ChatRequest;
use App\Domain\Ai\Chat\ChatResult;
use App\Domain\Ai\Chat\ChatTool;
use App\Domain\Ai\Chat\ChatUsage;
use App\Domain\Ai\Chat\ToolCall;
use App\Domain\Ai\Providers\Capabilities;
use App\Domain\Ai\Providers\Contracts\ChatDriver;
use App\Domain\Ai\Providers\ModelInfo;
use App\Domain\Ai\Providers\Models\ProviderConnection;
use App\Domain\Ai\Providers\ProviderType;
use App\Domain\Llm\LlmException;
use Closure;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Process\Exceptions\ProcessTimedOutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;

/**
 * Claude Code CLI (`claude -p`) com o login do plano do claude.ai do próprio usuário (D-118).
 *
 * Uso pessoal: só com ANE_CLAUDE_CODE_ENABLED (em produção, para teste, também ANE_CLAUDE_CODE_ALLOW_PRODUCTION).
 * Sem login interativo (servidor), usa o token de `claude setup-token` da conexão. O binário oficial
 * roda sem modificação, num diretório vazio, sem ferramentas embutidas, sem configurações de usuário ou
 * projeto (um apiKeyHelper cairia na API) e sem variáveis ANTHROPIC_* no ambiente: assim o consumo vai
 * para o limite do plano, nunca para créditos de API. Uma chamada por vez (trava no cache).
 *
 * O CLI não aceita ferramentas próprias, então elas vão pelo schema de saída: o modelo responde
 * {"passo":"ferramenta",...} para chamar uma ferramenta ou {"passo":"responder",...} com a resposta final. O nome
 * é "passo" porque "acao" já é um campo da saída dos agentes: iguais, o modelo misturava os dois níveis.
 */
final class ClaudeCodeDriver implements ChatDriver
{
    private const MODELS = [
        'sonnet' => 'Claude Sonnet (plano)',
        'opus' => 'Claude Opus (plano)',
        'haiku' => 'Claude Haiku (plano)',
    ];

    public function chat(ProviderConnection $connection, string $model, ChatRequest $request, Capabilities $caps, ?Closure $onEvent = null): ChatResult
    {
        $this->ensureAllowed($connection);
        $schema = $this->schema($request);
        $system = $this->system($request);
        $systemFile = tempnam(sys_get_temp_dir(), 'ane-cc-');
        if ($systemFile === false) {
            throw new LlmException('Claude Code: não foi possível criar o arquivo do prompt.', retryable: false);
        }
        file_put_contents($systemFile, $system);

        // Com imagens, a entrada vai em blocos (stream-json), que exige a saída no mesmo formato.
        $images = $caps->vision ? array_merge([], ...array_map(fn (ChatMessage $m) => $m->images, $request->messages)) : [];
        $args = [
            $this->command(), '-p',
            ...($images === [] ? ['--output-format', 'json'] : ['--input-format', 'stream-json', '--output-format', 'stream-json', '--verbose']),
            '--no-session-persistence',
            '--tools=',
            '--setting-sources', '',
            '--strict-mcp-config',
            '--system-prompt-file', $systemFile,
            '--model', $model,
        ];
        if ($schema !== null) {
            $args[] = '--json-schema';
            $args[] = (string) json_encode($schema, JSON_UNESCAPED_UNICODE);
        }

        $started = hrtime(true);
        try {
            $timeout = $request->timeoutS ?? (int) config('ane.claude_code.timeout_s');
            $envelope = Cache::lock('ane:claude-code', $timeout + 30)
                ->block((int) config('ane.claude_code.lock_wait_s'), fn () => $this->run($args, $this->input($request, $images, $caps), $timeout, $this->env($connection), $request->shouldStop));
        } catch (LockTimeoutException) {
            throw new LlmException('Claude Code: outra chamada ainda está em andamento (uma por vez, para poupar o limite do plano).', retryable: true);
        } finally {
            @unlink($systemFile);
        }
        $latencyMs = (int) ((hrtime(true) - $started) / 1_000_000);

        $result = $this->result($envelope, $request, $model, $latencyMs);
        if ($onEvent !== null && $result->text !== '') {
            $onEvent(new ChatEvent(ChatEvent::TEXT, $result->text));
        }
        foreach ($result->toolCalls as $call) {
            $onEvent?->__invoke(new ChatEvent(ChatEvent::TOOL_CALL, toolCall: $call));
        }

        return $result;
    }

    public function models(ProviderConnection $connection): array
    {
        $this->ensureAllowed($connection);
        $version = Process::path($this->workDir())->env($this->env($connection))->timeout(30)->run([$this->command(), '--version']);
        if (! $version->successful()) {
            throw new LlmException('Claude Code CLI não encontrado ('.$this->command().'). Instale, rode "claude" uma vez e faça login com a conta do plano.', retryable: false);
        }
        $caps = (new Capabilities(tools: true, vision: true, structuredOutput: true, reasoning: false, effort: false))->toArray();

        return array_map(fn (string $id, string $label) => new ModelInfo($id, $label, $caps), array_keys(self::MODELS), self::MODELS);
    }

    private function ensureAllowed(ProviderConnection $connection): void
    {
        if (! ProviderType::claudeCodeAllowed()) {
            throw new LlmException(app()->isProduction()
                ? 'Claude Code (plano pessoal) não pode ser usado em produção: use uma chave de API (só para teste: ANE_CLAUDE_CODE_ALLOW_PRODUCTION=true).'
                : 'Claude Code (plano pessoal) está desligado: defina ANE_CLAUDE_CODE_ENABLED=true no .env.', retryable: false);
        }
        if (blank($connection->api_key) && ProviderType::ClaudeCode->requiresPlanToken()) {
            throw new LlmException('Claude Code: informe na conexão o token do plano (gere com "claude setup-token").', retryable: false);
        }
    }

    private function command(): string
    {
        return (string) config('ane.claude_code.command');
    }

    /** Diretório vazio fora do projeto: o CLI não acha CLAUDE.md nem configurações de projeto. */
    private function workDir(): string
    {
        $dir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'ane-claude-code';
        if (! is_dir($dir)) {
            mkdir($dir, 0700, true);
        }

        return $dir;
    }

    /**
     * Ambiente do processo filho: sem chave de API (senão o `-p` a usaria) e sem as marcas de uma
     * sessão do Claude Code em volta (o painel pode ter sido iniciado de dentro de uma).
     *
     * @return array<string, string|false>
     */
    private function env(ProviderConnection $connection): array
    {
        $remove = ['ANTHROPIC_API_KEY', 'ANTHROPIC_AUTH_TOKEN', 'ANTHROPIC_BASE_URL', 'CLAUDECODE', 'CLAUDE_CODE_ENTRYPOINT', 'CLAUDE_CODE_SSE_PORT'];
        foreach (array_keys(getenv()) as $name) {
            if (str_starts_with($name, 'ANTHROPIC_')) {
                $remove[] = $name;
            }
        }

        $env = array_fill_keys(array_unique($remove), false);
        $token = $connection->api_key ?: config('ane.claude_code.oauth_token');
        if (filled($token)) {
            $env['CLAUDE_CODE_OAUTH_TOKEN'] = (string) $token;
        }

        return $env;
    }

    /**
     * @param  list<string>  $args
     * @param  array<string, string|false>  $env
     * @return array<string, mixed>
     */
    private function run(array $args, string $input, int $timeout, array $env, ?Closure $shouldStop): array
    {
        try {
            $running = Process::path($this->workDir())
                ->env($env)
                ->timeout($timeout)
                ->input($input)
                ->start($args);
            while ($shouldStop !== null && $running->running()) {
                if ($shouldStop()) {
                    $running->stop(3);
                    throw new LlmException('Parada pedida no painel.', retryable: false);
                }
                $running->ensureNotTimedOut();
                Sleep::for(500)->milliseconds();
            }
            $process = $running->wait();
        } catch (ProcessTimedOutException) {
            throw new LlmException("O Claude Code passou de {$timeout} s nesta chamada (contexto ou resposta grandes demais). Tente de novo ou peça em partes menores.", retryable: false);
        }

        $envelope = $this->envelope($process->output());
        if (! is_array($envelope)) {
            $message = trim($process->errorOutput() ?: $process->output());
            throw new LlmException('Claude Code terminou com código '.$process->exitCode().': '.Str::limit($message, 300).$this->hint($message), retryable: false);
        }
        if (($envelope['is_error'] ?? false) === true || ($envelope['subtype'] ?? '') !== 'success') {
            $message = (string) ($envelope['result'] ?? $envelope['subtype'] ?? 'erro desconhecido');
            throw new LlmException('Claude Code: '.Str::limit($message, 300).$this->hint($message), retryable: false, httpStatus: is_int($envelope['api_error_status'] ?? null) ? $envelope['api_error_status'] : null);
        }

        return $envelope;
    }

    /**
     * O resultado: o JSON inteiro (`json`) ou a linha de tipo "result" (`stream-json`).
     *
     * @return array<string, mixed>|null
     */
    private function envelope(string $output): ?array
    {
        $whole = json_decode(trim($output), true);
        if (is_array($whole)) {
            return $whole;
        }
        foreach (array_reverse(explode("\n", trim($output))) as $line) {
            $event = json_decode($line, true);
            if (is_array($event) && ($event['type'] ?? null) === 'result') {
                return $event;
            }
        }

        return null;
    }

    /**
     * Entrada do stdin: o texto da conversa ou, com imagens, uma mensagem stream-json com o texto e as imagens numeradas.
     *
     * @param  list<array{data_uri: string, detail?: 'low'|'high'}>  $images
     */
    private function input(ChatRequest $request, array $images, Capabilities $caps): string
    {
        $transcript = $this->transcript($request, $caps->vision);
        if ($images === []) {
            return $transcript;
        }
        $content = [['type' => 'text', 'text' => $transcript]];
        foreach ($images as $i => $image) {
            if (preg_match('#^data:(image/[a-z+.-]+);base64,(.+)$#s', $image['data_uri'], $match) !== 1) {
                throw new LlmException('Claude Code: imagem em formato não suportado.', retryable: false);
            }
            $content[] = ['type' => 'text', 'text' => 'Imagem '.($i + 1).':'];
            $content[] = ['type' => 'image', 'source' => ['type' => 'base64', 'media_type' => $match[1], 'data' => $match[2]]];
        }

        return json_encode(['type' => 'user', 'message' => ['role' => 'user', 'content' => $content]], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)."\n";
    }

    private function hint(string $message): string
    {
        return match (true) {
            (bool) preg_match('/log ?in|auth|credential|unauthori[sz]ed|401/i', $message) => ' (rode "claude" no terminal e faça login com a conta do plano; no servidor, gere um novo token com "claude setup-token" e salve na conexão)',
            (bool) preg_match('/limit|rate|429|usage/i', $message) => ' (limite de uso do plano atingido; tente mais tarde)',
            default => '',
        };
    }

    /** Prompt de sistema do agente, mais o protocolo de ferramentas quando há ferramentas. */
    private function system(ChatRequest $request): string
    {
        if ($request->tools === []) {
            return $request->system;
        }
        $lines = [
            $request->system,
            '',
            '## Ferramentas',
            'Para usar uma ferramenta, responda com "passo": "ferramenta", "ferramenta" com o nome e "argumentos" conforme o schema dela; o resultado volta na conversa e você continua.',
            'Quando tiver a resposta final, responda com "passo": "responder" e o conteúdo em "resposta".',
        ];
        if ($request->outputSchema !== null) {
            $lines[] = '"resposta" é obrigatória ao responder e é o próprio objeto JSON pedido acima: todos os campos dele ficam dentro de "resposta", nunca fora nem como texto.';
        }
        foreach ($request->tools as $tool) {
            $lines[] = "- `{$tool->name}`: {$tool->description} Argumentos (JSON Schema): ".json_encode($tool->parameters, JSON_UNESCAPED_UNICODE);
        }

        return implode("\n", $lines);
    }

    /**
     * Schema passado ao `--json-schema`. Com ferramentas, envolve a saída no protocolo acao/ferramenta/resposta.
     *
     * @return array<string, mixed>|null
     */
    private function schema(ChatRequest $request): ?array
    {
        if ($request->tools === []) {
            return $request->outputSchema;
        }

        return [
            'type' => 'object',
            'properties' => [
                'passo' => ['type' => 'string', 'enum' => ['ferramenta', 'responder']],
                'ferramenta' => ['type' => 'string', 'enum' => array_map(fn (ChatTool $t) => $t->name, $request->tools)],
                'argumentos' => ['type' => 'object'],
                'resposta' => $request->outputSchema ?? ['type' => 'string'],
            ],
            'required' => ['passo'],
        ];
    }

    /** A conversa como texto (o `-p` recebe um único prompt pelo stdin). */
    private function transcript(ChatRequest $request, bool $vision): string
    {
        $parts = [];
        $image = 0;
        foreach ($request->messages as $message) {
            $parts[] = match ($message->role) {
                'user' => "[usuário]\n".$message->text.$this->imageNote($message, $vision, $image),
                'assistant' => $this->assistantPart($message),
                'tool' => '[resultado da ferramenta'.($message->isError ? ', com erro' : '')." ({$message->toolCallId})]\n".$message->text,
            };
        }
        $parts[] = '[instrução]'."\n".'Continue a partir da última mensagem acima, seguindo as instruções do sistema.';

        return implode("\n\n", $parts);
    }

    /** Diz quais das imagens numeradas são desta mensagem. */
    private function imageNote(ChatMessage $message, bool $vision, int &$count): string
    {
        if ($message->images === []) {
            return '';
        }
        if (! $vision) {
            return "\n[imagem anexada omitida: este modelo não recebe imagens]";
        }
        $note = '';
        foreach ($message->images as $_) {
            $note .= "\n[imagem anexada: Imagem ".(++$count).']';
        }

        return $note;
    }

    private function assistantPart(ChatMessage $message): string
    {
        $text = "[você]\n".$message->text;
        foreach ($message->toolCalls as $call) {
            $text .= "\n[você chamou a ferramenta {$call->name} ({$call->id}) com ".json_encode($call->arguments, JSON_UNESCAPED_UNICODE).']';
        }

        return $text;
    }

    /**
     * Resposta final dentro do protocolo de ferramentas. O schema só exige "passo" (a chamada de ferramenta não tem
     * "resposta"), então o modelo às vezes põe os campos do formato fora dela ou manda o objeto no texto.
     *
     * @param  array<string, mixed>  $structured
     */
    private function answer(array $structured, ChatRequest $request, string $raw): string
    {
        $answer = $structured['resposta'] ?? null;
        if ($request->outputSchema === null) {
            return is_string($answer) ? $answer : ($answer === null ? $raw : (string) json_encode($answer, JSON_UNESCAPED_UNICODE));
        }
        if (is_array($answer)) {
            return (string) json_encode($answer, JSON_UNESCAPED_UNICODE);
        }
        $outside = array_intersect_key($structured, (array) ($request->outputSchema['properties'] ?? []));
        if ($outside !== []) {
            return (string) json_encode($outside, JSON_UNESCAPED_UNICODE);
        }
        // Texto com o objeto dentro (cercado por ``` ou por uma frase): fica só o objeto.
        foreach ([$answer, $raw] as $text) {
            if (is_string($text) && preg_match('/\{.*\}/s', $text, $match) === 1) {
                $object = json_decode($match[0], true);
                if (is_array($object) && ! isset($object['passo'])) {
                    return $match[0];
                }
            }
        }

        return is_string($answer) ? $answer : $raw;
    }

    /** @param array<string, mixed> $envelope */
    private function result(array $envelope, ChatRequest $request, string $model, int $latencyMs): ChatResult
    {
        $usage = is_array($envelope['usage'] ?? null) ? $envelope['usage'] : [];
        $cacheRead = (int) ($usage['cache_read_input_tokens'] ?? 0);
        $cacheWrite = (int) ($usage['cache_creation_input_tokens'] ?? 0);
        $chatUsage = new ChatUsage(
            input: (int) ($usage['input_tokens'] ?? 0) + $cacheRead + $cacheWrite, // a Anthropic conta o cache à parte
            cachedRead: $cacheRead,
            cacheWrite: $cacheWrite,
            output: (int) ($usage['output_tokens'] ?? 0),
        );
        $modelUsage = is_array($envelope['modelUsage'] ?? null) ? array_key_first($envelope['modelUsage']) : null;
        $resolvedModel = is_string($modelUsage) ? $modelUsage : $model;
        $structured = $envelope['structured_output'] ?? null;
        $text = (string) ($envelope['result'] ?? '');
        $toolCalls = [];

        if ($request->tools !== []) {
            if (! is_array($structured)) {
                throw new LlmException('Claude Code não devolveu a saída estruturada esperada.', retryable: true, invalidOutput: true);
            }
            if (($structured['passo'] ?? null) === 'ferramenta') {
                $toolCalls[] = new ToolCall('cc_'.Str::lower(Str::random(12)), (string) ($structured['ferramenta'] ?? ''),
                    is_array($structured['argumentos'] ?? null) ? $structured['argumentos'] : []);
                $text = '';
            } else {
                $text = $this->answer($structured, $request, $text);
            }
        } elseif ($request->outputSchema !== null && is_array($structured)) {
            $text = (string) json_encode($structured, JSON_UNESCAPED_UNICODE);
        }

        // Plano do claude.ai: não há cobrança por token (custo 0); os tokens ficam registrados.
        return new ChatResult($text, '', $toolCalls, $chatUsage, $toolCalls !== [] ? ChatResult::STOP_TOOL_USE : ChatResult::STOP_END,
            $resolvedModel, is_string($envelope['session_id'] ?? null) ? $envelope['session_id'] : null, null, 0, $latencyMs);
    }
}
