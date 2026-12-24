<?php

namespace App\Domain\Ai\Workflows;

use App\Domain\Tenancy\TenantContext;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Validation\ValidationException;

/**
 * Imagens que o fluxo envia ao cliente (nó Transformar → atribuição "imagem"), ex.: foto de exemplo
 * de como fotografar a fatura. Ficam no disco de mídia por tenant, com nome pelo conteúdo
 * (`<sha256[0..24]>.<ext>`), e são servidas por URL assinada sem validade: o integrador baixa e envia
 * ao cliente. Não são dados de cliente (não entram na purga de anexos).
 */
final class FlowImages
{
    public const MIMES = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];

    public const MAX_BYTES = 5 * 1024 * 1024;

    /** Token da imagem dentro das mensagens do turno (`RunState::$drafts`), até virar mensagem de saída. */
    public const TOKEN = '[[imagem:%s]]';

    public function __construct(private readonly TenantContext $tenants) {}

    /** @throws ValidationException */
    public function store(UploadedFile $file): string
    {
        $mime = (string) $file->getMimeType();
        if (! isset(self::MIMES[$mime]) || $file->getSize() > self::MAX_BYTES) {
            throw ValidationException::withMessages(['imagem' => 'Envie uma imagem JPG, PNG ou WebP de até 5 MB.']);
        }
        $bytes = (string) file_get_contents($file->getRealPath());
        $key = substr(hash('sha256', $bytes), 0, 24).'.'.self::MIMES[$mime];
        $this->disk()->put($this->path($this->tenants->id(), $key), $bytes);

        return $key;
    }

    /** Grava uma imagem que veio com o código. Recusa se o conteúdo não for o da chave. */
    public function put(string $key, string $bytes): bool
    {
        return self::validKey($key) && str_starts_with(hash('sha256', $bytes), pathinfo($key, PATHINFO_FILENAME))
            && $this->disk()->put($this->path($this->tenants->id(), $key), $bytes);
    }

    public function get(string $key): ?string
    {
        return $this->exists($key) ? $this->disk()->get($this->path($this->tenants->id(), $key)) : null;
    }

    public function exists(string $key): bool
    {
        return self::validKey($key) && $this->disk()->exists($this->path($this->tenants->id(), $key));
    }

    public static function validKey(string $key): bool
    {
        return preg_match('/^[0-9a-f]{24}\.(jpg|png|webp)$/', $key) === 1;
    }

    public static function mime(string $key): string
    {
        return (string) array_search(pathinfo($key, PATHINFO_EXTENSION), self::MIMES, true);
    }

    /** URL assinada, sem validade, para o integrador baixar a imagem. */
    public function url(string $key): string
    {
        return URL::signedRoute('flow.image', ['tenant' => $this->tenants->id(), 'file' => $key]);
    }

    public static function token(string $key): string
    {
        return sprintf(self::TOKEN, $key);
    }

    /** Chave da imagem se a mensagem for um token de imagem; senão null. */
    public static function fromToken(string $text): ?string
    {
        return preg_match('/^\[\[imagem:([0-9a-f]{24}\.(?:jpg|png|webp))\]\]$/', trim($text), $m) === 1 ? $m[1] : null;
    }

    /** Texto da mensagem para histórico e revisão: a imagem vira uma descrição. */
    public static function describe(string $content): string
    {
        return self::fromToken($content) !== null ? '[imagem de exemplo enviada pelo fluxo]' : $content;
    }

    public function path(string $tenantId, string $key): string
    {
        return "saida/$tenantId/$key";
    }

    public function disk(): Filesystem
    {
        return Storage::disk((string) config('ane.media.disk'));
    }
}
