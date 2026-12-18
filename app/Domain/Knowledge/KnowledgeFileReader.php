<?php

namespace App\Domain\Knowledge;

use App\Domain\Ai\Chat\ChatCallContext;
use App\Domain\Ai\Chat\ChatGateway;
use App\Domain\Ai\Chat\ChatMessage;
use App\Domain\Ai\Chat\ChatRequest;
use App\Domain\Ai\Providers\Models\ProviderModel;
use App\Domain\Llm\LlmException;
use App\Domain\Media\FileTypeDetector;
use App\Domain\Media\Image\HeicConverter;
use App\Domain\Media\Image\ImageToolkit;
use App\Domain\Media\MediaProblem;
use App\Domain\Media\Pdf\PdfToolkit;
use InvalidArgumentException;

/**
 * Lê um arquivo anexado à base de conhecimento (D-128) e devolve o texto em Markdown, que é o
 * que os agentes consultam. PDF com texto: usa a camada de texto. Página escaneada ou imagem:
 * um modelo com visão do painel transcreve (e descreve o layout, útil para faturas e documentos).
 * Com `mask`, tudo passa pelo modelo, que troca dados pessoais por marcadores.
 */
final class KnowledgeFileReader
{
    public const METHOD_TEXT = 'texto_do_pdf';

    public const METHOD_MODEL = 'leitura_por_modelo';

    public const METHOD_MIXED = 'misto';

    public function __construct(
        private readonly FileTypeDetector $detector,
        private readonly ImageToolkit $images,
        private readonly HeicConverter $heic,
        private readonly PdfToolkit $pdfs,
        private readonly ChatGateway $gateway,
    ) {}

    /** Tipo aceito pelos magic bytes (null se não for PDF nem imagem suportada). */
    public function kind(string $bytes): ?string
    {
        $mime = $this->detector->detect($bytes);

        return in_array($mime, [FileTypeDetector::PDF, FileTypeDetector::JPEG, FileTypeDetector::PNG, FileTypeDetector::WEBP, FileTypeDetector::HEIC], true) ? $mime : null;
    }

    /**
     * @return array{content: string, pages: int, read: int, method: string, cost: int}
     *
     * @throws InvalidArgumentException|LlmException
     */
    public function read(string $bytes, string $title, string $category, ?ProviderModel $model, bool $mask): array
    {
        $mime = $this->kind($bytes) ?? throw new InvalidArgumentException('Envie um PDF ou uma imagem (JPG, PNG, WEBP, HEIC).');

        try {
            if ($mime !== FileTypeDetector::PDF) {
                $jpeg = $this->jpeg($mime === FileTypeDetector::HEIC ? $this->heic->toJpeg($bytes) : $bytes);
                [$text, $cost] = $this->transcribe($this->requireModel($model), [[1, $jpeg, '']], $title, $category, $mask);

                return ['content' => $text, 'pages' => 1, 'read' => 1, 'method' => self::METHOD_MODEL, 'cost' => $cost];
            }

            return $this->readPdf($bytes, $title, $category, $model, $mask);
        } catch (MediaProblem $e) {
            throw new InvalidArgumentException('Não consegui abrir o arquivo ('.$e->getMessage().').');
        }
    }

    /**
     * @return array{content: string, pages: int, read: int, method: string, cost: int}
     */
    private function readPdf(string $bytes, string $title, string $category, ?ProviderModel $model, bool $mask): array
    {
        $tmp = (string) tempnam(sys_get_temp_dir(), 'kbpdf');
        file_put_contents($tmp, $bytes);
        try {
            $total = $this->pdfs->info($tmp)['pages'];
            $read = min($total, (int) config('ane.knowledge.max_file_pages'));
            $minChars = (int) config('ane.knowledge.min_text_chars_per_page');

            /** @var array<int, string> $parts */
            $parts = [];
            /** @var list<array{0: int, 1: string, 2: string}> $toModel */
            $toModel = [];
            for ($page = 1; $page <= $read; $page++) {
                $text = $this->pdfs->text($tmp, $page);
                if (! $mask && mb_strlen(preg_replace('/\s+/u', '', $text) ?? '') >= $minChars) {
                    $parts[$page] = $text;
                } else {
                    $toModel[] = [$page, $this->jpeg($this->pdfs->render($tmp, $page, (int) config('ane.knowledge.read_dpi'))), $text];
                }
            }
        } finally {
            @unlink($tmp);
        }

        $cost = 0;
        if ($toModel !== []) {
            $model = $this->requireModel($model);
            foreach (array_chunk($toModel, max(1, (int) config('ane.knowledge.pages_per_call'))) as $batch) {
                [$text, $spent] = $this->transcribe($model, $batch, $title, $category, $mask);
                $parts[$batch[0][0]] = $text;
                $cost += $spent;
            }
        }
        ksort($parts);

        $content = $read === 1 ? (string) reset($parts) : implode("\n\n", array_map(
            fn (int $page, string $text) => "<!-- página $page -->\n".trim($text), array_keys($parts), $parts));
        if ($read < $total) {
            $content .= "\n\n(Arquivo com $total páginas: só as $read primeiras foram lidas.)";
        }
        $method = $toModel === [] ? self::METHOD_TEXT : (count($toModel) === $read ? self::METHOD_MODEL : self::METHOD_MIXED);

        return ['content' => trim($content), 'pages' => $total, 'read' => $read, 'method' => $method, 'cost' => $cost];
    }

