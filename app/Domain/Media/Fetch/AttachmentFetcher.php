<?php

namespace App\Domain\Media\Fetch;

use App\Domain\Media\MediaProblem;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/**
 * Download do anexo com timeout, limite de tamanho, IP fixado (sem DNS rebinding) e
 * redirecionamentos revalidados um a um.
 */
final class AttachmentFetcher
{
    public function __construct(private readonly SsrfGuard $guard) {}

    /** Arquivos do WhatsApp na Meta: exigem o token da conta, e o token só vai para este endereço. */
    public const META_HOST = 'lookaside.fbsbx.com';

    public static function isMeta(string $url): bool
    {
        return strtolower((string) parse_url($url, PHP_URL_HOST)) === self::META_HOST;
    }

    public function fetch(string $url, ?string $metaToken = null): string
    {
        $max = (int) config('ane.media.max_download_bytes');

        for ($hop = 0; $hop <= (int) config('ane.media.max_redirects'); $hop++) {
            $target = $this->guard->check($url);

            try {
                $response = Http::timeout((int) config('ane.media.download_timeout_s'))
                    ->connectTimeout((int) config('ane.media.connect_timeout_s'))
                    ->withOptions([
                        'allow_redirects' => false,
                        'curl' => [CURLOPT_RESOLVE => ["{$target['host']}:{$target['port']}:{$target['ip']}"]],
                        'on_headers' => function ($response) use ($max): void {
                            if ((int) $response->getHeaderLine('Content-Length') > $max) {
                                throw new MediaProblem(MediaProblem::GRANDE, 'content_length');
                            }
                        },
                        'progress' => function ($total, $downloaded) use ($max): void {
                            if ($downloaded > $max) {
                                throw new MediaProblem(MediaProblem::GRANDE, 'download');
                            }
                        },
                    ])
                    ->when($metaToken !== null && str_starts_with(strtolower($url), 'https://') && self::isMeta($url), fn ($request) => $request->withToken((string) $metaToken))
                    ->get($url);
            } catch (ConnectionException $e) {
                $previous = $e->getPrevious();
                while ($previous !== null && ! $previous instanceof MediaProblem) {
                    $previous = $previous->getPrevious();
                }
                throw $previous ?? new FetchFailed('falha de conexão: '.$e->getMessage());
            }

            if ($response->redirect()) {
                $url = (string) $response->header('Location');

                continue;
            }
            if (! $response->successful()) {
                throw new FetchFailed('HTTP '.$response->status(), retryable: $response->serverError() || $response->status() === 429);
            }

            $body = $response->body();
            if (strlen($body) > $max) {
                throw new MediaProblem(MediaProblem::GRANDE, 'download');
            }

            return $body;
        }

        throw new MediaProblem(MediaProblem::CORROMPIDO, 'redirecionamentos_demais');
    }
}
