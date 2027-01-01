<?php
/**
 * Centrale élèves — fonctions communes (base de données, codes, sécurité).
 *
 * Ce dossier "lib" et le dossier "data" sont EN DEHORS de la racine web :
 * personne ne peut les télécharger depuis internet.
 */
declare(strict_types=1);

const DOSSIER_DATA = __DIR__ . '/../data';
const VERSION_CENTRALE = '1.0';

/**
 * Version en cours de la Centrale : version.json, écrit par le déploiement (.github/workflows/deploy.yml : commit, date,
 * message, mise en ligne), sinon le dépôt git local (essais). ['commit', 'date', 'message', 'deploye', 'source' => deploiement|local]
 */
function version_deployee(): array
{
    static $v = null;
    if ($v !== null) {
        return $v;
    }
    $racine = dirname(__DIR__);
    $j = is_file($racine . '/version.json') ? json_decode((string) file_get_contents($racine . '/version.json'), true) : null;
    if (is_array($j) && !empty($j['commit'])) {
        return $v = array_map('strval', $j) + ['date' => '', 'message' => '', 'deploye' => '', 'source' => 'deploiement'];
    }
    $v = ['commit' => '', 'date' => '', 'message' => '', 'deploye' => '', 'source' => 'local'];
    $git = $racine . '/.git';
    $head = trim((string) @file_get_contents($git . '/HEAD'));
    $sha = $head;
    $fichier = $git . '/HEAD';
    if (str_starts_with($head, 'ref: ')) {
        $ref = substr($head, 5);
        $fichier = $git . '/' . $ref;
        $sha = trim((string) @file_get_contents($fichier));
        if ($sha === '' && preg_match('/^([0-9a-f]{40}) ' . preg_quote($ref, '/') . '$/m', (string) @file_get_contents($git . '/packed-refs'), $m)) {
            $sha = $m[1];
            $fichier = $git . '/packed-refs';
        }
    }
    if (preg_match('/^[0-9a-f]{7,40}$/', $sha)) {
        $v['commit'] = substr($sha, 0, 7);
        $v['date'] = date('c', (int) @filemtime($fichier));
    }
    return $v;
}

/** « TEST », « 5TEST », « 4 TEST », « 3-TEST » (et les classes simulées « 5SIM ») : classes réservées aux essais de l'enseignant
 * (espace enseignant, et api/essai.php : changer d'élève dans un essai). */
function est_classe_test(string $nom): bool
{
    return (bool) preg_match('/^(?:[3-6][\s_-]?)?(?:TEST|SIM)$/i', trim($nom));
}

/**
 * Classe de test (TEST, 5TEST, 4TEST…) : ses élèves ont tous les ateliers de leur niveau, ouverts à la suite, sans calendrier.
 * Les classes simulées (5SIM…) n'en font pas partie : elles suivent leur calendrier, comme de vraies classes.
 */
function est_classe_acces_libre(string $nom): bool
{
    return est_classe_test($nom) && !preg_match('/SIM$/i', trim($nom));
}

/** Copies des applications servies par la Centrale (miroirs.txt) : [nom => ['date' => ISO, 'commit' => court]], d'après leur fichier .copie. */
function copies_applications(): array
{
    $res = [];
    foreach (['/../public/miroir/', '/../prive/miroir/'] as $d) {
        foreach (glob(__DIR__ . $d . '*/.copie') ?: [] as $f) {
            $l = preg_split('/\s+/', trim((string) @file_get_contents($f)));
            $res[basename(dirname($f))] = ['date' => (string) ($l[0] ?? ''), 'commit' => (string) ($l[1] ?? '')];
        }
    }
    ksort($res);
    return $res;
}

/** Connexion à la base SQLite (créée automatiquement au premier appel). */
/**
 * Logos des applications, repris de leur charte graphique (NetSim/CHARTE-GRAPHIQUE.md, etabli3d/…, TechnoStudio/…).
 * Mêmes dessins que LOGOS dans public/index.php (le portail élève, sans PHP commun) : modifier les deux ensemble.
 * Les couleurs viennent de la feuille de style (.app-netsim…, variables --app, --app-2, --app-3, --app-trait).
 */
const LOGOS_APPS = [
    'netsim' => '<svg viewBox="0 0 28 28" aria-hidden="true"><path d="M7 20L14 7l7 13z" fill="none" stroke="var(--app-trait)" stroke-width="2"/>'
        . '<circle cx="14" cy="7" r="4" fill="var(--app)"/><circle cx="7" cy="20" r="4" fill="var(--app-2)"/><circle cx="21" cy="20" r="4" fill="var(--app-3)"/></svg>',
    'etabli3d' => '<svg viewBox="0 0 32 32" aria-hidden="true" fill="none" stroke="var(--app)" stroke-width="2.4" stroke-linejoin="round">'
        . '<path d="M16 3 28 9.5v13L16 29 4 22.5v-13z"/><path d="M4 9.5 16 16l12-6.5M16 16v13"/></svg>',
    'technostudio' => '<svg viewBox="0 0 512 512" aria-hidden="true"><rect width="512" height="512" rx="112" fill="#2F57A1"/>'
        . '<path d="M120 176h272M256 176v208" stroke="#fff" stroke-width="28" stroke-linecap="round"/><circle cx="120" cy="176" r="30" fill="#F5C400"/>'
        . '<circle cx="392" cy="176" r="30" fill="#fff"/><circle cx="256" cy="384" r="34" fill="#fff"/></svg>',
];

/** Icône d'une application pour l'espace enseignant : son logo de charte, sinon l'icône déclarée ($secours), sinon 🧩. */
function icone_app(string $app, ?string $secours = ''): string
{
    if (isset(LOGOS_APPS[$app])) {
        return '<span class="logo-app app-' . $app . '" aria-hidden="true">' . LOGOS_APPS[$app] . '</span>';
    }
    return '<span class="icone-app-secours" aria-hidden="true">' . htmlspecialchars((string) ($secours ?: '🧩'), ENT_QUOTES) . '</span>';
}

/** Logo de la Centrale : le mot « Centrale » entouré d'un rectangle arrondi relié à quatre nœuds. Dessiné en ligne (couleurs du thème). */
function logo_centrale(int $hauteur = 40): string
{
    $largeur = (int) round($hauteur * 150 / 62);
    return '<svg class="logo" role="img" aria-label="Centrale" width="' . $largeur . '" height="' . $hauteur . '" viewBox="0 -12 150 62">'
        . '<rect x="2.5" y="2.5" width="145" height="45" rx="7" fill="none" style="stroke:var(--accent)" stroke-width="5"/>'
        . '<path d="M63 2.5 A12 12 0 0 1 87 2.5 Z" style="fill:var(--accent)"/>'
        . '<text x="75" y="25" text-anchor="middle" dominant-baseline="central" style="fill:var(--texte)" '
        . 'font-family="system-ui, -apple-system, sans-serif" font-size="22" font-weight="700">Centrale</text></svg>';
}

/**
 * Requête dont fetch() et fetchColumn() lisent UNE ligne puis referment la lecture. Sans cela, SQLite garde la lecture
 * ouverte tant que la requête existe : si deux élèves écrivent alors au même moment, l'un reçoit aussitôt « database is
 * locked » (erreur 500), sans attendre busy_timeout. Pour lire plusieurs lignes : fetchAll() ou foreach, jamais
 * fetch() en boucle.
 */
final class RequeteUneLigne extends PDOStatement
{
    public function fetch(int $mode = PDO::FETCH_DEFAULT, int $cursorOrientation = PDO::FETCH_ORI_NEXT, int $cursorOffset = 0): mixed
    {
        $r = parent::fetch($mode, $cursorOrientation, $cursorOffset);
        $this->closeCursor();
        return $r;
    }

    public function fetchColumn(int $column = 0): mixed
    {
        $r = parent::fetchColumn($column);
        $this->closeCursor();
        return $r;
    }
}

function db(): PDO
{
    static $pdo = null;
    if ($pdo !== null) {
        return $pdo;
    }
    if (!is_dir(DOSSIER_DATA)) {
        mkdir(DOSSIER_DATA, 0700, true);
        // Protection supplémentaire si le dossier se retrouvait un jour dans la racine web.
        file_put_contents(DOSSIER_DATA . '/.htaccess', "Require all denied\n");
    }
    $pdo = new PDO('sqlite:' . DOSSIER_DATA . '/centrale.sqlite');
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
    $pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS, [RequeteUneLigne::class]);
    $pdo->exec('PRAGMA foreign_keys = ON');
    $pdo->exec('PRAGMA busy_timeout = 5000');
    creer_tables($pdo);
    preparer_empreintes($pdo);
    return $pdo;
}

