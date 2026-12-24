# Operação em produção

Guia para subir, monitorar e manter o Núcleo Ane. As decisões estão em [`DECISIONS.md`](DECISIONS.md) (D-88 a D-93).

## 1. Componentes

| Processo (dentro do container `app`) | Função |
|---|---|
| `web` (FrankenPHP/Caddy) | API (`/api`), painel (`/painel`, login em `/entrar`) e estáticos. Porta 8080 só em HTTP, atrás do proxy com TLS (Traefik do Easypanel, balanceador). Encaminha o WebSocket (`/app`) para o Reverb, na mesma origem. |
| `horizon` | Filas `turns`, `media`, `deliveries`, `knowledge`, `default` (dry-run). |
| `scheduler` | Sweepers (rede de segurança da fila), expurgo de mídia e do histórico de webhooks, batimento do health. |
| `reverb` | Tempo real do painel (execuções ao vivo, simulador), em `127.0.0.1:8081`. Fora do ar, o painel só deixa de atualizar sozinho. |

A imagem é uma só (`ane-app`, `docker/production/Dockerfile`): não há nginx nem php-fpm, e o `supervisor` mantém os quatro processos (`docker/production/supervisord.conf`). Se um cair, ele sobe de novo. No `.env.production`, use `REVERB_HOST=127.0.0.1`.

| Serviço externo | | Função |
|---|---|---|
| PostgreSQL 17 + pgvector | | Fonte da verdade. Precisa de backup. |
| Redis 7 | | Fila, locks, debounce, cache e sessão. Não precisa de backup (tudo é refeito a partir do banco). Use `maxmemory-policy noeviction`. |
| S3 (bucket privado) | | Arquivos de mídia (`ANE_MEDIA_DISK=media_s3`). |

A imagem leva o painel React já compilado (`public/build`, estágio `assets` do Dockerfile); a configuração de tempo real não entra no build: vai ao navegador em tempo de execução. Ela não tem dependências de desenvolvimento, roda como `www-data`, usa opcache sem revalidação (código só muda com imagem nova) e gera os caches de config/rotas/views ao iniciar (`docker/production/entrypoint.sh`).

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
```

Provedores com a chave no `.env` (`OPENAI_API_KEY`, `ANTHROPIC_API_KEY`, `OPENROUTER_API_KEY`): `podman compose -f compose.prod.yaml exec app php artisan ane:provider:connect <tenant> openai` (idem `anthropic`, `openrouter`). A chave fica só no `.env`; para trocá-la, edite o `.env` e recrie os containers.

Depois, no painel (`https://<domínio>/entrar`): cadastre um provedor em **Provedores e modelos** (ou confira os ligados pelo comando) (habilite os modelos e confira os preços), crie e publique os agentes, monte o fluxo e **publique e ative**. O `ane:check-production` avisa, por tenant, o que falta para responder.

Banco ou Redis gerenciados: remova os serviços `postgres`/`redis` do `compose.prod.yaml` e aponte `DB_HOST`/`REDIS_HOST`. Com PgBouncer, use o modo **sessão** (o lock de contingência usa advisory lock de sessão, D-29).

### Deploys seguintes

1. `podman compose -f compose.prod.yaml build`
2. `... run --rm app php artisan migrate --force` (migrations são aditivas; rode antes de trocar os containers)
3. `... up -d` (o Horizon recebe SIGTERM e tem 160 s para terminar o turno em andamento; turnos interrompidos são retomados pelos sweepers, sem duplicar resposta)
4. `... exec app php artisan ane:workflow:import <tenant> flows/analise-de-arquivos.json` (fluxos ficam no banco: sem este passo, o fluxo do projeto não chega à produção)
5. `... exec app php artisan ane:check-production`

Sobre o passo 4 (D-172):
- Use `--simular` antes, para ver o que ele faria. Sem mudança no arquivo, ele não faz nada.
- Se o fluxo tiver sido alterado no painel de produção, ele para sem mudar nada. `--forcar` troca pelo do arquivo.
- **Bitrix24:** preencha `ANE_BITRIX_WEBHOOK_URL` nas variáveis do servidor e acrescente `--ligar-bitrix` na primeira vez. Daí em diante, cada adesão concluída cria contato e deal de verdade.
- No Easypanel, rode no terminal do serviço, depois do `php artisan migrate --force`.
- Mudou o fluxo no ambiente local? Atualize o arquivo com `php artisan ane:workflow:export <tenant> "Análise de arquivos" flows/analise-de-arquivos.json` e faça o commit.

## 3. `ane:check-production`

Confere ambiente, debug, HTTPS, cookies seguros, segredos, 2FA, filas, migrations, scheduler, disco de mídia (com **gravação, leitura e comparação** de um arquivo de teste), chave e preços do modelo, painel compilado, tempo real (Reverb configurado e acessível), se cada tenant ativo tem provedor, agente publicado e fluxo ativo, logs e Sentry. **FALHA** = não suba; **AVISO** = decida conscientemente. Termina com código de saída ≠ 0 se houver falha (dá para usar no pipeline de deploy).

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
| `tempo_real` | `ok` / `fora` | só com `BROADCAST_CONNECTION=reverb`. **Informativo**, não degrada: sem Reverb os turnos seguem e o painel mostra o que foi gravado. A transmissão de uma execução é abandonada na primeira falha (timeouts de 1 s/2 s), então o Reverb fora não atrasa turnos. |

Monitore também:
- **Horizon** (`/horizon`, só admin ativo com 2FA configurado): jobs falhos, tempo de espera.
- **Entregas mortas**: contador no início do painel e em **Entregas**. Reenvio manual com motivo.
- **Execuções** (`/painel/{tenant}/execucoes`): cada turno com os agentes, passagens de vez, consultas, ferramentas, raciocínio e custo; filtro por falha. **Custos** por dia, agente e modelo.
- Alerta útil: `execucao.transmissao_falhou` (Reverb fora).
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

## Easypanel (ou outro host de containers com proxy próprio)

- Crie um serviço de aplicação a partir do `docker/production/Dockerfile` (contexto na raiz do repositório) e aponte o domínio para a **porta 8080**. O TLS fica com o proxy do Easypanel: preencha `ANE_TRUSTED_PROXIES` (IP/CIDR do proxy ou `*`) e `APP_URL` com `https://...`.
- Variáveis: as do `.env.production.example`, sendo `DB_HOST`/`REDIS_HOST` os nomes dos serviços de banco e Redis no Easypanel (com o prefixo do projeto) e `REVERB_HOST=127.0.0.1`. `APP_KEY`, `ANE_API_KEY_PEPPER`, `REVERB_APP_KEY` e `REVERB_APP_SECRET` são obrigatórios.
- Migrations: rode `php artisan migrate --force` no terminal do serviço a cada deploy (a imagem não as roda sozinha).
- Uma réplica só. O container leva Horizon, scheduler e Reverb; várias réplicas duplicariam esses processos.
- Dê ao serviço um tempo de parada de pelo menos 160 s (o Horizon deixa o turno em andamento terminar).
- O Postgres precisa ser a imagem `pgvector/pgvector:pg17` (a extensão `vector` é criada pela migration).
