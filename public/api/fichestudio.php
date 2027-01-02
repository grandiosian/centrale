<?php
/**
 * FicheStudio (outil réservé à l'enseignant, servi par /admin/appli.php/fichestudio/) : classes et avancement
 * de la correction projetée en classe.
 *
 * GET  → { ok, simulation (accueil sur « Simulées »), classes: [{ id: "c5", nom, court, niveau, etablissement, groupes: [{ id: "c5g2", nom }] }],
 *          cours: { cible, libelle, debut, fin, maintenant } | null,      (cours en cours, sinon le prochain du jour)
 *          avancement: { "<cible>": { "<document>": {…} } } }
 * GET  ?ateliers                 → { ok, cours: { cible, intitule, debut, fin, moment: encours|fini|prochain } | null,
 *          ateliers: { "c5": [{ cle, titre, groupe, etat, ouvre_le, jusqu_au, fichier, devine, present, suivi }] },
 *          applications: { "netsim": "NetSim" } }      (suivi : avancement des élèves, { "c5": { eleves, commences, finis, taux } })
 *      tous les ateliers de chaque classe et leur fiche papier (lib/correction_ateliers.php) ; lecture seule
 * POST { cible, doc, avancement: {…} | null, age? }  → enregistre (ou efface) l'avancement d'une classe pour un document
 *      (age : ms depuis la modification ; 409 si la Centrale a plus récent).
 * POST ?exercice { app, atelier, activite }  → { ok, adresse } : exercice d'une application, à afficher à côté de la fiche
 *      (session d'essai d'un élève de test, lib/admin_tester.php ; l'adresse contient son jeton : jamais en cache)
 * GET  ?eleve_essai               → { ok, eleves: [{ id, classe, nom }], choisi } : élèves de test proposés pour ces exercices
 * POST ?eleve_essai { eleve }     → { ok } : élève retenu pour les prochains (400 si ce n'est pas un élève de test)
 * GET  ?documents                → { ok, documents: [{ nom, taille, maj }] }  documents de l'enseignant (.fstudio)
 * GET  ?document=<nom>           → le document (JSON FicheStudio, images intégrées)
 * GET  ?calendriers              → { ok, calendriers: { "c5": [{ app, atelier, titre, seances, ouvre_le, jusqu_au, doc, contenus }] } }
 *      calendrier des ateliers de chaque classe, dans l'ordre (page Calendrier) ; « Mes ateliers » de FicheStudio le suit
 * GET  ?annee                    → { ok, aujourdhui, fin, seances: { "c5": ["2026-09-03", …] }, vacances: { "c5": [{ libelle, debut, fin }] } }
 *      jours de cours de chaque classe sur l'année scolaire (emploi du temps) et vacances (fin : jour de reprise) ; lecture seule
 * POST ?document=<nom>           (corps : le document en JSON) → l'enregistre ; ?document=<nom>&supprimer → le retire
 *      &nouveau : 409 si ce document existe déjà (envoi groupé de « Mes ateliers » : rien n'est jamais remplacé)
 *      &garder&lu=<maj>-<taille> : mise à jour groupée ; la version remplacée est gardée (une par document), 409 si le document a
 *      changé depuis qu'il a été lu. &revenir : échange le document et la version gardée (GET ?documents : « avant » = sa date)
 * GET  ?resumes                  → { ok, resumes: { "<document>": { taille, maj, lecture, resume, mini } } }  cartes de « Mes ateliers »
 *      (résumé et petite image), pour ne pas télécharger tous les documents ; absentes si le document a changé depuis
 * POST ?resume=<document>        { lecture, resume, mini } → les enregistre
 * GET  ?pieces                   → { ok, pieces: [{ nom, taille, maj }] }  anciens ateliers en PDF, diaporama ou dessin Affinity
 * GET  ?piece=<nom.ext>          → le fichier ; POST ?piece=<nom.ext> (application/octet-stream) → l'enregistre, 409 s'il existe
 *
 * Seulement pour la session enseignant (cookie centrale_admin, SameSite=Strict) ; pas d'en-tête CORS, et le POST
 * exige du JSON : un autre site ne peut ni lire ni écrire. Rien de nominatif : des classes et des numéros de feuille.
 */