function creer_tables(PDO $pdo): void
{
    $pdo->exec(<<<SQL
        CREATE TABLE IF NOT EXISTS reglages (
            cle    TEXT PRIMARY KEY,
            valeur TEXT
        );
        CREATE TABLE IF NOT EXISTS classes (
            id      INTEGER PRIMARY KEY AUTOINCREMENT,
            nom     TEXT NOT NULL UNIQUE COLLATE NOCASE,
            cree_le INTEGER NOT NULL
        );
        CREATE TABLE IF NOT EXISTS depots (
            id        INTEGER PRIMARY KEY AUTOINCREMENT,
            classe_id INTEGER NOT NULL REFERENCES classes(id) ON DELETE CASCADE,
            app       TEXT NOT NULL DEFAULT '*',
            url       TEXT NOT NULL,
            mdp       TEXT NOT NULL DEFAULT '',
            UNIQUE (classe_id, app)
        );
        CREATE TABLE IF NOT EXISTS eleves (
            id                 INTEGER PRIMARY KEY AUTOINCREMENT,
            classe_id          INTEGER NOT NULL REFERENCES classes(id) ON DELETE CASCADE,
            etiquette          TEXT NOT NULL,
            code_hash          TEXT NOT NULL UNIQUE,
            actif              INTEGER NOT NULL DEFAULT 1,
            cree_le            INTEGER NOT NULL,
            derniere_connexion INTEGER
        );
        CREATE TABLE IF NOT EXISTS echecs (
            cle TEXT NOT NULL,
            ts  INTEGER NOT NULL
        );
        CREATE INDEX IF NOT EXISTS idx_echecs ON echecs (cle, ts);

        -- Sessions des élèves (jeton donné après la saisie du code)
        CREATE TABLE IF NOT EXISTS sessions (
            jeton_hash TEXT PRIMARY KEY,
            eleve_id   INTEGER NOT NULL REFERENCES eleves(id) ON DELETE CASCADE,
            expire     INTEGER NOT NULL
        );
        CREATE INDEX IF NOT EXISTS idx_sessions_expire ON sessions (expire);

        -- Données sauvegardées par les applications (JSON), par élève / atelier / clé
        CREATE TABLE IF NOT EXISTS donnees (
            eleve_id INTEGER NOT NULL REFERENCES eleves(id) ON DELETE CASCADE,
            app      TEXT NOT NULL,
            cle      TEXT NOT NULL,
            valeur   TEXT NOT NULL,
            taille   INTEGER NOT NULL,
            maj      INTEGER NOT NULL,
            PRIMARY KEY (eleve_id, app, cle)
        );
        -- Anciennes versions (une toutes les 10 minutes au plus, 10 gardées par clé)
        CREATE TABLE IF NOT EXISTS donnees_versions (
            id       INTEGER PRIMARY KEY AUTOINCREMENT,
            eleve_id INTEGER NOT NULL REFERENCES eleves(id) ON DELETE CASCADE,
            app      TEXT NOT NULL,
            cle      TEXT NOT NULL,
            valeur   TEXT NOT NULL,
            taille   INTEGER NOT NULL,
            maj      INTEGER NOT NULL
        );
        CREATE INDEX IF NOT EXISTS idx_versions ON donnees_versions (eleve_id, app, cle, maj);

        -- Fichiers des élèves (stockés dans data/fichiers, hors de la racine web)
        CREATE TABLE IF NOT EXISTS fichiers (
            id       INTEGER PRIMARY KEY AUTOINCREMENT,
            eleve_id INTEGER NOT NULL REFERENCES eleves(id) ON DELETE CASCADE,
            app      TEXT NOT NULL,
            nom      TEXT NOT NULL,
            type     TEXT NOT NULL DEFAULT 'application/octet-stream',
            taille   INTEGER NOT NULL,
            chemin   TEXT NOT NULL,
            maj      INTEGER NOT NULL,
            UNIQUE (eleve_id, app, nom)
        );

        -- Ressources déposées par l'enseignant pour un atelier (lisibles par tous les élèves)
        CREATE TABLE IF NOT EXISTS ressources (
            id     INTEGER PRIMARY KEY AUTOINCREMENT,
            app    TEXT NOT NULL,
            nom    TEXT NOT NULL,
            type   TEXT NOT NULL DEFAULT 'application/octet-stream',
            taille INTEGER NOT NULL,
            chemin TEXT NOT NULL,
            maj    INTEGER NOT NULL,
            UNIQUE (app, nom)
        );

        -- Avancement déclaré par les applications : une ligne par élève / atelier / activité
        CREATE TABLE IF NOT EXISTS progression (
            eleve_id  INTEGER NOT NULL REFERENCES eleves(id) ON DELETE CASCADE,
            app       TEXT NOT NULL,
            activite  TEXT NOT NULL,
            titre     TEXT NOT NULL DEFAULT '',
            statut    TEXT NOT NULL DEFAULT 'commence',   -- commence | termine
            faites    INTEGER,                             -- étapes faites (meilleur résultat)
            total     INTEGER,                             -- nombre d'étapes
            score     REAL,                                -- meilleur score
            score_max REAL,
            details   TEXT,                                -- JSON libre (réponses, erreurs…)
            debut     INTEGER NOT NULL,
            maj       INTEGER NOT NULL,
            fin       INTEGER,
            PRIMARY KEY (eleve_id, app, activite)
        );
        CREATE INDEX IF NOT EXISTS idx_progression_app ON progression (app, activite);

        -- Catalogue des activités d'un atelier (déclaré par l'application) : colonnes du suivi
        CREATE TABLE IF NOT EXISTS activites (
            app      TEXT NOT NULL,
            activite TEXT NOT NULL,
            titre    TEXT NOT NULL DEFAULT '',
            groupe   TEXT NOT NULL DEFAULT '',
            total    INTEGER,
            ordre    INTEGER NOT NULL DEFAULT 0,
            PRIMARY KEY (app, activite)
        );

        -- Parcours : enchaînement d'étapes, éventuellement dans plusieurs logiciels
        CREATE TABLE IF NOT EXISTS parcours (
            id          INTEGER PRIMARY KEY AUTOINCREMENT,
            nom         TEXT NOT NULL,
            description TEXT NOT NULL DEFAULT '',
            classes     TEXT NOT NULL DEFAULT '',          -- "5A,5B" ; vide = toutes les classes
            cree_le     INTEGER NOT NULL
        );
        -- Ateliers proposés aux élèves sur le portail (registre des applications)
        CREATE TABLE IF NOT EXISTS ateliers (
            id          INTEGER PRIMARY KEY AUTOINCREMENT,
            app         TEXT NOT NULL UNIQUE,
            nom         TEXT NOT NULL,
            description TEXT NOT NULL DEFAULT '',
            url         TEXT NOT NULL,
            icone       TEXT NOT NULL DEFAULT '',
            classes     TEXT NOT NULL DEFAULT '',          -- vide = toutes les classes
            ordre       INTEGER NOT NULL DEFAULT 0,
            actif       INTEGER NOT NULL DEFAULT 1,
            urls_secours TEXT NOT NULL DEFAULT ''          -- autres adresses, une par ligne
        );

        -- Journal des ouvertures d'ateliers : d'où l'application a été chargée (pas d'adresse IP)
        CREATE TABLE IF NOT EXISTS connexions (
            id       INTEGER PRIMARY KEY AUTOINCREMENT,
            eleve_id INTEGER NOT NULL REFERENCES eleves(id) ON DELETE CASCADE,
            app      TEXT NOT NULL,
            origine  TEXT NOT NULL,                          -- ex. https://grandiosian.github.io
            moyen    TEXT NOT NULL,                          -- code | portail
            ts       INTEGER NOT NULL
        );
        CREATE INDEX IF NOT EXISTS idx_connexions ON connexions (eleve_id, ts);

        -- ===== Organisation : établissements, grilles horaires, salles, emploi du temps =====
        CREATE TABLE IF NOT EXISTS etablissements (
            id              INTEGER PRIMARY KEY AUTOINCREMENT,
            nom             TEXT NOT NULL,
            zone            TEXT NOT NULL DEFAULT '',        -- A, B, C ou vide (vacances scolaires)
            ab_actif        INTEGER NOT NULL DEFAULT 0,      -- semaines A/B
            ref_semaine_a   TEXT NOT NULL DEFAULT '',        -- un lundi de semaine A (AAAA-MM-JJ)
            ab_sans_vacances INTEGER NOT NULL DEFAULT 1,     -- les semaines de vacances ne comptent pas dans l'alternance
            samedi          INTEGER NOT NULL DEFAULT 0,      -- cours le samedi
            couleur         TEXT NOT NULL DEFAULT '',
            cree_le         INTEGER NOT NULL
        );
        -- Grille horaire : M1 08:00-08:55, M2…
        CREATE TABLE IF NOT EXISTS creneaux (
            id              INTEGER PRIMARY KEY AUTOINCREMENT,
            etablissement_id INTEGER NOT NULL REFERENCES etablissements(id) ON DELETE CASCADE,
            ordre           INTEGER NOT NULL,
            libelle         TEXT NOT NULL,
            debut           TEXT NOT NULL,                   -- HH:MM
            fin             TEXT NOT NULL
        );
        CREATE TABLE IF NOT EXISTS vacances (
            id              INTEGER PRIMARY KEY AUTOINCREMENT,
            etablissement_id INTEGER NOT NULL REFERENCES etablissements(id) ON DELETE CASCADE,
            libelle         TEXT NOT NULL,
            debut           TEXT NOT NULL,                   -- premier jour sans cours (AAAA-MM-JJ)
            fin             TEXT NOT NULL,                   -- jour de reprise (exclu)
            source          TEXT NOT NULL DEFAULT 'manuel'   -- officiel | manuel
        );
        -- Salles et leur plan (objets placés : tables, postes, places élèves…)
        CREATE TABLE IF NOT EXISTS salles (
            id              INTEGER PRIMARY KEY AUTOINCREMENT,
            etablissement_id INTEGER NOT NULL REFERENCES etablissements(id) ON DELETE CASCADE,
            nom             TEXT NOT NULL,
            plan            TEXT NOT NULL DEFAULT ''         -- JSON { largeur, hauteur, objets: [...] }
        );
        -- Placement des élèves d'une classe dans une salle : place -> élève
        CREATE TABLE IF NOT EXISTS placements (
            classe_id INTEGER NOT NULL REFERENCES classes(id) ON DELETE CASCADE,
            salle_id  INTEGER NOT NULL REFERENCES salles(id) ON DELETE CASCADE,
            place     TEXT NOT NULL,
            eleve_id  INTEGER NOT NULL REFERENCES eleves(id) ON DELETE CASCADE,
            PRIMARY KEY (classe_id, salle_id, place)
        );
        -- Versions nommées d'un plan (début d'année, Toussaint, atelier…) : carte = { place: eleve_id }
        CREATE TABLE IF NOT EXISTS plans_versions (
            id        INTEGER PRIMARY KEY AUTOINCREMENT,
            classe_id INTEGER NOT NULL REFERENCES classes(id) ON DELETE CASCADE,
            groupe_id INTEGER NOT NULL DEFAULT 0,
            salle_id  INTEGER NOT NULL REFERENCES salles(id) ON DELETE CASCADE,
            nom       TEXT NOT NULL,
            carte     TEXT NOT NULL DEFAULT '{}',
            cree_le   TEXT NOT NULL DEFAULT ''
        );
        -- Cours récurrents (emploi du temps de la semaine type)
        CREATE TABLE IF NOT EXISTS cours (
            id              INTEGER PRIMARY KEY AUTOINCREMENT,
            classe_id       INTEGER NOT NULL REFERENCES classes(id) ON DELETE CASCADE,
            jour            INTEGER NOT NULL,                -- 1 = lundi … 6 = samedi
            creneau_id      INTEGER NOT NULL REFERENCES creneaux(id) ON DELETE CASCADE,
            duree           INTEGER NOT NULL DEFAULT 1,      -- en nombre de créneaux
            semaine         TEXT NOT NULL DEFAULT '',        -- '' = toutes, 'A' ou 'B'
            salle_id        INTEGER REFERENCES salles(id) ON DELETE SET NULL,
            intitule        TEXT NOT NULL DEFAULT '',
            debut           TEXT NOT NULL DEFAULT '',        -- date de début (vide = toujours)
            fin             TEXT NOT NULL DEFAULT ''         -- date de fin (vide = toujours)
        );
        -- Modifications ponctuelles : cours annulé, modifié (déplacé, autre salle, note) ou ajouté
        CREATE TABLE IF NOT EXISTS seances_modifiees (
            id              INTEGER PRIMARY KEY AUTOINCREMENT,
            cours_id        INTEGER REFERENCES cours(id) ON DELETE CASCADE,  -- vide = cours ajouté
            classe_id       INTEGER NOT NULL REFERENCES classes(id) ON DELETE CASCADE,
            date_origine    TEXT NOT NULL DEFAULT '',        -- date prévue du cours récurrent
            statut          TEXT NOT NULL,                   -- annule | modifie | ajoute
            date            TEXT NOT NULL DEFAULT '',        -- date effective (modifie / ajoute)
            creneau_id      INTEGER REFERENCES creneaux(id) ON DELETE SET NULL,
            duree           INTEGER NOT NULL DEFAULT 1,
            salle_id        INTEGER REFERENCES salles(id) ON DELETE SET NULL,
            intitule        TEXT NOT NULL DEFAULT '',
            note            TEXT NOT NULL DEFAULT ''
        );
        CREATE INDEX IF NOT EXISTS idx_seances_date ON seances_modifiees (date);
        CREATE INDEX IF NOT EXISTS idx_seances_origine ON seances_modifiees (cours_id, date_origine);
        CREATE TABLE IF NOT EXISTS parcours_etapes (
            id          INTEGER PRIMARY KEY AUTOINCREMENT,
            parcours_id INTEGER NOT NULL REFERENCES parcours(id) ON DELETE CASCADE,
            ordre       INTEGER NOT NULL,
            titre       TEXT NOT NULL,
            app         TEXT NOT NULL,
            activite    TEXT NOT NULL DEFAULT '',          -- vide = tout l'atelier
            url         TEXT NOT NULL DEFAULT ''
        );
        SQL);
    ajouter_colonne($pdo, 'ateliers', 'urls_secours', "TEXT NOT NULL DEFAULT ''");
    ajouter_colonne($pdo, 'ateliers', 'descripteur', "TEXT NOT NULL DEFAULT ''");       // centrale.json lu (passerelle.atelier)
    ajouter_colonne($pdo, 'ateliers', 'descripteur_url', "TEXT NOT NULL DEFAULT ''");
    ajouter_colonne($pdo, 'ateliers', 'descripteur_lu', 'INTEGER NOT NULL DEFAULT 0');
    // Emplacements de chaque application (local, GitHub Pages, GitLab Pages, alwaysdata) : voir adresses_atelier().
    $avait_emplacements = in_array('url_local', array_column($pdo->query('PRAGMA table_info(ateliers)')->fetchAll(), 'name'), true);
    foreach (EMPLACEMENTS as $type => $_) {
        ajouter_colonne($pdo, 'ateliers', 'url_' . $type, "TEXT NOT NULL DEFAULT ''");
    }
    if (!$avait_emplacements) {
        // Première fois : on range les adresses déjà connues (principale + secours) dans les bons emplacements.
        foreach ($pdo->query('SELECT * FROM ateliers')->fetchAll() as $a) {
            $r = ranger_adresses(array_merge([$a['url']], preg_split('/\R/', (string) $a['urls_secours']) ?: []), $a['app']);
            $pdo->prepare('UPDATE ateliers SET url_local = ?, url_github = ?, url_gitlab = ?, url_alwaysdata = ?, urls_secours = ? WHERE id = ?')
                ->execute([$r['local'], $r['github'], $r['gitlab'], $r['alwaysdata'], implode("\n", $r['autres']), $a['id']]);
        }
    }
    // Activation d'un atelier par calendrier : fenêtres de disponibilité par classe/groupe.
    // Aucune fenêtre pour un atelier = visible en permanence (comportement historique).
    $pdo->exec("CREATE TABLE IF NOT EXISTS atelier_activations (
        id            INTEGER PRIMARY KEY AUTOINCREMENT,
        app           TEXT    NOT NULL,
        classe_id     INTEGER NOT NULL REFERENCES classes(id) ON DELETE CASCADE,
        groupe_id     INTEGER NOT NULL DEFAULT 0,          -- 0 = toute la classe
        mode          TEXT    NOT NULL DEFAULT 'periode',  -- 'periode' | 'cours'
        pendant_cours INTEGER NOT NULL DEFAULT 0,          -- mode 'cours' : 1 = seulement pendant le créneau
        debut         TEXT    NOT NULL DEFAULT '',          -- mode 'periode' : AAAA-MM-JJ (vide = sans borne)
        fin           TEXT    NOT NULL DEFAULT '',          -- mode 'periode' : AAAA-MM-JJ
        actif         INTEGER NOT NULL DEFAULT 1,
        cree_le       INTEGER NOT NULL DEFAULT 0
    )");
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_activations_app ON atelier_activations (app, classe_id)');
    ajouter_colonne($pdo, 'classes', 'etablissement_id', 'INTEGER REFERENCES etablissements(id) ON DELETE SET NULL');
    ajouter_colonne($pdo, 'etablissements', 'code', "TEXT NOT NULL DEFAULT ''");   // 3 lettres, dans les codes élèves
    ajouter_colonne($pdo, 'eleves', 'surnom', "TEXT NOT NULL DEFAULT ''");          // identifiant : 4C-LHA-<surnom>
    // Dernière remise à zéro du travail de l'élève (horodatage) : ce que le navigateur avait gardé d'avant n'est plus accepté
    ajouter_colonne($pdo, 'eleves', 'remis_le', 'INTEGER NOT NULL DEFAULT 0');
    ajouter_colonne($pdo, 'sessions', 'essai', 'INTEGER NOT NULL DEFAULT 0');     // 1 = ouverte par l'enseignant (« Tester à la place d'un élève »)
    ajouter_colonne($pdo, 'sessions', 'vue', "TEXT NOT NULL DEFAULT ''");
    ajouter_colonne($pdo, 'sessions', 'vu', 'INTEGER NOT NULL DEFAULT 0');   // dernier appel de l'élève (à la minute près) : « connecté » sur le plan de l'accueil          // essai : 'eleve' ou 'enseignant' (interrupteur des applications)
    // Groupes d'une classe (demi-groupes GR1 / GR2…) : un élève appartient à un groupe au plus
    $pdo->exec('CREATE TABLE IF NOT EXISTS groupes (
        id        INTEGER PRIMARY KEY AUTOINCREMENT,
        classe_id INTEGER NOT NULL REFERENCES classes(id) ON DELETE CASCADE,
        nom       TEXT NOT NULL,
        ordre     INTEGER NOT NULL DEFAULT 0
    )');
    ajouter_colonne($pdo, 'eleves', 'groupe_id', 'INTEGER REFERENCES groupes(id) ON DELETE SET NULL');
    ajouter_colonne($pdo, 'cours', 'groupe_id', 'INTEGER REFERENCES groupes(id) ON DELETE SET NULL');
    ajouter_colonne($pdo, 'seances_modifiees', 'groupe_id', 'INTEGER REFERENCES groupes(id) ON DELETE SET NULL');
    // FicheStudio (outil enseignant) : avancement de la correction projetée, par classe ou groupe (cible « c5 », « c5g2 »)
    // et par document. valeur = JSON de FicheStudio { last, mark, sessions, pages } (lu tel quel, jamais interprété ici)
    $pdo->exec('CREATE TABLE IF NOT EXISTS fichestudio_avancement (
        cible  TEXT NOT NULL,
        doc    TEXT NOT NULL,
        valeur TEXT NOT NULL,
        maj    INTEGER NOT NULL,
        PRIMARY KEY (cible, doc)
    )');
    // Suivi de classe noté par l'enseignant (feuille de séance, appel, cartons, statuts…), synchronisé entre ses
    // ordinateurs : une ligne par unité (élève et séance, incident, élève…), rangée par numéro d'élève — jamais de nom
    // (les noms et photos restent dans le navigateur). valeur = JSON tel que l'enregistre admin.js ; NULL = effacé
    // (gardé pour que les autres ordinateurs l'effacent aussi). classe_id 0 : réglages communs (critères).
    $pdo->exec('CREATE TABLE IF NOT EXISTS suivi_classe (
        classe_id INTEGER NOT NULL,
        type      TEXT NOT NULL,
        cle       TEXT NOT NULL,
        valeur    TEXT,
        maj       INTEGER NOT NULL,
        PRIMARY KEY (classe_id, type, cle)
    )');
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_suivi_maj ON suivi_classe (maj)');
    // Ateliers transversaux : parcours individuel ou en équipe, étapes qui reçoivent / produisent des fichiers
    ajouter_colonne($pdo, 'parcours', 'mode', "TEXT NOT NULL DEFAULT 'individuel'");      // individuel | equipe
    ajouter_colonne($pdo, 'parcours', 'deblocage', "TEXT NOT NULL DEFAULT 'libre'");      // libre | ordre | validation
    // Boutons des applications dans un parcours : « ← » (avant) et bouton du bas (après) mènent à l'étape d'à côté
    // ('etape') ou à la Centrale ('portail') ; une étape peut changer le réglage du parcours ('' = celui du parcours)
    ajouter_colonne($pdo, 'parcours', 'avant', "TEXT NOT NULL DEFAULT 'etape'");
    ajouter_colonne($pdo, 'parcours', 'apres', "TEXT NOT NULL DEFAULT 'etape'");
    ajouter_colonne($pdo, 'parcours_etapes', 'avant', "TEXT NOT NULL DEFAULT ''");
    ajouter_colonne($pdo, 'parcours_etapes', 'apres', "TEXT NOT NULL DEFAULT ''");
    ajouter_colonne($pdo, 'parcours_etapes', 'consigne', "TEXT NOT NULL DEFAULT ''");
    ajouter_colonne($pdo, 'parcours_etapes', 'entrees', "TEXT NOT NULL DEFAULT ''");      // « cahier.json, chassis.glb »
    ajouter_colonne($pdo, 'parcours_etapes', 'sorties', "TEXT NOT NULL DEFAULT ''");
    $pdo->exec("CREATE TABLE IF NOT EXISTS equipes (
        id        INTEGER PRIMARY KEY AUTOINCREMENT,
        classe_id INTEGER NOT NULL REFERENCES classes(id) ON DELETE CASCADE,
        nom       TEXT NOT NULL,
        ordre     INTEGER NOT NULL DEFAULT 0
    )");
    ajouter_colonne($pdo, 'eleves', 'equipe_id', 'INTEGER REFERENCES equipes(id) ON DELETE SET NULL');
    // Équipe refaite alors que son dossier de projet a du travail : gardée « ancienne » (archivee = date) avec ses membres
    // d'alors (JSON d'identifiants d'élèves), pour que l'enseignant retrouve le dossier ; jamais proposée aux élèves.
    ajouter_colonne($pdo, 'equipes', 'archivee', 'INTEGER NOT NULL DEFAULT 0');
    ajouter_colonne($pdo, 'equipes', 'membres', "TEXT NOT NULL DEFAULT ''");
    // Îlot du plan de classe d'où vient l'équipe (« îlot 3 »), vide pour une équipe tirée au hasard ou faite à la main
    ajouter_colonne($pdo, 'equipes', 'ilot', "TEXT NOT NULL DEFAULT ''");
    // Rôle de l'élève dans son équipe (ROLES_EQUIPE : chef, secretaire…), vide = aucun
    ajouter_colonne($pdo, 'eleves', 'role_equipe', "TEXT NOT NULL DEFAULT ''");
    // Fichiers fournis par l'enseignant pour un parcours (gabarits, consignes, modèles de départ)
    $pdo->exec("CREATE TABLE IF NOT EXISTS parcours_fournis (
        id          INTEGER PRIMARY KEY AUTOINCREMENT,
        parcours_id INTEGER NOT NULL REFERENCES parcours(id) ON DELETE CASCADE,
        nom         TEXT NOT NULL,
        chemin      TEXT NOT NULL,
        taille      INTEGER NOT NULL,
        type        TEXT NOT NULL DEFAULT 'application/octet-stream',
        maj         INTEGER NOT NULL,
        UNIQUE (parcours_id, nom)
    )");
    // Dossier de projet : fichiers d'un élève (proprietaire « e12 ») ou d'une équipe (« q5 ») pour un parcours
    $pdo->exec("CREATE TABLE IF NOT EXISTS projet_fichiers (
        id          INTEGER PRIMARY KEY AUTOINCREMENT,
        parcours_id INTEGER NOT NULL REFERENCES parcours(id) ON DELETE CASCADE,
        proprietaire TEXT NOT NULL,
        nom         TEXT NOT NULL,
        chemin      TEXT NOT NULL,
        taille      INTEGER NOT NULL,
        type        TEXT NOT NULL DEFAULT 'application/octet-stream',
        maj         INTEGER NOT NULL,
        version     INTEGER NOT NULL DEFAULT 1,
        auteur_id   INTEGER REFERENCES eleves(id) ON DELETE SET NULL,
        etape       INTEGER,
        UNIQUE (parcours_id, proprietaire, nom)
    )");
    // Bibliothèque : activités proposées par l'enseignant à une classe (groupe_id 0 = classe entière) ou à un groupe
    $pdo->exec("CREATE TABLE IF NOT EXISTS propositions (
        id        INTEGER PRIMARY KEY AUTOINCREMENT,
        app       TEXT NOT NULL,
        activite  TEXT NOT NULL,
        classe_id INTEGER NOT NULL REFERENCES classes(id) ON DELETE CASCADE,
        groupe_id INTEGER NOT NULL DEFAULT 0,
        pour_le   TEXT NOT NULL DEFAULT '',
        consigne  TEXT NOT NULL DEFAULT '',
        cree_le   INTEGER NOT NULL,
        UNIQUE (app, activite, classe_id, groupe_id)
    )");
    creer_tables_competences($pdo);   // évaluations des compétences, compétences des étapes de parcours
    creer_tables_catalogue($pdo);     // ateliers importés depuis les applications
    creer_tables_progression($pdo);   // progression des ateliers par classe (dates, étapes une à une)
    creer_tables_hors_ligne($pdo);    // ateliers hors ligne (portables) : fichiers préparés, rendus ; validation de l'enseignant
    creer_tables_etapes_activite($pdo);  // étapes réussies, passées, réussies après coup (colonne progression.etapes)
    creer_tables_remise_atelier($pdo);   // atelier remis à zéro pour un élève test (bouton ↺ de l'essai)
    creer_tables_evaluations_ateliers($pdo);   // évaluation d'un atelier : fermée par défaut, ouverte par l'enseignant
    // Mesures envoyées avec la progression (monitoring) : cumuls de l'application, remplacés à chaque envoi
    foreach (['temps_actif', 'essais', 'questions', 'premier_coup', 'revelees', 'delai_median'] as $c) {
        ajouter_colonne($pdo, 'progression', $c, 'INTEGER');
    }
    ajouter_colonne($pdo, 'progression', 'mesures', 'TEXT');   // JSON : détail par question [{ q, essais, ok1, okA, delai, revele }]
    $pdo->exec("CREATE TABLE IF NOT EXISTS parcours_validations (
        parcours_id  INTEGER NOT NULL REFERENCES parcours(id) ON DELETE CASCADE,
        proprietaire TEXT NOT NULL,
        ordre        INTEGER NOT NULL,
        valide_le    INTEGER NOT NULL,
        PRIMARY KEY (parcours_id, proprietaire, ordre)
    )");
    // Plans de classe : un placement par classe ENTIÈRE (groupe 0) ou par groupe
    $cols = array_column($pdo->query('PRAGMA table_info(placements)')->fetchAll(), 'name');
    if (!in_array('groupe_id', $cols, true)) {
        $pdo->exec('BEGIN IMMEDIATE');   // une seule requête fait la migration
        $cols = array_column($pdo->query('PRAGMA table_info(placements)')->fetchAll(), 'name');
        if (in_array('groupe_id', $cols, true)) {
            $pdo->exec('COMMIT');
            return;
        }
        $pdo->exec('CREATE TABLE placements_v2 (
            classe_id INTEGER NOT NULL REFERENCES classes(id) ON DELETE CASCADE,
            groupe_id INTEGER NOT NULL DEFAULT 0,
            salle_id  INTEGER NOT NULL REFERENCES salles(id) ON DELETE CASCADE,
            place     TEXT NOT NULL,
            eleve_id  INTEGER NOT NULL REFERENCES eleves(id) ON DELETE CASCADE,
            PRIMARY KEY (classe_id, groupe_id, salle_id, place)
        )');
        $pdo->exec('INSERT INTO placements_v2 (classe_id, groupe_id, salle_id, place, eleve_id) SELECT classe_id, 0, salle_id, place, eleve_id FROM placements');
        $pdo->exec('DROP TABLE placements');
        $pdo->exec('ALTER TABLE placements_v2 RENAME TO placements');
        $pdo->exec('COMMIT');
    }
}