    /**
     * @param  list<array{0: int, 1: string, 2: string}>  $pages  [número, jpeg, texto do PDF]
     * @return array{0: string, 1: int}
     *
     * @throws LlmException
     */
    private function transcribe(ProviderModel $model, array $pages, string $title, string $category, bool $mask): array
    {
        $hint = [];
        foreach ($pages as [$number, , $text]) {
            if (trim($text) !== '') {
                $hint[] = "Texto extraído da página $number (pode estar incompleto ou fora de ordem):\n".mb_substr(trim($text), 0, 6000);
            }
        }
        $numbers = implode(', ', array_column($pages, 0));
        $request = new ChatRequest(
            system: self::instructions($mask),
            messages: [ChatMessage::user(
                "Documento: \"$title\" (categoria `$category`). Páginas nesta parte: $numbers.\n\n".implode("\n\n", $hint),
                array_map(fn (array $p) => ['data_uri' => 'data:image/jpeg;base64,'.base64_encode($p[1]), 'detail' => 'high'], $pages),
            )],
            maxOutputTokens: 8000,
        );
        $result = $this->gateway->chat($model, $request, new ChatCallContext('conhecimento.leitura_arquivo', 'conhecimento'));
        $text = trim($result->text);
        if ($text === '') {
            throw new LlmException('O modelo não devolveu texto ao ler o arquivo.', retryable: true);
        }

        return [$text, (int) $result->costMicros];
    }

    private static function instructions(bool $mask): string
    {
        $out = <<<'TXT'
            Você transcreve arquivos para a base de conhecimento de uma empresa. Agentes de atendimento vão consultar o seu texto para responder clientes,
            então ele precisa ser fiel, completo e fácil de buscar.

            - Transcreva TODO o conteúdo legível, na ordem de leitura, em Markdown: títulos com #, listas, e tabelas como tabelas Markdown.
            - Não resuma, não invente e não corrija valores. O que estiver ilegível vira [ilegível].
            - Se for um documento de modelo ou exemplo (fatura de energia, conta, documento de identidade, formulário), comece com uma seção
              "## Como é este documento" descrevendo o layout: que tipo de documento é, onde fica cada campo (nome, número, datas, valores,
              códigos, consumo, unidade consumidora…), como reconhecer, e depois transcreva os campos com os rótulos que aparecem.
            - Se houver várias páginas, comece cada uma com "<!-- página N -->".
            - Responda só com o Markdown, sem comentários antes ou depois.
            TXT;
        if ($mask) {
            $out .= "\n".<<<'TXT'
                - DADOS PESSOAIS: troque por marcadores os dados de pessoas reais: nome → [NOME], CPF → [CPF], RG → [RG], data de nascimento →
                  [DATA DE NASCIMENTO], endereço → [ENDEREÇO], telefone → [TELEFONE], e-mail → [E-MAIL], filiação → [FILIAÇÃO], número de
                  documento, de cliente ou de instalação → [NÚMERO], assinatura → [ASSINATURA], foto → [FOTO]. Mantenha os rótulos, o
                  formato (ex.: "CPF: [CPF] (11 dígitos, 000.000.000-00)") e os dados que não são pessoais (empresa, tarifas, textos padrão).
                TXT;
        }

        return $out;
    }

    private function jpeg(string $bytes): string
    {
        return $this->images->jpeg($this->images->load($bytes), 2000, 88);
    }

    private function requireModel(?ProviderModel $model): ProviderModel
    {
        if ($model === null || ! $model->caps()->vision) {
            throw new InvalidArgumentException('Escolha um modelo que leia imagens para ler este arquivo (páginas escaneadas ou imagens).');
        }

        return $model;
    }
}