declare(strict_types=1);

require __DIR__ . '/../../lib/api.php';
require_once __DIR__ . '/../../lib/simulation.php';

header('X-Content-Type-Options: nosniff');

$enseignant = session_enseignant();   // prolonge la session (lib/commun.php)
if (!$enseignant) {
    envoyer_json(401, ['ok' => false, 'erreur' => "Connectez-vous à l'espace enseignant de la Centrale."]);
}

$pdo = db();

/** Cibles existantes : « c<classe> » et « c<classe>g<groupe> ». */
function cibles_valides(PDO $pdo): array
{
    $ok = [];
    foreach ($pdo->query('SELECT id FROM classes') as $c) {
        $ok['c' . $c['id']] = true;
    }
    foreach ($pdo->query('SELECT id, classe_id FROM groupes') as $g) {
        $ok['c' . $g['classe_id'] . 'g' . $g['id']] = true;
    }
    return $ok;
}

// --- Documents de l'enseignant (.fstudio, images intégrées), rangés dans data/fichestudio/ : hors racine web ---
const DOSSIER_DOCS = DOSSIER_DATA . '/fichestudio';
const TAILLE_MAX_DOC = 60 * 1024 * 1024;

/** Nom de document sûr (lettres accentuées, chiffres, espace, _ - . ( ) ; sans extension) ou null. */
function nom_document(string $nom): ?string
{
    $nom = trim(preg_replace('/\.fstudio$/i', '', $nom) ?? '');
    return $nom !== '' && $nom[0] !== '.' && mb_strlen($nom) <= 120 && preg_match('/^[\p{L}\p{N} _.()\'-]+$/u', $nom) ? $nom : null;
}

/** Écrit un fichier de l'enseignant en une fois (jamais un fichier à moitié écrit). $nouveau : faux s'il existe déjà. */
function ecrire_fichier_enseignant(string $chemin, string $corps, bool $nouveau = false): bool
{
    if (!is_dir(dirname($chemin))) {
        mkdir(dirname($chemin), 0700, true);
    }
    $tmp = $chemin . '.' . bin2hex(random_bytes(4)) . '.tmp';
    if (@file_put_contents($tmp, $corps) !== strlen($corps)) {   // disque plein : écriture incomplète
        @unlink($tmp);
        envoyer_json(507, ['ok' => false, 'erreur' => "Enregistrement impossible sur le serveur (place insuffisante ?)."]);
    }
    if ($nouveau) {   // le nom est réservé d'abord : pas d'écrasement, même avec deux envois en même temps
        $reserve = @fopen($chemin, 'x');
        if ($reserve === false) {
            @unlink($tmp);
            return false;
        }
        fclose($reserve);
    }
    if (!rename($tmp, $chemin)) {
        @unlink($tmp);
        envoyer_json(500, ['ok' => false, 'erreur' => 'Enregistrement impossible sur le serveur.']);
    }
    return true;
}

/** Version gardée d'un document lors de la dernière mise à jour : data/fichestudio/avant/. */
function version_avant(string $nom): string
{
    return DOSSIER_DOCS . '/avant/' . $nom . '.fstudio';
}