/** Ajoute une colonne à une table existante (mise à jour d'une base créée par une version précédente). */
function ajouter_colonne(PDO $pdo, string $table, string $colonne, string $definition): void
{
    $colonnes = array_column($pdo->query("PRAGMA table_info($table)")->fetchAll(), 'name');
    if (!in_array($colonne, $colonnes, true)) {
        $pdo->exec("ALTER TABLE $table ADD COLUMN $colonne $definition");
    }
}

/* ---------- Origine des connexions ---------- */

/** Nom lisible de l'hébergement d'une application, d'après son origine (https://hote). */
function nom_origine(string $origine): string
{
    $hote = strtolower((string) parse_url($origine, PHP_URL_HOST));
    $port = parse_url($origine, PHP_URL_PORT);
    $ici = strtolower((string) ($_SERVER['HTTP_HOST'] ?? ''));
    return match (true) {
        $hote === '' => 'inconnue',
        $hote . ($port ? ':' . $port : '') === $ici => 'Serveur (Centrale)',
        str_ends_with($hote, '.github.io') => 'GitHub',
        str_ends_with($hote, 'forge.apps.education.fr') || str_contains($hote, 'gitlab') => 'Forge / GitLab',
        str_ends_with($hote, '.alwaysdata.net') => 'alwaysdata',
        $hote === 'localhost' || $hote === '127.0.0.1' => 'Ordinateur local',
        default => $hote,
    };
}

