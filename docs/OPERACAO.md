# Operação em produção

Guia para subir, monitorar e manter o Núcleo Ane. As decisões estão em [`DECISIONS.md`](DECISIONS.md) (D-88 a D-93).

## 1. Componentes

| Serviço | Imagem | Função |
|---|---|---|
| `web` | `ane-web` (nginx) | Estáticos (`public/`) e proxy para o php-fpm. Porta 8080, atrás do balanceador com TLS. |
| `app` | `ane-app` (php-fpm) | API (`/api`) e painel (`/painel`, login em `/entrar`). |
| `horizon` | `ane-app` | Filas `turns`, `media`, `deliveries`, `knowledge`, `default` (dry-run). |
| `scheduler` | `ane-app` | Sweepers (rede de segurança da fila), expurgo de mídia, batimento do health. |
| PostgreSQL 17 + pgvector | | Fonte da verdade. Precisa de backup. |
| Redis 7 | | Fila, locks, debounce, cache e sessão. Não precisa de backup (tudo é refeito a partir do banco). Use `maxmemory-policy noeviction`. |
| S3 (bucket privado) | | Arquivos de mídia (`ANE_MEDIA_DISK=media_s3`). |

A imagem `ane-app` não tem dependências de desenvolvimento, roda como `www-data`, usa opcache sem revalidação (código só muda com imagem nova) e gera os caches de config/rotas/views ao iniciar (`docker/production/entrypoint.sh`).

## 2. Primeiro deploy

```sh
cp .env.production.example .env.production     # preencha (APP_KEY, pepper, banco, S3, OPENAI_API_KEY…)
printf 'POSTGRES_USER=ane\nPOSTGRES_PASSWORD=<a mesma do DB_PASSWORD>\nPOSTGRES_DB=ane\n' > .env.production.db

podman compose -f compose.prod.yaml build
podman compose -f compose.prod.yaml up -d postgres redis
podman compose -f compose.prod.yaml run --rm app php artisan migrate --force
podman compose -f compose.prod.yaml run --rm app php artisan ane:check-production
podman compose -f compose.prod.yaml up -d

podman compose -f compose.prod.yaml exec app php artisan ane:user:create voce@empresa.com "Seu Nome" --role=admin --pii
podman compose -f compose.prod.yaml exec app php artisan ane:llm:price ...   # preço de cada modelo (custos)
```

Banco ou Redis gerenciados: remova os serviços `postgres`/`redis` do `compose.prod.yaml` e aponte `DB_HOST`/`REDIS_HOST`. Com PgBouncer, use o modo **sessão** (o lock de contingência usa advisory lock de sessão, D-29).

### Deploys seguintes

1. `podman compose -f compose.prod.yaml build`
2. `... run --rm app php artisan migrate --force` (migrations são aditivas; rode antes de trocar os containers)
3. `... up -d` (o Horizon recebe SIGTERM e tem 160 s para terminar o turno em andamento; turnos interrompidos são retomados pelos sweepers, sem duplicar resposta)
4. `... exec app php artisan ane:check-production`

## 3. `ane:check-production`

Confere ambiente, debug, HTTPS, cookies seguros, segredos, 2FA, filas, migrations, scheduler, disco de mídia (com **gravação, leitura e comparação** de um arquivo de teste), chave e preços do modelo, logs e Sentry. **FALHA** = não suba; **AVISO** = decida conscientemente. Termina com código de saída ≠ 0 se houver falha (dá para usar no pipeline de deploy).

O teste de ida e volta existe por um motivo real: o SeaweedFS 3.97 devolve o objeto **ainda cifrado** quando gravado com SSE-S3. Qualquer provedor com esse comportamento corromperia todas as análises de mídia sem erro aparente.

## 4. Armazenamento de mídia (S3)

- Disco `media_s3` (`config/filesystems.php`): bucket privado, criptografia no servidor (`ANE_S3_SSE=AES256` ou `aws:kms` com `ANE_S3_KMS_KEY_ID`), endpoint configurável para provedores compatíveis.
- Cada anexo grava o disco em que está (`message_attachments.storage_disk`). Trocar `ANE_MEDIA_DISK` vale para os arquivos **novos**; os antigos continuam legíveis onde estão.
- Migrar os antigos do disco local para o S3:
  ```sh
  php artisan ane:media:move-disk --to=media_s3 --dry-run
  php artisan ane:media:move-disk --to=media_s3 --delete-source   # em lotes de 500; repita até "Movidos: 0"
  ```
  O comando copia, lê de volta, compara o conteúdo e só então troca o disco do anexo. É idempotente.
