# Núcleo de IA da Ane

Backend multi-tenant que recebe mensagens e anexos por API, passa cada turno por uma equipe de agentes de IA configurável (grafo desenhado pelo usuário) e devolve as respostas por callback assinado.

- Especificação: [`ane-nucleo-ia-prompt-v2.md`](ane-nucleo-ia-prompt-v2.md)
- Arquitetura: [`docs/ARCHITECTURE.md`](docs/ARCHITECTURE.md) · Respostas e mídia: [`docs/RESPOSTAS_E_ANALISES.md`](docs/RESPOSTAS_E_ANALISES.md)
- **Plataforma de agentes** (em andamento, fases A–D concluídas): [`docs/AGENTES.md`](docs/AGENTES.md)
- Decisões: [`docs/DECISIONS.md`](docs/DECISIONS.md) · Contrato da API: [`docs/openapi.yaml`](docs/openapi.yaml) · Testes: [`docs/TESTING.md`](docs/TESTING.md)

## Estado atual: Fases 1 a 7 concluídas + preparação para produção (a migração do n8n foi cancelada)

- **Fase 1:** tenants e chaves de API, ingestão idempotente, debounce, turnos com lock e `superseded`, commit atômico com outbox, callbacks HMAC, sweepers. (O handoff humano foi removido na plataforma de agentes, D-104.)
- **Memória:** estado estruturado com envelope por campo, matriz de sobrescrita e auditoria (`state_events`).
- **Fases 3 e 4 (substituídas):** o motor de fluxo YAML, o interpretador e o Responder deram lugar à plataforma de agentes (fase D). O validador de saída, o histórico de N interações, os custos e o disjuntor continuam.

- **Plataforma de agentes:** provedores (OpenAI, Anthropic, OpenRouter, compatível com OpenAI) com streaming e custo; agentes versionados com prompt gerado por IA; fluxos em grafo (agentes, condição, mídia, base de conhecimento, transformar, validador, resposta final) com etapas do cliente, passagem de vez e consulta entre agentes, execuções gravadas e transmitidas ao vivo (Reverb). Painel novo em `/painel`.

- **Fase 5:** análise de mídia (faturas e documentos de identidade): download seguro, tipo real, HEIC/PDF, métricas de qualidade, classificação e extração por visão com schema estrito, cruzamento com o texto do PDF, validação de CPF/CNPJ/datas, problemas padronizados, frente/verso, conferência de nomes, deduplicação e retenção.

- **Fase 6:** base de conhecimento (documentos versionados e aprovados, trechos com embeddings no pgvector, busca top-k com limiar por tenant e categoria) e ferramentas (registro, limite por turno, cache, `tool_calls`). Dúvidas são respondidas só com base nos trechos, com fontes conferidas pelo validador. Comandos: `ane:kb:add`, `ane:kb:approve`, `ane:kb:search`.

- **Fase 7:** painel administrativo (Filament 5, substituído pelo painel React na fase F de `docs/AGENTES.md`): conversas (linha do tempo, estado com edição auditada, turnos, mídia, chamadas ao modelo, ferramentas, entregas, handoffs), dados pessoais mascarados com revelação auditada, handoff/resume, fluxos (editor YAML validado, diff, publicar, rollback, migração de conversas), parâmetros, templates, base de conhecimento, entregas com reentrega, simulador, dry-run, usuários com perfis (admin, operador, leitura) e 2FA, auditoria e custos.

- **Produção:** mídia em S3 com criptografia no servidor (`ANE_MEDIA_DISK=media_s3`, `ane:media:move-disk`), health com filas e scheduler, dados pessoais mascarados em logs e Sentry, imagem php-fpm + nginx (`docker/production`, `compose.prod.yaml`), `ane:check-production`, backups verificados (`scripts/`), suíte de concorrência com processos reais. Guia: [`docs/OPERACAO.md`](docs/OPERACAO.md).

Para responder de verdade: cadastre um provedor em **Provedores e modelos** (`/painel/{tenant}/provedores`), crie e publique os agentes e publique e ative um fluxo. A análise de mídia e os embeddings ainda usam `OPENAI_API_KEY` do `.env`.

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
PHP_INI_SCAN_DIR=":$PWD/docker" php artisan serve --port=8080   # API e painel em http://127.0.0.1:8080/painel (login em /entrar)
                                  # o PHP_INI_SCAN_DIR aplica o docker/php.ini (uploads de até 20 MB, como em produção);
                                  # sem ele, o PHP do sistema costuma limitar uploads a 2 MB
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