/** Enregistre l'ouverture d'un atelier par un élève (origine = site qui héberge l'application). */
function noter_connexion(int $eleve_id, string $app, string $moyen): void
{
    $origine = (string) ($_SERVER['HTTP_ORIGIN'] ?? '');
    if ($origine === '' || $origine === 'null') {
        // Même site que la Centrale : le navigateur n'envoie pas toujours l'en-tête Origin
        $origine = (est_https() ? 'https://' : 'http://') . ($_SERVER['HTTP_HOST'] ?? '');
    }
    db()->prepare('INSERT INTO connexions (eleve_id, app, origine, moyen, ts) VALUES (?, ?, ?, ?, ?)')
        ->execute([$eleve_id, $app, mb_substr($origine, 0, 200), $moyen, time()]);
    // On ne garde que 120 jours d'historique
    if (random_int(1, 50) === 1) {
        db()->prepare('DELETE FROM connexions WHERE ts < ?')->execute([time() - 120 * 86400]);
    }
}

/* ---------- Disponibilité des adresses (ateliers) ---------- */

/**
 * L'adresse répond-elle ? Vérifié par le serveur (pas par le navigateur de l'élève),
 * avec un cache de 5 minutes pour ne pas ralentir le portail.
 */
function adresse_repond(string $url): bool
{
    // Adresse sur ce serveur (ex. copie de secours /miroir/netsim/) : on regarde directement le disque
    $p = parse_url($url);
    $domaine = strtolower((string) ($p['host'] ?? '')) === hote_domaine_centrale() && hote_domaine_centrale() !== '';
    if (meme_serveur($p) || $domaine) {   // ce serveur, ou son nom de domaine : même disque
        if (preg_match('#^/miroir/([A-Za-z0-9_-]+)/#', (string) ($p['path'] ?? ''), $m)) {
            return is_file(__DIR__ . '/../public/miroir/' . $m[1] . '/index.html');
        }
        return true;
    }
    $cle = 'etat_url:' . md5($url);
    $cache = reglage($cle);
    if ($cache !== null) {
        [$ok, $quand] = explode('|', $cache) + [1 => 0];
        if (time() - (int) $quand < 300) {
            return $ok === '1';
        }
    }
    $ok = false;
    if (function_exists('curl_init')) {
        $c = curl_init($url);
        curl_setopt_array($c, [CURLOPT_NOBODY => true, CURLOPT_FOLLOWLOCATION => true, CURLOPT_MAXREDIRS => 3,
            CURLOPT_CONNECTTIMEOUT => 3, CURLOPT_TIMEOUT => 4, CURLOPT_RETURNTRANSFER => true,
            CURLOPT_USERAGENT => 'Centrale-eleves (verification)']);
        curl_exec($c);
        $code = (int) curl_getinfo($c, CURLINFO_RESPONSE_CODE);
        // curl_close() est inutile depuis PHP 8.0 (le handle est libéré automatiquement) et déprécié en 8.5.
        // Redirigé vers un autre site (ex. page de connexion de la Forge pour un projet absent ou privé) : ne répond pas
        $final = strtolower((string) parse_url((string) curl_getinfo($c, CURLINFO_EFFECTIVE_URL), PHP_URL_HOST));
        $ok = $code >= 200 && $code < 400 && $final === strtolower((string) parse_url($url, PHP_URL_HOST));
    } else {
        $ctx = stream_context_create(['http' => ['method' => 'HEAD', 'timeout' => 4, 'ignore_errors' => true]]);
        $h = @get_headers($url, false, $ctx);
        $ok = $h && preg_match('#\s[23]\d\d\s#', (string) $h[0]);
    }
    definir_reglage($cle, ($ok ? '1' : '0') . '|' . time());
    return $ok;
}

/* ---------- Emplacements des applications (local, GitHub, GitLab, alwaysdata) ---------- */

/** Emplacements possibles d'une application (colonnes url_<type> de la table ateliers). */
const EMPLACEMENTS = [
    'local'      => 'Local (copie sur cet ordinateur)',
    'domaine'    => 'Nom de domaine de la Centrale',
    'github'     => 'GitHub Pages',
    'gitlab'     => 'GitLab Pages (Forge ÉdNat)',
    'alwaysdata' => 'Serveur alwaysdata',
];

/** Ordre de préférence par défaut, selon l'endroit où tourne la Centrale. */
const ORDRE_EMPLACEMENTS = [
    'local'    => 'local,github,gitlab,domaine,alwaysdata',
    'en_ligne' => 'domaine,alwaysdata,github,gitlab',   // d'abord la copie de ce serveur (son nom de domaine) : l'app y parle à cette Centrale
];

/** Nom de domaine de la Centrale en ligne, par défaut (réglage « domaine_centrale », page Applications ; vide = aucun). */
const DOMAINE_CENTRALE_DEFAUT = 'https://technoversailles.fr';

/** Nom de domaine de la Centrale (« https://technoversailles.fr », sans / final), ou '' s'il n'y en a pas. */
function domaine_centrale(): string
{
    static $d = null;   // lu une fois par page (type_emplacement l'appelle souvent)
    if ($d === null) {
        $d = rtrim(trim((string) reglage('domaine_centrale', DOMAINE_CENTRALE_DEFAUT)), '/');
        $d = preg_match('#^https?://[^/\s]+$#', $d) ? $d : '';
    }
    return $d;
}

/** Hôte du nom de domaine de la Centrale (« technoversailles.fr »), ou ''. */
function hote_domaine_centrale(): string
{
    return strtolower((string) parse_url(domaine_centrale(), PHP_URL_HOST));
}

/** Chemin de la copie d'une application sur la Centrale (« /miroir/netsim/ »), d'après ses emplacements ; null s'il n'y en a pas. */
function chemin_miroir(array $atelier): ?string
{
    foreach (['url_local', 'url_alwaysdata', 'url_domaine'] as $champ) {
        $chemin = (string) parse_url((string) ($atelier[$champ] ?? ''), PHP_URL_PATH);
        if (preg_match('#^(/miroir/[A-Za-z0-9_-]+/)#', $chemin, $m)) {
            return $m[1];
        }
    }
    return null;
}

/** Type d'emplacement d'une adresse, d'après son hôte (« autre » si inconnu). */
function type_emplacement(string $url): string
{
    if (str_starts_with($url, '/')) {
        return 'local';                                   // chemin sur la Centrale, ex. /miroir/netsim/
    }
    $hote = strtolower((string) parse_url($url, PHP_URL_HOST));
    return match (true) {
        hote_local($hote) => 'local',
        $hote !== '' && ($hote === hote_domaine_centrale() || $hote === 'www.' . hote_domaine_centrale()) => 'domaine',
        str_ends_with($hote, '.github.io') => 'github',
        str_ends_with($hote, 'forge.apps.education.fr') || str_contains($hote, 'gitlab') => 'gitlab',
        str_ends_with($hote, '.alwaysdata.net') => 'alwaysdata',
        default => 'autre',
    };
}

