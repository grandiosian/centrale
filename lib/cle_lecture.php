<?php
/**
 * Centrale élèves — clés de l'outil outils/centrale.mjs, créées, remplacées ou supprimées par l'enseignant (Réglages) :
 *  - « lecture »    : api/lecture.php, lecture seule, sans données d'élèves ;
 *  - « calendrier » : api/calendrier.php, modifier le Calendrier des ateliers, rien d'autre.
 * Elles n'ouvrent pas l'espace enseignant. Seule leur empreinte est gardée (réglages cle_<sorte>_empreinte et _date).
 */
declare(strict_types=1);

const CLES_OUTIL = [
    'lecture' => ['titre' => 'Clé de lecture (outil de contrôle)',
        'texte' => 'Permet à l’outil <code>centrale.mjs</code> de <strong>lire</strong> l’état des classes, du calendrier et des ateliers, et de signaler ce qui cloche. Cette clé ne permet de rien modifier, et l’outil ne reçoit ni nom, ni numéro, ni code d’élève. Il reçoit aussi le texte de vos repères de correction, où les noms avec une majuscule sont masqués : n’y écrivez pas de nom d’élève.'],
    'calendrier' => ['titre' => 'Clé du calendrier (outil de contrôle)',
        'texte' => 'Permet à l’outil <code>centrale.mjs</code> de <strong>modifier le Calendrier des ateliers</strong>, et rien d’autre. Chaque modification passe par un aperçu, et la dernière peut être annulée. Supprimez cette clé quand vous n’en avez plus besoin.'],
];

/** Nouvelle clé (remplace la précédente). Seule son empreinte est gardée : elle n'est montrée qu'une fois. */
function creer_cle_outil(string $sorte): string
{
    $cle = $sorte . '_' . bin2hex(random_bytes(32));
    definir_reglage("cle_{$sorte}_empreinte", hash('sha256', $cle));
    definir_reglage("cle_{$sorte}_date", (string) time());
    return $cle;
}

/** Clé reçue : en-tête X-Cle-Lecture ou X-Cle-Calendrier, sinon Authorization: Bearer. '' sans clé. */
function cle_outil_recue(string $sorte): string
{
    $x = trim((string) ($_SERVER['HTTP_X_CLE_' . strtoupper($sorte)] ?? ''));
    $a = trim((string) ($_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? ''));
    return $x !== '' ? $x : (preg_match('/^Bearer\s+(\S+)$/i', $a, $m) ? $m[1] : '');
}

function cle_outil_valide(string $sorte, string $cle): bool
{
    $empreinte = (string) reglage("cle_{$sorte}_empreinte", '');
    return $empreinte !== '' && $cle !== '' && hash_equals($empreinte, hash('sha256', $cle));
}

/** Actions des Réglages (public/admin/index.php). */
function action_cle_outil(string $action): void
{
    $sorte = (string) ($_POST['sorte'] ?? '');
    if (!in_array($action, ['creer_cle_outil', 'retirer_cle_outil'], true) || !isset(CLES_OUTIL[$sorte])) {
        return;
    }
    if ($action === 'creer_cle_outil') {
        $_SESSION['cle_outil'] = [$sorte => creer_cle_outil($sorte)];   // montrée une seule fois, à la page suivante
    } else {
        db()->prepare('DELETE FROM reglages WHERE cle IN (?, ?)')->execute(["cle_{$sorte}_empreinte", "cle_{$sorte}_date"]);
        flash('Clé supprimée : l’outil ne peut plus s’en servir.');
    }
    rediriger('./?p=reglages#cle-' . $sorte);
}

function sections_cles_outil(): void
{
    $nouvelles = (array) ($_SESSION['cle_outil'] ?? []);
    unset($_SESSION['cle_outil']);
    foreach (CLES_OUTIL as $sorte => $infos):
        $nouvelle = (string) ($nouvelles[$sorte] ?? '');
        $existe = (string) reglage("cle_{$sorte}_empreinte", '') !== '';
        ?>
    <section id="cle-<?= h($sorte) ?>">
        <h2><?= h($infos['titre']) ?></h2>
        <div class="carte">
            <p><?= $infos['texte'] ?></p>
            <?php if ($nouvelle !== ''): ?>
                <p class="alerte-bloc">Copiez la clé maintenant : elle ne sera <strong>plus jamais affichée</strong>.</p>
                <p><input class="mono" readonly value="<?= h($nouvelle) ?>" aria-label="<?= h($infos['titre']) ?>" onfocus="this.select()"></p>
            <?php elseif ($existe): ?>
                <p class="aide">Une clé existe depuis le <?= h(date('d/m/Y à H:i', (int) reglage("cle_{$sorte}_date", '0'))) ?>.</p>
            <?php endif; ?>
            <div class="ligne-actions">
                <?= bouton('creer_cle_outil', $existe ? 'Remplacer la clé' : 'Créer la clé', ['sorte' => $sorte], $existe ? 'secondaire' : '',
                    $existe ? 'Remplacer la clé ? L’ancienne ne fonctionnera plus.' : '') ?>
                <?php if ($existe): ?><?= bouton('retirer_cle_outil', 'Supprimer la clé', ['sorte' => $sorte], 'danger', 'Supprimer la clé ? L’outil ne pourra plus s’en servir.') ?><?php endif; ?>
            </div>
        </div>
    </section>
    <?php endforeach;
}
