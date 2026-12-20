<?php
declare(strict_types=1);
$attached = $documentId ? $projects->attachment($projectId, $page, $documentId) : null;
?>
<div class="attachment">
    <?php if ($attached): ?>
        <?php $fileUrl = h(documentUrl($projectId, $page, $providerId, $documentId)) . '&amp;attachment=1'; ?>
        <a data-view-file aria-haspopup="dialog" href="<?= $fileUrl ?>">Voir le justificatif</a>
        <a download href="<?= $fileUrl ?>">
            Télécharger <?= $attached['mime'] === 'application/pdf' ? 'le PDF' : 'la photo' ?> · <?= ceil($attached['bytes'] / 1000) ?> Ko
        </a>
        <label class="remove-file"><input type="checkbox" name="remove_file" value="1" <?= input('remove_file') === '1' ? 'checked' : '' ?>>Retirer le justificatif</label>
    <?php endif; ?>
    <label><?= $attached ? 'Remplacer le justificatif' : 'Justificatif' ?>
        <input type="file" name="attachment" accept="image/jpeg,image/png,image/webp,image/heic,image/heif,image/avif,.heic,.heif,application/pdf"
            data-limit="<?= Attachment::LIMIT ?>" data-max="<?= Attachment::INPUT_LIMIT ?>" aria-describedby="file-info">
    </label>
    <small id="file-info" aria-live="polite">Photo ou PDF · Réduction automatique à 500 Ko maximum.</small>
    <?php if (($error || !empty($rateRefreshed)) && isset($_FILES['attachment']) && $_FILES['attachment']['error'] !== UPLOAD_ERR_NO_FILE): ?>
        <small>Choisissez à nouveau le fichier avant d’enregistrer.</small>
    <?php endif; ?>
</div>
<script src="?asset=attachment-js&amp;v=<?= APP_VERSION ?>" defer></script>