/** Hôte d'un ordinateur de la classe : localhost, adresse privée (192.168…, 10…), nom en .local. */
function hote_local(string $hote): bool
{
    $hote = trim(strtolower($hote), '[]');
    if ($hote === 'localhost' || $hote === '::1' || str_ends_with($hote, '.localhost') || str_ends_with($hote, '.local')) {
        return true;
    }
    return filter_var($hote, FILTER_VALIDATE_IP) !== false
        && filter_var($hote, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false;
}

/** Où tourne cette Centrale : « local » ou « en_ligne » (réglage « lieu_centrale », automatique par défaut). */
function lieu_centrale(): string
{
    $r = reglage('lieu_centrale', 'auto');
    if ($r === 'local' || $r === 'en_ligne') {
        return $r;
    }
    return hote_local((string) parse_url('http://' . ($_SERVER['HTTP_HOST'] ?? 'localhost'), PHP_URL_HOST)) ? 'local' : 'en_ligne';
}

/** Ordre de préférence des emplacements pour un lieu (réglage « ordre_<lieu> », modifiable dans l'onglet Ateliers). */
function ordre_emplacements(?string $lieu = null): array
{
    $lieu ??= lieu_centrale();
    $ordre = array_values(array_unique(array_intersect(array_map('trim', explode(',', (string) reglage('ordre_' . $lieu, ORDRE_EMPLACEMENTS[$lieu]))), array_keys(EMPLACEMENTS))));
    if (domaine_centrale() === '') {
        return array_values(array_diff($ordre, ['domaine']));
    }
    if (!in_array('domaine', $ordre, true)) {   // ordre enregistré avant le nom de domaine : il passe juste avant alwaysdata
        $i = array_search('alwaysdata', $ordre, true);
        array_splice($ordre, $i === false ? ($lieu === 'en_ligne' ? 0 : count($ordre)) : $i, 0, ['domaine']);
    }
    return $ordre;
}

/**
 * Range des adresses dans les emplacements (le premier trouvé par type gagne) ; le reste va dans « autres ».
 * Sans adresse locale, on propose la copie miroir de la Centrale : /miroir/<app>/.
 */
function ranger_adresses(array $urls, string $app): array
{
    $r = array_fill_keys(array_keys(EMPLACEMENTS), '') + ['autres' => []];
    foreach (array_unique(array_filter(array_map('trim', $urls))) as $u) {
        $t = type_emplacement($u);
        if ($t !== 'autre' && $r[$t] === '') {
            $r[$t] = $u;
        } else {
            $r['autres'][] = $u;
        }
    }
    if ($r['local'] === '' && preg_match('/^[A-Za-z0-9_-]+$/', $app)) {
        $r['local'] = '/miroir/' . $app . '/';
    }
    return $r;
}

/** Adresse complète : un chemin « /miroir/netsim/ » est pris sur cette Centrale. */
function adresse_complete(string $url): string
{
    if (str_starts_with($url, '/') && !str_starts_with($url, '//')) {
        return (est_https() ? 'https' : 'http') . '://' . ($_SERVER['HTTP_HOST'] ?? 'localhost') . racine_site() . $url;
    }
    return $url;
}

/** Chemin de la racine du site (« » si la Centrale est à la racine du domaine). */
function racine_site(): string
{
    // Les scripts sont à la racine (index.php) ou un niveau en dessous (admin/, api/, passerelle/).
    $script = str_replace('\\', '/', (string) ($_SERVER['SCRIPT_NAME'] ?? '/index.php'));
    $dossier = dirname($script);
    if (preg_match('#/(admin|api|passerelle)$#', $dossier)) {
        $dossier = dirname($dossier);
    }
    return rtrim($dossier, '/');
}

/**
 * Emplacements d'un atelier, dans l'ordre où ils seront essayés :
 * [ ['type' => local|github|gitlab|alwaysdata|autre, 'url' => adresse complète, 'utilise' => bool] ].
 * Les emplacements hors de l'ordre de préférence (ex. le local quand la Centrale est en ligne) sont à la fin, non utilisés.
 */
function emplacements_atelier(array $atelier): array
{
    $ordre = ordre_emplacements();
    $res = [];
    $vus = [];
    $ajouter = function (string $type, string $u, bool $utilise) use (&$res, &$vus) {
        $u = trim($u);
        if ($u === '') {
            return;
        }
        $u = adresse_complete($u);
        if (!isset($vus[$u])) {
            $vus[$u] = true;
            $res[] = ['type' => $type, 'url' => $u, 'utilise' => $utilise];
        }
    };
    $local = (string) ($atelier['url_local'] ?? '');
    foreach ($ordre as $t) {
        $u = (string) ($atelier['url_' . $t] ?? '');
        if ($t === 'domaine' && $u === '' && domaine_centrale() !== '' && ($m = chemin_miroir($atelier)) !== null) {
            $u = domaine_centrale() . $m;   // nom de domaine : la copie /miroir/<app>/ de cette Centrale, à son adresse officielle
        }
        if ($t === 'alwaysdata' && $u === '' && str_starts_with($local, '/') && lieu_centrale() === 'en_ligne') {
            $u = $local;   // Centrale en ligne : sa copie /miroir/<app>/ est la copie « serveur »
        }
        $ajouter($t, $u, true);
    }
    // Adresse principale et adresses de secours non rangées : après les emplacements choisis
    $autres = array_merge([(string) $atelier['url']], preg_split('/\R/', (string) ($atelier['urls_secours'] ?? '')) ?: []);
    foreach ($autres as $u) {
        $t = type_emplacement(trim($u));
        $ajouter($t, $u, $t === 'autre' || in_array($t, $ordre, true));
    }
    foreach (array_diff(array_keys(EMPLACEMENTS), $ordre) as $t) {
        $ajouter($t, (string) ($atelier['url_' . $t] ?? ''), false);
    }
    // Les non utilisés à la fin (ex. le local quand la Centrale est en ligne : l'élève ne peut pas joindre l'ordinateur du professeur)
    usort($res, fn($x, $y) => $y['utilise'] <=> $x['utilise']);
    return $res;
}

/** L'adresse (découpée par parse_url) désigne-t-elle cette Centrale ? localhost, 127.0.0.1 et ::1 sont équivalents. */
function meme_serveur(array $p): bool
{
    $ici = parse_url('http://' . ($_SERVER['HTTP_HOST'] ?? 'localhost'));
    $boucle = fn($h) => in_array(trim(strtolower((string) $h), '[]'), ['localhost', '127.0.0.1', '::1'], true);
    $h1 = strtolower((string) ($p['host'] ?? ''));
    $h2 = strtolower((string) ($ici['host'] ?? ''));
    return ($h1 === $h2 || ($boucle($h1) && $boucle($h2))) && (int) ($p['port'] ?? 0) === (int) ($ici['port'] ?? 0);
}

/** Adresses d'un atelier à essayer, dans l'ordre de préférence. */
function adresses_atelier(array $atelier): array
{
    $adresses = array_column(array_filter(emplacements_atelier($atelier), fn($e) => $e['utilise']), 'url');
    return $adresses ?: [(string) $atelier['url']];
}

/** Toutes les adresses connues d'un atelier (pour reconnaître ses liens, ex. dans les étapes de parcours). */
function toutes_adresses_atelier(array $atelier): array
{
    return array_values(array_unique(array_merge(array_column(emplacements_atelier($atelier), 'url'), [(string) $atelier['url']])));
}

/** Première adresse qui répond, dans l'ordre de préférence (sinon la première adresse publique). */
function meilleure_adresse(array $atelier): string
{
    $adresses = adresses_atelier($atelier);
    foreach ($adresses as $u) {
        if (adresse_repond($u)) {
            return $u;
        }
    }
    foreach ($adresses as $u) {
        if (type_emplacement($u) !== 'local') {
            return $u;
        }
    }
    return $adresses[0];
}

/** Remplace, au début d'un lien vers une application, son adresse par la meilleure (ex. étape de parcours). */
function lien_vers_meilleure_adresse(string $url, array $ateliers): string
{
    static $table = null;
    if ($table === null) {
        $table = [];
        foreach ($ateliers as $a) {
            $meilleure = meilleure_adresse($a);
            foreach (array_merge(toutes_adresses_atelier($a), [(string) ($a['url_local'] ?? '')]) as $u) {
                if ($u !== '' && $u !== $meilleure) {
                    $table[$u] = $meilleure;
                }
            }
        }
        uksort($table, fn($x, $y) => strlen($y) <=> strlen($x));   // la plus longue d'abord
    }
    // Lien vers une copie locale (http://localhost:8000/miroir/netsim/…) : ramené à /miroir/netsim/…,
    // car « localhost » ne mène nulle part depuis le serveur en ligne ou l'ordinateur d'un élève.
    if (type_emplacement($url) === 'local' && preg_match('#^(?:https?://[^/]+)?(/miroir/[A-Za-z0-9_-]+/.*)$#', $url, $m)) {
        $url = $m[1];
    }
    foreach ($table as $de => $vers) {
        if ($url !== '' && str_starts_with($url, $de)) {
            return $vers . substr($url, strlen($de));
        }
    }
    return $url;
}

/* ---------- Progression ---------- */

/** Identifiant d'activité : comme une clé (ex. "relier-salle", "niveau-2/defi-3"). */
function activite_propre(string $a): string
{
    return cle_propre($a);
}

/**
 * Taux d'avancement (0 à 1) d'une ligne de progression.
 * Terminé = 1 ; sinon étapes faites / total ; commencé sans détail = 0,1.
 */
function taux_ligne(?array $p): float
{
    if (!$p) {
        return 0.0;
    }
    if ($p['statut'] === 'termine') {
        return 1.0;
    }
    if ((int) ($p['total'] ?? 0) > 0) {
        return min(0.99, max(0.0, (int) $p['faites'] / (int) $p['total']));
    }
    if ((float) ($p['score_max'] ?? 0) > 0) {
        return min(0.99, max(0.0, (float) $p['score'] / (float) $p['score_max']));
    }
    return 0.1;
}

/**
 * Avancement d'un élève sur une étape de parcours ou une colonne du suivi.
 * $lignes : progression de l'élève pour cet atelier, indexée par activité.
 * $catalogue : activités déclarées pour l'atelier (pour une étape « tout l'atelier »).
 * Renvoie ['statut' => a_faire|commence|termine, 'taux' => 0..1, 'texte' => '3/5', 'maj' => ts|null]
 */
function etat_etape(string $activite, array $lignes, array $catalogue): array
{
    if ($activite !== '') {
        $p = $lignes[$activite] ?? null;
        if (!$p) {
            return ['statut' => 'a_faire', 'taux' => 0.0, 'texte' => '', 'maj' => null];
        }
        $texte = '';
        if ((int) ($p['total'] ?? 0) > 0) {
            $texte = min((int) $p['faites'], (int) $p['total']) . '/' . (int) $p['total'];
        } elseif ($p['score'] !== null && $p['score_max'] !== null) {
            $texte = rtrim(rtrim(number_format((float) $p['score'], 1, ',', ''), '0'), ',') . '/' . rtrim(rtrim(number_format((float) $p['score_max'], 1, ',', ''), '0'), ',');
        }
        return ['statut' => $p['statut'] === 'termine' ? 'termine' : 'commence', 'taux' => taux_ligne($p),
                'texte' => $texte, 'maj' => (int) $p['maj'],
                'prof' => isset($p['valide_prof']) ? (int) $p['valide_prof'] : null, 'hl' => isset($p['hors_ligne']) ? (int) $p['hors_ligne'] : null];
    }
    // Tout l'atelier : moyenne sur le catalogue (ou sur ce qui a été commencé si rien n'est déclaré)
    $ids = $catalogue ? array_keys($catalogue) : array_keys($lignes);
    if (!$ids || !$lignes) {
        return ['statut' => 'a_faire', 'taux' => 0.0, 'texte' => $ids ? '0/' . count($ids) : '', 'maj' => null];
    }
    $somme = 0.0;
    $finies = 0;
    $maj = 0;
    foreach ($ids as $id) {
        $somme += taux_ligne($lignes[$id] ?? null);
        if (($lignes[$id]['statut'] ?? '') === 'termine') {
            $finies++;
        }
        $maj = max($maj, (int) ($lignes[$id]['maj'] ?? 0));
    }
    $taux = $somme / count($ids);
    $prof = max(array_map(fn($id) => (int) ($lignes[$id]['valide_prof'] ?? 0), $ids)) ?: null;
    $hl = max(array_map(fn($id) => (int) ($lignes[$id]['hors_ligne'] ?? 0), $ids)) ?: null;
    return ['statut' => $finies === count($ids) ? 'termine' : 'commence', 'taux' => $taux,
            'texte' => $finies . '/' . count($ids), 'maj' => $maj ?: null, 'prof' => $prof, 'hl' => $hl];
}

/** Progression d'un ensemble d'élèves : [eleve_id][app][activite] => ligne */
function progression_eleves(array $eleve_ids): array
{
    if (!$eleve_ids) {
        return [];
    }
    $marques = implode(',', array_fill(0, count($eleve_ids), '?'));
    $st = db()->prepare("SELECT * FROM progression WHERE eleve_id IN ($marques)");
    $st->execute(array_values($eleve_ids));
    $res = [];
    foreach ($st->fetchAll() as $p) {
        $res[(int) $p['eleve_id']][$p['app']][$p['activite']] = $p;
    }
    return $res;
}

/** Catalogue des activités : [app][activite] => ligne, dans l'ordre déclaré */
function catalogue_activites(?string $app = null): array
{
    $st = $app === null
        ? db()->query('SELECT * FROM activites ORDER BY app, ordre, activite')
        : db()->prepare('SELECT * FROM activites WHERE app = ? ORDER BY ordre, activite');
    if ($app !== null) {
        $st->execute([$app]);
    }
    $res = [];
    foreach ($st->fetchAll() as $a) {
        $res[$a['app']][$a['activite']] = $a;
    }
    return $res;
}

/** Une classe fait-elle partie de la liste "5A,5B" ? (liste vide = toutes) */
function classe_concernee(string $liste, ?string $classe): bool
{
    $classes = array_filter(array_map('trim', explode(',', $liste)));
    return $classe === null || !$classes
        || in_array(mb_strtoupper($classe), array_map('mb_strtoupper', $classes), true);
}

/**
 * Un atelier est-il disponible maintenant pour cette classe/groupe ?
 * Aucune fenêtre d'activation définie → toujours disponible (comportement historique).
 * Sinon, disponible si au moins une fenêtre active correspond : période (dates) ou jour de cours.
 */
function atelier_disponible_maintenant(string $app, int $classe_id, ?int $groupe_id = null): bool
{
    $st = db()->prepare('SELECT * FROM atelier_activations
                         WHERE app = ? AND classe_id = ? AND actif = 1 AND (groupe_id = 0 OR groupe_id = ?)');
    $st->execute([$app, $classe_id, (int) ($groupe_id ?? 0)]);
    $fenetres = $st->fetchAll();
    if (!$fenetres) {
        return true;
    }
    $date = aujourd_hui();
    $heure = (new DateTimeImmutable('now', fuseau()))->format('H:i');
    $seances = null;   // séances du jour de la classe, chargées seulement si un mode 'cours' le demande
    foreach ($fenetres as $f) {
        if ($f['mode'] === 'periode') {
            if (($f['debut'] === '' || $date >= $f['debut']) && ($f['fin'] === '' || $date <= $f['fin'])) {
                return true;
            }
        } else { // 'cours' : la classe a un cours aujourd'hui (et, si pendant_cours, l'heure est dans le créneau)
            if ($seances === null) {
                $seances = array_filter(seances_du_jour($date),
                    fn($s) => (int) $s['classe_id'] === $classe_id && $s['statut'] !== 'annule');
            }
            foreach ($seances as $s) {
                if (!$f['pendant_cours'] || ($s['debut'] <= $heure && $s['fin'] > $heure)) {
                    return true;
                }
            }
        }
    }
    return false;
}

/** Prochains débuts de cours (horodatages) d'une classe, sur ~3 semaines, triés. Mémoïsé par requête. */
function prochaines_seances_classe(int $classe_id): array
{
    static $cache = [];
    if (isset($cache[$classe_id])) {
        return $cache[$classe_id];
    }
    $maintenant = new DateTimeImmutable('now', fuseau());
    $lundi = lundi_de($maintenant->format('Y-m-d'));
    $etabs = db()->query('SELECT * FROM etablissements')->fetchAll();
    $ts = [];
    for ($s = 0; $s < 3; $s++) {
        $jourLundi = ajouter_jours($lundi, $s * 7);
        foreach ($etabs as $e) {
            $creneaux = [];
            foreach (creneaux_de((int) $e['id']) as $c) {
                $creneaux[(int) $c['id']] = $c;
            }
            foreach (semaine_emploi_du_temps($e, $jourLundi)['seances'] as $x) {
                if ((int) $x['classe_id'] !== $classe_id || $x['statut'] === 'annule' || !isset($creneaux[$x['creneau_id']])) {
                    continue;
                }
                $deb = (new DateTimeImmutable($x['date'] . ' ' . $creneaux[$x['creneau_id']]['debut'], fuseau()))->getTimestamp();
                if ($deb > $maintenant->getTimestamp()) {
                    $ts[] = $deb;
                }
            }
        }
    }
    sort($ts);
    return $cache[$classe_id] = $ts;
}

/**
 * Quand un atelier (gated par le calendrier) (re)devient disponible pour cette classe/groupe :
 * horodatage de la prochaine ouverture, ou null s'il est disponible maintenant ou jamais à l'horizon.
 */
function prochaine_disponibilite(string $app, int $classe_id, ?int $groupe_id = null): ?int
{
    $st = db()->prepare('SELECT * FROM atelier_activations
                         WHERE app = ? AND classe_id = ? AND actif = 1 AND (groupe_id = 0 OR groupe_id = ?)');
    $st->execute([$app, $classe_id, (int) ($groupe_id ?? 0)]);
    $fenetres = $st->fetchAll();
    if (!$fenetres) {
        return null;
    }
    $aujourdhui = aujourd_hui();
    $meilleur = null;
    $seances = null;
    foreach ($fenetres as $f) {
        if ($f['mode'] === 'periode') {
            if ($f['debut'] === '' || $f['debut'] <= $aujourdhui) {
                continue;   // sans borne de début, ou déjà commencée : ce n'est pas « bientôt »
            }
            $deb = (new DateTimeImmutable($f['debut'] . ' 00:00', fuseau()))->getTimestamp();
            $meilleur = $meilleur === null ? $deb : min($meilleur, $deb);
        } else { // 'cours' : prochain cours de la classe
            $seances ??= prochaines_seances_classe($classe_id);
            if ($seances) {
                $meilleur = $meilleur === null ? $seances[0] : min($meilleur, $seances[0]);
            }
        }
    }
    return $meilleur;
}

/**
 * Ateliers actifs proposés à une classe, dans l'ordre.
 * Si $classe_id est fourni, applique en plus les fenêtres d'activation par calendrier (portail élève).
 */
function ateliers_pour_classe(?string $classe, ?int $classe_id = null, ?int $groupe_id = null): array
{
    $tous = db()->query('SELECT * FROM ateliers WHERE actif = 1 ORDER BY ordre, nom')->fetchAll();
    return array_values(array_filter($tous, fn($a) => classe_concernee($a['classes'], $classe)
        && ($classe_id === null || atelier_disponible_maintenant($a['app'], $classe_id, $groupe_id))));
}

/** Parcours visibles par une classe, avec leurs étapes. */
function parcours_pour_classe(?string $classe): array
{
    $tous = db()->query('SELECT * FROM parcours ORDER BY nom')->fetchAll();
    $st = db()->prepare('SELECT * FROM parcours_etapes WHERE parcours_id = ? ORDER BY ordre, id');
    $res = [];
    foreach ($tous as $p) {
        $classes = array_filter(array_map('trim', explode(',', $p['classes'])));
        if ($classe !== null && $classes && !in_array(mb_strtoupper($classe), array_map('mb_strtoupper', $classes), true)) {
            continue;
        }
        $st->execute([$p['id']]);
        $p['etapes'] = $st->fetchAll();
        $res[] = $p;
    }
    return $res;
}

/* ---------- Stockage des fichiers ---------- */

const TAILLE_MAX_DONNEE = 2 * 1024 * 1024; // 2 Mo par clé JSON (au-delà : utiliser les fichiers)

function quota_eleve_octets(): int
{
    return max(1, (int) reglage('quota_eleve_mo', '100')) * 1024 * 1024;
}

function fichier_max_octets(): int
{
    return max(1, (int) reglage('fichier_max_mo', '20')) * 1024 * 1024;
}

/** Espace utilisé par un élève (données + fichiers), en octets. */
function usage_eleve(int $eleve_id): int
{
    $st = db()->prepare('SELECT
            COALESCE((SELECT SUM(taille) FROM donnees WHERE eleve_id = :e), 0)
          + COALESCE((SELECT SUM(taille) FROM donnees_versions WHERE eleve_id = :e), 0)
          + COALESCE((SELECT SUM(taille) FROM fichiers WHERE eleve_id = :e), 0)
          + COALESCE((SELECT SUM(taille) FROM projet_fichiers WHERE auteur_id = :e), 0)');
    $st->execute([':e' => $eleve_id]);
    return (int) $st->fetchColumn();
}

/** Chemin absolu d'un fichier stocké (chemin relatif enregistré en base). */
function chemin_stockage(string $relatif): string
{
    return DOSSIER_DATA . '/' . $relatif;
}

/** Range un fichier envoyé dans data/<sous_dossier>/ sous un nom aléatoire. Renvoie le chemin relatif. */
function ranger_fichier(string $source, string $sous_dossier, bool $deplacer_upload = true): string
{
    db(); // crée data/ si besoin
    $dossier = DOSSIER_DATA . '/' . $sous_dossier;
    if (!is_dir($dossier)) {
        mkdir($dossier, 0700, true);
    }
    $relatif = $sous_dossier . '/' . bin2hex(random_bytes(16)) . '.bin';
    $ok = $deplacer_upload ? move_uploaded_file($source, DOSSIER_DATA . '/' . $relatif)
                           : rename($source, DOSSIER_DATA . '/' . $relatif);
    if (!$ok) {
        throw new RuntimeException("Impossible d'enregistrer le fichier.");
    }
    return $relatif;
}

function effacer_fichier_stocke(?string $relatif): void
{
    if ($relatif && is_file(chemin_stockage($relatif))) {
        unlink(chemin_stockage($relatif));
    }
}

/** Supprime du disque tous les fichiers d'un élève (à appeler avant de le supprimer en base). */
function effacer_fichiers_eleve(int $eleve_id): void
{
    $st = db()->prepare('SELECT chemin FROM fichiers WHERE eleve_id = ?');
    $st->execute([$eleve_id]);
    foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $c) {
        effacer_fichier_stocke($c);
    }
    @rmdir(DOSSIER_DATA . '/fichiers/' . $eleve_id);
}

/** Nom de fichier sûr : pas de dossier, pas de caractères bizarres. */
function nom_fichier_propre(string $nom): string
{
    $nom = basename(str_replace('\\', '/', $nom));
    $nom = preg_replace('/[\x00-\x1f\x7f<>:"|?*]/u', '', $nom) ?? '';
    $nom = trim($nom, " .");
    return mb_substr($nom, 0, 120);
}

/** Clé de donnée : lettres, chiffres, - _ . / (ex. "projet", "niveau-2/score"). */
function cle_propre(string $cle): string
{
    $cle = preg_replace('#[^A-Za-z0-9_./-]#', '', trim($cle)) ?? '';
    // Pas de segments vides, "." ou ".." (évite les chemins piégés dans les exports ZIP)
    $segments = array_filter(explode('/', $cle), fn($s) => $s !== '' && $s !== '.' && $s !== '..');
    return substr(implode('/', $segments), 0, 80);
}

function format_taille(int $octets): string
{
    if ($octets < 1024) {
        return $octets . ' o';
    }
    if ($octets < 1024 * 1024) {
        return round($octets / 1024) . ' Ko';
    }
    if ($octets < 1024 ** 3) {
        return number_format($octets / 1024 / 1024, 1, ',', ' ') . ' Mo';
    }
    return number_format($octets / 1024 ** 3, 2, ',', ' ') . ' Go';
}

/** Convertit une taille de php.ini ("8M", "1G") en octets. */
function octets_ini(string $valeur): int
{
    $valeur = trim($valeur);
    $n = (int) $valeur;
    return match (strtolower(substr($valeur, -1))) {
        'g' => $n * 1024 ** 3,
        'm' => $n * 1024 ** 2,
        'k' => $n * 1024,
        default => $n,
    };
}

/** Taille totale du dossier data/ (base + fichiers). */
function taille_dossier_data(): int
{
    $total = 0;
    if (!is_dir(DOSSIER_DATA)) {
        return 0;
    }
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(DOSSIER_DATA, FilesystemIterator::SKIP_DOTS));
    foreach ($it as $f) {
        $total += $f->getSize();
    }
    return $total;
}

/** Envoie un fichier stocké au navigateur. */
function servir_fichier(string $relatif, string $nom, string $type, bool $piece_jointe = true): never
{
    $chemin = chemin_stockage($relatif);
    if (!is_file($chemin)) {
        http_response_code(404);
        exit;
    }
    header('Content-Type: ' . (preg_match('#^[a-z]+/[a-z0-9.+-]+$#i', $type) ? $type : 'application/octet-stream'));
    header('Content-Length: ' . filesize($chemin));
    header('X-Content-Type-Options: nosniff');
    header("Content-Security-Policy: default-src 'none'; sandbox");
    header('Cache-Control: private, no-store');
    $ascii = preg_replace('/[^A-Za-z0-9._-]/', '_', $nom);
    header('Content-Disposition: ' . ($piece_jointe ? 'attachment' : 'inline')
        . '; filename="' . $ascii . '"; filename*=UTF-8\'\'' . rawurlencode($nom));
    readfile($chemin);
    exit;
}

/* ---------- Pseudonymes ---------- */

/** Prochain numéro libre dans une classe ("01", "02"…). */
function prochain_numero(int $classe_id): int
{
    $st = db()->prepare("SELECT MAX(CAST(etiquette AS INTEGER)) FROM eleves
                         WHERE classe_id = ? AND etiquette GLOB '[0-9]*'");
    $st->execute([$classe_id]);
    return ((int) $st->fetchColumn()) + 1;
}

function est_pseudonyme(string $etiquette): bool
{
    return (bool) preg_match('/^\d{2,3}$/', $etiquette);
}

/* ---------- Réglages ---------- */

function reglage(string $cle, ?string $defaut = null): ?string
{
    $st = db()->prepare('SELECT valeur FROM reglages WHERE cle = ?');
    $st->execute([$cle]);
    $v = $st->fetchColumn();
    return $v === false ? $defaut : (string) $v;
}

/**
 * Renommages de classes : les noms des élèves sont rangés PAR NOM DE CLASSE dans le navigateur de l'enseignant
 * (et dans ses fichiers CSV). La liste des renommages est envoyée à chaque page pour que chaque ordinateur
 * déplace lui-même ses noms locaux de l'ancien nom vers le nouveau.
 */
function renommages_classes(): array
{
    $l = json_decode(reglage('renommages_classes', '[]') ?? '[]', true);
    return is_array($l) ? $l : [];
}

/** Un nom de classe réutilisé (nouvelle classe « 5A ») ne doit plus être déplacé vers l'ancien renommage. */
function oublier_renommage(string $nom): void
{
    $l = array_values(array_filter(renommages_classes(), fn($r) => mb_strtolower($r['ancien']) !== mb_strtolower($nom)));
    definir_reglage('renommages_classes', json_encode($l, JSON_UNESCAPED_UNICODE));
}

function renommer_classe(int $id, string $nouveau): ?string
{
    $pdo = db();
    $classe = classe_par_id($id);
    if (!$classe) {
        return 'Classe introuvable.';
    }
    $ancien = $classe['nom'];
    if ($ancien === $nouveau) {
        return null;
    }
    $st = $pdo->prepare('SELECT COUNT(*) FROM classes WHERE nom = ? COLLATE NOCASE AND id <> ?');
    $st->execute([$nouveau, $id]);
    if ($st->fetchColumn()) {
        return "Une autre classe s'appelle déjà « $nouveau ».";
    }
    $pdo->beginTransaction();
    $pdo->prepare('UPDATE classes SET nom = ? WHERE id = ?')->execute([$nouveau, $id]);
    // Ateliers et parcours réservés à certaines classes : « 5A,5B » → « 5EME A,5B »
    foreach (['ateliers', 'parcours'] as $table) {
        foreach ($pdo->query("SELECT id, classes FROM $table WHERE classes <> ''")->fetchAll() as $r) {
            $liste = array_map('trim', explode(',', $r['classes']));
            $change = false;
            foreach ($liste as $i => $c) {
                if (mb_strtolower($c) === mb_strtolower($ancien)) {
                    $liste[$i] = $nouveau;
                    $change = true;
                }
            }
            if ($change) {
                $pdo->prepare("UPDATE $table SET classes = ? WHERE id = ?")->execute([implode(',', $liste), $r['id']]);
            }
        }
    }
    $l = array_values(array_filter(renommages_classes(), fn($r) => mb_strtolower($r['ancien']) !== mb_strtolower($nouveau)));
    $l[] = ['ancien' => $ancien, 'nouveau' => $nouveau, 'le' => time()];
    definir_reglage('renommages_classes', json_encode(array_slice($l, -300), JSON_UNESCAPED_UNICODE));
    $pdo->commit();
    return null;
}

/** Nouveaux codes pour plusieurs élèves d'une classe (les anciens ne fonctionnent plus). */
function regenerer_codes(int $classe_id, ?array $ids): array
{
    $pdo = db();
    $classe = classe_par_id($classe_id);
    if (!$classe) {
        return [];
    }
    $st = $pdo->prepare('SELECT id, etiquette FROM eleves WHERE classe_id = ?
        ORDER BY CASE WHEN etiquette GLOB \'[0-9]*\' THEN CAST(etiquette AS INTEGER) ELSE 9999 END, etiquette');
    $st->execute([$classe_id]);
    $codes = [];
    $prefixe = prefixe_codes($classe);
    $maj = $pdo->prepare('UPDATE eleves SET code_hash = ? WHERE id = ?');
    $sessions = $pdo->prepare('DELETE FROM sessions WHERE eleve_id = ?');
    $pdo->beginTransaction();
    foreach ($st->fetchAll() as $e) {
        if ($ids !== null && !in_array((int) $e['id'], $ids, true)) {
            continue;
        }
        $code = generer_code($prefixe);
        $maj->execute([hash_code($code), $e['id']]);
        $sessions->execute([$e['id']]);
        $codes[] = ['numero' => $e['etiquette'], 'code' => $code];
    }
    $pdo->commit();
    return $codes;
}

function definir_reglage(string $cle, string $valeur): void
{
    db()->prepare('INSERT INTO reglages (cle, valeur) VALUES (?, ?)
                   ON CONFLICT(cle) DO UPDATE SET valeur = excluded.valeur')
        ->execute([$cle, $valeur]);
}

/** Sites autorisés à interroger l'API. Liste vide = tous autorisés. */
function origines_autorisees(): array
{
    $brut = reglage('origines', '') ?? '';
    return array_values(array_filter(array_map('trim', explode("\n", $brut))));
}

/* ---------- Codes élèves ---------- */

/**
 * Génère un code du type 5A-dfgdfkj-orei-flgdf.
 * Alphabet sans i, l, o (pour éviter les confusions avec 1 et 0) :
 * 16 lettres tirées au hasard = environ 72 bits, impossible à deviner.
 */
/**
 * Code élève : CLASSE-ÉTB-chiffres-lettres-lettres, ex. « 4C-LHA-9943-kfmz-tqpr ».
 * Pas de 0/1/i/l/o (confusions à la lecture). Environ 48 bits de hasard : impossible à deviner.
 */
function generer_code(string $prefixe): string
{
    $lettres = 'abcdefghjkmnpqrstuvwxyz';
    $chiffres = '23456789';
    $tirer = function (string $alphabet, int $n): string {
        $s = '';
        for ($i = 0; $i < $n; $i++) {
            $s .= $alphabet[random_int(0, strlen($alphabet) - 1)];
        }
        return $s;
    };
    return $prefixe . '-' . $tirer($chiffres, 4) . '-' . $tirer($lettres, 4) . '-' . $tirer($lettres, 4);
}

function sans_accents_maj(string $s): string
{
    $t = iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $s);
    return strtoupper($t === false ? $s : $t);
}

/** « Collège les hautiers » → LHA ; « Collège Albert Camus » → ACA ; « Lycée Hoche » → HOC. */
function code_etablissement_suggere(string $nom): string
{
    $mots = preg_split('/[^A-Z0-9]+/', sans_accents_maj($nom), -1, PREG_SPLIT_NO_EMPTY) ?: [];
    $generiques = ['COLLEGE', 'LYCEE', 'ECOLE', 'CLG', 'LGT', 'LP', 'EREA', 'CITE', 'SCOLAIRE', 'ENSEMBLE', 'GROUPE', 'PRIVE', 'PRIVEE', 'PUBLIC', 'PUBLIQUE'];
    $mots = array_values(array_filter($mots, fn($m) => !in_array($m, $generiques, true)));
    if (!$mots) {
        return 'ETB';
    }
    $code = count($mots) >= 2 ? $mots[0][0] . substr(end($mots), 0, 2) : substr($mots[0], 0, 3);
    if (in_array($code, ['SEX', 'CUL', 'CON', 'PUE', 'PET', 'PDF', 'FDP', 'NUL', 'BIT', 'ZOB'], true)) {
        $code = substr(end($mots), 0, 3);   // ex. « Saint-Exupéry » → EXU
    }
    return str_pad(preg_replace('/[^A-Z]/', 'X', $code), 3, 'X');
}

/** Code à 3 lettres de l'établissement ; s'il n'a pas encore été choisi, on en propose un (unique) et on l'enregistre. */
function code_etablissement(int $eid): string
{
    $pdo = db();
    $st = $pdo->prepare('SELECT nom, code FROM etablissements WHERE id = ?');
    $st->execute([$eid]);
    $e = $st->fetch();
    if (!$e) {
        return '';
    }
    if ($e['code'] !== '') {
        return $e['code'];
    }
    $pris = $pdo->query("SELECT code FROM etablissements WHERE code <> ''")->fetchAll(PDO::FETCH_COLUMN);
    $code = code_etablissement_suggere($e['nom']);
    for ($i = 0; in_array($code, $pris, true) && $i < 26; $i++) {
        $code = substr($code, 0, 2) . chr(65 + $i);
    }
    $pdo->prepare('UPDATE etablissements SET code = ? WHERE id = ?')->execute([$code, $eid]);
    return $code;
}

/**
 * Début des codes d'une classe : « 4C-LHA ». Si le nom de la classe contient déjà l'établissement
 * (« 4C-HAUTIERS », « 4A-ALBERTCAMUS »), on ne garde que la classe.
 */
function prefixe_codes(array $classe): string
{
    $eid = (int) ($classe['etablissement_id'] ?? 0);
    $code_etab = $eid ? code_etablissement($eid) : '';
    $segments = preg_split('/[^A-Z0-9]+/', sans_accents_maj($classe['nom']), -1, PREG_SPLIT_NO_EMPTY) ?: [];
    if ($eid && count($segments) > 1) {
        $e = etablissement_par_id($eid);
        $mots = preg_split('/[^A-Z0-9]+/', sans_accents_maj($e['nom'] ?? ''), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $mots = array_values(array_filter($mots, fn($m) => strlen($m) > 2 && !in_array($m, ['COLLEGE', 'LYCEE', 'ECOLE', 'LES'], true)));
        $reconnus = array_merge([$code_etab, implode('', $mots)], $mots);
        while (count($segments) > 1 && in_array(end($segments), $reconnus, true)) {
            array_pop($segments);
        }
    }
    $classe_part = substr(implode('', $segments), 0, 10) ?: 'X';
    return $classe_part . ($code_etab !== '' ? '-' . $code_etab : '');
}

/* ---------- Surnoms : identifiant visible de l'élève, « 4C-LHA-LoutreAgile » ---------- */

const SURNOM_ANIMAUX = ['Loutre', 'Panda', 'Renard', 'Hibou', 'Koala', 'Lynx', 'Castor', 'Dauphin', 'Faucon', 'Gecko', 'Lama',
    'Manchot', 'Orque', 'Puma', 'Suricate', 'Tigre', 'Zebre', 'Yack', 'Bison', 'Chamois', 'Coyote', 'Ecureuil', 'Flamant',
    'Gazelle', 'Herisson', 'Ibis', 'Jaguar', 'Kiwi', 'Lemurien', 'Marmotte', 'Narval', 'Ocelot', 'Pelican', 'Quokka',
    'Raton', 'Salamandre', 'Tapir', 'Toucan', 'Varan', 'Wombat', 'Alpaga', 'Baleine', 'Caribou', 'Dingo', 'Elan', 'Fennec',
    'Gorille', 'Hamster', 'Impala', 'Lievre', 'Mouflon', 'Oryx', 'Paon', 'Requin', 'Tatou', 'Vautour', 'Zebu', 'Phoque'];
const SURNOM_ADJECTIFS = ['Agile', 'Rapide', 'Calme', 'Brave', 'Habile', 'Sage', 'Fidele', 'Magique', 'Cosmique', 'Tranquille',
    'Intrepide', 'Solaire', 'Lunaire', 'Polaire', 'Electrique', 'Atomique', 'Logique', 'Pratique', 'Robuste', 'Souple',
    'Vaillant', 'Lucide', 'Stellaire', 'Sonique', 'Mecanique', 'Numerique', 'Optique', 'Magnetique', 'Dynamique', 'Unique'];
// Refusés dans un surnom choisi par l'élève (comparaison sans accents ni majuscules)
const SURNOM_INTERDITS = ['merd', 'putain', 'pute', 'salope', 'salaud', 'connard', 'connasse', 'encule', 'batard', 'couille',
    'niquer', 'niktamer', 'enfoire', 'bordel', 'branl', 'abruti', 'debile', 'cretin', 'gogol', 'negro', 'nazi', 'hitler', 'pedo', 'zizi',
    'teub', 'chatte', 'sexe', 'porno', 'penis', 'vagin', 'bouffon', 'tapette', 'pd', 'fdp', 'ntm', 'tg', 'con', 'cul', 'nul',
    'bite', 'boloss', 'pétasse', 'petasse', 'grognasse', 'clochard', 'gueule', 'tamere', 'mort', 'tuer', 'suicide'];

function surnom_aleatoire(): string
{
    return SURNOM_ANIMAUX[random_int(0, count(SURNOM_ANIMAUX) - 1)] . SURNOM_ADJECTIFS[random_int(0, count(SURNOM_ADJECTIFS) - 1)];
}

/** Message d'erreur (pour l'élève) si le surnom n'est pas acceptable, sinon null. */
function surnom_refuse(string $surnom): ?string
{
    if (!preg_match('/^[\p{L}0-9]{3,20}$/u', $surnom)) {
        return 'Ton surnom doit faire de 3 à 20 lettres ou chiffres, sans espace ni tiret.';
    }
    $t = strtolower(sans_accents_maj($surnom));
    foreach (SURNOM_INTERDITS as $mot) {
        $m = strtolower(sans_accents_maj($mot));
        if (strlen($m) <= 3 ? $t === $m : str_contains($t, $m)) {
            return 'Ce surnom n’est pas accepté. Choisis-en un autre.';
        }
    }
    return null;
}

function surnom_libre(int $classe_id, string $surnom, int $sauf_eleve = 0): bool
{
    $st = db()->prepare('SELECT COUNT(*) FROM eleves WHERE classe_id = ? AND surnom = ? COLLATE NOCASE AND id <> ?');
    $st->execute([$classe_id, $surnom, $sauf_eleve]);
    return (int) $st->fetchColumn() === 0;
}

/** Surnom aléatoire, unique dans la classe. */
function attribuer_surnom(int $eleve_id, int $classe_id): string
{
    for ($i = 0; $i < 50; $i++) {
        $s = surnom_aleatoire() . ($i >= 20 ? (string) random_int(2, 99) : '');
        if (surnom_libre($classe_id, $s, $eleve_id)) {
            break;
        }
    }
    db()->prepare('UPDATE eleves SET surnom = ? WHERE id = ?')->execute([$s, $eleve_id]);
    return $s;
}

/** Élèves créés avant les surnoms : on leur en donne un. */
function attribuer_surnoms_manquants(): void
{
    foreach (db()->query("SELECT id, classe_id FROM eleves WHERE surnom = ''")->fetchAll() as $e) {
        attribuer_surnom((int) $e['id'], (int) $e['classe_id']);
    }
}

/** « 4C-LHA-LoutreAgile » : le début suit la classe et l'établissement, l'élève peut changer la fin. */
function identifiant_eleve(array $classe, string $surnom): string
{
    return prefixe_codes($classe) . '-' . $surnom;
}

/** Infos d'identité renvoyées à l'élève par l'API (connexion, session, surnom). */
function identite_eleve(int $eleve_id): array
{
    $st = db()->prepare('SELECT e.surnom, e.classe_id, c.nom, c.etablissement_id FROM eleves e JOIN classes c ON c.id = e.classe_id WHERE e.id = ?');
    $st->execute([$eleve_id]);
    $r = $st->fetch();
    $surnom = $r['surnom'] !== '' ? $r['surnom'] : attribuer_surnom($eleve_id, (int) $r['classe_id']);
    $classe = ['nom' => $r['nom'], 'etablissement_id' => $r['etablissement_id']];
    return [
        'identifiant'       => identifiant_eleve($classe, $surnom),
        'prefixe'           => prefixe_codes($classe),
        'surnom'            => $surnom,
        'surnom_modifiable' => reglage('surnom_modifiable', '1') === '1',
        'equipe'            => equipe_affichee($eleve_id),   // { numero, nom } ou null
    ];
}

/* ---------- Groupes ---------- */

function groupes_de(int $classe_id): array
{
    $st = db()->prepare('SELECT g.*, (SELECT COUNT(*) FROM eleves e WHERE e.groupe_id = g.id) AS nb FROM groupes g WHERE g.classe_id = ? ORDER BY g.ordre, g.id');
    $st->execute([$classe_id]);
    return $st->fetchAll();
}

function groupe_par_id(int $id): ?array
{
    $st = db()->prepare('SELECT * FROM groupes WHERE id = ?');
    $st->execute([$id]);
    return $st->fetch() ?: null;
}

/** Choix « classe ou groupe » des formulaires : « 12 » (classe entière) ou « 12:5 » (groupe 5 de la classe 12). */
function options_classes_groupes(array $classes, string $choisi = ''): string
{
    $html = '<option value="">—</option>';
    foreach ($classes as $cid => $nom) {
        $html .= '<option value="' . (int) $cid . '"' . ($choisi === (string) $cid ? ' selected' : '') . '>' . h($nom) . '</option>';
        foreach (groupes_de((int) $cid) as $g) {
            $v = $cid . ':' . $g['id'];
            $html .= '<option value="' . h($v) . '"' . ($choisi === $v ? ' selected' : '') . '>' . h($nom . ' · ' . $g['nom']) . '</option>';
        }
    }
    return $html;
}

/** « 12:5 » → [12, 5] ; « 12 » → [12, null]. Le groupe doit appartenir à la classe. */
function lire_classe_groupe(string $valeur): array
{
    [$cid, $gid] = array_map('intval', explode(':', $valeur . ':'));
    if ($gid) {
        $g = groupe_par_id($gid);
        if (!$g || (int) $g['classe_id'] !== $cid) {
            $gid = 0;
        }
    }
    return [$cid, $gid ?: null];
}

/* ---------- Code couleur des classes : pastille du niveau, liseré de l'établissement ---------- */

// Fond de la pastille selon le niveau ; le texte est toujours bleu marine
const COULEURS_NIVEAUX = ['6' => '#74c0fc', '5' => '#51cf66', '4' => '#ffd43b', '3' => '#ff6b6b'];
const BLEU_MARINE = '#13294b';
// Couleurs proposées pour les établissements (distinctes du jaune, du vert et du rouge des niveaux)
const COULEURS_ETABLISSEMENTS = ['#2f6fdb', '#8b5cf6', '#0f9b8e', '#e8590c', '#c2255c', '#5c7cfa', '#495057'];

/** Niveau d'une classe d'après son nom : « 4C-HAUTIERS » → 4, « 5EME A » → 5 ; null si inconnu. */
function niveau_classe(string $nom): ?string
{
    return preg_match('/^\s*([3-6])/u', $nom, $m) ? $m[1] : null;
}

/** Nom court de la classe, sans le nom de l'établissement : « 4C-HAUTIERS » → « 4C ». */
function nom_court_classe(array $classe): string
{
    $p = prefixe_codes(['nom' => $classe['nom'], 'etablissement_id' => $classe['etablissement_id'] ?? null]);
    $court = preg_replace('/-[A-Z]{3}$/', '', $p) ?? $p;
    return mb_strlen($court) <= 6 ? $court : mb_substr($classe['nom'], 0, 6);
}

function couleur_etablissement(?int $eid): string
{
    if (!$eid) {
        return '';
    }
    static $cache = [];
    if (!isset($cache[$eid])) {
        $e = etablissement_par_id($eid);
        $c = (string) ($e['couleur'] ?? '');
        $cache[$eid] = preg_match('/^#[0-9a-f]{6}$/i', $c) ? $c : COULEURS_ETABLISSEMENTS[($eid - 1) % count(COULEURS_ETABLISSEMENTS)];
    }
    return $cache[$eid];
}

/** Classe par identifiant, mise en cache (pour les pastilles). */
function classe_cache(int $id): ?array
{
    static $toutes = null;
    if ($toutes === null) {
        $toutes = [];
        foreach (db()->query('SELECT id, nom, etablissement_id FROM classes')->fetchAll() as $c) {
            $toutes[(int) $c['id']] = $c;
        }
    }
    return $toutes[$id] ?? null;
}

/**
 * Pastille d'une classe : fond selon le niveau (5e vert, 4e jaune, 3e rouge), nom court en bleu marine,
 * liseré de la couleur de l'établissement. $suffixe : un groupe (« GR1 ») affiché à côté.
 */
function pastille_classe(array|int $classe, string $suffixe = '', string $taille = ''): string
{
    $c = is_int($classe) ? classe_cache($classe) : $classe;
    if (!$c) {
        return '';
    }
    $niv = niveau_classe($c['nom']);
    $fond = $niv ? COULEURS_NIVEAUX[$niv] : '#dee2e6';
    $etab = couleur_etablissement(isset($c['etablissement_id']) ? (int) $c['etablissement_id'] : null);
    $titre = $c['nom'] . ($suffixe !== '' ? ' · ' . $suffixe : '') . ($niv ? ' (' . $niv . 'e)' : '');
    return '<span class="pastille-classe' . ($taille !== '' ? ' ' . h($taille) : '') . ($etab ? ' avec-etab' : '') . '" title="' . h($titre) . '"'
        . ' style="--niv:' . $fond . ';--etab:' . ($etab ?: 'transparent') . '">' . h(nom_court_classe($c))
        . ($suffixe !== '' ? '<small>' . h($suffixe) . '</small>' : '') . '</span>';
}

function etablissement_par_id(int $id): ?array
{
    $st = db()->prepare('SELECT * FROM etablissements WHERE id = ?');
    $st->execute([$id]);
    return $st->fetch() ?: null;
}

function prefixe_classe(string $classe): string
{
    $p = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $classe) ?? '');
    return $p !== '' ? substr($p, 0, 10) : 'X';
}

/** Majuscules/minuscules et espaces ignorés : "5a-ABC…" = "5A-abc…". */
function normaliser_code(string $code): string
{
    return strtolower(preg_replace('/\s+/', '', $code) ?? '');
}

/**
 * Seule l'empreinte du code est stockée, jamais le code lui-même :
 *   empreinte = HMAC-SHA256(clé secrète, SHA-256(code))
 * La clé secrète est rangée hors du site, de la base et du dépôt GitHub : une copie de la base
 * seule ne permet pas de retrouver les codes, même en essayant des milliards de codes.
 */
function hash_code(string $code): string
{
    return empreinte_avec_cle(hash('sha256', normaliser_code($code)));
}

/** SHA-256(code) → empreinte stockée. Lève une exception si la clé secrète est introuvable. */
function empreinte_avec_cle(string $sha): string
{
    if (reglage('empreintes_version', '') !== '2') {
        return $sha;   // ancienne base pas encore convertie (clé impossible à créer) : ancien calcul
    }
    $cle = cle_secrete();
    if ($cle === null || etat_cle() !== 'ok') {
        throw new RuntimeException('cle_absente');
    }
    return hash_hmac('sha256', $sha, $cle);
}

/* ---------- Clé secrète des empreintes ---------- */

const FICHIER_CLE = 'cle_secrete.txt';

/** Dossier de la clé : dans le dossier personnel du compte (hors du site web, de data/ et du déploiement). */
function dossier_cle(): string
{
    $d = getenv('CENTRALE_DOSSIER_CLE');
    if ($d) {
        return rtrim($d, '/');
    }
    $home = getenv('HOME') ?: ($_SERVER['HOME'] ?? '');
    if (!$home && function_exists('posix_getpwuid') && function_exists('posix_geteuid')) {
        $home = posix_getpwuid(posix_geteuid())['dir'] ?? '';
    }
    $racine_site = realpath(__DIR__ . '/../public') ?: '';
    if ($home && is_dir($home) && is_writable($home) && !str_starts_with($racine_site, rtrim($home, '/') . '/centrale-cle')) {
        return rtrim($home, '/') . '/centrale-cle';
    }
    return dirname(__DIR__, 2) . '/centrale-cle';
}

function cle_secrete(bool $relire = false): ?string
{
    static $cle = false;
    if ($cle === false || $relire) {
        $f = dossier_cle() . '/' . FICHIER_CLE;
        $t = is_file($f) ? trim((string) @file_get_contents($f)) : '';
        $cle = preg_match('/^[0-9a-f]{64}$/', $t) ? $t : null;
    }
    return $cle;
}

function ecrire_cle(string $cle): bool
{
    $d = dossier_cle();
    if (!is_dir($d) && !@mkdir($d, 0700, true)) {
        return false;
    }
    @file_put_contents($d . '/.htaccess', "Require all denied\n");
    $ok = @file_put_contents($d . '/' . FICHIER_CLE, $cle . "\n", LOCK_EX) !== false;
    @chmod($d . '/' . FICHIER_CLE, 0600);
    cle_secrete(true);
    return $ok;
}

/** Petite empreinte de la clé, gardée dans la base, pour reconnaître la bonne clé lors d'une restauration. */
function empreinte_cle(string $cle): string
{
    return substr(hash_hmac('sha256', 'centrale-verification-cle', $cle), 0, 16);
}

/** 'ok', 'absente' (fichier perdu) ou 'differente' (ce n'est pas la clé qui a servi aux empreintes). */
function etat_cle(): string
{
    $cle = cle_secrete();
    if ($cle === null) {
        return 'absente';
    }
    $attendue = reglage('cle_empreinte', '');
    return $attendue === '' || hash_equals($attendue, empreinte_cle($cle)) ? 'ok' : 'differente';
}

/**
 * Première fois : crée la clé et convertit les empreintes existantes (SHA-256 seul → HMAC avec la clé).
 * Les codes déjà distribués restent valables : on part de l'ancienne empreinte, pas du code.
 * Si la base est déjà convertie et la clé introuvable, on n'en crée SURTOUT PAS une nouvelle.
 */
function preparer_empreintes(PDO $pdo): void
{
    $version = $pdo->query("SELECT valeur FROM reglages WHERE cle = 'empreintes_version'")->fetchColumn();
    if ($version === '2') {
        return;
    }
    $cle = cle_secrete();
    if ($cle === null) {
        $cle = bin2hex(random_bytes(32));
        if (!ecrire_cle($cle)) {
            return;   // dossier non accessible en écriture : on garde l'ancien calcul, rien n'est cassé
        }
    }
    $pdo->exec('BEGIN IMMEDIATE');
    if ($pdo->query("SELECT valeur FROM reglages WHERE cle = 'empreintes_version'")->fetchColumn() === '2') {
        $pdo->exec('COMMIT');
        return;
    }
    $maj = $pdo->prepare('UPDATE eleves SET code_hash = ? WHERE id = ?');
    foreach ($pdo->query('SELECT id, code_hash FROM eleves')->fetchAll() as $e) {
        $maj->execute([hash_hmac('sha256', $e['code_hash'], $cle), $e['id']]);
    }
    $reglage = $pdo->prepare('INSERT INTO reglages (cle, valeur) VALUES (?, ?) ON CONFLICT(cle) DO UPDATE SET valeur = excluded.valeur');
    $reglage->execute(['cle_empreinte', empreinte_cle($cle)]);
    $reglage->execute(['empreintes_version', '2']);
    $pdo->exec('COMMIT');
}

/** Identifiant d'application : lettres, chiffres, - et _. Vide = "*" (toutes). */
function normaliser_app(string $app): string
{
    $app = strtolower(trim($app));
    if ($app === '' || $app === '*') {
        return '*';
    }
    $app = preg_replace('/[^a-z0-9_-]/', '', $app) ?? '';
    return $app !== '' ? substr($app, 0, 40) : '*';
}

/** Lien de dépôt Nuage pour une classe : celui de l'app s'il existe, sinon celui par défaut (*). */
function depot_pour(int $classe_id, string $app): ?array
{
    $st = db()->prepare("SELECT app, url, mdp FROM depots
                         WHERE classe_id = ? AND app IN (?, '*')
                         ORDER BY CASE WHEN app = '*' THEN 1 ELSE 0 END
                         LIMIT 1");
    $st->execute([$classe_id, $app]);
    $d = $st->fetch();
    return $d ?: null;
}

/* ---------- Anti-force brute ---------- */

function ip_client(): string
{
    return (string) ($_SERVER['REMOTE_ADDR'] ?? 'inconnue');
}

function trop_d_echecs(string $cle, int $max, int $minutes): bool
{
    // Ménage : on oublie les échecs de plus de 24 h.
    db()->prepare('DELETE FROM echecs WHERE ts < ?')->execute([time() - 86400]);
    $st = db()->prepare('SELECT COUNT(*) FROM echecs WHERE cle = ? AND ts >= ?');
    $st->execute([$cle, time() - $minutes * 60]);
    return (int) $st->fetchColumn() >= $max;
}

function noter_echec(string $cle): void
{
    db()->prepare('INSERT INTO echecs (cle, ts) VALUES (?, ?)')->execute([$cle, time()]);
}

/* ---------- Divers ---------- */

/** Échappe un texte pour l'afficher dans une page HTML. */
function h(?string $s): string
{
    return htmlspecialchars((string) $s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function est_https(): bool
{
    return (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
}

/**
 * Session de l'espace enseignant (cookie centrale_admin). Elle doit tenir toute une journée de cours : sans réglage,
 * PHP efface les sessions inactives depuis 24 min (session.gc_maxlifetime d'alwaysdata), et les sauvegardes de
 * FicheStudio (repères de fin de cours) étaient refusées en silence le 9/12/2026 de 8 h 32 à 12 h 53.
 * Les sessions sont donc rangées à part, dans data/sessions/ (hors racine web, jamais touché par le déploiement),
 * avec leur propre durée : DUREE_SESSION_ENSEIGNANT après la dernière requête.
 */
const DUREE_SESSION_ENSEIGNANT = 14 * 3600;

function configurer_session_enseignant(): void
{
    $dossier = DOSSIER_DATA . '/sessions';
    if (!is_dir($dossier)) {
        @mkdir($dossier, 0700, true);
    }
    if (is_dir($dossier) && is_writable($dossier)) {
        session_save_path($dossier);
    }
    ini_set('session.gc_maxlifetime', (string) DUREE_SESSION_ENSEIGNANT);
    session_name('centrale_admin');
    session_set_cookie_params(['httponly' => true, 'samesite' => 'Strict', 'secure' => est_https()]);
}

/**
 * Pour les API réservées à l'enseignant : vrai si la session enseignant est ouverte. On n'en crée pas ; si elle
 * existe, on la prolonge (session_write_close sans changement remet sa date à jour), puis on la referme aussitôt
 * pour ne pas bloquer les requêtes suivantes.
 */
function session_enseignant(): bool
{
    if (!isset($_COOKIE['centrale_admin']) || !preg_match('/^[A-Za-z0-9,-]{16,128}$/', (string) $_COOKIE['centrale_admin'])) {
        return false;
    }
    configurer_session_enseignant();
    session_start();
    $ok = !empty($_SESSION['admin']);
    if (!$ok && !$_SESSION) {
        session_abort();   // cookie périmé : on ne crée pas de session vide
    } else {
        session_write_close();
    }
    return $ok;
}

/** Adresse de base du site, ex. https://moncompte.alwaysdata.net */
function url_base(): string
{
    $hote = $_SERVER['HTTP_HOST'] ?? 'localhost';
    // Le script est dans /admin/ ou /api/ : on remonte d'un niveau.
    $chemin = rtrim(str_replace('\\', '/', dirname(dirname($_SERVER['SCRIPT_NAME'] ?? '/x/y'))), '/');
    return (est_https() ? 'https' : 'http') . '://' . $hote . $chemin;
}

require_once __DIR__ . '/projets.php';
require_once __DIR__ . '/passerelles.php';
require_once __DIR__ . '/bibliotheque.php';
require_once __DIR__ . '/competences.php';
require_once __DIR__ . '/catalogue_ateliers.php';
require_once __DIR__ . '/ateliers_centrale.php';   // ateliers transférés par la Centrale (dossier ateliers/<app>/)
require_once __DIR__ . '/progression.php';    // progression des ateliers d'une classe
require_once __DIR__ . '/hors_ligne.php';     // travail hors ligne et écriture commune de la progression
require_once __DIR__ . '/etapes_activite.php';  // état de chaque étape d'une activité (réussie ou passée)
require_once __DIR__ . '/remise_atelier.php';   // essai de l'enseignant : un atelier remis à zéro pour son élève test
require_once __DIR__ . '/evaluations_ateliers.php';   // évaluation des ateliers ouverte par l'enseignant (tout de suite ou à une date)
require_once __DIR__ . '/organisation.php';   // emploi du temps : utilisé par l'activation calendaire des ateliers (portail)
