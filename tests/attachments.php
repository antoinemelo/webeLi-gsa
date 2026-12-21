<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') exit;
require dirname(__DIR__) . '/app/Attachment.php';

function prepareFile(string $bytes): Attachment
{
    $source = fopen('php://temp', 'w+b');
    fwrite($source, $bytes);
    rewind($source);
    return Attachment::prepare($source);
}

// Deux pages et une table de références valide, sans dépendance à un générateur de PDF.
function samplePdf(int $padding = 0): string
{
    $content = "0 0 1 rg 20 20 100 100 re f\n" . str_repeat("% Justificatif\n", $padding);
    $objects = [
        '<< /Type /Catalog /Pages 2 0 R >>',
        '<< /Type /Pages /Count 2 /Kids [3 0 R 4 0 R] >>',
        '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 300 300] /Resources << >> /Contents 5 0 R >>',
        '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 300 300] /Resources << >> /Contents 5 0 R >>',
        '<< /Length ' . strlen($content) . " >>\nstream\n" . $content . 'endstream',
    ];
    $pdf = "%PDF-1.4\n";
    $xref = "xref\n0 6\n0000000000 65535 f \n";
    foreach ($objects as $i => $object) {
        $xref .= sprintf("%010d 00000 n \n", strlen($pdf));
        $pdf .= ($i + 1) . " 0 obj\n$object\nendobj\n";
    }
    return $pdf . $xref . "trailer\n<< /Size 6 /Root 1 0 R >>\nstartxref\n" . strlen($pdf) . "\n%%EOF\n";
}

function samplePng(): string
{
    $chunk = static fn (string $name, string $bytes) => pack('N', strlen($bytes)) . $name . $bytes . pack('N', crc32($name . $bytes));
    $pixels = str_repeat("\0" . str_repeat("\x08\x6b\x56", 600), 400);
    return "\x89PNG\r\n\x1a\n" . $chunk('IHDR', pack('NNCCCCC', 600, 400, 8, 2, 0, 0, 0))
        . $chunk('IDAT', gzcompress($pixels, 0)) . $chunk('IEND', '');
}

function checkAttachment(bool $valid): void
{
    if (!$valid) throw new RuntimeException('Échec ligne ' . debug_backtrace()[0]['line']);
}

$small = samplePdf();
checkAttachment(prepareFile($small)->data === $small);
$large = samplePdf(40000);
checkAttachment(strlen($large) > Attachment::LIMIT);
$reduced = prepareFile($large);
checkAttachment($reduced->type === 'application/pdf' && str_starts_with($reduced->data, '%PDF-')
    && strlen($reduced->data) <= Attachment::LIMIT);
$png = samplePng();
checkAttachment(strlen($png) > Attachment::LIMIT);
$photo = prepareFile($png);
checkAttachment($photo->type === 'image/jpeg' && strlen($photo->data) <= Attachment::LIMIT
    && getimagesizefromstring($photo->data)['mime'] === 'image/jpeg');
checkAttachment(Attachment::previewJpeg($photo->data) === $photo->data);
if (function_exists('imagejpeg') && function_exists('imagescale') && function_exists('imagecreatefromstring')) {
    $photoData = $photo->data . str_repeat(' ', 160000);
    $preview = Attachment::previewJpeg($photoData);
    checkAttachment(strlen($preview) < strlen($photoData) && getimagesizefromstring($preview)['mime'] === 'image/jpeg');
    checkAttachment(Attachment::previewJpeg($photoData . "Exif\0\0") === $photoData . "Exif\0\0");
}
foreach (["%PDF-1.4\ninvalid", str_replace('Justificatif', '/ByteRange  ', $large)] as $invalid) {
    try {
        prepareFile($invalid);
        throw new RuntimeException('PDF invalide ou signé accepté.');
    } catch (DomainException $exception) {
        checkAttachment(!str_contains($exception->getMessage(), 'indisponible'));
    }
}
echo "OK — PDF conservé, PDF multipage et photo réduits, fichiers invalides ou signés non modifiés.\n";
