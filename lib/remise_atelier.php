<?php
/**
 * Essai de l'enseignant : remettre UN atelier à zéro pour l'élève TEST dont il a pris la place (bouton ↺ à côté de
 * l'interrupteur Élève | Enseignant, Centrale.boutonReinitialiser). Jamais pour un vrai élève ni une classe simulée :
 * api/essai.php le vérifie avant d'appeler remettre_atelier_a_zero().
 */
declare(strict_types=1);

/** Dernière remise à zéro d'un atelier, par élève et application : les autres navigateurs oublient leur ancienne copie. */
function creer_tables_remise_atelier(PDO $pdo): void
{
    $pdo->exec('CREATE TABLE IF NOT EXISTS remises_ateliers (
        eleve_id INTEGER NOT NULL REFERENCES eleves(id) ON DELETE CASCADE,
        app      TEXT NOT NULL,
        numero   INTEGER NOT NULL DEFAULT 1,
        le       INTEGER NOT NULL,
        PRIMARY KEY (eleve_id, app)
    )');
}

/** Numéro de la dernière remise à zéro (0 : aucune), lu par le module à l'ouverture de l'application. */
function numero_remise_atelier(int $eleve_id, string $app): int
{
    $st = db()->prepare('SELECT numero FROM remises_ateliers WHERE eleve_id = ? AND app = ?');
    $st->execute([$eleve_id, $app]);
    return (int) $st->fetchColumn();
}

/**
 * Atelier ouvert dans l'application : celui annoncé s'il contient l'activité ouverte, sinon celui qui la contient.
 * Un atelier pas encore au catalogue (« atelier/P1 ») est reconnu à son identifiant. null si rien ne correspond.
 * → ['id', 'titre', 'activites' => [ids]]
 */
function atelier_ouvert(string $app, string $atelier, string $activite): ?array
{
    $trouve = null;
    foreach (catalogue_ateliers($app) as $r) {
        $ids = array_map('strval', array_column($r['activites'], 'id'));
        $contient = $activite !== '' && in_array($activite, $ids, true);
        $annonce = $atelier !== '' && $r['atelier'] === $atelier;
        $a = ['id' => (string) $r['atelier'], 'titre' => (string) $r['titre'], 'activites' => $ids];
        if ($annonce && ($contient || $activite === '' || str_starts_with($activite, $atelier . '/'))) {
            return $a;
        }
        if ($contient) {
            $trouve ??= $a;
        }
    }
    if (!$trouve && str_contains($activite, '/')) {
        $id = explode('/', $activite, 2)[0];
        foreach (catalogue_ateliers($app) as $r) {
            if ($r['atelier'] === $id) {
                return ['id' => $id, 'titre' => (string) $r['titre'], 'activites' => array_map('strval', array_column($r['activites'], 'id'))];
            }
        }
        return ['id' => $id, 'titre' => $id, 'activites' => []];
    }
    return $trouve;
}

/**
 * Le travail en cours d'une application qui n'en garde qu'un (NetSim « schema », Établi 3D « projet ») est-il celui d'une
 * autre activité que celles de l'atelier ? Sans repère d'activité : non, c'est ce qui est à l'écran.
 */
function travail_d_un_autre_atelier(string $cle, string $json, callable $dans_atelier): bool
{
    $v = json_decode($json, true);
    if (!is_array($v)) {
        return false;
    }
    if ($cle === 'schema') {
        $k = (string) ($v['exo']['k'] ?? '');
        return $k !== '' && !$dans_atelier($k);
    }
    $k = (string) ($v['tuto']['k'] ?? '');
    return $k !== '' && !$dans_atelier('tuto-' . $k) && !$dans_atelier('exo-' . $k);
}

/**
 * Efface ce que l'élève a fait dans cet atelier, et rien d'autre : avancement, constats de compétences de l'application,
 * travail enregistré et son historique ; dans ses parcours individuels, la validation et les fichiers des étapes qui
 * ouvrent cet atelier. Les notes du professeur, les autres ateliers et les dossiers d'équipe restent.
 */
function remettre_atelier_a_zero(int $eleve_id, string $app, array $atelier): void
{
    $pdo = db();
    $dans = fn(string $id): bool => in_array($id, $atelier['activites'], true) || $id === $atelier['id']
        || str_starts_with($id, $atelier['id'] . '/');

    $etapes = [];   // étapes de parcours qui ouvrent cet atelier : [parcours, rang de l'étape]
    $rang = [];
    foreach ($pdo->query('SELECT parcours_id, app, activite FROM parcours_etapes ORDER BY parcours_id, ordre, id')->fetchAll() as $e) {
        $i = $rang[$e['parcours_id']] = ($rang[$e['parcours_id']] ?? -1) + 1;
        if ($e['app'] === $app && $e['activite'] !== '' && $dans($e['activite'])) {
            $etapes[] = [(int) $e['parcours_id'], $i];
        }
    }

    $pdo->exec('BEGIN IMMEDIATE');
    try {
        $st = $pdo->prepare('SELECT activite FROM progression WHERE eleve_id = ? AND app = ?');
        $st->execute([$eleve_id, $app]);
        $del = $pdo->prepare('DELETE FROM progression WHERE eleve_id = ? AND app = ? AND activite = ?');
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $id) {
            if ($dans((string) $id)) {
                $del->execute([$eleve_id, $app, $id]);
            }
        }

        $st = $pdo->prepare("SELECT id, details FROM evaluations WHERE eleve_id = ? AND source = ? AND source <> 'prof'");
        $st->execute([$eleve_id, $app]);
        $del = $pdo->prepare('DELETE FROM evaluations WHERE id = ?');
        foreach ($st->fetchAll() as $l) {
            if ($dans((string) (json_decode((string) $l['details'], true)['activite'] ?? ''))) {
                $del->execute([$l['id']]);
            }
        }

        $st = $pdo->prepare('SELECT cle, valeur FROM donnees WHERE eleve_id = ? AND app = ? AND cle IN (?, ?, ?)');
        $st->execute([$eleve_id, $app, 'at/' . $atelier['id'], 'schema', 'projet']);
        foreach ($st->fetchAll() as $l) {
            if (!str_starts_with($l['cle'], 'at/') && travail_d_un_autre_atelier($l['cle'], (string) $l['valeur'], $dans)) {
                continue;
            }
            foreach (['donnees', 'donnees_versions'] as $table) {
                $pdo->prepare("DELETE FROM $table WHERE eleve_id = ? AND app = ? AND cle = ?")->execute([$eleve_id, $app, $l['cle']]);
            }
        }

        foreach ($etapes as [$pid, $i]) {
            $pdo->prepare('DELETE FROM parcours_validations WHERE parcours_id = ? AND proprietaire = ? AND ordre = ?')->execute([$pid, 'e' . $eleve_id, $i]);
            supprimer_fichiers_projet('parcours_id = ? AND proprietaire = ? AND etape = ?', [$pid, 'e' . $eleve_id, $i]);
        }

        $pdo->prepare('INSERT INTO remises_ateliers (eleve_id, app, numero, le) VALUES (?, ?, 1, ?)
                       ON CONFLICT (eleve_id, app) DO UPDATE SET numero = numero + 1, le = excluded.le')->execute([$eleve_id, $app, time()]);
        $pdo->exec('COMMIT');
    } catch (Throwable $x) {
        $pdo->exec('ROLLBACK');
        throw $x;
    }
}
