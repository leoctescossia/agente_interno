<?php

namespace App\Domain\Media;

use App\Domain\Ai\Workflows\WorkflowRepository;
use App\Domain\Conversation\Models\Conversation;
use App\Domain\Conversation\Models\Message;
use App\Domain\Conversation\Models\MessageAttachment;
use App\Domain\Llm\LlmCallContext;
use App\Domain\Llm\LlmException;
use App\Domain\Llm\LlmGateway;
use App\Domain\Llm\Models\LlmCall;
use App\Domain\Media\Audio\AudioTypeDetector;
use App\Domain\Media\Audio\VoiceMessage;
use App\Domain\Media\Consensus\MediaConsensus;
use App\Domain\Media\Fetch\AttachmentFetcher;
use App\Domain\Media\Fetch\FetchFailed;
use App\Domain\Media\Image\HeicConverter;
use App\Domain\Media\Image\ImageToolkit;
use App\Domain\Media\Image\MetadataStripper;
use App\Domain\Media\Models\MediaAnalysis;
use App\Domain\Media\Pdf\PdfToolkit;
use App\Domain\Media\Quality\ProblemConsolidator;
use App\Domain\Media\Quality\QualityMetrics;
use App\Domain\Media\Validation\DocumentValidator;
use App\Domain\Media\Vision\CustomDocumentTypes;
use App\Domain\Media\Vision\ExtractionSchemaRepository;
use App\Domain\Media\Vision\VisionClassifier;
use App\Domain\Media\Vision\VisionExtractor;
use App\Domain\Support\Parameters\ParameterSnapshot;
use App\Domain\Tenancy\TenantContext;
use App\Domain\Webhooks\Models\TeamWebhook;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Pipeline de mídia (RESPOSTAS_E_ANALISES Parte B), por anexo:
 * obter → deduplicar → tipo real → sanitizar → unidades (imagem/páginas) → métricas → classificar →
 * extrair (por documento) → cruzar com texto do PDF → 2ª passada → validar → problemas → persistir.
 *
 * Grava SÓ message_attachments e media_analyses; nunca o estado da conversa (quem aplica é o turno).
 * Retomável: classificação e extração já gravadas não são refeitas (não paga duas vezes).
 */
final class MediaPipeline
{
    private const FINAL = ['analyzed', 'rejected', 'purged', 'failed'];

    private const AUDIO = 'audio';

    /** Dados da fatura que qualquer cliente sabe dizer; os técnicos nunca são perguntados. */
    private const ASKABLE = ['titular_nome', 'endereco'];

    private const DOCUMENT_TYPES = ['fatura_energia', 'documento_identidade'];

    private const INVOICE_KEYWORDS = ['kwh', 'unidade consumidora', 'vencimento', 'consumo', 'distribuidora', 'tarifa', 'leitura'];

    public function __construct(
        private readonly TenantContext $tenants,
        private readonly AttachmentFetcher $fetcher,
        private readonly FileTypeDetector $detector,
        private readonly MetadataStripper $stripper,
        private readonly ImageToolkit $images,
        private readonly HeicConverter $heic,
        private readonly PdfToolkit $pdfs,
        private readonly QualityMetrics $metrics,
        private readonly VisionClassifier $classifier,
        private readonly VisionExtractor $extractor,
        private readonly ExtractionSchemaRepository $schemas,
        private readonly DocumentValidator $validator,
        private readonly ProblemConsolidator $problems,
        private readonly WorkflowRepository $workflows,
        private readonly AudioTypeDetector $audio,
        private readonly LlmGateway $llm,
    ) {}

