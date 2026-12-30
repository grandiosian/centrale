<?php
/**
 * Centrale élèves — suivi en direct d'une classe pendant le cours (accueil et page Suivi de l'espace enseignant).
 *
 * Pour chaque élève, un seul état, déduit de ce que le serveur sait déjà (sessions, connexions, progression, sauvegardes) :
 *   travaille  connecté, et quelque chose a bougé depuis moins de DIRECT_SANS_ACTIVITE (ou il vient d'arriver)
 *   arrete     connecté, mais rien n'a bougé depuis ce délai : à aller voir
 *   fini       connecté, sa dernière activité est terminée et il n'en a pas commencé d'autre : à aller voir
 *   parti      s'est connecté pendant ce cours, ne l'est plus
 *   absent     pas connecté depuis le début du cours
 * « Rien n'a bougé » ne veut pas dire qu'il ne fait rien (il peut lire, câbler, écrire) : les textes restent factuels.
 * Affiché par public/admin/direct.js, rafraîchi par ?p=direct. Rien n'est enregistré ici.
 */
declare(strict_types=1);

/** Délai (secondes) sans activité enregistrée après lequel un élève connecté est signalé. */
const DIRECT_SANS_ACTIVITE = 600;

/** Cours en ce moment (dans les classes montrées par l'accueil : vraies ou simulées), ou null. */
function cours_en_ce_moment(): ?array
{
    static $cours = false;
    if ($cours !== false) {
        return $cours;
    }
    $auj = aujourd_hui();
    $heure = (new DateTimeImmutable('now', fuseau()))->format('H:i');
    $liste = array_values(array_filter(seances_du_jour($auj), fn($s) => $s['statut'] !== 'annule' && $s['debut'] <= $heure && $s['fin'] > $heure
        && classe_est_fictive(explode(' · ', (string) $s['classe'])[0], (string) $s['etablissement']) === (mode_classes_accueil() === 'simulees')));
    usort($liste, fn($a, $b) => strcmp($a['fin'], $b['fin']));   // même choix que l'horloge de l'accueil : celui qui finit le premier
    return $cours = $liste[0] ?? null;
}

/** Début (horodatage) de la séance à suivre : celle de la classe si elle a cours maintenant, sinon la dernière heure. */
function debut_direct(int $classe_id, int $groupe_id): int
{
    $c = cours_en_ce_moment();
    if ($c && (int) $c['classe_id'] === $classe_id && (!$groupe_id || !(int) ($c['groupe_id'] ?? 0) || (int) $c['groupe_id'] === $groupe_id)) {
        return (new DateTimeImmutable($c['date'] . ' ' . $c['debut'], fuseau()))->getTimestamp();
    }
    return time() - 3600;
}

/**
 * État de chaque élève actif de la classe (ou du groupe) :
 * ['classe', 'groupe' (nom), 'classe_id', 'groupe_id', 'eleves' => [['id', 'numero', 'simule', 'etat', 'depuis' (minutes), 'texte', 'app', 'faites', 'total', 'finies'], …],
 *  'compte' => [état => nombre], 'atelier' => titre ou '', 'cle_atelier' => « app|atelier » (« *parcours|3 ») ou '']
 */
