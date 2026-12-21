<?php
declare(strict_types=1);

final class Attachment
{
    public const LIMIT = 500000;
    public const INPUT_LIMIT = 25000000;
    private const BIN_DIRS = ['/usr/bin', '/usr/local/bin', '/bin'];
    public const EXTENSIONS = [
        'application/pdf' => 'pdf', 'image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp',
    ];

    private function __construct(public readonly string $type, public readonly string $data) {}

    public static function upload(): ?self
    {
        $file = $_FILES['attachment'] ?? null;
        if (!$file || $file['error'] === UPLOAD_ERR_NO_FILE) {
            return null;
        }
        if ($file['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name'])) {
            throw new DomainException('Échec du transfert du justificatif. Choisissez à nouveau le fichier.');
        }
        return self::prepare(fopen($file['tmp_name'], 'rb'));
    }

    // Le nom et le type fournis par le navigateur ne servent jamais à ouvrir ni à identifier le fichier.
    public static function prepare($stream): self
    {
        $dir = sys_get_temp_dir() . '/msa-piece-' . bin2hex(random_bytes(16));
        if (!$stream || !mkdir($dir, 0700)) {
            throw new DomainException('Stockage temporaire indisponible.');
        }
        try {
            $source = $dir . '/source';
            $handle = fopen($source, 'xb');
            $size = stream_copy_to_stream($stream, $handle, self::INPUT_LIMIT + 1);
            fclose($handle);
            if (!$size || $size > self::INPUT_LIMIT) {
                throw new DomainException('Choisissez un fichier non vide de 25 Mo au maximum.');
            }
            $mime = (new finfo(FILEINFO_MIME_TYPE))->file($source);
            if ($mime === 'application/pdf') {
                return self::pdf($dir, $source, $size);
            }
            $decoder = match ($mime) {
                'image/jpeg' => 'jpeg', 'image/png' => 'png', 'image/webp' => 'webp',
                'image/heic', 'image/heif', 'image/avif' => 'heic',
                default => throw new DomainException('Choisissez un PDF ou une photo JPEG, PNG, WebP, HEIC ou AVIF.'),
            };
            if ($decoder !== 'heic') {
                $dimensions = @getimagesize($source);
                if (!$dimensions || $dimensions['mime'] !== $mime || $dimensions[0] * $dimensions[1] > 65000000) {
                    throw new DomainException('Photo illisible ou de dimensions trop importantes.');
                }
                if ($size <= self::LIMIT) {
                    return new self($mime, file_get_contents($source));
                }
            }
            $output = $dir . '/photo.jpg';
            foreach ([[2400, 85], [1850, 78], [1450, 70], [1150, 65], [950, 55]] as [$width, $quality]) {
                self::run($dir, [self::binary('magick', 'convert'), '-limit', 'thread', '2', '-limit', 'area', '65MP',
                    '-limit', 'memory', '256MiB', '-limit', 'disk', '512MiB', "$decoder:$source" . '[0]',
                    '-auto-orient', '-thumbnail', $width . 'x' . $width . '>', '-background', 'white',
                    '-alpha', 'remove', '-alpha', 'off', '-strip', '-quality', (string) $quality, $output]);
                clearstatcache(true, $output);
                if (is_file($output) && filesize($output) > 0 && filesize($output) <= self::LIMIT && @getimagesize($output)) {
                    return new self('image/jpeg', file_get_contents($output));
                }
            }
            throw new DomainException('Impossible de réduire la photo à 500 Ko. Essayez une photo recadrée.');
        } finally {
            fclose($stream);
            foreach (glob($dir . '/*') as $path) {
                unlink($path);
            }
            rmdir($dir);
        }
    }

    // L'original reste disponible au téléchargement. Ne pas perdre l'orientation EXIF.
    public static function previewJpeg(string $data): string
    {
        if (strlen($data) < 150000 || !function_exists('imagecreatefromstring') || !function_exists('imagejpeg') || !function_exists('imagescale')
            || str_contains($data, "Exif\0\0")) return $data;
        $size = @getimagesizefromstring($data);
        if (!$size || $size[0] * $size[1] > 6000000) return $data;
        $image = @imagecreatefromstring($data);
        if (!$image) return $data;
        $scale = min(1, 1200 / $size[0], 1800 / $size[1]);
        if ($scale < 1) {
            $width = max(1, (int) round($scale * $size[0]));
            $height = max(1, (int) round($scale * $size[1]));
            $small = imagescale($image, $width, $height);
            if (!$small) return $data;
            $image = $small;
        }
        ob_start();
        $ok = imagejpeg($image, null, 80);
        $preview = ob_get_clean();
        return $ok && $preview && strlen($preview) < .85 * strlen($data) ? $preview : $data;
    }

    private static function pages(string $dir, string $path): int
    {
        $info = self::run($dir, [self::binary('pdfinfo'), $path]);
        if (!preg_match('/^Pages:\s+([1-9]\d*)/m', $info, $m)) {
            throw new DomainException('Le PDF est illisible ou protégé par un mot de passe.');
        }
        return (int) $m[1];
    }

    private static function pdf(string $dir, string $source, int $size): self
    {
        $pages = self::pages($dir, $source);
        if ($size <= self::LIMIT) {
            return new self('application/pdf', file_get_contents($source));
        }
        if (str_contains(file_get_contents($source), '/ByteRange')) {
            throw new DomainException('La réduction invaliderait la signature du PDF. Fournissez un exemplaire de 500 Ko au maximum.');
        }
        $output = $dir . '/compressed.pdf';
        foreach ([150, 110, 85, 72] as $dpi) {
            self::run($dir, [self::binary('gs'), '-q', '-dSAFER', '-dBATCH', '-dNOPAUSE', '-dPDFSTOPONERROR',
                '-sDEVICE=pdfwrite', '-dCompatibilityLevel=1.6', '-dAutoRotatePages=/None', '-dDetectDuplicateImages=true',
                '-dPassThroughJPEGImages=false', '-dPassThroughJPXImages=false', '-dDownsampleColorImages=true',
                '-dDownsampleGrayImages=true', '-dDownsampleMonoImages=true', '-dColorImageDownsampleThreshold=1.0',
                '-dGrayImageDownsampleThreshold=1.0', "-dColorImageResolution=$dpi", "-dGrayImageResolution=$dpi",
                '-dMonoImageResolution=' . (2*$dpi), '-dAutoFilterColorImages=false', '-dColorImageFilter=/DCTEncode',
                '-dAutoFilterGrayImages=false', '-dGrayImageFilter=/DCTEncode', '-sOutputFile=' . $output, '-f', $source]);
            clearstatcache(true, $output);
            if (is_file($output) && filesize($output) > 0 && filesize($output) <= self::LIMIT
                && self::pages($dir, $output) === $pages) {
                return new self('application/pdf', file_get_contents($output));
            }
        }
        throw new DomainException('Le PDF dépasse encore 500 Ko après réduction. Choisissez une version plus légère.');
    }

    // Seuls les noms fixes ci-dessus et les répertoires système sont autorisés.
    private static function binary(string ...$names): string
    {
        if (function_exists('is_executable')) {
            foreach ($names as $name) {
                foreach (self::BIN_DIRS as $dir) {
                    $path = "$dir/$name";
                    if (@is_executable($path) && is_file($path)) return $path;
                }
            }
        }
        error_log('GSA: outil de traitement indisponible (' . implode(', ', $names) . ').');
        throw new DomainException('Outil de traitement des justificatifs indisponible sur ce serveur.');
    }

    private static function run(string $dir, array $args): string
    {
        if (!function_exists('proc_open')) {
            throw new DomainException('Le serveur ne permet pas de lancer les outils de traitement des justificatifs.');
        }
        // Mêmes limites de mémoire virtuelle, de taille de fichier et de temps CPU sur les deux systèmes.
        $limits = PHP_OS_FAMILY === 'BSD'
            ? [self::binary('limits'), '-v', '1073741824', '-f', '134217728', '-t', '12']
            : [self::binary('prlimit'), '--as=1073741824', '--fsize=134217728', '--cpu=12', '--'];
        $log = $dir . '/result';
        $command = [self::binary('timeout'), '-k', '1', '15', ...$limits, ...$args];
        $process = proc_open($command, [['file', '/dev/null', 'r'], ['file', $log, 'w'], ['file', '/dev/null', 'w']],
            $pipes, $dir, ['PATH' => implode(':', self::BIN_DIRS), 'LC_ALL' => 'C', 'HOME' => $dir, 'TMPDIR' => $dir, 'XDG_CACHE_HOME' => $dir]);
        if (!$process || proc_close($process) !== 0) {
            throw new DomainException('Le justificatif est illisible, protégé ou trop complexe. Choisissez un autre fichier.');
        }
        return file_get_contents($log, false, null, 0, 65536);
    }
}
