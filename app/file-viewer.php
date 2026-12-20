<dialog class="file-viewer" aria-labelledby="file-title">
    <div class="viewer-toolbar">
        <strong id="file-title">Justificatif</strong>
        <a download aria-label="Télécharger" title="Télécharger"><?php appIcon('download-simple'); ?></a>
        <button type="button" data-close aria-label="Fermer le justificatif" autofocus><?php appIcon('x'); ?></button>
    </div>
    <div class="viewer-page"></div>
    <div class="viewer-toolbar" data-pages hidden>
        <button type="button" data-prev aria-label="Page précédente"><?php appIcon('caret-left'); ?></button>
        <output aria-live="polite"></output>
        <button type="button" data-next aria-label="Page suivante"><?php appIcon('caret-right'); ?></button>
    </div>
</dialog>
<script src="?asset=viewer-js&amp;v=<?= APP_VERSION ?>" defer></script>
