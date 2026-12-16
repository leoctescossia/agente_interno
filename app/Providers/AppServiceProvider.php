<?php

namespace App\Providers;

use App\Domain\Ai\Providers\DriverRegistry;
use App\Domain\Conversation\Turn\TurnHandler;
use App\Domain\Flow\Calculators\CalculatorRegistry;
use App\Domain\Flow\FlowTurnHandler;
use App\Domain\Flow\Interpretation\Interpreter;
use App\Domain\Flow\Interpretation\LlmInterpreter;
use App\Domain\Knowledge\Tools\KnowledgeSearchTool;
use App\Domain\Knowledge\Tools\ToolRegistry;
use App\Domain\Llm\Contracts\LlmProvider;
use App\Domain\Llm\Providers\OpenAiProvider;
use App\Domain\Media\Fetch\DnsHostResolver;
use App\Domain\Media\Fetch\HostResolver;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\ServiceProvider;
use InvalidArgumentException;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Descartado ao fim de cada request e de cada job: o tenant nunca vaza para a próxima execução.
        $this->app->scoped(TenantContext::class);

        // Pipeline do turno: motor de fluxo + interpretador (LLM) + Responder + validador de saída.
        $this->app->bind(TurnHandler::class, FlowTurnHandler::class);
        $this->app->bind(Interpreter::class, LlmInterpreter::class);

        $this->app->bind(LlmProvider::class, fn () => match (config('ane.llm.provider')) {
            'openai' => new OpenAiProvider,
            default => throw new InvalidArgumentException('Provedor de LLM desconhecido: '.config('ane.llm.provider')),
        });

        $this->app->bind(HostResolver::class, DnsHostResolver::class);

        // Ferramentas (§10). "scoped": dependem do TenantContext, que é recriado a cada request/job.
        $this->app->scoped(ToolRegistry::class, fn ($app) => new ToolRegistry([
            $app->make(KnowledgeSearchTool::class),
        ]));

        // Calculadoras chegam com o fluxo comercial (§18): registre-as aqui.
        // Plataforma de agentes: tipo de provedor → driver (sem estado; os testes trocam por falsos).
        $this->app->singleton(DriverRegistry::class);
        $this->app->singleton(CalculatorRegistry::class, fn () => new CalculatorRegistry([]));
    }

    public function boot(): void
    {
        Model::shouldBeStrict(! $this->app->isProduction());
    }
}