function direct_classe(int $classe_id, int $groupe_id = 0): ?array
{
    $classe = classe_par_id($classe_id);
    if (!$classe) {
        return null;
    }
    $pdo = db();
    $debut = debut_direct($classe_id, $groupe_id);
    $maintenant = time();
    $st = $pdo->prepare('SELECT id, etiquette FROM eleves WHERE classe_id = ? AND actif = 1' . ($groupe_id ? ' AND groupe_id = ?' : '') . "
        ORDER BY CASE WHEN etiquette GLOB '[0-9]*' THEN CAST(etiquette AS INTEGER) ELSE 9999 END, etiquette");
    $st->execute($groupe_id ? [$classe_id, $groupe_id] : [$classe_id]);
    $eleves = $st->fetchAll();
    $ids = implode(',', array_map(fn($e) => (int) $e['id'], $eleves)) ?: '0';
    $connectes = array_flip(eleves_connectes($classe_id));
    $colonne = fn(string $sql) => $pdo->query($sql)->fetchAll(PDO::FETCH_KEY_PAIR);
    $arrivees = $colonne("SELECT eleve_id, MIN(ts) FROM connexions WHERE eleve_id IN ($ids) AND ts >= $debut GROUP BY eleve_id");
    $sauvegardes = $colonne("SELECT eleve_id, MAX(maj) FROM donnees WHERE eleve_id IN ($ids) AND maj >= $debut GROUP BY eleve_id");
    // activités touchées pendant la séance, la plus récente d'abord (validées par l'enseignant ou importées : ce n'est pas l'élève)
    $activites = [];
    foreach ($pdo->query("SELECT eleve_id, app, activite, titre, statut, faites, total, maj, fin FROM progression
                          WHERE eleve_id IN ($ids) AND maj >= $debut AND maj > COALESCE(valide_prof, 0) AND maj > COALESCE(hors_ligne, 0)
                          ORDER BY maj DESC, fin IS NOT NULL") as $p) {
        $activites[(int) $p['eleve_id']][] = $p;
    }
    $res = [];
    $compte = ['travaille' => 0, 'arrete' => 0, 'fini' => 0, 'parti' => 0, 'absent' => 0];
    $ateliers = [];
    foreach ($eleves as $e) {
        $id = (int) $e['id'];
        $acts = $activites[$id] ?? [];
        $a = $acts[0] ?? null;
        $derniere = max((int) ($a['maj'] ?? 0), (int) ($sauvegardes[$id] ?? 0));
        $repere = $derniere ?: (int) ($arrivees[$id] ?? $debut);   // rien d'enregistré : depuis son arrivée
        $minutes = intdiv(max(0, $maintenant - $repere), 60);
        if (!isset($connectes[$id])) {
            $etat = $derniere || isset($arrivees[$id]) ? 'parti' : 'absent';
        } elseif ($a && $a['statut'] === 'termine' && (int) ($a['fin'] ?? 0) >= $debut && (int) ($sauvegardes[$id] ?? 0) <= (int) $a['maj'] + 60) {
            $etat = 'fini';
        } else {
            $etat = $maintenant - $repere >= DIRECT_SANS_ACTIVITE ? 'arrete' : 'travaille';
        }
        $compte[$etat]++;
        if ($a) {
            $cle = $a['app'] . '|' . explode('/', (string) $a['activite'])[0];
            $ateliers[$cle] = ($ateliers[$cle] ?? 0) + 1;
        }
        $profil = profil_simule((string) $classe['nom'], (string) $e['etiquette']);
        $res[] = ['id' => $id, 'numero' => (string) $e['etiquette'], 'simule' => $profil !== null ? str_replace(' · simulé', '', $profil) : null,
                  'etat' => $etat, 'depuis' => $minutes, 'actif' => $derniere > 0,
                  'texte' => $a ? (string) ($a['titre'] !== '' ? $a['titre'] : $a['activite']) : '', 'app' => (string) ($a['app'] ?? ''),
                  'faites' => $a && $a['faites'] !== null ? (int) $a['faites'] : null, 'total' => $a && $a['total'] !== null ? (int) $a['total'] : null,
                  'finies' => count(array_filter($acts, fn($x) => (int) ($x['fin'] ?? 0) >= $debut))];
    }
    arsort($ateliers);   // l'atelier où travaillent le plus d'élèves pendant ce cours
    $atelier = '';
    $cle_atelier = (string) array_key_first($ateliers);
    if ($ateliers) {
        [$app, $id_atelier] = explode('|', $cle_atelier, 2);
        $st = $pdo->prepare('SELECT titre FROM catalogue_ateliers WHERE app = ? AND atelier = ?');
        $st->execute([$app, $id_atelier]);
        $atelier = (string) ($st->fetchColumn() ?: '');
    }
    if ($atelier === '' && ($courant = atelier_courant_classe($classe_id))) {
        $atelier = (string) $courant['titre'];
        $cle_atelier = $cle_atelier ?: (string) $courant['cle'];
    }
    return ['classe' => (string) $classe['nom'], 'groupe' => $groupe_id ? (string) (groupe_par_id($groupe_id)['nom'] ?? '') : '', 'classe_id' => $classe_id, 'groupe_id' => $groupe_id,
            'eleves' => $res, 'compte' => $compte, 'atelier' => $atelier, 'cle_atelier' => $cle_atelier];
}

/** Description du cours en ce moment pour le navigateur, ou null. */
function cours_direct(): ?array
{
    $c = cours_en_ce_moment();
    return $c ? ['cle' => $c['date'] . ' ' . $c['debut'] . ' ' . (int) $c['classe_id'] . '-' . (int) ($c['groupe_id'] ?? 0),
        'classe_id' => (int) $c['classe_id'], 'groupe_id' => (int) ($c['groupe_id'] ?? 0), 'classe' => (string) $c['classe'],
        'debut' => $c['debut'], 'fin' => $c['fin']] : null;
}

/**
 * ?p=direct[&classe=3&groupe=5] : cours en ce moment et état des élèves de la classe demandée (sinon de celle qui a cours).
 * Réponse : { ok, cours: {cle, classe_id, groupe_id, classe, debut, fin} | null, direct: {…} | null }
 */
function envoyer_direct(): never
{
    $cours = cours_direct();
    $classe_id = (int) ($_GET['classe'] ?? 0) ?: (int) ($cours['classe_id'] ?? 0);
    $groupe_id = isset($_GET['classe']) ? (int) ($_GET['groupe'] ?? 0) : (int) ($cours['groupe_id'] ?? 0);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode(['ok' => true, 'cours' => $cours, 'direct' => $classe_id ? direct_classe($classe_id, $groupe_id) : null], JSON_UNESCAPED_UNICODE);
    exit;
}

/** Script du suivi en direct (public/admin/direct.js), à mettre après le HTML où il s'affiche. */
function script_direct(): void
{
    echo '<script src="direct.js?v=' . (@filemtime(__DIR__ . '/../public/admin/direct.js') ?: 1) . '"></script>';
}