- Política de bucket recomendada: bloquear acesso público, exigir TLS, versionamento desligado (o expurgo da retenção precisa apagar de verdade) e, se quiser, regra de ciclo de vida apagando objetos com mais de `retention_days` + margem como segunda barreira.
- Disco local (`media`) só serve para um servidor: o volume `media` precisa ser compartilhado entre `app` e `horizon`, e não há criptografia em repouso.

## 5. Monitoramento

`GET /api/health` (sem autenticação, sem detalhes):

| Check | Valores | Efeito |
|---|---|---|
| `postgres` | `ok` / `fail` | `fail` → `down` (503) |
| `redis` | `ok` / `fail` | `fail` → `degraded` (503) |
| `filas` | `ok` / `atrasada` / `fail` | job mais antigo pendente acima de `ane.health.queue_lag_s` (turns 60 s, deliveries 120 s, media 300 s, knowledge/default 900 s) → `degraded` |
| `scheduler` | `ok` / `parado` / `desconhecido` | batimento com mais de 180 s → `degraded`; `desconhecido` só logo depois de subir |

Monitore também:
- **Horizon** (`/horizon`, só admin ativo com 2FA configurado): jobs falhos, tempo de espera.
- **Entregas mortas**: contador no painel (Operação → Entregas). Reenvio manual com motivo.
- **Logs** em JSON no stderr com `request_id`, `tenant_id`, `turn_id`; CPF, CNPJ, e-mail e telefone são mascarados em todos os canais (`App\Logging\MaskPiiProcessor`). Eventos úteis para alertas: `turno.falhou` (com `desistiu: true` = turno sem resposta após as tentativas; veja a execução em Execuções), `entrega.falhou` (com `morta: true`), `midia.mover_disco.falhou`.
- **Sentry** (opcional, `SENTRY_LARAVEL_DSN`): `send_default_pii` fixo em `false` e máscara de dados pessoais em mensagens, extras e breadcrumbs.

## 6. Backups

PostgreSQL é a única coisa que precisa de backup (mais os arquivos de mídia, se estiverem em disco local).

```sh
scripts/pg-backup.sh                 # dump custom em ./backups, verificado com pg_restore --list, retenção KEEP_DAYS (14)
scripts/pg-restore-check.sh          # restaura o mais recente num banco temporário, confere tabelas e apaga
```

- Agende o backup (cron do host, por exemplo a cada 6 h) e o teste de restauração (semanal). Copie `./backups` para fora do servidor.
- Banco gerenciado: prefira o backup com recuperação a um ponto no tempo do provedor; os scripts continuam úteis para cópias lógicas.
- **Guarde o `APP_KEY` (e `APP_PREVIOUS_KEYS`) em cofre separado.** Mensagens, estado, campos extraídos, payloads de entrega e a auditoria são criptografados com ele: sem a chave, o dump é ilegível. O `ANE_API_KEY_PEPPER` também: sem ele, nenhuma chave de API emitida funciona.

## 7. Segredos e rotação

| Segredo | Rotação |
|---|---|
| `APP_KEY` | Gere a nova, mova a atual para `APP_PREVIOUS_KEYS`, faça deploy. Leituras usam as duas; o que for regravado passa para a nova. |
| `ANE_API_KEY_PEPPER` | Trocar invalida **todas** as chaves de API: só com reemissão coordenada (`ane:client:create`). |
| Segredo de callback | Lista por cliente (`callback_secrets`); a assinatura sai com os dois primeiros: acrescente o novo, avise o chamador, remova o antigo. |
| `OPENAI_API_KEY`, credenciais S3, Sentry | Troque no `.env.production` e refaça o deploy. |

## 8. Segurança na borda

- TLS no balanceador; defina `ANE_TRUSTED_PROXIES` para o IP real aparecer na auditoria e no rate limit, e para o HSTS valer.
- Cabeçalhos em todas as respostas: `X-Content-Type-Options`, `X-Frame-Options: SAMEORIGIN`, `Referrer-Policy`, `Permissions-Policy` e HSTS em HTTPS.
- Painel: 2FA obrigatório (`ANE_PANEL_REQUIRE_MFA=true`), cookies `Secure`/`HttpOnly`, sessão criptografada.
- Restrinja `/painel`, `/entrar` e `/horizon` por rede (VPN ou lista de IPs) se possível; a API (`/api`) é a única superfície que precisa ficar pública para o sistema chamador.
