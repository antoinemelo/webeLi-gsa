<?php
declare(strict_types=1);

require_once __DIR__ . '/DocumentPdf.php';

final class DocumentMail
{
    // Conserver uniquement les informations publiques de la pièce enregistrée.
    public static function prepare(Projects $projects, array $project, array $contact, array $document): array
    {
        $id = $project['id'];
        $doc = $document['id'];
        $quote = $document['kind'] === 'quote';
        $number = $quote ? $doc : ($projects->pieceNumbers($id)['d' . $doc] ?? null);
        $price = $document['amount'];
        $currency = $document['currency'] ?? $project['base_currency'];
        $bill = $quote ? [] : $projects->matching($id, true)['bills'][$doc];
        $open = $bill['open'] ?? $price;
        $discount = $bill['discount'] ?? 0;
        $exchange = $bill['exchange'] ?? 0;
        $paid = $price - $open - $discount - $exchange;
        $date = static fn ($day) => $day ? implode('.', array_reverse(explode('-', $day))) : '';
        $status = ['accepted'=>'Accepté', 'refused'=>'Refusé', 'pending'=>'En attente'];
        $data = [
            'title' => ($quote ? 'Devis' : 'Facture') . ($number ? ' n° ' . $number : ''),
            'date' => $date($document['created_on']),
            'issuer' => Projects::issuerName($project), 'contact' => $contact['name'], 'info' => $contact['public_info'],
            'issuer_info' => Projects::issuerInfo($project, $quote),
            'payment_details' => $quote ? '' : $project['payment_details'],
            'caption' => $document['label'] !== '' ? $document['label'] : Projects::DEBTORS[$project['debtors']][1],
            'total' => tableAmount($price) . ' ' . $currency,
            'paid' => $paid ? tableAmount($paid) . ' ' . $currency : '',
            'discount' => $discount ? tableAmount($discount) . ' ' . $currency : '',
            'exchange' => $exchange ? str_replace('−', '-', tableAmount($exchange)) . ' ' . $currency : '',
            'due' => $open < $price ? tableAmount($open) . ' ' . $currency : '',
            'note' => $quote ? $status[$document['status']] : ($document['due_on'] ? 'Échéance du ' . $date($document['due_on']) : ''),
        ];
        return [
            'number' => $number, 'paid' => $paid, 'discount'=>$discount, 'exchange'=>$exchange,
            'recipient' => $projects->claimRecipient($id, $doc, $contact['id']),
            'filename' => ($quote ? 'devis-' : 'facture-') . ($number ?: $doc) . '.pdf',
            'data' => $data, 'pdf' => DocumentPdf::supported($data),
        ];
    }

    public static function send(array $mail, string $message, string $storage): void
    {
        $to = $mail['recipient'];
        $from = getenv('MSA_MAIL_FROM') ?: 'no-reply@localhost.localdomain';
        foreach ([$to, $from] as $address) {
            if (!filter_var($address, FILTER_VALIDATE_EMAIL) || strlen($address) > 254 || preg_match('/[\r\n,]/', $address)) {
                throw new DomainException('Vérifiez l’adresse courriel du destinataire et celle de l’expéditeur.');
            }
        }
        $message = trim($message);
        if (mb_strlen($message) > 1500) throw new DomainException('Le message peut contenir 1 500 caractères au maximum.');
        $d = $mail['data'];
        $subject = mb_encode_mimeheader(preg_replace('/[\x00-\x1f\x7f]+/u', ' ', $d['title'] . ' · ' . $d['issuer']), 'UTF-8', 'B');
        $text = $message . "\n\n" . $d['title'] . ' · ' . $d['date'] . "\n" . $d['issuer']
            . ($d['issuer_info'] !== '' ? "\n" . $d['issuer_info'] : '')
            . "\n\nDestinataire\n" . $d['contact'] . "\n" . $d['info'] . "\n\n" . $d['caption']
            . "\nTotal · " . $d['total'];
        foreach (['paid'=>'Déjà réglé','discount'=>'Réduction accordée','exchange'=>'Variation de change','due'=>'Reste à payer'] as $key => $label) {
            if ($d[$key] !== '') $text .= "\n$label · " . $d[$key];
        }
        $text = trim($text . "\n" . $d['note']);
        if ($d['payment_details'] !== '') $text .= "\n\nCoordonnées de paiement\n" . $d['payment_details'];
        $body = chunk_split(base64_encode(preg_replace('/\R/u', "\r\n", $text)));
        $headers = ['From' => 'GSA <' . $from . '>', 'MIME-Version' => '1.0'];
        if ($mail['pdf']) {
            $boundary = 'gsa-' . bin2hex(random_bytes(16));
            $headers['Content-Type'] = 'multipart/mixed; boundary="' . $boundary . '"';
            $body = "--$boundary\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n"
                . $body . "--$boundary\r\nContent-Type: application/pdf\r\nContent-Disposition: attachment; filename=\""
                . $mail['filename'] . "\"\r\nContent-Transfer-Encoding: base64\r\n\r\n"
                . chunk_split(base64_encode(DocumentPdf::render($d))) . "--$boundary--\r\n";
        } else {
            $headers += ['Content-Type' => 'text/plain; charset=UTF-8', 'Content-Transfer-Encoding' => 'base64'];
        }
        if (getenv('MSA_DEV') === '1') {
            $dir = $storage . '/mail-test';
            if (!is_dir($dir)) mkdir($dir, 0700);
            $raw = "To: $to\r\nSubject: $subject\r\n";
            foreach ($headers as $name => $value) $raw .= "$name: $value\r\n";
            $raw .= "\r\n" . $body;
            if (file_put_contents("$dir/" . $mail['filename'] . '.eml', $raw, LOCK_EX) === strlen($raw)) return;
        } elseif (function_exists('mail') && mail($to, $subject, $body, $headers)) {
            return;
        }
        throw new DomainException('Envoi impossible. Vérifiez la configuration du courrier sur le serveur.');
    }
}