// --- Résumés et miniatures des documents (cartes de « Mes ateliers ») : data/fichestudio/resumes/ ---
const DOSSIER_RESUMES = DOSSIER_DOCS . '/resumes';
if (isset($_GET['resumes'])) {
    $resumes = [];
    foreach (glob(DOSSIER_RESUMES . '/*.json') ?: [] as $f) {
        $nom = basename($f, '.json');
        $doc = DOSSIER_DOCS . '/' . $nom . '.fstudio';
        $r = json_decode((string) file_get_contents($f), true);
        // document remplacé depuis : son ancien résumé ne vaut plus rien
        if (is_array($r) && is_file($doc) && $r['taille'] === filesize($doc) && $r['maj'] === filemtime($doc)) {
            $resumes[$nom] = $r;
        }
    }
    envoyer_json(200, ['ok' => true, 'resumes' => (object) $resumes]);
}
if (isset($_GET['resume'])) {
    $nom = nom_document((string) $_GET['resume']);
    $doc = DOSSIER_DOCS . '/' . $nom . '.fstudio';
    if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !str_contains($_SERVER['CONTENT_TYPE'] ?? '', 'application/json')) {
        envoyer_json(415, ['ok' => false, 'erreur' => 'JSON attendu.']);
    }
    if ($nom === null || !is_file($doc)) {
        envoyer_json(404, ['ok' => false, 'erreur' => 'Document introuvable.']);
    }
    $corps = (string) file_get_contents('php://input', false, null, 0, 256 * 1024 + 1);
    $r = strlen($corps) <= 256 * 1024 ? json_decode($corps, true) : null;
    $mini = is_array($r) ? ($r['mini'] ?? null) : null;
    if (!is_array($r) || !(($r['resume'] ?? null) === null || is_array($r['resume']))
        || !($mini === null || (is_string($mini) && preg_match('#^data:image/jpeg;base64,[A-Za-z0-9+/=]+$#', $mini)))) {
        envoyer_json(400, ['ok' => false, 'erreur' => 'Résumé invalide.']);
    }
    ecrire_fichier_enseignant(DOSSIER_RESUMES . '/' . $nom . '.json', json_encode([
        'taille' => filesize($doc), 'maj' => filemtime($doc), 'lecture' => (int) ($r['lecture'] ?? 0), 'resume' => $r['resume'] ?? null, 'mini' => $mini,
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    envoyer_json(200, ['ok' => true]);
}

// --- Anciens ateliers que FicheStudio ne convertit pas (PDF, diaporama, dessin Affinity) : data/fichestudio/pieces/ ---
const DOSSIER_PIECES = DOSSIER_DOCS . '/pieces';
const SIGNATURES_PIECES = ['pdf' => '%PDF', 'pptx' => "PK\x03\x04", 'afdesign' => "\x00\xFFKA", 'af' => "\x00\xFFKA"];
if (isset($_GET['pieces'])) {
    $liste = [];
    foreach (glob(DOSSIER_PIECES . '/*') ?: [] as $f) {
        if (isset(SIGNATURES_PIECES[pathinfo($f, PATHINFO_EXTENSION)])) {
            $liste[] = ['nom' => basename($f), 'taille' => filesize($f), 'maj' => filemtime($f)];
        }
    }
    envoyer_json(200, ['ok' => true, 'pieces' => $liste]);
}
if (isset($_GET['piece'])) {
    $ext = strtolower(pathinfo((string) $_GET['piece'], PATHINFO_EXTENSION));
    $nom = nom_document(pathinfo((string) $_GET['piece'], PATHINFO_FILENAME));
    if ($nom === null || !isset(SIGNATURES_PIECES[$ext]) || str_contains((string) $_GET['piece'], '/')) {
        envoyer_json(400, ['ok' => false, 'erreur' => 'Nom de fichier invalide.']);
    }
    $chemin = DOSSIER_PIECES . '/' . $nom . '.' . $ext;
    if ($_SERVER['REQUEST_METHOD'] === 'GET') {
        if (!is_file($chemin)) {
            envoyer_json(404, ['ok' => false, 'erreur' => 'Fichier introuvable.']);
        }
        header('Cache-Control: private, no-store');
        header('Content-Type: application/octet-stream');
        header('Content-Disposition: attachment');
        header('Content-Length: ' . filesize($chemin));
        readfile($chemin);
        exit;
    }
    // « octet-stream » : un autre site ne peut pas l'envoyer sans accord préalable (CORS), comme le JSON des documents
    if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !str_contains($_SERVER['CONTENT_TYPE'] ?? '', 'application/octet-stream')) {
        envoyer_json(415, ['ok' => false, 'erreur' => 'Fichier attendu.']);
    }
    $corps = (string) file_get_contents('php://input', false, null, 0, TAILLE_MAX_DOC + 1);
    if (strlen($corps) > TAILLE_MAX_DOC) {
        envoyer_json(413, ['ok' => false, 'erreur' => 'Fichier trop volumineux (60 Mo au plus).']);
    }
    if (!str_starts_with($corps, SIGNATURES_PIECES[$ext])) {
        envoyer_json(400, ['ok' => false, 'erreur' => "Ce fichier n'est pas un $ext."]);
    }
    if (!ecrire_fichier_enseignant($chemin, $corps, true)) {
        envoyer_json(409, ['ok' => false, 'erreur' => 'Ce fichier est déjà sur la Centrale.']);
    }
    envoyer_json(200, ['ok' => true, 'nom' => $nom . '.' . $ext, 'taille' => strlen($corps)]);
}

if (isset($_GET['documents'])) {
    $liste = [];
    foreach (glob(DOSSIER_DOCS . '/*.fstudio') ?: [] as $f) {
        $liste[] = ['nom' => basename($f, '.fstudio'), 'taille' => filesize($f), 'maj' => filemtime($f),
                    'avant' => @filemtime(version_avant(basename($f, '.fstudio'))) ?: null];
    }
    usort($liste, fn($a, $b) => strcasecmp($a['nom'], $b['nom']));
    envoyer_json(200, ['ok' => true, 'documents' => $liste, 'garde' => true]);
}
if (isset($_GET['document'])) {
    $nom = nom_document((string) $_GET['document']);
    if ($nom === null) {
        envoyer_json(400, ['ok' => false, 'erreur' => 'Nom de document invalide.']);
    }
    $chemin = DOSSIER_DOCS . '/' . $nom . '.fstudio';
    if ($_SERVER['REQUEST_METHOD'] === 'GET') {
        if (!is_file($chemin)) {
            envoyer_json(404, ['ok' => false, 'erreur' => 'Document introuvable.']);
        }
        // gardé par le navigateur, revalidé à chaque ouverture : 304 sans renvoyer les Mo du document s'il n'a pas changé
        $etag = '"' . dechex(filemtime($chemin) ?: 0) . '-' . dechex(filesize($chemin) ?: 0) . '"';
        header('Cache-Control: private, no-cache');
        header('ETag: ' . $etag);
        if (trim((string) ($_SERVER['HTTP_IF_NONE_MATCH'] ?? '')) === $etag) {
            http_response_code(304);
            exit;
        }
        header('Content-Type: application/json; charset=utf-8');
        header('Content-Length: ' . filesize($chemin));
        readfile($chemin);
        exit;
    }
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_GET['supprimer'])) {
        if (is_file($chemin)) {
            unlink($chemin);
        }
        @unlink(DOSSIER_RESUMES . '/' . $nom . '.json');
        @unlink(version_avant($nom));
        envoyer_json(200, ['ok' => true]);
    }
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_GET['revenir'])) {
        $avant = version_avant($nom);
        if (!is_file($chemin) || !is_file($avant)) {
            envoyer_json(404, ['ok' => false, 'erreur' => "Pas de version gardée pour ce document."]);
        }
        $tmp = $avant . '.' . bin2hex(random_bytes(4)) . '.tmp';
        if (!rename($chemin, $tmp) || !rename($avant, $chemin) || !rename($tmp, $avant)) {
            if (!is_file($chemin)) {   // jamais sans document
                @rename(is_file($tmp) ? $tmp : $avant, $chemin);
            }
            envoyer_json(500, ['ok' => false, 'erreur' => 'Retour impossible sur le serveur.']);
        }
        envoyer_json(200, ['ok' => true]);
    }
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        if (!str_contains($_SERVER['CONTENT_TYPE'] ?? '', 'application/json')) {
            envoyer_json(415, ['ok' => false, 'erreur' => 'JSON attendu.']);
        }
        $corps = (string) file_get_contents('php://input', false, null, 0, TAILLE_MAX_DOC + 1);
        if (strlen($corps) > TAILLE_MAX_DOC) {
            envoyer_json(413, ['ok' => false, 'erreur' => 'Document trop volumineux (60 Mo au plus).']);
        }
        if (isset($_GET['nouveau']) && is_file($chemin)) {
            envoyer_json(409, ['ok' => false, 'erreur' => 'Ce document est déjà sur la Centrale.']);
        }
        // contrôle léger (le document peut peser des dizaines de Mo) : objet JSON au format FicheStudio
        if (($corps[0] ?? '') !== '{' || !preg_match('/"format"\s*:\s*"fichestudio"/', $corps)) {
            envoyer_json(400, ['ok' => false, 'erreur' => "Ce n'est pas un document FicheStudio."]);
        }
        if (isset($_GET['garder'])) {   // la copie d'abord : si elle échoue (disque plein), rien n'est remplacé
            if (!is_file($chemin) || (string) ($_GET['lu'] ?? '') !== filemtime($chemin) . '-' . filesize($chemin)) {
                envoyer_json(409, ['ok' => false, 'erreur' => 'Ce document a changé sur la Centrale entre-temps : recommencez.']);
            }
            $avant = version_avant($nom);
            if (!is_dir(dirname($avant))) {
                mkdir(dirname($avant), 0700, true);
            }
            $copie = $avant . '.' . bin2hex(random_bytes(4)) . '.tmp';
            if (!@copy($chemin, $copie) || filesize($copie) !== filesize($chemin) || !touch($copie, filemtime($chemin)) || !rename($copie, $avant)) {
                @unlink($copie);
                envoyer_json(507, ['ok' => false, 'erreur' => "Copie de l'ancienne version impossible sur le serveur (place insuffisante ?)."]);
            }
        }
        if (!ecrire_fichier_enseignant($chemin, $corps, isset($_GET['nouveau']))) {
            envoyer_json(409, ['ok' => false, 'erreur' => 'Ce document est déjà sur la Centrale.']);
        }
        envoyer_json(200, ['ok' => true, 'nom' => $nom, 'taille' => strlen($corps), 'maj' => time()]);
    }
    envoyer_json(405, ['ok' => false, 'erreur' => 'Méthode non prise en charge.']);
}

