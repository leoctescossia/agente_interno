# Núcleo de IA da Ane

Backend multi-tenant que recebe mensagens e anexos por API, controla o fluxo da conversa e devolve as respostas por callback assinado.

- Especificação: [`ane-nucleo-ia-prompt-v2.md`](ane-nucleo-ia-prompt-v2.md)
- Arquitetura: [`docs/ARCHITECTURE.md`](docs/ARCHITECTURE.md) · Respostas e mídia: [`docs/RESPOSTAS_E_ANALISES.md`](docs/RESPOSTAS_E_ANALISES.md)
- **Em andamento:** plataforma de agentes de IA em grafo, com painel React: [`docs/AGENTES.md`](docs/AGENTES.md)
- Decisões: [`docs/DECISIONS.md`](docs/DECISIONS.md) · Contrato da API: [`docs/openapi.yaml`](docs/openapi.yaml) · Testes: [`docs/TESTING.md`](docs/TESTING.md)

## Estado atual: Fases 1 a 7 concluídas + preparação para produção (a migração do n8n foi cancelada)

- **Fase 1:** tenants e chaves de API, ingestão idempotente, debounce, turnos com lock e `superseded`, commit atômico com outbox, callbacks HMAC, handoff/resume, sweepers.
- **Memória:** estado estruturado com envelope por campo, matriz de sobrescrita e auditoria (`state_events`).
- **Fase 3:** motor de fluxo configurável (YAML versionado, compilado e validado), templates, parâmetros, publicação/rollback e migração de conversas. Formato em [`docs/FLUXO.md`](docs/FLUXO.md).

- **Fase 4:** interpretador e Responder com LLM (OpenAI Responses API, JSON Schema estrito), validador de saída, prompts versionados, histórico de N interações, custos por chamada/turno/conversa, disjuntor e modelo de contingência.

- **Fase 5:** análise de mídia (faturas e documentos de identidade): download seguro, tipo real, HEIC/PDF, métricas de qualidade, classificação e extração por visão com schema estrito, cruzamento com o texto do PDF, validação de CPF/CNPJ/datas, problemas padronizados, frente/verso, conferência de nomes, deduplicação e retenção.

- **Fase 6:** base de conhecimento (documentos versionados e aprovados, trechos com embeddings no pgvector, busca top-k com limiar por tenant e categoria) e ferramentas (registro, limite por turno, cache, `tool_calls`). Dúvidas são respondidas só com base nos trechos, com fontes conferidas pelo validador. Comandos: `ane:kb:add`, `ane:kb:approve`, `ane:kb:search`.

- **Fase 7:** painel administrativo (Filament 5) em `/admin/{tenant}`: conversas (linha do tempo, estado com edição auditada, turnos, mídia, chamadas ao modelo, ferramentas, entregas, handoffs), dados pessoais mascarados com revelação auditada, handoff/resume, fluxos (editor YAML validado, diff, publicar, rollback, migração de conversas), parâmetros, templates, base de conhecimento, entregas com reentrega, simulador, dry-run, usuários com perfis (admin, operador, leitura) e 2FA, auditoria e custos.

- **Produção:** mídia em S3 com criptografia no servidor (`ANE_MEDIA_DISK=media_s3`, `ane:media:move-disk`), health com filas e scheduler, dados pessoais mascarados em logs e Sentry, imagem php-fpm + nginx (`docker/production`, `compose.prod.yaml`), `ane:check-production`, backups verificados (`scripts/`), suíte de concorrência com processos reais. Guia: [`docs/OPERACAO.md`](docs/OPERACAO.md).

Para responder de verdade é preciso `OPENAI_API_KEY` no `.env`, um fluxo publicado (`ane:flow:import <tenant> <arquivo> --publish`) e, para custos, o preço do modelo (`ane:llm:price`).

## Rodando localmente

Requisitos: PHP 8.3+ (com `pdo_pgsql`, `pcntl`, `intl`), Composer e Podman (ou Docker).

```sh
podman compose up -d postgres redis      # Postgres 17 + pgvector em 127.0.0.1:55432, Redis em 127.0.0.1:56379
composer install
cp .env.example .env && php artisan key:generate
# defina ANE_API_KEY_PEPPER no .env (ex.: php -r 'echo bin2hex(random_bytes(32));')
php artisan migrate

php artisan ane:tenant:create demo "Empresa Demo"
php artisan ane:client:create demo "n8n" --callback=https://seu-sistema/callback-ane   # mostra a chave UMA vez

php artisan ane:user:create voce@empresa.com "Seu Nome" --role=admin --pii   # mostra a senha UMA vez

npm install && npm run build      # painel React (ou `npm run dev` durante o desenvolvimento)
php artisan serve --port=8080     # API e painéis: novo em http://127.0.0.1:8080/painel, Filament em /admin (até a fase F)
php artisan reverb:start          # tempo real do painel (porta 8081)
php artisan horizon               # filas: turns, media, deliveries, knowledge, default (dry-run)
php artisan schedule:work         # sweepers (rede de segurança da fila)
```

No primeiro acesso ao painel, configure o app autenticador (2FA obrigatório; em desenvolvimento dá para desligar com `ANE_PANEL_REQUIRE_MFA=false`). O simulador e o dry-run precisam do Horizon rodando.

Ou tudo em containers: `podman compose up -d` (app em `127.0.0.1:8080`, Horizon e scheduler).

Exemplo:

```sh
curl -H "Authorization: Bearer $ANE_KEY" -H 'Content-Type: application/json' \
  -d '{"message_id":"ext-1","conversation_key":"conta1:+5584999990000","timestamp":"2026-11-16T10:00:00-03:00","text":"oi"}' \
  http://127.0.0.1:8080/api/v1/messages
curl -H "Authorization: Bearer $ANE_KEY" "http://127.0.0.1:8080/api/v1/messages/<id>?wait=15"
```

## Qualidade

```sh
./vendor/bin/pest                                   # testes (Postgres e Redis reais, banco ane_test; inclui concorrência)
ANE_TEST_S3_ENDPOINT=http://127.0.0.1:58333 ./vendor/bin/pest tests/Feature/Storage   # S3 real (podman compose up -d s3)
./vendor/bin/phpstan analyse --memory-limit=1G     # Larastan nível 8
./vendor/bin/pint --test                            # estilo
```