    public function process(MessageAttachment $attachment): void
    {
        if (in_array($attachment->status, self::FINAL, true)) {
            return;
        }
        $started = hrtime(true);
        $conversation = Conversation::query()->findOrFail($attachment->conversation_id);
        [$params, $documents] = $this->flowConfig($conversation);

        try {
            $bytes = $this->obtain($attachment);

            $audio = $this->audio->detect($bytes, $attachment->kind === self::AUDIO);
            if ($audio !== null) {
                $this->transcribe($attachment, $bytes, $audio);

                return;
            }

            if ($this->reuseDuplicate($attachment)) {
                return;
            }

            $mime = $this->detector->detect($bytes) ?? throw new MediaProblem(MediaProblem::FORMATO);
            $attachment->update(['detected_mime' => $mime]);

            $units = $this->units($bytes, $mime);
            $this->analyze($attachment, $units, $params, $documents, $started);
            $attachment->update(['status' => 'analyzed', 'problem' => null]);
        } catch (MediaProblem $problem) {
            $this->reject($attachment, $problem, $started);
        }
    }

    /** Depois de esgotar as tentativas (modelo fora, download falhando): registra a falha para o fluxo. */
    public function fail(MessageAttachment $attachment, Throwable $error): void
    {
        if (self::isVoice($attachment)) {
            VoiceMessage::write($attachment, null);
            $attachment->update(['status' => 'failed', 'error' => mb_substr($error->getMessage(), 0, 1000)]);

            return;
        }
        MediaAnalysis::query()->updateOrCreate(['attachment_id' => $attachment->id, 'page' => 1], [
            'conversation_id' => $attachment->conversation_id,
            'pipeline_version' => (string) config('ane.media.pipeline_version'),
            'status' => MediaAnalysis::REJECTED,
            'problems' => [],
            'signals' => ['falha_analise' => true],
        ]);
        $attachment->update(['status' => 'failed', 'error' => mb_substr($error->getMessage(), 0, 1000)]);
    }

    /**
     * Parâmetros do fluxo da conversa e a configuração por documento do nó Mídia (sem fluxo: padrões,
     * todos os campos do tipo).
     *
     * @return array{0: ParameterSnapshot, 1: array<string, mixed>}
     */
    private function flowConfig(Conversation $conversation): array
    {
        $version = $this->workflows->versionFor($conversation);

        return [$this->workflows->parameters($version), $this->workflows->mediaConfig($version)];
    }

    /** Baixa pelo link principal; se ele falhar, pelo reserva (o original da Meta, D-157). */
    private function download(MessageAttachment $attachment, string $url): string
    {
        $token = TeamWebhook::query()->whereIn('api_client_id', Conversation::query()->whereKey($attachment->conversation_id)->select('api_client_id'))->first()?->meta_token;
        $fallback = $attachment->fallback_url;
        try {
            return $this->fetcher->fetch($url, $token);
        } catch (FetchFailed|MediaProblem $e) {
            if ($fallback === null || (AttachmentFetcher::isMeta($fallback) && $token === null) || ($e instanceof MediaProblem && $e->problem === MediaProblem::GRANDE)) {
                throw $e;
            }

            return $this->fetcher->fetch($fallback, $token);
        }
    }

    private function obtain(MessageAttachment $attachment): string
    {
        // O disco do próprio anexo (pode ser anterior à troca de ANE_MEDIA_DISK); novos vão para o disco atual.
        $diskName = (string) ($attachment->storage_disk ?? config('ane.media.disk'));
        $disk = Storage::disk($diskName);

        if ($attachment->storage_path !== null && $disk->exists($attachment->storage_path)) {
            $bytes = (string) $disk->get($attachment->storage_path);
        } elseif ($attachment->source_url !== null) {
            $bytes = $this->download($attachment, $attachment->source_url);
        } else {
            throw new MediaProblem(MediaProblem::CORROMPIDO, 'sem_arquivo');
        }

        if (strlen($bytes) > (int) config('ane.media.max_download_bytes')) {
            throw new MediaProblem(MediaProblem::GRANDE);
        }

        if ($attachment->stored_at === null) {
            // Hash do arquivo RECEBIDO (calculado na ingestão para multipart; aqui para URL).
            // Nunca do arquivo guardado, que é a versão sem metadados.
            $sha = $attachment->sha256 ?? hash('sha256', $bytes);
            $mime = $this->detector->detect($bytes);
            $path = $attachment->storage_path ?? $this->tenants->id().'/'.now()->format('Y/m').'/'.$sha;
            $disk->put($path, $this->sanitizedForStorage($bytes, $mime));
            $attachment->update([
                'sha256' => $sha, 'size' => strlen($bytes), 'storage_disk' => $diskName, 'storage_path' => $path,
                'stored_at' => now(), 'purge_after' => now()->addDays((int) config('ane.media.retention_days')), 'status' => 'stored',
            ]);
        }

        return $bytes;
    }