// --- Élève de test avec lequel ces exercices s'ouvrent (jamais un vrai élève : son travail serait modifié) ---
if (isset($_GET['eleve_essai'])) {
    require_once __DIR__ . '/../../lib/admin_tester.php';
    $tests = array_values(array_filter(eleves_test(), fn($e) => $e['test']));
    header('Cache-Control: no-store');
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        if (!str_contains($_SERVER['CONTENT_TYPE'] ?? '', 'application/json')) {
            envoyer_json(415, ['ok' => false, 'erreur' => 'JSON attendu.']);
        }
        $e = json_decode((string) file_get_contents('php://input', false, null, 0, 4096), true);
        $id = is_array($e) && is_int($e['eleve'] ?? null) ? $e['eleve'] : 0;
        if (!in_array($id, array_column($tests, 'id'), true)) {
            envoyer_json(400, ['ok' => false, 'erreur' => "Cet élève n'est pas un élève de test."]);
        }
        definir_reglage('eleve_exercice', (string) $id);
        envoyer_json(200, ['ok' => true]);
    }
    envoyer_json(200, ['ok' => true, 'choisi' => eleve_exercice()['id'] ?? 0, 'eleves' => array_map(
        fn($e) => ['id' => $e['id'], 'classe' => $e['classe'], 'nom' => $e['identifiant'] ?: $e['classe'] . ' · ' . $e['etiquette']], $tests)]);
}

