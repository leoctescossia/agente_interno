<?php

/*
|--------------------------------------------------------------------------
| Núcleo Ane — configuração técnica
|--------------------------------------------------------------------------
|
| Apenas padrões TÉCNICOS. Regras de negócio, limiares e textos ficam no
| banco (flow_parameters, message_templates). Os valores marcados como
| "sobrescrevível por tenant" podem ser alterados em tenants.settings
| usando a mesma chave (ex.: settings.debounce.window_ms).
|
*/

return [

    'api_keys' => [
        // Pepper do HMAC das chaves de API. Se vazio, usa APP_KEY.
        'pepper' => env('ANE_API_KEY_PEPPER'),
        'prefix' => 'ane_live_',
    ],

    // Sobrescrevível por tenant.
    'debounce' => [
        'window_ms' => 4000,
        'max_wait_ms' => 15000,
    ],

    'turn' => [
        'queue' => 'turns',
        // Quantas vezes um turno pode ser substituído por mensagens novas antes de ser confirmado mesmo assim.
        'max_supersede' => 3,
        // Falhas (ex.: do modelo) antes de gerar handoff.
        'max_failures' => 3,
        'failure_backoff_s' => [10, 30, 90],
        // Espera quando outra execução segura o lock da conversa.
        'lock_busy_retry_s' => 1,
        'lock_ttl_s' => 180,
        // Turno em "processing" há mais tempo que isso é considerado órfão pelo sweeper.
        'stale_processing_s' => 300,
    ],

    // D-139: os supervisores revisam a resposta ANTES de ela ir ao cliente e podem trocá-la pela corrigida.
    'supervision' => [
        'before_send' => (bool) env('ANE_SUPERVISION_BEFORE_SEND', true),
        // Tempo máximo da revisão dentro do turno; esgotado, a resposta do agente segue como está.
        'before_send_budget_s' => (int) env('ANE_SUPERVISION_BEFORE_SEND_BUDGET_S', 60),
        // O turno inteiro precisa caber no timeout do job (150 s): a revisão só usa o que sobra até aqui.
        'turn_limit_s' => 130,
    ],

    // Equipes (D-146 a D-149): índices, ranking, reuniões e pesquisa de satisfação.
    'team' => [
        'timezone' => 'America/Sao_Paulo',
        // Padrões; cada empresa liga e desliga em Configurações.
        'meetings' => (bool) env('ANE_TEAM_MEETINGS', true),
        'csat' => (bool) env('ANE_TEAM_CSAT', false),
        // Intervalo entre as equipes no mesmo horário (nunca duas em reunião) e atraso máximo para ainda acontecer.
        'stagger_min' => 15,
        'max_delay_min' => 120,
        // Ritmo em que as falas aparecem na tela.
        'speech_s' => 6,
        // Etapas do fluxo: venda (cliente entregou tudo para a adesão), perda e atendimento pausado.
        'sale_stages' => ['concluido'],
        'lost_stages' => ['encerrado'],
        'paused_stages' => ['grupo_a'],
        // Ranking: volume mínimo no período para entrar na classificação e conversão que vale 100 pontos.
        'ranking_min_conversations' => 5,
        'conversion_reference_pct' => 40,
    ],

    'delivery' => [
        'queue' => 'deliveries',
        'timeout_s' => 10,
        'backoff_s' => [10, 30, 120, 600, 1800, 3600, 10800],
        // Por quanto tempo uma entrega pendente segura as próximas da mesma conversa.
        'order_block_timeout_s' => 900,
        'order_wait_retry_s' => 2,
        'require_https' => env('ANE_CALLBACK_REQUIRE_HTTPS', true),
        'response_excerpt_bytes' => 500,
    ],

    'messages' => [
        'max_text_chars' => 8000,
        'max_attachments' => 10,
        'max_context_bytes' => 16384,
    ],

    'media' => [
        // Disco dos arquivos novos: media (local, padrão) ou media_s3 (D-88).
        'disk' => env('ANE_MEDIA_DISK', 'media'),
        'queue' => 'media',
        // Mudar quando o pipeline mudar: análises de outra versão não são reaproveitadas.
        // 2: corte só invalida a fatura quando falta campo obrigatório (D-145).
        // 3: texto do PDF sem os dados do documento (CNH-e) não rebaixa a leitura (D-146).
        // 4: saldo de créditos "ref 12/26: 0,00 kWh" não é energia injetada (D-146).
        // 6: propaganda de Tarifa Social não é benefício ativo (D-166) e endereço conferido por trechos (D-168).
        // 7: regras de baixa renda, energia solar, corte e reflexo revistas com faturas reais (D-169).
        'pipeline_version' => '7',
        // Mudou? Ajuste junto: docker/php.ini, docker/production/Caddyfile e resources/js/lib/upload.ts.
        'max_upload_bytes' => 50 * 1024 * 1024,
        'max_download_bytes' => 50 * 1024 * 1024,
        'download_timeout_s' => 20,
        'connect_timeout_s' => 5,
        'max_redirects' => 3,
        'require_https' => env('ANE_MEDIA_REQUIRE_HTTPS', true),
        'max_pages' => 10,
        'max_dimension_px' => 8000,
        // GD descomprime a imagem inteira (~5 bytes/pixel): 40 MP ≈ 200 MB. Fotos de celular têm 12–50 MP.
        'max_pixels' => 40_000_000,
        'low_px' => 1024,   // variante para classificação (barata)
        'high_px' => 2048,  // variante para extração
        'pdf_dpi_low' => 110,
        'pdf_dpi_high' => 200,
        'pdf_min_text_chars' => 40,
        'process_timeout_s' => 60,
        'max_attempts' => 3,
        // Quanto o turno espera a análise da mídia das suas mensagens antes de seguir sem ela.
        'max_wait_s' => 90,
        // Mensagens de voz (D-158). Preço em micro-USD por minuto (gpt-transcribe, 19/12/2026).
        'audio' => [
            'model' => env('MODEL_TRANSCRIPTION', 'gpt-transcribe'),
            'languages' => ['pt'],
            'max_bytes' => 16 * 1024 * 1024, // limite de áudio do WhatsApp (a API aceita 25 MB)
            'price_per_minute_micros' => 4500,
        ],
        // D-06: retenção do arquivo original (validar com jurídico/LGPD).
        'retention_days' => 30,
    ],

    // Webhook das equipes (D-157): a chamada espera a resposta do agente. Acima do máximo, subir também
    // o fastcgi_read_timeout (nginx) e o request_terminate_timeout (php-fpm).
    'webhook' => [
        'wait_s' => 90,
        'max_wait_s' => 120,
        'rate_per_minute' => 600,
        'outbound_delay_s' => 3,   // espera antes de mandar pela Meta a imagem do agente: o chat envia antes o texto da resposta
        'receipts_days' => 90,   // por quanto tempo o histórico de chamadas recebidas fica guardado
    ],
    // Long-poll de GET /messages/{id}?wait=
    'wait' => [
        'max_s' => 25,
        'poll_ms' => 250,
    ],

    'rate_limit' => [
        'default_per_minute' => 600,
    ],

    'locks' => [
        'store' => 'redis',
    ],

    // Plataforma de agentes (docs/AGENTES.md §8): provedores configurados por tenant no painel.
    'ai' => [
        'connect_timeout_s' => (int) env('ANE_AI_CONNECT_TIMEOUT_S', 10),
        'timeout_s' => (int) env('ANE_AI_TIMEOUT_S', 300),       // tempo total de uma geração em streaming
        'read_timeout_s' => (int) env('ANE_AI_READ_TIMEOUT_S', 120), // silêncio máximo no meio do streaming
        'max_retries' => 2, // 429/5xx/conexão antes do primeiro byte
    ],

    // Chaves de provedor guardadas no .env do servidor. Uma conexão do painel pode usá-las em vez de
    // guardar a própria chave (opção "chave do servidor"): trocar a chave é só editar o .env. Valem para
    // todos os tenants, por isso só admin cria conexões.
    'provider_keys' => [
        'openai' => env('OPENAI_API_KEY'),
        'anthropic' => env('ANTHROPIC_API_KEY'),
        'openrouter' => env('OPENROUTER_API_KEY'),
    ],

    // Modo local (desenvolvimento): libera opções de teste das Configurações, como a supervisão das
    // conversas de teste do agente (D-127). Nunca vale em produção.
    'local_mode' => env('APP_ENV') === 'local',

    // Follow-up de leads: fuso do horário comercial e quantos contatos saem por equipe a cada ciclo de 10 min.
    // Bitrix24 (D-170). O webhook é um segredo: só no .env, nunca no código, no banco ou na tela.
    'bitrix' => [
        'webhook_url' => env('ANE_BITRIX_WEBHOOK_URL'),
    ],

    'follow_up' => [
        'timezone' => env('ANE_FOLLOW_UP_TIMEZONE', 'America/Sao_Paulo'),
        'per_run' => (int) env('ANE_FOLLOW_UP_PER_RUN', 10),
    ],

    // Claude Code CLI com o login do plano do claude.ai, para USO PESSOAL em desenvolvimento (D-118).
    // Desligado por padrão e sempre recusado em produção. Uma chamada por vez para poupar o limite do plano.
    'claude_code' => [
        'enabled' => (bool) env('ANE_CLAUDE_CODE_ENABLED', false),
        // Só para TESTE num servidor com APP_ENV=production; sem isto o plano é recusado lá.
        'allow_production' => (bool) env('ANE_CLAUDE_CODE_ALLOW_PRODUCTION', false),
        // Token de `claude setup-token` (servidor sem navegador); o da conexão, no painel, tem prioridade.
        'oauth_token' => env('CLAUDE_CODE_OAUTH_TOKEN'),
        'command' => env('ANE_CLAUDE_CODE_BIN', 'claude'),
        'timeout_s' => (int) env('ANE_CLAUDE_CODE_TIMEOUT_S', 100),
        // Assistente do painel: passos que reescrevem prompts ou fluxos inteiros levam mais tempo.
        'long_timeout_s' => (int) env('ANE_CLAUDE_CODE_LONG_TIMEOUT_S', 300),
        'lock_wait_s' => 40,
    ],

    'llm' => [
        'provider' => env('ANE_LLM_PROVIDER', 'openai'),
        'openai' => [
            'api_key' => env('OPENAI_API_KEY'),
            'base_url' => env('OPENAI_BASE_URL', 'https://api.openai.com/v1'),
            'timeout_s' => (int) env('OPENAI_TIMEOUT_S', 60),
            'connect_timeout_s' => 5,
            'max_retries' => 2, // 429/5xx dentro da mesma chamada (respeita Retry-After)
            // Retenção zero / sem treino: o pedido sempre sai com store=false (Q9).
        ],
        // Slots independentes (§9 do prompt). Padrão inicial do prompt: gpt-6.1-terra (Q1: a confirmar).
        'slots' => [
            'interpreter' => ['model' => env('MODEL_INTERPRETER', 'gpt-6.1-terra'), 'fallback' => env('MODEL_INTERPRETER_FALLBACK'), 'max_output_tokens' => 1200, 'reasoning_effort' => 'low'],
            'responder' => ['model' => env('MODEL_RESPONDER', 'gpt-6.1-terra'), 'fallback' => env('MODEL_RESPONDER_FALLBACK'), 'max_output_tokens' => 1500, 'reasoning_effort' => 'low'],
            'media' => ['model' => env('MODEL_MEDIA', 'gpt-6.1-terra'), 'fallback' => env('MODEL_MEDIA_FALLBACK'), 'max_output_tokens' => 2500, 'reasoning_effort' => 'low'],
            'knowledge' => ['model' => env('MODEL_KNOWLEDGE', 'gpt-6.1-terra'), 'fallback' => env('MODEL_KNOWLEDGE_FALLBACK'), 'max_output_tokens' => 800, 'reasoning_effort' => 'low'],
        ],
        // Capacidades por modelo: parâmetros não suportados são REMOVIDOS (e registrados), nunca enviados às cegas.
        // Modelo sem entrada aqui usa 'default'. Q1: capacidades do gpt-6.1-terra não confirmadas.
        'models' => [
            'default' => ['structured_output' => true, 'vision' => true, 'reasoning_effort' => false, 'temperature' => true, 'prompt_cache_key' => true],
            'gpt-6.1-terra' => ['structured_output' => true, 'vision' => true, 'reasoning_effort' => true, 'temperature' => false, 'prompt_cache_key' => true],
        ],
        'circuit_breaker' => [
            'failures' => 5,      // falhas na janela abrem o disjuntor
            'window_s' => 60,
            'open_s' => 30,
        ],
        'history_interactions' => 30, // sobrescrevível por tenant (historico.interacoes)

        // Base de conhecimento (Q2: modelo a confirmar). A dimensão vale para a migration: mudar exige reindexar.
        'embeddings' => [
            'model' => env('MODEL_EMBEDDINGS', 'text-embedding-3-small'),
            'dimensions' => (int) env('ANE_EMBEDDING_DIMENSIONS', 1536),
            'batch_size' => 64,
        ],
    ],

    'knowledge' => [
        'queue' => 'knowledge',
        'chunk_chars' => 1800,   // ~450 tokens
        'overlap_chars' => 250,
        'max_document_chars' => 400_000,
        // Arquivos (PDF e imagens) anexados à base (D-128): lidos por um modelo com visão do painel.
        'max_file_bytes' => 20 * 1024 * 1024, // abaixo do upload_max_filesize do docker/php.ini
        'max_batch_files' => 50, // envio em lote: um arquivo por requisição, cada um vira um documento
        'max_file_pages' => 40,
        'pages_per_call' => 4,
        'read_dpi' => 150,
        'min_text_chars_per_page' => 120, // abaixo disso, a página é lida como imagem (escaneada)
    ],

    // Parâmetros de um turno (docs/AGENTES.md): padrões do núcleo; o fluxo publicado pode sobrescrever.
    'parameters' => [
        // Execução do grafo de agentes (proteções por turno)
        'execucao.max_passos' => 12,
        'execucao.max_transferencias' => 4,
        'execucao.max_custo_micros' => 500_000,   // US$ 0,50 por turno
        'execucao.max_segundos' => 150,
        'agente.max_rodadas_ferramentas' => 4,    // idas e voltas de ferramentas por agente
        'agente.tentativas_formato' => 1,         // nova tentativa quando a saída não segue o contrato
        'historico.interacoes' => 30,
        // Saída para o cliente
        'saida.max_mensagens' => 3,
        'saida.delay_base_ms' => 800,
        'saida.ms_por_caractere' => 25,
        'saida.delay_min_ms' => 600,
        'saida.delay_max_ms' => 4000,
        'saida.max_caracteres' => 1000,
        'validador.similaridade_prompt_ngram' => 8,
        // Mídia (técnicos, calibrados com as imagens sintéticas; ajuste com dados reais)
        'midia.classificacao_confianca_min' => 0.6,
        'midia.campo_confianca_min' => 0.7,
        'midia.max_passadas' => 1,
        'midia.consenso_leituras' => 1, // leituras independentes por documento (2–3 = consenso; padrão 1)
        'midia.fator_divergencia_texto' => 0.5,
        'qualidade.foco_min' => 40,
        'qualidade.foco_critico' => 12,
        'qualidade.brilho_min' => 60,
        'qualidade.brilho_critico' => 35,
        'qualidade.reflexo_max' => 0.12,
        'qualidade.reflexo_critico' => 0.3,
        'nomes.limiar_igual' => 0.97,
        'nomes.limiar_provavelmente_igual' => 0.85,
        // Regras de negócio SEM valor padrão (nulo = desligado): o fluxo define.
        'fatura.idade_max_meses' => null,
        // Conhecimento e ferramentas
        'conhecimento.k' => 4,
        'conhecimento.limiar_similaridade' => 0.45, // calibrar com o modelo de embeddings real
        'conhecimento.categorias' => null,          // lista de categorias consultadas; nulo = todas
        'ferramentas.max_por_turno' => 8,
    ],

    'panel' => [
        // 2FA (app autenticador) obrigatório para entrar no painel. Desligar só em desenvolvimento.
        'require_mfa' => (bool) env('ANE_PANEL_REQUIRE_MFA', true),
        // Cliente de API interno do simulador (sem callback: as respostas são lidas pelo painel).
        'simulator_client' => 'simulador',
        // Taxa para exibir custos em BRL (os valores ficam em micro-USD no banco).
        'usd_brl' => (float) env('ANE_USD_BRL', 5.0),
        // Fila dos dry-runs (supervisor "background" do Horizon).
        'dry_run_queue' => 'default',
        // Endereço do Reverb visto pelo navegador. Vazio = mesma origem do painel (produção, via nginx).
        'realtime' => [
            'host' => env('ANE_REVERB_PUBLIC_HOST'),
            'port' => env('ANE_REVERB_PUBLIC_PORT'),
            'scheme' => env('ANE_REVERB_PUBLIC_SCHEME'),
        ],
    ],

    // Proxies confiáveis (balanceador): `*` ou IPs/CIDRs separados por vírgula. Vazio = nenhum.
    'trusted_proxies' => env('ANE_TRUSTED_PROXIES'),

    // /api/health (D-89): atraso máximo tolerado (s) do job mais antigo de cada fila e do batimento do scheduler.
    'health' => [
        'queue_lag_s' => ['turns' => 60, 'deliveries' => 120, 'media' => 300, 'knowledge' => 900, 'default' => 900],
        'scheduler_stale_s' => 180,
    ],
];
