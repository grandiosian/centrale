<?php
/**
 * Espace enseignant : Minuteur d'évaluation (?p=minuteur) et Centrale de secours (?p=secours).
 *
 * Centrale de secours : un seul fichier HTML, à garder sur l'ordinateur ou une clé USB, qui s'ouvre sans internet
 * si le serveur ne répond plus. Le serveur fournit ses données (?p=secours_donnees : classes, numéros et surnoms,
 * emploi du temps des semaines à venir, calendrier des ateliers, avancement des élèves, plans de classe, adresses
 * des applications sur GitHub Pages et la forge) ; le navigateur de l'enseignant y ajoute ce qu'il garde lui-même
 * (noms, PAP…) puis assemble le fichier (secours.js). Rien de nominatif ne passe par le serveur.
 */

/** Nombre de semaines d'emploi du temps recopiées dans la Centrale de secours (à partir de la semaine en cours). */
const SECOURS_SEMAINES = 8;

function page_minuteur(): void
{
    $v = @filemtime(__DIR__ . '/../public/admin/minuteur.js') ?: 1;
    entete('Minuteur');
    barre('minuteur');
    ?>
    <main class="page-minuteur">
        <div data-minuteur-ici></div>
        <p class="aide">Pour l'afficher au tableau : « Plein écran ». Le minuteur marche aussi sans internet dans la
            <a href="./?p=secours">Centrale de secours</a>.</p>
    </main>
    <script src="minuteur.js?v=<?= $v ?>"></script>
    <?php
    pied();
}