// --- Exercice d'une application, affiché par FicheStudio à côté de la fiche ---
if (isset($_GET['exercice'])) {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !str_contains($_SERVER['CONTENT_TYPE'] ?? '', 'application/json')) {
        envoyer_json(415, ['ok' => false, 'erreur' => 'JSON attendu.']);
    }
    require_once __DIR__ . '/../../lib/admin_tester.php';
    $e = json_decode((string) file_get_contents('php://input', false, null, 0, 4096), true);
    $lu = fn(string $k) => is_array($e) && is_string($e[$k] ?? null) ? $e[$k] : '';
    $adresse = adresse_exercice_essai($lu('app'), $lu('atelier'), $lu('activite'));
    header('Cache-Control: no-store');
    if ($adresse === '') {
        envoyer_json(404, ['ok' => false, 'erreur' => "Cet exercice n'est plus au catalogue de la Centrale."]);
    }
    envoyer_json(200, ['ok' => true, 'adresse' => $adresse]);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!str_contains($_SERVER['CONTENT_TYPE'] ?? '', 'application/json')) {
        envoyer_json(415, ['ok' => false, 'erreur' => 'JSON attendu.']);
    }
    $brut = (string) file_get_contents('php://input', false, null, 0, 512 * 1024 + 1);
    if (strlen($brut) > 512 * 1024) {
        envoyer_json(413, ['ok' => false, 'erreur' => 'Avancement trop volumineux.']);
    }
    $e = json_decode($brut, true);
    $cible = is_array($e) ? (string) ($e['cible'] ?? '') : '';
    $doc = is_array($e) ? trim((string) ($e['doc'] ?? '')) : '';
    if (!isset(cibles_valides($pdo)[$cible]) || $doc === '' || mb_strlen($doc) > 200) {
        envoyer_json(400, ['ok' => false, 'erreur' => 'Classe ou document inconnu.']);
    }
    $av = $e['avancement'] ?? null;
    // Envoi retardé (gardé sur un poste pendant une coupure ou une session expirée) : « age » = millisecondes depuis la
    // modification, mesurées sur l'horloge du poste (pas d'écart d'heure). Si la Centrale a reçu entre-temps une version
    // plus récente (autre poste), on la garde : 409. Marge de 2 min pour les envois ordinaires qui se croisent.
    if (isset($e['age']) && is_numeric($e['age'])) {
        $modifie = time() - (int) round(max(0, (float) $e['age']) / 1000);
        $st = $pdo->prepare('SELECT maj FROM fichestudio_avancement WHERE cible = ? AND doc = ?');
        $st->execute([$cible, $doc]);
        $maj = $st->fetchColumn();
        if ($maj !== false && (int) $maj > $modifie + 120) {
            envoyer_json(409, ['ok' => false, 'erreur' => 'Une version plus récente est déjà enregistrée.', 'maj' => (int) $maj]);
        }
    }
    if ($av === null) {
        $pdo->prepare('DELETE FROM fichestudio_avancement WHERE cible = ? AND doc = ?')->execute([$cible, $doc]);
    } elseif (is_array($av)) {
        $pdo->prepare('INSERT INTO fichestudio_avancement (cible, doc, valeur, maj) VALUES (?, ?, ?, ?)
            ON CONFLICT (cible, doc) DO UPDATE SET valeur = excluded.valeur, maj = excluded.maj')
            ->execute([$cible, $doc, json_encode($av, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), time()]);
    } else {
        envoyer_json(400, ['ok' => false, 'erreur' => 'Avancement invalide.']);
    }
    envoyer_json(200, ['ok' => true, 'maj' => time()]);
}