    /**
     * O arquivo guardado não carrega EXIF/GPS: JPEG/PNG sem metadados (sem perda) e HEIC convertido
     * para JPEG sem metadados (o HEIC de celular costuma trazer localização). O hash é o do arquivo recebido.
     */
    private function sanitizedForStorage(string $bytes, ?string $mime): string
    {
        if ($mime === FileTypeDetector::HEIC) {
            try {
                return $this->stripper->strip($this->heic->toJpeg($bytes), FileTypeDetector::JPEG);
            } catch (MediaProblem) {
                return $bytes; // sem conversor: a análise vai rejeitar como formato não suportado
            }
        }

        return $mime !== null ? $this->stripper->strip($bytes, $mime) : $bytes;
    }

    /** Mesmo arquivo (sha256) já analisado nesta conversa pela mesma versão do pipeline: reaproveita. */
    private function reuseDuplicate(MessageAttachment $attachment): bool
    {
        $original = MessageAttachment::query()
            ->where('conversation_id', $attachment->conversation_id)
            ->where('sha256', $attachment->sha256)
            ->where('status', 'analyzed')
            ->whereKeyNot($attachment->id)
            ->oldest()
            ->first();
        if ($original === null) {
            return false;
        }

        $analyses = MediaAnalysis::query()->where('attachment_id', $original->id)
            ->where('pipeline_version', (string) config('ane.media.pipeline_version'))->get();
        if ($analyses->isEmpty()) {
            return false;
        }

        foreach ($analyses as $analysis) {
            MediaAnalysis::create([
                ...$analysis->only(['page', 'pipeline_version', 'status', 'classification', 'classification_confidence', 'document_subtype',
                    'side', 'fields', 'validations', 'quality', 'problems', 'text_layer_used']),
                'conversation_id' => $attachment->conversation_id,
                'attachment_id' => $attachment->id,
                'signals' => [...$analysis->signals, 'duplicado' => true],
                'stages' => ['reaproveitada' => true],
                'reused_from_id' => $analysis->id,
            ]);
        }
        $attachment->update(['status' => 'analyzed', 'duplicate_of' => $original->id]);

        return true;
    }

    /** @return list<MediaUnit> */
    private function units(string $bytes, string $mime): array
    {
        if ($mime === FileTypeDetector::PDF) {
            return $this->pdfUnits($bytes);
        }

        if ($mime === FileTypeDetector::HEIC) {
            $bytes = $this->heic->toJpeg($bytes);
        }

        $image = $this->images->load($bytes);
        $low = $this->images->jpeg($image, (int) config('ane.media.low_px'));
        $high = $this->images->jpeg($image, (int) config('ane.media.high_px'));

        return [new MediaUnit(1, $low, fn () => $high, null, $this->metrics->measure($image),
            topLoader: fn () => $this->images->top($this->images->load($bytes), (int) config('ane.media.high_px')))];
    }