function page_secours(): void
{
    $pdo = db();
    $nb_classes = (int) $pdo->query('SELECT COUNT(*) FROM classes')->fetchColumn();
    $nb_eleves = (int) $pdo->query('SELECT COUNT(*) FROM eleves')->fetchColumn();
    entete('Centrale de secours');
    barre('');
    ?>
    <main class="secours">
        <h1>Centrale de secours</h1>
        <?php messages(); ?>
        <p>Un seul fichier <strong>.html</strong> qui s'ouvre dans n'importe quel navigateur, <strong>sans internet</strong>,
            si la Centrale ne répond plus (serveur en panne, domaine coupé, réseau du collège en panne).</p>
        <div class="carte">
            <h2 style="margin-top:0">Ce qu'il contient</h2>
            <ul class="liste-secours">
                <li><strong>Les cours</strong> : l'emploi du temps des <?= SECOURS_SEMAINES ?> semaines à venir (séances annulées ou déplacées comprises), avec « aujourd'hui » en premier.</li>
                <li><strong>Les classes</strong> (<?= $nb_classes ?>) et leurs élèves (<?= $nb_eleves ?>) : numéro, identifiant, groupe et, si vous le cochez, le <strong>nom</strong> et les PAP/PPS/PAI gardés sur cet ordinateur.</li>
                <li><strong>Les plans de classe</strong> (places des élèves).</li>
                <li><strong>Le calendrier des ateliers</strong> de chaque classe et <strong>l'avancement</strong> de chaque élève (activités commencées, terminées).</li>
                <li><strong>L'appel et les observations</strong> déjà notés (absences, retards, cartons).</li>
                <li><strong>Les liens des applications</strong> qui marchent sans la Centrale (GitHub Pages, forge Éducation nationale) : les élèves peuvent continuer à travailler, leur travail reste dans leur navigateur.</li>
                <li><strong>Le minuteur</strong> d'évaluation.</li>
            </ul>
            <p class="aide">Pas les codes de connexion des élèves (inutiles sans le serveur), ni le travail déposé par les élèves
                (pour cela : page d'une classe → « Télécharger le travail »).</p>
        </div>

        <div class="carte" id="secours-generer">
            <label class="case"><input type="checkbox" id="secours-noms" checked>
                Mettre les noms des élèves et les PAP/PPS/PAI gardés sur cet ordinateur</label>
            <p class="aide">Le fichier est fabriqué par votre navigateur : les noms ne passent jamais par le serveur.
                Avec les noms, rangez le fichier dans un endroit privé (votre ordinateur, une clé USB, un dossier privé du Nuage).</p>
            <p class="actions-secours">
                <button type="button" id="secours-telecharger">Télécharger la Centrale de secours</button>
                <button type="button" class="secondaire" id="secours-apercu">Aperçu</button>
            </p>
            <p class="aide" id="secours-etat" role="status"></p>
            <p class="aide" id="secours-derniere"></p>
        </div>

        <div class="carte">
            <h2 style="margin-top:0">Conseils</h2>
            <ul class="liste-secours">
                <li>Téléchargez une nouvelle copie <strong>chaque semaine</strong> (ou après un changement d'emploi du temps ou de calendrier) : le fichier montre la date de la copie.</li>
                <li>Gardez-la sur l'ordinateur de la salle <em>et</em> sur une clé USB.</li>
                <li>Pour le travail des élèves pendant la panne : ouvrez l'application depuis les liens du fichier (adresses GitHub ou forge) ; ils enregistrent dans leur navigateur ou téléchargent leur fichier.</li>
            </ul>
        </div>
    </main>
    <?php $v = @filemtime(__DIR__ . '/../public/admin/secours.js') ?: 1; ?>
    <script src="secours.js?v=<?= $v ?>"></script>
    <?php
    pied();
}

/** Réponse JSON des données du serveur pour la Centrale de secours (enseignant connecté seulement). */
function envoyer_donnees_secours(): never
{
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode(donnees_secours(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

/** Tout ce que le serveur sait et qui sert en classe, par numéro d'élève (rien de nominatif). */
function donnees_secours(): array
{
    $pdo = db();
    $aujourdhui = aujourd_hui();

    // Applications : toutes leurs adresses (la copie de la Centrale ne marchera pas si le serveur est en panne)
    $applications = [];
    foreach ($pdo->query('SELECT * FROM ateliers ORDER BY ordre, nom') as $a) {
        $adresses = [];
        foreach (['github' => 'GitHub Pages', 'gitlab' => 'Forge Éducation nationale', 'alwaysdata' => 'Serveur de la Centrale', 'domaine' => 'Nom de domaine'] as $type => $libelle) {
            $u = trim((string) ($a['url_' . $type] ?? ''));
            if ($u !== '' && preg_match('#^https?://#', $u)) {
                $adresses[] = ['type' => $type, 'libelle' => $libelle, 'url' => $u];
            }
        }
        foreach (array_merge([(string) $a['url']], preg_split('/\R/', (string) $a['urls_secours']) ?: []) as $u) {
            $u = trim($u);
            if ($u !== '' && preg_match('#^https?://#', $u) && !in_array($u, array_column($adresses, 'url'), true)) {
                $adresses[] = ['type' => 'autre', 'libelle' => 'Autre adresse', 'url' => $u];
            }
        }
        $applications[] = ['app' => $a['app'], 'nom' => $a['nom'], 'description' => $a['description'], 'actif' => (int) $a['actif'], 'adresses' => $adresses];
    }

    // Ateliers du catalogue : titre et activités (pour lire le calendrier et l'avancement)
    $ateliers = [];
    foreach ($pdo->query("SELECT app, atelier, titre, niveau, duree, activites, ouvrir FROM catalogue_ateliers WHERE etat = 'actif'") as $r) {
        $acts = [];
        foreach (json_decode((string) $r['activites'], true) ?: [] as $x) {
            if (isset($x['id']) && is_string($x['id'])) {
                $acts[] = ['id' => $x['id'], 'titre' => (string) ($x['titre'] ?? $x['id'])];
            }
        }
        $ateliers[$r['app'] . '|' . $r['atelier']] = ['app' => $r['app'], 'atelier' => $r['atelier'], 'titre' => $r['titre'],
            'niveau' => $r['niveau'], 'duree' => $r['duree'], 'ouvrir' => $r['ouvrir'], 'activites' => $acts];
    }

    // Établissements et créneaux
    $etablissements = [];
    foreach ($pdo->query('SELECT * FROM etablissements ORDER BY nom') as $e) {
        $etablissements[] = ['id' => (int) $e['id'], 'nom' => $e['nom'], 'simule' => est_etablissement_simule($e['nom']),
            'creneaux' => array_map(fn($c) => ['libelle' => $c['libelle'], 'debut' => $c['debut'], 'fin' => $c['fin']], creneaux_de((int) $e['id']))];
    }

    // Séances des semaines à venir (tous établissements, classes simulées comprises mais marquées)
    $seances = [];
    $lundi = lundi_de($aujourdhui);
    for ($i = 0; $i < SECOURS_SEMAINES; $i++) {
        foreach ($pdo->query('SELECT * FROM etablissements')->fetchAll() as $e) {
            $creneaux = array_values(creneaux_de((int) $e['id']));
            $index = [];
            foreach ($creneaux as $k => $c) {
                $index[(int) $c['id']] = $k;
            }
            $sem = semaine_emploi_du_temps($e, $lundi);
            foreach ($sem['seances'] as $s) {
                if (!isset($index[$s['creneau_id']])) {
                    continue;
                }
                $k = $index[$s['creneau_id']];
                $seances[] = ['date' => $s['date'], 'debut' => $creneaux[$k]['debut'],
                    'fin' => $creneaux[min(count($creneaux) - 1, $k + max(1, $s['duree']) - 1)]['fin'],
                    'creneau' => $creneaux[$k]['libelle'], 'classe_id' => $s['classe_id'], 'groupe_id' => $s['groupe_id'],
                    'classe' => $s['classe'], 'salle_id' => $s['salle_id'], 'salle' => $s['salle'], 'statut' => $s['statut'],
                    'intitule' => $s['intitule'], 'note' => $s['note'], 'etablissement' => $e['nom'], 'semaine_ab' => $sem['semaine']];
            }
            foreach ($sem['jours'] as $d => $vac) {
                if ($vac !== null) {
                    $seances[] = ['date' => $d, 'vacances' => $vac, 'etablissement' => $e['nom']];
                }
            }
        }
        $lundi = ajouter_jours($lundi, 7);
    }
    usort($seances, fn($a, $b) => strcmp($a['date'] . ($a['debut'] ?? ''), $b['date'] . ($b['debut'] ?? '')));

    // Salles (plans)
    $salles = [];
    foreach ($pdo->query('SELECT s.*, e.nom AS etablissement FROM salles s LEFT JOIN etablissements e ON e.id = s.etablissement_id') as $s) {
        $p = plan_de($s);
        $salles[] = ['id' => (int) $s['id'], 'nom' => $s['nom'], 'etablissement' => (string) $s['etablissement'],
            'largeur' => (float) ($p['largeur'] ?? 16), 'hauteur' => (float) ($p['hauteur'] ?? 11), 'objets' => $p['objets'] ?? [],
            'vue' => is_array($p['vue'] ?? null) ? $p['vue'] : []];
    }

    // Classes : élèves (numéro, surnom, identifiant), groupes, placements, calendrier, avancement, suivi de classe
    $classes = [];
    $carte = carte_activites_ateliers()[0];
    foreach ($pdo->query('SELECT c.*, COALESCE(e.nom, \'\') AS etablissement FROM classes c LEFT JOIN etablissements e ON e.id = c.etablissement_id
                          ORDER BY e.nom IS NULL, e.nom, c.nom')->fetchAll() as $c) {
        $cid = (int) $c['id'];
        $prefixe = prefixe_codes($c);
        $groupes = [];
        $st = $pdo->prepare('SELECT id, nom FROM groupes WHERE classe_id = ? ORDER BY ordre, nom');
        $st->execute([$cid]);
        foreach ($st->fetchAll() as $g) {
            $groupes[(int) $g['id']] = $g['nom'];
        }
        $st = $pdo->prepare('SELECT id, etiquette, surnom, actif, groupe_id, derniere_connexion FROM eleves WHERE classe_id = ? ORDER BY etiquette');
        $st->execute([$cid]);
        $eleves = [];
        $par_id = [];
        foreach ($st->fetchAll() as $e) {
            $par_id[(int) $e['id']] = $e['etiquette'];
            $eleves[] = ['num' => $e['etiquette'], 'surnom' => $e['surnom'], 'identifiant' => $prefixe . '-' . $e['surnom'],
                'groupe' => $e['groupe_id'] !== null ? ($groupes[(int) $e['groupe_id']] ?? '') : '', 'actif' => (int) $e['actif'],
                'derniere_connexion' => $e['derniere_connexion'] !== null ? date('Y-m-d', (int) $e['derniere_connexion']) : ''];
        }

        // Placements : salle → place → numéro
        $placements = [];
        $st = $pdo->prepare('SELECT salle_id, place, eleve_id FROM placements WHERE classe_id = ?');
        $st->execute([$cid]);
        foreach ($st->fetchAll() as $p) {
            if (isset($par_id[(int) $p['eleve_id']])) {
                $placements[(int) $p['salle_id']][$p['place']] = $par_id[(int) $p['eleve_id']];
            }
        }

        // Calendrier des ateliers
        $echeances = echeances_progression($cid);
        $calendrier = [];
        foreach (progression_classe($cid) as $r) {
            $calendrier[] = ['app' => $r['app'], 'atelier' => $r['atelier'],
                'titre' => $ateliers[$r['app'] . '|' . $r['atelier']]['titre'] ?? $r['atelier'],
                'ouvre_le' => (string) $r['ouvre_le'], 'jusqu_au' => $echeances[$r['app']][$r['atelier']] ?? '',
                'seances' => (int) $r['seances'], 'revision' => (int) $r['revision']];
        }

        // Avancement : par élève, activité → état (rangé par atelier quand on le connaît)
        $avancement = [];
        if ($par_id) {
            try {
                $st = $pdo->prepare('SELECT p.eleve_id, p.app, p.activite, p.titre, p.statut, p.faites, p.total, p.score, p.score_max, p.maj, p.valide_prof
                                     FROM progression p JOIN eleves e ON e.id = p.eleve_id WHERE e.classe_id = ?');
                $st->execute([$cid]);
                $lignes = $st->fetchAll();
            } catch (Throwable $x) {   // base ancienne sans valide_prof
                $st = $pdo->prepare('SELECT p.eleve_id, p.app, p.activite, p.titre, p.statut, p.faites, p.total, p.score, p.score_max, p.maj, 0 AS valide_prof
                                     FROM progression p JOIN eleves e ON e.id = p.eleve_id WHERE e.classe_id = ?');
                $st->execute([$cid]);
                $lignes = $st->fetchAll();
            }
            foreach ($lignes as $p) {
                $num = $par_id[(int) $p['eleve_id']] ?? null;
                if ($num === null) {
                    continue;
                }
                $at = $carte[$p['app']][$p['activite']] ?? ($carte[$p['app']][explode('/', $p['activite'])[0]] ?? '');
                $avancement[$num][] = ['app' => $p['app'], 'atelier' => $at, 'activite' => $p['activite'], 'titre' => $p['titre'],
                    'statut' => $p['statut'], 'faites' => $p['faites'] !== null ? (int) $p['faites'] : null, 'total' => $p['total'] !== null ? (int) $p['total'] : null,
                    'score' => $p['score'] !== null ? (float) $p['score'] : null, 'score_max' => $p['score_max'] !== null ? (float) $p['score_max'] : null,
                    'valide' => (int) $p['valide_prof'], 'maj' => date('Y-m-d', (int) $p['maj'])];
            }
        }

        // Suivi de classe (appel, observations, cartons, statuts, incidents), par numéro
        $suivi = [];
        try {
            $st = $pdo->prepare('SELECT type, cle, valeur FROM suivi_classe WHERE classe_id = ? AND valeur IS NOT NULL');
            $st->execute([$cid]);
            foreach ($st->fetchAll() as $s) {
                $suivi[$s['type']][$s['cle']] = json_decode((string) $s['valeur'], true);
            }
        } catch (Throwable $x) {
            // table absente (base ancienne) : pas de suivi
        }

        $classes[] = ['id' => $cid, 'nom' => $c['nom'], 'etablissement' => $c['etablissement'],
            'simule' => est_etablissement_simule($c['etablissement']), 'groupes' => array_values($groupes),
            'eleves' => $eleves, 'placements' => $placements, 'calendrier' => $calendrier, 'avancement' => $avancement, 'suivi' => $suivi];
    }

    $v = version_deployee();
    return [
        'format' => 'centrale-secours', 'version' => 1,
        'genere_le' => (new DateTimeImmutable('now', fuseau()))->format('Y-m-d H:i'),
        'aujourdhui' => $aujourdhui,
        'centrale' => ['adresse' => url_base(), 'version' => VERSION_CENTRALE, 'commit' => $v['commit']],
        'applications' => $applications,
        'ateliers' => array_values($ateliers),
        'etablissements' => $etablissements,
        'salles' => $salles,
        'seances' => $seances,
        'classes' => $classes,
    ];
}