// --- Calendrier des ateliers de chaque classe (lecture seule ; il se modifie dans la page Calendrier) ---
if (isset($_GET['calendriers'])) {
    $titres = [];
    foreach ($pdo->query('SELECT app, atelier, titre FROM catalogue_ateliers') as $r) {
        $titres[$r['app'] . '|' . $r['atelier']] = $r['titre'];
    }
    $parcours = $pdo->query('SELECT id, nom FROM parcours')->fetchAll(PDO::FETCH_KEY_PAIR);
    $etapes = [];   // parcours → titres des ateliers de ses étapes, sans doublon
    foreach ($pdo->query('SELECT parcours_id, titre, app, activite FROM parcours_etapes ORDER BY parcours_id, ordre') as $r) {
        $t = $titres[$r['app'] . '|' . explode('/', (string) $r['activite'], 2)[0]] ?? $r['titre'];
        $etapes[(int) $r['parcours_id']][$t] = true;
    }
    $calendriers = [];
    foreach ($pdo->query('SELECT DISTINCT classe_id FROM progression_ateliers')->fetchAll(PDO::FETCH_COLUMN) as $cid) {
        $fins = echeances_progression((int) $cid);
        foreach (progression_classe((int) $cid) as $r) {
            $cle = $r['app'] . '|' . $r['atelier'];
            $est_parcours = $r['app'] === APP_PARCOURS;
            $calendriers['c' . $cid][] = [
                'app' => $r['app'], 'atelier' => (string) $r['atelier'],
                'titre' => (string) (($est_parcours ? $parcours[(int) $r['atelier']] ?? '' : $titres[$cle] ?? '') ?: $r['atelier']),
                'seances' => $r['seances'], 'ouvre_le' => (string) $r['ouvre_le'],
                'jusqu_au' => (string) ($fins[$r['app']][$r['atelier']] ?? ''),
                'doc' => $est_parcours ? '' : (string) reglage('fiche_atelier:' . $cle, ''),
                'contenus' => $est_parcours ? array_map('strval', array_keys($etapes[(int) $r['atelier']] ?? [])) : [],
            ];
        }
    }
    envoyer_json(200, ['ok' => true, 'calendriers' => (object) $calendriers]);
}

