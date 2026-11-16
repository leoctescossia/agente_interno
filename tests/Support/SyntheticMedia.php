<?php

namespace Tests\Support;

use GdImage;
use Illuminate\Support\Facades\Process;

/**
 * Gerador de mídia SINTÉTICA para os testes (§16 do prompt: nunca documentos reais no repositório).
 * Todos os dados são fictícios.
 */
final class SyntheticMedia
{
    /** Cartão de documento fotografado sobre uma mesa: fundo cinza, cartão claro, texto e linhas. */
    public static function card(array $lines = ['DOCUMENTO FICTICIO', 'NOME: MARIA DE TESTE', 'CPF: 529.982.247-25'], int $w = 900, int $h = 600): GdImage
    {
        $img = imagecreatetruecolor($w, $h);
        imagefill($img, 0, 0, imagecolorallocate($img, 110, 110, 115));
        imagefilledrectangle($img, 60, 60, $w - 60, $h - 60, imagecolorallocate($img, 228, 226, 220));
        $ink = imagecolorallocate($img, 20, 20, 30);
        imagerectangle($img, 80, 80, 260, 300, $ink); // "foto"
        for ($i = 0; $i < 12; $i++) {
            imageline($img, 300, 100 + $i * 30, $w - 100, 100 + $i * 30, imagecolorallocate($img, 150, 150, 160));
        }
        foreach ($lines as $i => $line) {
            imagestring($img, 5, 300, 110 + $i * 40, $line, $ink);
            imagestring($img, 5, 301, 110 + $i * 40, $line, $ink);
        }

        return $img;
    }

    public static function blurred(GdImage $img, int $passes = 40): GdImage
    {
        $small = imagescale($img, (int) (imagesx($img) / 6), (int) (imagesy($img) / 6));
        $back = imagescale($small, imagesx($img), imagesy($img), IMG_BILINEAR_FIXED);
        for ($i = 0; $i < $passes; $i++) {
            imagefilter($back, IMG_FILTER_GAUSSIAN_BLUR);
        }

        return $back;
    }

    public static function dark(GdImage $img): GdImage
    {
        imagefilter($img, IMG_FILTER_BRIGHTNESS, -175);

        return $img;
    }

    public static function glare(GdImage $img): GdImage
    {
        imagefilledellipse($img, (int) (imagesx($img) * 0.55), (int) (imagesy($img) / 2), (int) (imagesx($img) * 0.7), (int) (imagesy($img) * 0.65), imagecolorallocate($img, 255, 255, 255));

        return $img;
    }

    /** "Selfie": formas coloridas, nada de documento. */
    public static function selfie(): GdImage
    {
        $img = imagecreatetruecolor(600, 800);
        imagefill($img, 0, 0, imagecolorallocate($img, 90, 140, 200));
        imagefilledellipse($img, 300, 350, 320, 420, imagecolorallocate($img, 230, 190, 160));
        imagefilledellipse($img, 240, 300, 40, 25, imagecolorallocate($img, 40, 30, 20));
        imagefilledellipse($img, 360, 300, 40, 25, imagecolorallocate($img, 40, 30, 20));

        return $img;
    }

    public static function jpeg(GdImage $img, int $quality = 90): string
    {
        ob_start();
        imagejpeg($img, null, $quality);

        return (string) ob_get_clean();
    }

    public static function png(GdImage $img, array $textChunks = []): string
    {
        ob_start();
        imagepng($img);
        $png = (string) ob_get_clean();
        foreach ($textChunks as $key => $value) {
            $data = $key."\0".$value;
            $chunk = pack('N', strlen($data)).'tEXt'.$data.pack('N', crc32('tEXt'.$data));
            $png = substr($png, 0, 33).$chunk.substr($png, 33); // logo após o IHDR
        }

        return $png;
    }

    /** JPEG com segmento EXIF contendo Orientation (e um marcador de "GPS" para provar a remoção). */
    public static function jpegWithOrientation(GdImage $img, int $orientation): string
    {
        $jpeg = self::jpeg($img);
        // TIFF little-endian: IFD0 com Orientation (0x0112) e ImageDescription apontando para "GPS-FICTICIO"
        $desc = "GPS-FICTICIO\0";
        $ifd = pack('v', 2)
            .pack('vvVvv', 0x0112, 3, 1, $orientation, 0)
            .pack('vvVV', 0x010E, 2, strlen($desc), 8 + 2 + 24 + 4)
            .pack('V', 0);
        $tiff = 'II'.pack('v', 42).pack('V', 8).$ifd.$desc;
        $app1 = "Exif\0\0".$tiff;
        $segment = "\xFF\xE1".pack('n', strlen($app1) + 2).$app1;

        return substr($jpeg, 0, 2).$segment.substr($jpeg, 2);
    }

