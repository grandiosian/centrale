<?php
/**
 * Centrale élèves — clé de lecture : accès en lecture seule de l'outil outils/centrale.mjs à api/lecture.php.
 * Créée, remplacée ou supprimée par l'enseignant (Réglages). Elle n'ouvre rien d'autre : ni l'espace enseignant, ni les
 * données des élèves. Seule son empreinte est gardée (réglages cle_lecture_empreinte, cle_lecture_date).
 */
declare(strict_types=1);

/** Nouvelle clé de lecture (remplace la précédente). Seule son empreinte est gardée : elle n'est montrée qu'une fois. */
function creer_cle_lecture(): string
{
    $cle = 'lecture_' . bin2hex(random_bytes(32));
    definir_reglage('cle_lecture_empreinte', hash('sha256', $cle));
    definir_reglage('cle_lecture_date', (string) time());
    return $cle;
}

/** Clé reçue : en-tête X-Cle-Lecture, ou Authorization: Bearer (que certains hébergements suppriment). '' sans clé. */
function cle_lecture_recue(): string
{
    $x = trim((string) ($_SERVER['HTTP_X_CLE_LECTURE'] ?? ''));
    $a = trim((string) ($_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? ''));
    return $x !== '' ? $x : (preg_match('/^Bearer\s+(\S+)$/i', $a, $m) ? $m[1] : '');
}

function cle_lecture_valide(string $cle): bool
{
    $empreinte = (string) reglage('cle_lecture_empreinte', '');
    return $empreinte !== '' && $cle !== '' && hash_equals($empreinte, hash('sha256', $cle));
}

/** Actions des Réglages (public/admin/index.php). */
function action_cle_lecture(string $action): void
{
    if ($action === 'creer_cle_lecture') {
        $_SESSION['cle_lecture'] = creer_cle_lecture();   // montrée une seule fois, à la page suivante
        rediriger('./?p=reglages#cle-lecture');
    }
    if ($action === 'retirer_cle_lecture') {
        db()->exec("DELETE FROM reglages WHERE cle IN ('cle_lecture_empreinte', 'cle_lecture_date')");
        flash('Clé de lecture supprimée : l’outil de contrôle n’a plus accès à la Centrale.');
        rediriger('./?p=reglages#cle-lecture');
    }
}

function section_cle_lecture(): void
{
    $nouvelle = (string) ($_SESSION['cle_lecture'] ?? '');
    unset($_SESSION['cle_lecture']);
    $existe = (string) reglage('cle_lecture_empreinte', '') !== '';
    ?>
    <section id="cle-lecture">
        <h2>Clé de lecture (outil de contrôle)</h2>
        <div class="carte">
            <p>Permet à l’outil <code>centrale.mjs</code> de <strong>lire</strong> l’état des classes, du calendrier et des ateliers, et de signaler
                ce qui cloche. Cette clé ne permet de rien modifier, et l’outil ne reçoit ni nom, ni numéro, ni code d’élève.</p>
            <?php if ($nouvelle !== ''): ?>
                <p class="alerte-bloc">Copiez la clé maintenant : elle ne sera <strong>plus jamais affichée</strong>.</p>
                <p><input class="mono" readonly value="<?= h($nouvelle) ?>" aria-label="Clé de lecture" onfocus="this.select()"></p>
            <?php elseif ($existe): ?>
                <p class="aide">Une clé existe depuis le <?= h(date('d/m/Y à H:i', (int) reglage('cle_lecture_date', '0'))) ?>.</p>
            <?php endif; ?>
            <div class="ligne-actions">
                <?= bouton('creer_cle_lecture', $existe ? 'Remplacer la clé' : 'Créer la clé', [], $existe ? 'secondaire' : '',
                    $existe ? 'Remplacer la clé ? L’ancienne ne fonctionnera plus.' : '') ?>
                <?php if ($existe): ?><?= bouton('retirer_cle_lecture', 'Supprimer la clé', [], 'danger', 'Supprimer la clé ? L’outil n’aura plus accès à la Centrale.') ?><?php endif; ?>
            </div>
        </div>
    </section>
    <?php
}