if (isset($_GET['annee'])) {   // « Mes ateliers », vue de l'année : dates prévues des ateliers pas encore au calendrier
    require_once __DIR__ . '/../../lib/frise_annee.php';   // seances_annee_etablissement()
    $aujourdhui = aujourd_hui();
    [$a1, $a2] = explode('-', annee_scolaire($aujourdhui));
    $fin = max("$a2-07-07", $aujourdhui);   // comme la frise de l'accueil
    $seances = $vacances = [];
    foreach ($pdo->query('SELECT * FROM etablissements')->fetchAll() as $etab) {
        foreach (seances_annee_etablissement($etab, "$a1-08-01", $fin) as $cid => $dates) {
            $seances['c' . $cid] = $dates;
            $vacances['c' . $cid] = array_map(fn($v) => ['libelle' => (string) $v['libelle'], 'debut' => $v['debut'], 'fin' => $v['fin']],
                array_values(array_filter(vacances_de((int) $etab['id']), fn($v) => $v['fin'] > "$a1-08-31" && $v['debut'] < $fin)));
        }
    }
    envoyer_json(200, ['ok' => true, 'aujourdhui' => $aujourdhui, 'fin' => $fin, 'seances' => (object) $seances, 'vacances' => (object) $vacances]);
}

// --- Classes, groupes (demi-groupes) et établissement ---
$etabs = [];
foreach ($pdo->query('SELECT id, nom FROM etablissements') as $et) {
    $etabs[(int) $et['id']] = $et['nom'];
}
$groupes = [];
foreach ($pdo->query('SELECT id, classe_id, nom FROM groupes ORDER BY ordre, nom') as $g) {
    $groupes[(int) $g['classe_id']][] = ['id' => 'c' . $g['classe_id'] . 'g' . $g['id'], 'nom' => $g['nom']];
}
require_once __DIR__ . '/../../lib/admin_accueil.php';   // mode_classes_accueil(), atelier_courant_classe(), fiche_pour_atelier()
$simu = mode_classes_accueil() === 'simulees';   // interrupteur « Mes classes | Simulées » de l'accueil
$classes = [];
foreach ($pdo->query('SELECT * FROM classes ORDER BY nom COLLATE NOCASE') as $c) {
    $eid = (int) ($c['etablissement_id'] ?? 0);
    $classes[] = [
        'id' => 'c' . $c['id'], 'nom' => $c['nom'], 'court' => nom_court_classe($c), 'niveau' => niveau_classe($c['nom']) ?? '',
        'etablissement' => $etabs[$eid] ?? '', 'simule' => isset($etabs[$eid]) && est_etablissement_simule($etabs[$eid]),
        'groupes' => $groupes[(int) $c['id']] ?? [],
    ];
}
// établissements réels d'abord, puis classes sans établissement (TEST…), puis simulées ; par nom. En simulation : les simulées en premier
usort($classes, fn($a, $b) => ($simu ? $b['simule'] <=> $a['simule'] : $a['simule'] <=> $b['simule']) ?: (($a['etablissement'] === '') <=> ($b['etablissement'] === ''))
    ?: strcasecmp($a['etablissement'], $b['etablissement']) ?: strcasecmp($a['nom'], $b['nom']));

