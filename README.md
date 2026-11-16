# Núcleo de IA da Ane

Backend multi-tenant que recebe mensagens e anexos por API, controla o fluxo da conversa e devolve as respostas por callback assinado.

- Especificação: [`ane-nucleo-ia-prompt-v2.md`](ane-nucleo-ia-prompt-v2.md)
- Arquitetura: [`docs/ARCHITECTURE.md`](docs/ARCHITECTURE.md) · Respostas e mídia: [`docs/RESPOSTAS_E_ANALISES.md`](docs/RESPOSTAS_E_ANALISES.md)
- Decisões: [`docs/DECISIONS.md`](docs/DECISIONS.md) · Contrato da API: [`docs/openapi.yaml`](docs/openapi.yaml) · Testes: [`docs/TESTING.md`](docs/TESTING.md)

## Estado atual: Fase 1 (fundação)

Pronto: tenants e chaves de API, ingestão idempotente, sequência por conversa, debounce, turnos com lock e regra `superseded`, commit atômico com outbox, callbacks HMAC com retentativas, dead-letter e ordem por conversa, handoff/resume, sweepers, healthcheck.

Ainda **não** responde: o turno usa o `NoReplyTurnHandler` (mensagens ficam `no_reply`) até o motor de fluxo (Fase 3) e a camada LLM (Fase 4).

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

php artisan serve --port=8080     # API
php artisan horizon               # filas: turns, media, deliveries, background
php artisan schedule:work         # sweepers (rede de segurança da fila)
```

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
./vendor/bin/pest                                   # testes (Postgres e Redis reais, banco ane_test)
./vendor/bin/phpstan analyse --memory-limit=1G     # Larastan nível 8
./vendor/bin/pint --test                            # estilo
```
