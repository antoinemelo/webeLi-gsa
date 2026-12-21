<?php
declare(strict_types=1);

// PDF A4 autonome, avec les polices standard du lecteur. Pas de service externe.
final class DocumentPdf
{
    private const DARK = '0.08 0.20 0.24';
    private const TEAL = '0 0.43 0.39';
    private const BLUE = '0 0.40 0.53';
    private array $pages = [];
    private int $y = 0;

    private function draw(string $content): void
    {
        $this->pages[array_key_last($this->pages)] .= $content . "\n";
    }

    private function text(int $x, int $y, string $value, int $size, bool $bold = false, string $color = self::DARK): void
    {
        $font = $bold ? 'F2' : 'F1';
        $hex = bin2hex(mb_convert_encoding($value, 'Windows-1252', 'UTF-8'));
        $this->draw("BT /$font $size Tf $color rg $x $y Td <$hex> Tj ET");
    }

    private function page(array $data): void
    {
        $this->pages[] = '';
        $this->draw(self::TEAL . ' rg 48 787 499 4 re f');
        $this->text(48, 743, $data['title'], 24, true);
        $this->text(455, 744, $data['date'], 12, false, self::BLUE);
        $this->text(48, 36, 'GSA', 10, true, self::TEAL);
        $this->text(493, 36, 'Page ' . count($this->pages), 10);
        $this->y = 695;
    }

    public static function supported(array $data): bool
    {
        $text = implode('', $data);
        return mb_convert_encoding(mb_convert_encoding($text, 'Windows-1252', 'UTF-8'), 'UTF-8', 'Windows-1252') === $text;
    }

    public static function render(array $data): string
    {
        $pdf = new self();
        $pdf->page($data);
        $pdf->block($data, 'ÉMETTEUR', trim($data['issuer'] . "\n" . ($data['issuer_info'] ?? '')));
        $pdf->block($data, 'DESTINATAIRE', trim($data['contact'] . "\n" . $data['info']));
        $pdf->block($data, 'LIBELLÉ', $data['caption']);
        if ($pdf->y < 323) $pdf->page($data);
        $pdf->draw('0.88 0.97 0.95 rg 48 ' . ($pdf->y - 16) . ' 499 44 re f');
        foreach (['total'=>'Total', 'paid'=>'Déjà réglé', 'discount'=>'Réduction accordée',
            'exchange'=>'Variation de change', 'due'=>'Reste à payer'] as $key => $label) {
            if (($data[$key] ?? '') === '') continue;
            $pdf->text(62, $pdf->y, $label, 14, true, self::TEAL);
            $pdf->text(349, $pdf->y, $data[$key], 14, true, self::TEAL);
            $pdf->y -= 44;
        }
        $pdf->text(48, $pdf->y - 12, $data['note'], 12, true, self::BLUE);
        if (($data['payment_details'] ?? '') !== '') {
            $pdf->y -= $data['note'] === '' ? 16 : 58;
            $pdf->block($data, 'COORDONNÉES DE PAIEMENT', $data['payment_details']);
        }
        return $pdf->encode();
    }

    private function block(array $data, string $label, string $value): void
    {
        // Largeur majorée pour les suites de capitales et les mots sans espaces.
        $text = mb_convert_encoding(str_replace(["\r\n","\r","\t"], ["\n","\n"," "], $value), 'Windows-1252', 'UTF-8');
        $lines = explode("\n", wordwrap($text, 40, "\n", true));
        // Garder les coordonnées ensemble lorsqu’elles tiennent sur une page.
        if ($this->y < min(695, max(140, 81 + count($lines) * 18))) $this->page($data);
        $this->text(48, $this->y, $label, 10, true, self::BLUE);
        $this->y -= 24;
        foreach ($lines as $i => $line) {
            if ($this->y < 75) $this->page($data);
            $this->text(48, $this->y, mb_convert_encoding($line, 'UTF-8', 'Windows-1252'), 12, $i === 0);
            $this->y -= 18;
        }
        $this->y -= 28;
    }

    private function encode(): string
    {
        $objects = [
            1 => '<< /Type /Catalog /Pages 2 0 R >>', 2 => '',
            3 => '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>',
            4 => '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>',
        ];
        $kids = [];
        foreach ($this->pages as $stream) {
            $page = count($objects) + 1;
            $kids[] = "$page 0 R";
            $objects[] = '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] '
                . '/Resources << /Font << /F1 3 0 R /F2 4 0 R >> >> /Contents ' . ($page + 1) . ' 0 R >>';
            $objects[] = '<< /Length ' . strlen($stream) . " >>\nstream\n" . $stream . "endstream";
        }
        $objects[2] = '<< /Type /Pages /Kids [' . implode(' ', $kids) . '] /Count ' . count($kids) . ' >>';
        $pdf = "%PDF-1.4\n";
        $count = count($objects) + 1;
        $index = "xref\n0 $count\n0000000000 65535 f \n";
        foreach ($objects as $number => $body) {
            $index .= sprintf("%010d 00000 n \n", strlen($pdf));
            $pdf .= "$number 0 obj\n$body\nendobj\n";
        }
        return $pdf . $index . "trailer\n<< /Size $count /Root 1 0 R >>\nstartxref\n" . strlen($pdf) . "\n%%EOF\n";
    }
}