// --- Ateliers de chaque classe et cours du moment (espace Présentation) : lecture seule ---
if (isset($_GET['ateliers'])) {
    require_once __DIR__ . '/../../lib/reperes.php';              // atelier où travaillent les élèves, à défaut de calendrier
    require_once __DIR__ . '/../../lib/correction_ateliers.php';
    $ateliers = [];
    foreach ($pdo->query('SELECT * FROM classes')->fetchAll() as $c) {
        $ateliers['c' . $c['id']] = ateliers_correction_classe($c);
    }
    envoyer_json(200, ['ok' => true, 'cours' => cours_correction(), 'applications' => (object) applications_correction(), 'ateliers' => (object) $ateliers]);
}

// --- Cours en cours (ou terminé depuis moins de 10 min, pour marquer la fin), sinon le prochain du jour ---
$cours = null;
$maintenant = new DateTimeImmutable('now', fuseau());
$hm = $maintenant->format('H:i');
$apres = $maintenant->modify('-10 minutes')->format('H:i');
foreach (seances_du_jour(aujourd_hui()) as $s) {
    if ($s['statut'] === 'annule' || est_etablissement_simule($s['etablissement']) !== $simu) {
        continue;
    }
    $en_cours = $s['debut'] <= $hm && $apres < $s['fin'];
    if ($en_cours || ($s['debut'] > $hm && $cours === null)) {
        $cours = ['cible' => 'c' . $s['classe_id'] . ($s['groupe_id'] ? 'g' . $s['groupe_id'] : ''), 'libelle' => $s['classe'],
                  'intitule' => $s['intitule'], 'debut' => $s['debut'], 'fin' => $s['fin'], 'maintenant' => $en_cours];
        if ($en_cours) {
            break;
        }
    }
}

// --- Avancement enregistré ---
$avancement = [];
$valides = cibles_valides($pdo);
foreach ($pdo->query('SELECT cible, doc, valeur FROM fichestudio_avancement') as $r) {
    $v = json_decode($r['valeur'], true);
    if (isset($valides[$r['cible']]) && is_array($v)) {
        $avancement[$r['cible']][$r['doc']] = $v;
    }
}

envoyer_json(200, ['ok' => true, 'classes' => $classes, 'cours' => $cours, 'avancement' => (object) $avancement, 'simulation' => $simu]);