    /** @return list<MediaUnit> */
    private function pdfUnits(string $bytes): array
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'anepdf');
        file_put_contents($path, $bytes);

        try {
            $pages = $this->pdfs->info($path)['pages'];
            if ($pages > (int) config('ane.media.max_pages')) {
                throw new MediaProblem(MediaProblem::GRANDE, "$pages páginas");
            }

            $units = [];
            for ($page = 1; $page <= $pages; $page++) {
                $low = $this->pdfs->render($path, $page, (int) config('ane.media.pdf_dpi_low'));
                $high = $this->pdfs->render($path, $page, (int) config('ane.media.pdf_dpi_high'));
                $text = $this->pdfs->text($path, $page);
                $units[] = new MediaUnit($page, $low, fn () => $high, $text !== '' ? $text : null, $this->metrics->measure($this->images->load($low)), true);
            }

            return $units;
        } finally {
            @unlink($path);
        }
    }

    /**
     * @param  list<MediaUnit>  $units
     * @param  array<string, mixed>  $documents  configuração `documentos` do fluxo
     */
    private function analyze(MessageAttachment $attachment, array $units, ParameterSnapshot $params, array $documents, int|float $started): void
    {
        $minConfidence = (float) $params->get('midia.classificacao_confianca_min');
        $custom = CustomDocumentTypes::from($documents);
        $analyses = [];

        foreach ($units as $unit) {
            $analysis = MediaAnalysis::query()->firstOrCreate(
                ['attachment_id' => $attachment->id, 'page' => $unit->page],
                ['conversation_id' => $attachment->conversation_id, 'pipeline_version' => (string) config('ane.media.pipeline_version'), 'status' => 'processing'],
            );

            if (! isset($analysis->stages['classificacao'])) {
                $context = new LlmCallContext($attachment->conversation_id, null, $analysis->id);
                $readings = [];
                $classification = $this->classifier->classify($unit->low, 'low', $context, $custom);
                if ($classification['confianca'] < $minConfidence) {
                    $classification = $this->classifier->classify($unit->high(), 'high', $context, $custom);
                }
                $classification = $this->reinforceWithText($classification, $unit->text);
                $readings[] = $classification;

                // Reconferência independente (2–3 leituras): cada leitura extra tem instrução,
                // resolução alta e cacheKey próprios, e o backend vota/consolida a classificação.
                $readingCount = max(1, (int) $params->get('midia.consenso_leituras'));
                for ($i = 1; $i < $readingCount; $i++) {
                    $reading = $this->classifier->classify($unit->high(), 'high', $context, $custom, 'revisor_'.$i);
                    $readings[] = $this->reinforceWithText($reading, $unit->text);
                }
                $consensus = MediaConsensus::classification($readings);
                $classification = $consensus['classification'];

                $analysis->fill([
                    'classification' => $classification['tipo'],
                    'classification_confidence' => $classification['confianca'],
                    'document_subtype' => $classification['subtipo'],
                    'side' => $classification['lado'],
                    'quality' => ['metricas' => $unit->metrics, 'modelo' => $classification['qualidade']],
                    'signals' => [...$analysis->signals, 'texto_instrucional_detectado' => $classification['texto_instrucional_detectado'],
                        'foto_de_tela' => (bool) ($classification['qualidade']['foto_de_tela'] ?? false)],
                    'stages' => [...$analysis->stages, 'classificacao' => $classification, 'classificacao_consenso' => $consensus['meta']],
                ])->save();
            }
            $analyses[$unit->page] = [$analysis, $unit];
        }

        // Extração por DOCUMENTO: páginas de fatura juntas numa chamada; identidade por unidade.
        $invoicePages = array_filter($analyses, fn ($pair) => $pair[0]->classification === 'fatura_energia');
        if ($invoicePages !== []) {
            $this->extractDocument('fatura_energia', array_values($invoicePages), $params, (array) ($documents['fatura_energia'] ?? []));
        }
        foreach ($analyses as $pair) {
            if ($pair[0]->classification === 'documento_identidade') {
                $this->extractDocument('documento_identidade', [$pair], $params, (array) ($documents['identidade'] ?? []));
            }
        }
        // Tipos cadastrados no nó Mídia: as páginas do mesmo tipo no anexo formam um documento.
        foreach ($custom as $key => $definition) {
            $pages = array_filter($analyses, fn ($pair) => $pair[0]->classification === $key);
            if ($pages !== []) {
                $this->extractDocument($key, array_values($pages), $params, ['campos_obrigatorios' => $definition['obrigatorios']], $definition);
            }
        }
        $documentTypes = [...self::DOCUMENT_TYPES, ...array_keys($custom)];

        foreach ($analyses as [$analysis, $unit]) {
            $classification = $analysis->stages['classificacao'];
            $config = isset($custom[(string) $analysis->classification])
                ? ['campos_obrigatorios' => $custom[(string) $analysis->classification]['obrigatorios']]
                : (array) ($documents[$analysis->classification === 'fatura_energia' ? 'fatura_energia' : 'identidade'] ?? []);
            $isPrimary = ! isset($analysis->signals['parte_de']);
            $problems = $this->problems->consolidate(
                $unit->metrics,
                $classification,
                $isPrimary ? ($analysis->fields ?? []) : [],
                $isPrimary && in_array($analysis->classification, $documentTypes, true) ? self::stringList($config['campos_obrigatorios'] ?? []) : [],
                $params,
                array_keys($custom),
                $unit->fromPdf,
            );
            if ($analysis->classification !== null && ! in_array($analysis->classification, $documentTypes, true) && $classification['confianca'] < $minConfidence) {
                $problems[] = MediaProblem::BAIXA_CONFIANCA;
            }

            $validations = $analysis->validations;
            if ($analysis->classification === 'fatura_energia' && $isPrimary) {
                $unread = $this->askableFields($analysis, $problems, $config, (float) $params->get('midia.campo_confianca_min'));
                if ($unread !== []) {
                    $problems = [MediaProblem::LEITURA_PARCIAL];
                }
                $validations['fatura'] = $this->invoiceValidity($analysis, $problems, $config, $minConfidence, $unread);
            }

            $analysis->fill([
                'status' => MediaAnalysis::ANALYZED,
                'problems' => array_values(array_unique($problems)),
                'validations' => $validations,
                'cost_micros' => (int) LlmCall::query()->where('media_analysis_id', $analysis->id)->sum('cost_micros'),
                'duration_ms' => (int) ((hrtime(true) - $started) / 1_000_000),
            ])->save();
        }
    }

    /**
     * @param  list<array{0: MediaAnalysis, 1: MediaUnit}>  $pages
     * @param  array<string, mixed>  $config
     * @param  array{nome: string, descricao: string, campos: array<string, array{descricao: string, tipo: string}>, obrigatorios: list<string>}|null  $custom
     */
    private function extractDocument(string $type, array $pages, ParameterSnapshot $params, array $config, ?array $custom = null): void
    {
        [$primary] = $pages[0];
        foreach (array_slice($pages, 1) as [$other]) {
            $other->update(['signals' => [...$other->signals, 'parte_de' => $primary->id]]);
        }
        if (isset($primary->stages['extracao'])) {
            return;
        }

        $context = new LlmCallContext($primary->conversation_id, null, $primary->id);
        $only = isset($config['campos']) ? self::stringList($config['campos']) : null;
        $images = array_map(fn ($pair) => $pair[1]->high(), $pages);
        $readingCount = max(1, (int) $params->get('midia.consenso_leituras'));
        $readings = [];
        $result = $this->extractor->extract($type, $images, $only, $context, null, $custom);
        $readings[] = $result['campos'];
        for ($i = 1; $i < $readingCount; $i++) {
            $retry = $this->extractor->extract($type, $images, $only, $context, null, $custom, 'revisor_'.$i);
            $readings[] = $retry['campos'];
        }
        // Consenso dos campos entre as leituras independentes (votação + impedimentos conservadores).
        $fieldConsensus = MediaConsensus::fields($readings);
        $fields = $fieldConsensus['fields'];
        $impediments = $fieldConsensus['impedimentos'];

        $text = implode("\n", array_filter(array_map(fn ($pair) => $pair[1]->text, $pages)));
        $usesText = mb_strlen($text) >= (int) config('ane.media.pdf_min_text_chars');
        $definitions = $custom['campos'] ?? $this->schemas->get($type)->definition['campos'];
        // Texto que não traz nenhum dado do documento (ex.: CNH-e) não serve de conferência.
        $usesText = $usesText && $this->validator->textHasData($fields, $definitions, $text);
        if ($usesText) {
            $fields = $this->validator->crossCheck($fields, $definitions, $text, (float) $params->get('midia.fator_divergencia_texto'));
        }

        // Segunda passada: campos obrigatórios ausentes ou duvidosos; sem obrigatórios declarados,
        // só campos LIDOS com confiança baixa (campo que não existe no documento não é relido).
        $passes = $readingCount;
        $declared = isset($config['campos_obrigatorios']);
        $required = $declared ? self::stringList($config['campos_obrigatorios']) : array_keys($fields);
        $minField = (float) $params->get('midia.campo_confianca_min');
        for ($extra = 0; $extra < (int) $params->get('midia.max_passadas'); $extra++) {
            $weak = array_values(array_filter($required, fn ($f) => isset($fields[$f])
                && ($fields[$f]['valor'] === null ? $declared : $fields[$f]['confianca'] < $minField)));
            if ($weak === []) {
                break;
            }
            $focus = 'Releia com atenção SOMENTE estes campos: '.implode(', ', $weak).'.';
            $top = $type === 'fatura_energia' && count($pages) === 1 ? $pages[0][1]->top() : null;
            if ($top !== null) {
                $focus .= ' A segunda imagem é a parte de cima da mesma página, ampliada.';
            }
            $retry = $this->extractor->extract($type, $top !== null ? [...$images, $top] : $images, $weak, $context, $focus, $custom);
            $passes++;
            foreach ($retry['campos'] as $name => $field) {
                // Impedimento já confirmado pelo consenso não é apagado/trocado por uma nova leitura.
                if (in_array($name, DocumentImpediments::CAMPOS, true)
                    && DocumentImpediments::fromFields([$name => $fields[$name] ?? null], true) !== []) {
                    continue;
                }
                if ($usesText) {
                    $field = $this->validator->crossCheck([$name => $field], $definitions, $text, (float) $params->get('midia.fator_divergencia_texto'))[$name];
                }
                if ($field['valor'] !== null && $field['confianca'] > ($fields[$name]['confianca'] ?? 0)) {
                    $fields[$name] = $field;
                }
            }
        }
        $isInvoice = $type === 'fatura_energia';
        if ($isInvoice) {
            $fields = $this->confirmLowIncome($type, $fields, $images, $context, $custom);
            if (! DocumentImpediments::isLowIncome(DocumentImpediments::value($fields, DocumentImpediments::BAIXA_RENDA))) {
                $impediments = array_values(array_diff($impediments, [DocumentImpediments::BAIXA_RENDA]));
            }
            $impediments = DocumentImpediments::order([
                ...$impediments,
                ...DocumentImpediments::fromFields($fields, true),
            ]);
        }

        $maxAge = $params->get('fatura.idade_max_meses');
        $primary->update([
            'fields' => $fields,
            'validations' => $custom !== null ? $this->validator->validateCustom($fields, $custom['campos']) : $this->validator->validate($type, $fields, now(), $maxAge !== null ? (int) $maxAge : null),
            'text_layer_used' => $usesText,
            'passes' => $passes,
            'signals' => $isInvoice ? [...$primary->signals, 'impedimentos' => $impediments] : $primary->signals,
            'stages' => [...$primary->stages,
                'extracao' => [
                    'schema_version' => $result['schema_version'],
                    'passadas' => $passes,
                    'consenso' => [...$fieldConsensus['meta'], 'impedimentos' => $impediments],
                ],
                ...($isInvoice ? ['impedimentos' => ['motivos' => $impediments]] : []),
            ],
        ]);
    }

    /**
     * Recusar um cliente custa caro (D-169): quando a classe lida da conta não comprova o benefício, uma segunda
     * leitura precisa achá-lo de novo, senão a indicação é descartada (o modelo já inventou "Desconto Social").
     *
     * @param  array<string, array<string, mixed>>  $fields
     * @param  list<string>  $images
     * @param  array<string, mixed>|null  $custom
     * @return array<string, array<string, mixed>>
     */
    private function confirmLowIncome(string $type, array $fields, array $images, LlmCallContext $context, ?array $custom): array
    {
        $name = DocumentImpediments::BAIXA_RENDA;
        $value = DocumentImpediments::value($fields, $name);
        $class = DocumentImpediments::value($fields, 'classe');
        if (! DocumentImpediments::isLowIncome($value)) {
            // A classe sozinha basta ("RESIDENCIAL / Tarifa Social"), mesmo que o campo próprio venha vazio.
            return DocumentImpediments::isLowIncomeClass($class)
                ? [...$fields, $name => [...$fields['classe'], 'valor' => "Baixa renda pela classe: $class"]]
                : $fields;
        }
        if (DocumentImpediments::statesDiscountAmount((string) $value)) {
            return $fields;
        }
        if (! DocumentImpediments::isFootnoteOnNormalClass((string) $value, $class)) {
            // Sem classe lida não há o que contradiga a indicação: vale a recusa.
            if ($class === null || DocumentImpediments::isLowIncomeClass($class)) {
                return $fields;
            }
            $again = $this->extractor->extract($type, $images, [$name], $context,
                'Confira de novo se ESTA conta tem o benefício ativo (classe ou item de desconto). Copie o trecho exatamente como está impresso; se não houver, devolva null.',
                $custom, 'confirmacao')['campos'];
            if (DocumentImpediments::isLowIncome(DocumentImpediments::value($again, $name))) {
                return $fields;
            }
        }

        return [...$fields, $name => ['valor' => null, 'confianca' => 0.0, 'legivel' => false]];
    }

    /**
     * @param  array<string, mixed>  $classification
     * @return array<string, mixed>
     */
    private function reinforceWithText(array $classification, ?string $text): array
    {
        if ($text === null) {
            return $classification;
        }
        $lower = mb_strtolower($text);
        $hits = count(array_filter(self::INVOICE_KEYWORDS, fn ($k) => str_contains($lower, $k)));

        if ($classification['tipo'] === 'fatura_energia' && $hits >= 2) {
            $classification['confianca'] = min(1.0, $classification['confianca'] + 0.1);
        } elseif ($classification['tipo'] === 'fatura_energia' && $hits === 0 && mb_strlen($text) > 200) {
            $classification['confianca'] = max(0.0, $classification['confianca'] - 0.2);
        }

        return $classification;
    }

    /**
     * Fatura boa em que só faltou ler o que o cliente sabe dizer (D-159). Vazio = não é o caso: ou está
     * tudo lido, ou o problema é do arquivo (foto ruim, cortada, sem o valor) e cabe pedir outro.
     *
     * @param  list<string>  $problems
     * @param  array<string, mixed>  $config
     * @return list<string>
     */
    private function askableFields(MediaAnalysis $analysis, array $problems, array $config, float $minField): array
    {
        $read = fn (string $f): bool => ($analysis->fields[$f]['valor'] ?? null) !== null && (float) ($analysis->fields[$f]['confianca'] ?? 0) >= $minField;
        $unread = array_values(array_filter(self::stringList($config['campos_obrigatorios'] ?? []), fn (string $f) => ! $read($f)));
        $fileIsBad = array_diff($problems, [MediaProblem::INCOMPLETO, MediaProblem::BAIXA_CONFIANCA]) !== [];
        $tooOld = ($analysis->validations['idade_fatura']['ok'] ?? true) === false;

        return $fileIsBad || $tooOld || ! $read('valor_total') || array_diff($unread, self::ASKABLE) !== [] ? [] : $unread;
    }

    /**
     * @param  list<string>  $problems
     * @param  array<string, mixed>  $config
     * @param  list<string>  $unread  campos a confirmar com o cliente, que não invalidam a fatura
     * @return array{valida: bool, motivos: list<string>, a_confirmar?: list<string>}
     */
    private function invoiceValidity(MediaAnalysis $analysis, array $problems, array $config, float $minConfidence, array $unread = []): array
    {
        $reasons = [];
        if ((float) $analysis->classification_confidence < $minConfidence) {
            $reasons[] = 'classificacao_incerta';
        }
        foreach ((array) ($config['campos_obrigatorios'] ?? []) as $field) {
            if (($analysis->fields[$field]['valor'] ?? null) === null && ! in_array($field, $unread, true)) {
                $reasons[] = "campo_ausente:$field";
            }
        }
        foreach (array_intersect($problems, MediaProblem::BLOCKING) as $problem) {
            $reasons[] = "problema:$problem";
        }
        if (($analysis->validations['idade_fatura']['ok'] ?? true) === false) {
            $reasons[] = 'fatura_antiga';
        }

        return ['valida' => $reasons === [], 'motivos' => array_values(array_unique($reasons)), ...($unread !== [] ? ['a_confirmar' => $unread] : [])];
    }

    /**
     * Lista de nomes vinda do YAML do fluxo (ignora o que não for texto).
     *
     * @return list<string>
     */
    private static function stringList(mixed $value): array
    {
        return array_values(array_filter((array) $value, 'is_string'));
    }

    private static function isVoice(MessageAttachment $attachment): bool
    {
        return $attachment->kind === self::AUDIO || str_starts_with((string) $attachment->detected_mime, 'audio/');
    }

    /**
     * Mensagem de voz (D-158): vira texto na própria mensagem, sem análise de documento.
     *
     * @param  array{mime: string, extension: string}  $type
     */
    private function transcribe(MessageAttachment $attachment, string $bytes, array $type): void
    {
        $attachment->update(['detected_mime' => $type['mime']]);
        if (strlen($bytes) > (int) config('ane.media.audio.max_bytes')) {
            throw new MediaProblem(MediaProblem::GRANDE, 'audio');
        }
        $turnId = Message::query()->whereKey($attachment->message_id)->value('turn_id');
        try {
            $response = $this->llm->transcribe($bytes, 'audio.'.$type['extension'], new LlmCallContext($attachment->conversation_id, $turnId));
        } catch (LlmException $e) {
            // 400: o provedor não conseguiu abrir este áudio. Repetir não adianta.
            throw $e->httpStatus === 400 ? new MediaProblem(MediaProblem::CORROMPIDO, 'audio') : $e;
        }
        if ($response->text === '') {
            throw new MediaProblem(MediaProblem::ILEGIVEL, 'audio sem fala');
        }
        VoiceMessage::write($attachment, $response->text);
        $attachment->update(['status' => 'analyzed', 'problem' => null]);
    }

    private function reject(MessageAttachment $attachment, MediaProblem $problem, int|float $started): void
    {
        if (self::isVoice($attachment)) {
            VoiceMessage::write($attachment, null);
            $attachment->update(['status' => 'rejected', 'problem' => $problem->problem]);

            return;
        }
        MediaAnalysis::query()->updateOrCreate(['attachment_id' => $attachment->id, 'page' => 1], [
            'conversation_id' => $attachment->conversation_id,
            'pipeline_version' => (string) config('ane.media.pipeline_version'),
            'status' => MediaAnalysis::REJECTED,
            'problems' => [$problem->problem],
            'signals' => ['detalhe' => $problem->getMessage()],
            'duration_ms' => (int) ((hrtime(true) - $started) / 1_000_000),
        ]);
        $attachment->update(['status' => 'rejected', 'problem' => $problem->problem]);
    }
}
