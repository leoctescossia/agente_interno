<?php

namespace App\Providers;

use App\Domain\Ai\Providers\DriverRegistry;
use App\Domain\Ai\Team\SatisfactionTurnHandler;
use App\Domain\Conversation\Turn\TurnHandler;
use App\Domain\Knowledge\Tools\KnowledgeSearchTool;
use App\Domain\Knowledge\Tools\ToolRegistry;
use App\Domain\Llm\Contracts\LlmProvider;
use App\Domain\Llm\Providers\OpenAiProvider;
use App\Domain\Media\Fetch\DnsHostResolver;
use App\Domain\Media\Fetch\HostResolver;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;
use InvalidArgumentException;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Descartado ao fim de cada request e de cada job: o tenant nunca vaza para a próxima execução.
        $this->app->scoped(TenantContext::class);

        // Turno: pesquisa de satisfação (D-146) em volta do grafo de agentes do fluxo ativo (docs/AGENTES.md).
        $this->app->bind(TurnHandler::class, SatisfactionTurnHandler::class);

        $this->app->bind(LlmProvider::class, fn () => match (config('ane.llm.provider')) {
            'openai' => new OpenAiProvider,
            default => throw new InvalidArgumentException('Provedor de LLM desconhecido: '.config('ane.llm.provider')),
        });

        $this->app->bind(HostResolver::class, DnsHostResolver::class);

        // Ferramentas (§10). "scoped": dependem do TenantContext, que é recriado a cada request/job.
        $this->app->scoped(ToolRegistry::class, fn ($app) => new ToolRegistry([
            $app->make(KnowledgeSearchTool::class),
        ]));

        // Plataforma de agentes: tipo de provedor → driver (sem estado; os testes trocam por falsos).
        $this->app->singleton(DriverRegistry::class);
    }

    public function boot(): void
    {
        Model::shouldBeStrict(! $this->app->isProduction());
        self::forceHttpsFromAppUrl();
    }

    /**
     * Com APP_URL em https, toda URL gerada pelo app (redirecionamentos, links assinados) sai em https, mesmo que o
     * proxy não tenha sido declarado em ANE_TRUSTED_PROXIES. Sem isso, atrás do Traefik/Cloudflare o app achava
     * que a requisição era http e os redirecionamentos saíam em http, bloqueados pelo navegador (conteúdo misto).
     */
    public static function forceHttpsFromAppUrl(): void
    {
        if (str_starts_with((string) config('app.url'), 'https://')) {
            URL::forceScheme('https');
        }
    }
}