    /**
     * PDF com camada de texto (uma página por item; cada página é uma lista de linhas).
     *
     * @param  list<list<string>>  $pages
     */
    public static function textPdf(array $pages): string
    {
        $objects = [];
        $pageRefs = [];
        $objects[3] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>';
        $next = 4;
        foreach ($pages as $lines) {
            $stream = "BT /F1 14 Tf 16 TL 60 780 Td\n";
            foreach ($lines as $line) {
                $text = (string) iconv('UTF-8', 'Windows-1252//TRANSLIT', $line);
                $stream .= '('.addcslashes($text, '()\\').") Tj T*\n";
            }
            $stream .= 'ET';
            $contents = $next++;
            $page = $next++;
            $objects[$contents] = '<< /Length '.strlen($stream)." >>\nstream\n$stream\nendstream";
            $objects[$page] = "<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Resources << /Font << /F1 3 0 R >> >> /Contents $contents 0 R >>";
            $pageRefs[] = "$page 0 R";
        }

        return self::assemble($objects, $pageRefs);
    }

    /**
     * PDF "escaneado": cada página é só uma imagem JPEG (sem camada de texto).
     *
     * @param  list<string>  $jpegs
     */
    public static function scannedPdf(array $jpegs): string
    {
        $objects = [];
        $pageRefs = [];
        $next = 3;
        foreach ($jpegs as $jpeg) {
            [$w, $h] = getimagesizefromstring($jpeg) ?: [600, 400];
            $image = $next++;
            $contents = $next++;
            $page = $next++;
            $objects[$image] = "<< /Type /XObject /Subtype /Image /Width $w /Height $h /ColorSpace /DeviceRGB /BitsPerComponent 8 /Filter /DCTDecode /Length ".strlen($jpeg)." >>\nstream\n$jpeg\nendstream";
            $stream = "q $w 0 0 $h 0 0 cm /Im1 Do Q";
            $objects[$contents] = '<< /Length '.strlen($stream)." >>\nstream\n$stream\nendstream";
            $objects[$page] = "<< /Type /Page /Parent 2 0 R /MediaBox [0 0 $w $h] /Resources << /XObject << /Im1 $image 0 R >> >> /Contents $contents 0 R >>";
            $pageRefs[] = "$page 0 R";
        }

        return self::assemble($objects, $pageRefs);
    }

    public static function canEncryptPdf(): bool
    {
        return Process::run(['sh', '-c', 'command -v qpdf'])->successful();
    }

    public static function encryptedPdf(string $pdf): string
    {
        $in = tempnam(sys_get_temp_dir(), 'pdf');
        $out = $in.'.enc.pdf';
        file_put_contents($in, $pdf);
        Process::run(['qpdf', '--encrypt', 'senha-usuario', 'senha-dono', '256', '--', $in, $out])->throw();
        $bytes = (string) file_get_contents($out);
        @unlink($in);
        @unlink($out);

        return $bytes;
    }

    public static function canMakeHeic(): bool
    {
        return Process::run(['sh', '-c', 'command -v heif-enc'])->successful();
    }

    public static function heic(GdImage $img): string
    {
        $in = tempnam(sys_get_temp_dir(), 'img').'.png';
        $out = $in.'.heic';
        imagepng($img, $in);
        Process::run(['heif-enc', '-o', $out, $in])->throw();
        $bytes = (string) file_get_contents($out);
        @unlink($in);
        @unlink($out);

        return $bytes;
    }

    /**
     * @param  array<int, string>  $objects  número => corpo
     * @param  list<string>  $pageRefs
     */
    private static function assemble(array $objects, array $pageRefs): string
    {
        $objects[1] = '<< /Type /Catalog /Pages 2 0 R >>';
        $objects[2] = '<< /Type /Pages /Kids ['.implode(' ', $pageRefs).'] /Count '.count($pageRefs).' >>';
        ksort($objects);

        $pdf = "%PDF-1.4\n";
        $offsets = [];
        foreach ($objects as $number => $body) {
            $offsets[$number] = strlen($pdf);
            $pdf .= "$number 0 obj\n$body\nendobj\n";
        }
        $xref = strlen($pdf);
        $pdf .= 'xref'."\n0 ".(max(array_keys($objects)) + 1)."\n0000000000 65535 f \n";
        for ($i = 1; $i <= max(array_keys($objects)); $i++) {
            $pdf .= sprintf("%010d 00000 n \n", $offsets[$i] ?? 0);
        }

        return $pdf.'trailer << /Size '.(max(array_keys($objects)) + 1)." /Root 1 0 R >>\nstartxref\n$xref\n%%EOF\n";
    }
}
