<?php
declare(strict_types=1);

final class ProjectIcons
{
    private const SUGGESTIONS = [
        'house' => 'Maison', 'wallet' => 'Portefeuille', 'bank' => 'Banque', 'buildings' => 'Entreprise',
        'mountains' => 'Montagnes', 'airplane' => 'Avion', 'briefcase' => 'Travail', 'storefront' => 'Commerce',
        'users-three' => 'Groupe', 'tree' => 'Arbre', 'piggy-bank' => 'Épargne', 'lightbulb' => 'Idée',
        'tent' => 'Camp', 'handshake' => 'Association', 'graduation-cap' => 'École', 'suitcase' => 'Voyage',
        'chart-bar' => 'Statistiques', 'basketball' => 'Sport', 'camera' => 'Photographie', 'car' => 'Voiture',
        'puzzle-piece' => 'Puzzle', 'globe' => 'Globe', 'calendar' => 'Calendrier', 'receipt' => 'Facture',
    ];

    public static function catalog(): array
    {
        static $catalog;
        return $catalog ??= json_decode(file_get_contents(__DIR__ . '/icons.json'), true, 512, JSON_THROW_ON_ERROR);
    }

    public static function validate(string $icon): void
    {
        if ($icon !== '' && !isset(self::catalog()[$icon])) {
            throw new DomainException('Choisissez une icône du catalogue.');
        }
    }

    public static function glyph(array $project): int
    {
        $id = max(1, (int) ($project['id'] ?? 1));
        $default = array_keys(self::SUGGESTIONS)[($id - 1) % count(self::SUGGESTIONS)];
        $catalog = self::catalog();
        return $catalog[$project['icon'] ?? ''][0] ?? $catalog[$default][0];
    }

    public static function picker(array $project): void
    {
        $catalog = self::catalog();
        $selected = $project['icon'] ?? '';
        $choices = self::SUGGESTIONS;
        if (isset($catalog[$selected]) && !isset($choices[$selected])) {
            $choices[$selected] = ucfirst(str_replace('-', ' ', $selected));
        }
        ?>
        <div data-icon-picker>
            <label for="project-icon">Icône du projet</label>
            <div class="icon-choice">
                <div data-icon-preview><span class="project-glyph" aria-hidden="true">&#<?= self::glyph($project) ?>;</span></div>
                <select name="icon" id="project-icon">
                    <option value="" data-glyph="<?= self::glyph(['id' => $project['id'] ?? 1]) ?>">Automatique</option>
                    <?php foreach ($choices as $name => $label): ?>
                        <option value="<?= h($name) ?>" data-glyph="<?= $catalog[$name][0] ?>" <?= $selected === $name ? 'selected' : '' ?>><?= h($label) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <details data-icon-library hidden class="chart-reference">
                <summary>Catalogue (<?= count($catalog) ?>)</summary>
                <label>Rechercher une icône<input type="search" data-icon-search></label>
                <div class="icon-results" data-icon-results></div>
                <div class="icon-paging">
                    <button type="button" class="text" data-icon-prev aria-label="Précédent">‹</button>
                    <output aria-live="polite" data-icon-status data-empty="Aucune icône trouvée." data-error="Catalogue indisponible."></output>
                    <button type="button" class="text" data-icon-next aria-label="Suivant">›</button>
                </div>
            </details>
        </div>
        <script src="?asset=icons-js&amp;v=<?= APP_VERSION ?>" defer></script>
        <?php
    }
}
