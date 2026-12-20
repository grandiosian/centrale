<?php
/**
 * Centrale élèves — espace enseignant : dossiers de projet des ateliers transversaux.
 * Pour un parcours et une classe : chaque élève (parcours individuel) ou chaque équipe (parcours en équipe),
 * l'avancement à chaque étape, la validation des étapes, et les fichiers déposés.
 */
declare(strict_types=1);

/**
 * Dossiers d'un parcours pour une classe : une ligne par élève, ou par équipe (+ élèves sans équipe),
 * avec l'état de chaque étape et les fichiers déposés.
 */
function dossiers_classe(array $parcours, int $classe_id): array
{
    $st = db()->prepare("SELECT id, etiquette, actif, equipe_id, role_equipe FROM eleves WHERE classe_id = ?
        ORDER BY CASE WHEN etiquette GLOB '[0-9]*' THEN CAST(etiquette AS INTEGER) ELSE 9999 END, etiquette");
    $st->execute([$classe_id]);
    $eleves = $st->fetchAll();
    $prog = progression_eleves(array_map(fn($e) => (int) $e['id'], $eleves));
    $catalogue = catalogue_activites();
    $lignes = [];
    if ($parcours['mode'] === 'equipe') {
        foreach (equipes_de($classe_id) as $q) {
            $membres = array_values(array_filter($eleves, fn($e) => (int) $e['equipe_id'] === (int) $q['id']));
            $lignes[] = ['cle' => 'q' . $q['id'], 'titre' => $q['nom'], 'membres' => $membres, 'ilot' => (string) $q['ilot'],
                         'proprio' => ['cle' => 'q' . $q['id'], 'membres' => array_map(fn($e) => (int) $e['id'], $membres)]];
        }
        // Anciennes équipes (refaites) qui ont du travail dans CE parcours : leur dossier reste consultable
        $par_id = array_column($eleves, null, 'id');
        $st = db()->prepare('SELECT q.* FROM equipes q WHERE q.classe_id = ? AND q.archivee > 0
            AND (EXISTS (SELECT 1 FROM projet_fichiers f WHERE f.parcours_id = ? AND f.proprietaire = \'q\' || q.id)
              OR EXISTS (SELECT 1 FROM parcours_validations v WHERE v.parcours_id = ? AND v.proprietaire = \'q\' || q.id))
            ORDER BY q.archivee DESC');
        $st->execute([$classe_id, (int) $parcours['id'], (int) $parcours['id']]);
        foreach ($st->fetchAll() as $q) {
            $ids = membres_equipe($q);
            $membres = array_values(array_map(fn($i) => ['role_equipe' => ''] + $par_id[$i], array_filter($ids, fn($i) => isset($par_id[$i]))));
            $lignes[] = ['cle' => 'q' . $q['id'], 'titre' => $q['nom'], 'membres' => $membres, 'ilot' => (string) $q['ilot'],
                         'ancienne' => (int) $q['archivee'], 'proprio' => ['cle' => 'q' . $q['id'], 'membres' => $ids]];
        }
        foreach ($eleves as $e) {
            if ($e['equipe_id'] === null) {
                $lignes[] = ['cle' => 'e' . $e['id'], 'titre' => 'Sans équipe', 'membres' => [$e],
                             'proprio' => ['cle' => 'e' . $e['id'], 'membres' => [(int) $e['id']]]];
            }
        }
    } else {
        foreach ($eleves as $e) {
            $lignes[] = ['cle' => 'e' . $e['id'], 'titre' => '', 'membres' => [$e],
                         'proprio' => ['cle' => 'e' . $e['id'], 'membres' => [(int) $e['id']]]];
        }
    }
    foreach ($lignes as &$l) {
        $l['etats'] = etapes_projet($parcours, $l['proprio'], $prog, $catalogue);
        $l['fichiers'] = fichiers_projet((int) $parcours['id'], $l['cle']);
        $l['attentes'] = empty($l['ancienne']) ? attentes_validation($parcours, $l['etats'], $l['fichiers'], $l['proprio']['membres']) : [];
        // Part de chaque membre : fichiers dont il a déposé la dernière version, et son dernier dépôt
        $l['depots'] = [];
        foreach ($l['fichiers'] as $f) {
            if ($f['auteur_id'] !== null) {
                $a = (int) $f['auteur_id'];
                $l['depots'][$a] = ['nb' => ($l['depots'][$a]['nb'] ?? 0) + 1, 'maj' => max((int) ($l['depots'][$a]['maj'] ?? 0), (int) $f['maj'])];
            }
        }
    }
    unset($l);
    return ['eleves' => $eleves, 'lignes' => $lignes];
}

/** États des étapes d'un dossier, en court pour le navigateur (fiche d'un îlot sur l'accueil). */
function etats_compacts(array $etats, array $attentes): array
{
    return array_map(fn($e) => [
        's' => $e['statut'], 'o' => (bool) $e['ouverte'], 'v' => $e['validee'] !== null, 't' => (string) $e['texte'],
        'a' => isset($attentes[$e['ordre']]) ? ($attentes[$e['ordre']]['valider'] ? 'valider' : 'noter') : '',
    ], $etats);
}

/** États à jour du dossier d'une équipe (« q5 ») ou d'un élève (« e12 ») pour un parcours, après une validation. */
function etats_dossier_json(array $parcours, string $cle): array
{
    if (preg_match('/^q(\d+)$/', $cle, $m)) {
        $st = db()->prepare('SELECT id FROM eleves WHERE equipe_id = ? AND actif = 1');
        $st->execute([(int) $m[1]]);
        $membres = array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
    } else {
        $membres = [(int) substr($cle, 1)];
    }
    $etats = etapes_projet($parcours, ['cle' => $cle, 'membres' => $membres]);
    return etats_compacts($etats, attentes_validation($parcours, $etats, fichiers_projet((int) $parcours['id'], $cle), $membres));
}

/**
 * Parcours en équipe d'une classe, vus par îlot sur le plan de l'accueil : les équipes actuelles (membres, rôles) et, pour
 * chaque parcours en équipe de la classe, l'état de chaque étape de chaque équipe. Le navigateur retrouve l'îlot d'une équipe
 * par la place de ses membres (calcul de PlanSalle.ilots). Parcours ouverts au calendrier d'abord, puis datés, puis les autres.
 * null si la classe n'a pas d'équipe (sans parcours en équipe : 'parcours' vide).
 */
function parcours_ilots_classe(int $classe_id): ?array
{
    $equipes = equipes_de($classe_id);
    $classe = classe_par_id($classe_id);
    if (!$equipes || !$classe) {
        return null;
    }
    $places = [];
    foreach (progression_classe($classe_id) as $r) {
        if ($r['app'] === APP_PARCOURS) {
            $places[(string) $r['atelier']] = true;
        }
    }
    $dispos = disponibilites_progression($classe_id)[APP_PARCOURS] ?? [];
    // sans parcours en équipe, les équipes sont quand même envoyées (fiche de l'îlot : membres, rôles, connectés)
    $liste = array_values(array_filter(parcours_pour_classe((string) $classe['nom']), fn($p) => $p['mode'] === 'equipe' && $p['etapes']));
    $rang = function (array $p) use ($places, $dispos): int {
        $id = (string) $p['id'];
        return (($dispos[$id]['etat'] ?? '') === 'ouvert' ? 0 : (isset($places[$id]) ? 1 : 2));
    };
    usort($liste, fn($a, $b) => $rang($a) <=> $rang($b) ?: strcmp((string) $a['nom'], (string) $b['nom']));
    $res = ['csrf' => $_SESSION['csrf'] ?? '', 'equipes' => [], 'parcours' => []];
    $st = db()->prepare('SELECT id, role_equipe FROM eleves WHERE equipe_id = ? AND actif = 1');
    foreach ($equipes as $q) {
        $st->execute([(int) $q['id']]);
        $res['equipes'][] = ['cle' => 'q' . $q['id'], 'nom' => (string) $q['nom'],
            'membres' => array_map(fn($e) => ['id' => (int) $e['id'], 'role' => (string) $e['role_equipe']], $st->fetchAll())];
    }
    foreach (array_slice($liste, 0, 4) as $p) {
        $d = dossiers_classe($p, $classe_id);
        $etats = [];
        foreach ($d['lignes'] as $l) {
            if ($l['cle'][0] !== 'q' || !empty($l['ancienne'])) {
                continue;
            }
            $etats[$l['cle']] = etats_compacts($l['etats'], $l['attentes']);
            $etats[$l['cle'] . ':fichiers'] = count($l['fichiers']);
        }
        $res['parcours'][] = ['id' => (int) $p['id'], 'nom' => (string) $p['nom'], 'deblocage' => (string) $p['deblocage'],
            'calendrier' => $rang($p) === 0 ? 'ouvert' : ($rang($p) === 1 ? 'date' : ''),
            'etapes' => array_map(fn($e) => (string) ($e['titre'] ?: '') , $p['etapes']),
            // application et atelier de chaque étape (logo de l'îlot sur le plan de l'accueil)
            'etapes_app' => array_map(fn($e) => ['app' => (string) $e['app'], 'atelier' => explode('/', (string) $e['activite'])[0]], $p['etapes']),
            'dossiers' => './?p=projets&parcours=' . (int) $p['id'] . '&classe=' . $classe_id, 'etats' => $etats];
    }
    $res['roles'] = array_map(fn($r) => [$r[0], $r[1]], ROLES_EQUIPE);
    return $res;
}

/**
 * Étapes terminées d'un dossier qui attendent l'enseignant :
 * - à valider (mode « après validation ») : ouverte, pas encore validée, pas la dernière ;
 * - à évaluer : l'étape porte des compétences que l'enseignant n'a pas encore notées pour ce dossier.
 * [ordre => ['depuis' => terminée depuis (horodatage ou 0), 'valider' => bool, 'noter' => bool]]
 */
function attentes_validation(array $parcours, array $etats, array $fichiers, array $membres = []): array
{
    $res = [];
    foreach ($etats as $i => $e) {
        if ($e['statut'] !== 'termine' || !$e['ouverte']) {
            continue;
        }
        $valider = $parcours['deblocage'] === 'validation' && $i < count($etats) - 1 && $e['validee'] === null;
        $codes = liste_codes_competences((string) ($parcours['etapes'][$i]['competences'] ?? ''));
        $noter = $codes && $membres && !notes_etape((int) $parcours['id'], $i, $membres);
        if (!$valider && !$noter) {
            continue;
        }
        $depuis = (int) ($e['maj'] ?? 0);
        foreach ($e['deposees'] as $n) {
            $depuis = max($depuis, (int) ($fichiers[$n]['maj'] ?? 0));
        }
        $res[$i] = ['depuis' => $depuis, 'valider' => $valider, 'noter' => $noter];
    }
    return $res;
}

/** Le parcours a-t-il une file « À valider / À évaluer » ? (étapes après validation, ou compétences à noter) */
function parcours_a_traiter(array $parcours): bool
{
    return $parcours['deblocage'] === 'validation'
        || (bool) array_filter($parcours['etapes'] ?? [], fn($e) => ($e['competences'] ?? '') !== '');
}

/** Tout ce qui attend une validation dans un parcours, toutes classes confondues, le plus ancien d'abord. */
function a_valider_parcours(array $parcours): array
{
    $res = [];
    if (!parcours_a_traiter($parcours)) {
        return $res;
    }
    foreach (db()->query('SELECT id, nom, etablissement_id FROM classes ORDER BY nom')->fetchAll() as $c) {
        if (!classe_concernee($parcours['classes'], $c['nom'])) {
            continue;
        }
        foreach (dossiers_classe($parcours, (int) $c['id'])['lignes'] as $l) {
            foreach ($l['attentes'] as $i => $a) {
                $res[] = ['classe' => $c, 'ligne' => $l, 'ordre' => $i] + $a;
            }
        }
    }
    usort($res, fn($a, $b) => [$a['depuis'] ?: PHP_INT_MAX, $a['classe']['nom']] <=> [$b['depuis'] ?: PHP_INT_MAX, $b['classe']['nom']]);
    return $res;
}

/**
 * Recopie le dossier de projet d'une ancienne équipe (ou d'un élève) dans un autre dossier du même parcours : fichiers
 * (copie sur le disque, l'auteur et l'étape d'origine gardés ; un fichier du même nom déjà là n'est pas écrasé) et
 * étapes validées. L'ancien dossier reste tel quel.
 */
function action_projets(string $action): void
{
    if ($action !== 'dossier_copier') {
        return;
    }
    $pdo = db();
    $parcours = parcours_par_id((int) ($_POST['parcours_id'] ?? 0));
    $de = (string) ($_POST['de'] ?? '');
    $vers = (string) ($_POST['vers'] ?? '');
    $classe_id = (int) ($_POST['classe_id'] ?? 0);
    $retour = './?p=projets&parcours=' . (int) ($parcours['id'] ?? 0) . '&classe=' . $classe_id;
    if (!$parcours || !preg_match('/^[eq]\d+$/', $de) || !preg_match('/^[eq]\d+$/', $vers) || $de === $vers) {
        flash('Choisissez le dossier où recopier.', 'err');
        rediriger($retour);
    }
    $pid = (int) $parcours['id'];
    $deja = fichiers_projet($pid, $vers);
    $copies = 0;
    $ignores = [];
    $ins = $pdo->prepare('INSERT INTO projet_fichiers (parcours_id, proprietaire, nom, chemin, taille, type, maj, version, auteur_id, etape)
                          VALUES (?, ?, ?, ?, ?, ?, ?, 1, ?, ?)');
    foreach (fichiers_projet($pid, $de) as $nom => $f) {
        if (isset($deja[$nom])) {
            $ignores[] = $nom;
            continue;
        }
        $source = chemin_stockage($f['chemin']);
        $tmp = tempnam(sys_get_temp_dir(), 'copie');
        if (!is_file($source) || !copy($source, $tmp)) {
            continue;
        }
        $ins->execute([$pid, $vers, $nom, ranger_fichier($tmp, 'projets/' . $pid, false), (int) $f['taille'], $f['type'], time(),
                       $f['auteur_id'], $f['etape']]);
        $copies++;
    }
    $pdo->prepare('INSERT OR IGNORE INTO parcours_validations (parcours_id, proprietaire, ordre, valide_le)
                   SELECT parcours_id, ?, ordre, valide_le FROM parcours_validations WHERE parcours_id = ? AND proprietaire = ?')
        ->execute([$vers, $pid, $de]);
    flash($copies . ' fichier' . ($copies > 1 ? 's recopiés' : ' recopié') . ' (et les étapes validées).'
        . ($ignores ? ' Déjà présents, non écrasés : ' . implode(', ', $ignores) . '.' : ''));
    rediriger($retour . '#' . $vers);
}

/** « il y a 12 min », « il y a 3 h », « il y a 2 j » */
function depuis_texte(int $ts): string
{
    if (!$ts) {
        return '—';
    }
    $s = max(0, time() - $ts);
    return $s < 60 ? 'à l’instant' : ($s < 3600 ? 'il y a ' . intdiv($s, 60) . ' min'
        : ($s < 86400 ? 'il y a ' . intdiv($s, 3600) . ' h' : 'il y a ' . intdiv($s, 86400) . ' j'));
}

function page_projets(): void
{
    $pdo = db();
    $tous = $pdo->query('SELECT id, nom, mode, classes FROM parcours ORDER BY nom')->fetchAll();
    $parcours = parcours_par_id((int) ($_GET['parcours'] ?? ($tous[0]['id'] ?? 0)));
    $classes = [];
    if ($parcours) {
        foreach ($pdo->query('SELECT id, nom FROM classes ORDER BY nom')->fetchAll() as $c) {
            if (classe_concernee($parcours['classes'], $c['nom'])) {
                $classes[(int) $c['id']] = $c['nom'];
            }
        }
    }
    $classe_id = (int) ($_GET['classe'] ?? 0);
    if (!isset($classes[$classe_id])) {
        $classe_id = (int) (array_key_first($classes) ?? 0);
    }
    $a_valider = $parcours ? a_valider_parcours($parcours) : [];
    $vue = ($_GET['vue'] ?? '') === 'a_valider' && $parcours && parcours_a_traiter($parcours) ? 'a_valider' : 'tous';
    $libelle_file = $parcours && $parcours['deblocage'] === 'validation' ? 'À valider' : 'À évaluer';
    entete('Dossiers de projet');
    barre('parcours');
    ?>
    <main class="large">
        <p class="fil"><a href="./?p=parcours">← Parcours</a></p>
        <h1>Dossiers de projet</h1>
        <?php messages(); ?>
        <?php if (!$parcours): ?>
            <p class="vide">Aucun parcours. Créez-en un dans l'onglet Parcours.</p></main><?php pied(); return; ?>
        <?php endif; ?>
        <form method="get" class="filtres">
            <input type="hidden" name="p" value="projets">
            <label>Parcours<select name="parcours" onchange="this.form.submit()">
                <?= options_html(array_column($tous, 'nom', 'id'), (string) $parcours['id']) ?></select></label>
            <?php if ($vue === 'tous'): ?><label>Classe<select name="classe" onchange="this.form.submit()"><?= options_html($classes, (string) $classe_id) ?></select></label><?php endif; ?>
            <?php if ($vue === 'a_valider'): ?><input type="hidden" name="vue" value="a_valider"><?php endif; ?>
            <noscript><button>Afficher</button></noscript>
        </form>
        <p class="sous"><?= h(MODES_PARCOURS[$parcours['mode']]) ?> · <?= h(DEBLOCAGES[$parcours['deblocage']]) ?></p>
        <?php if (parcours_a_traiter($parcours)): $base = './?p=projets&parcours=' . (int) $parcours['id']; ?>
            <nav class="onglets-vue" aria-label="Affichage">
                <a href="<?= $base ?>&vue=a_valider" class="<?= $vue === 'a_valider' ? 'actif' : '' ?><?= $a_valider ? ' urgent' : '' ?>"><?= $libelle_file ?><?= $a_valider ? ' <span class="compte">' . count($a_valider) . '</span>' : '' ?></a>
                <a href="<?= $base ?>&classe=<?= $classe_id ?>" class="<?= $vue === 'tous' ? 'actif' : '' ?>">Tous les dossiers</a>
            </nav>
        <?php endif; ?>
        <?php liste_locale(); ?>
        <?php if ($vue === 'a_valider') { liste_a_valider($parcours, $a_valider); echo '</main>'; pied(); return; } ?>
        <?php
        if (!$classe_id) {
            echo '<p class="vide">Aucune classe concernée par ce parcours.</p></main>';
            pied();
            return;
        }
        $classe = classe_par_id($classe_id);
        $lignes = dossiers_classe($parcours, $classe_id)['lignes'];   // une ligne par élève, ou par équipe (+ élèves sans équipe)
        // Dossiers actuels (où recopier le dossier d'une ancienne équipe) : équipes, ou élèves sans équipe
        $actuels = [];
        foreach ($lignes as $l) {
            if (empty($l['ancienne'])) {
                $actuels[$l['cle']] = $l['titre'] !== '' && $l['titre'] !== 'Sans équipe' ? $l['titre']
                    : 'Élève ' . implode(', ', array_column($l['membres'], 'etiquette'));
            }
        }
        ?>
        <?php if ($parcours['mode'] === 'equipe' && !equipes_de($classe_id)): ?>
            <p class="alerte-bloc">Cette classe n'a pas encore d'équipes : chaque élève travaille seul en attendant.
                <a href="./?p=classe&id=<?= $classe_id ?>#equipes">Former les équipes</a></p>
        <?php endif; ?>
        <?php if (!$lignes): ?>
            <p class="vide">Aucun élève dans cette classe.</p>
        <?php else: ?>
            <div class="defile suivi"><table class="table-projets">
                <thead><tr><th><?= $parcours['mode'] === 'equipe' ? 'Équipe' : 'Élève' ?></th>
                    <?php foreach ($parcours['etapes'] as $i => $et): ?>
                        <th class="col-etape" title="<?= h($et['titre']) ?>"><span class="num-etape"><?= $i + 1 ?></span> <?= h($et['titre']) ?>
                            <?php if ($et['sorties'] !== ''): ?><br><small class="discret">→ <?= h($et['sorties']) ?></small><?php endif; ?></th>
                    <?php endforeach; ?>
                    <th>Fichiers du dossier</th></tr></thead>
                <tbody>
                <?php foreach ($lignes as $l):
                    $etats = $l['etats'];
                    $fichiers = $l['fichiers']; ?>
                    <?php if (!empty($l['ancienne']) && empty($titre_anciennes)): $titre_anciennes = true; ?>
                        <tr class="separateur-anciennes"><th colspan="<?= count($parcours['etapes']) + 2 ?>">Anciennes équipes
                            <span class="discret">— refaites depuis ; leur dossier est gardé tel quel (fichiers, étapes validées)</span></th></tr>
                    <?php endif; ?>
                    <tr id="<?= h($l['cle']) ?>" class="<?= empty($l['ancienne']) ? '' : 'ancienne' ?>">
                        <td class="dossier">
                            <?php if ($l['titre'] !== ''): ?><strong><?= h($l['titre']) ?></strong><?php
                                if (!empty($l['ancienne'])): ?> <span class="discret">(jusqu’au <?= h(date('d/m', (int) $l['ancienne'])) ?>)</span><?php endif;
                                if (($l['ilot'] ?? '') !== ''): ?> <span class="discret"><?= h($l['ilot']) ?></span><?php endif; ?><br><?php endif; ?>
                            <?php foreach ($l['membres'] as $m): $dep = $l['depots'][(int) $m['id']] ?? null; ?>
                                <span class="membre"><span class="numero"><?= h($m['etiquette']) ?></span> <?= nom_eleve($classe['nom'], $m['etiquette']) ?><?php
                                    if (isset(ROLES_EQUIPE[$m['role_equipe'] ?? ''])): ?> <span title="<?= h(role_equipe_texte($m['role_equipe'], false)) ?>"><?= ROLES_EQUIPE[$m['role_equipe']][1] ?></span><?php endif;
                                    if ($parcours['mode'] === 'equipe' && count($l['membres']) > 1): ?> <small class="discret" title="Fichiers du dossier dont il a déposé la dernière version<?= $dep ? ' (dernier dépôt ' . h(depuis_texte($dep['maj'])) . ')' : '' ?>">· <?= $dep ? $dep['nb'] . ' dépôt' . ($dep['nb'] > 1 ? 's' : '') : 'aucun dépôt' ?></small><?php endif; ?></span>
                            <?php endforeach; ?>
                            <?php if (!$l['membres']): ?><span class="discret">aucun membre</span><?php endif; ?>
                        </td>
                        <?php foreach ($etats as $i => $e): ?>
                            <td class="etape-projet st-<?= h($e['statut']) ?><?= $e['ouverte'] ? '' : ' verrouillee' ?><?= isset($l['attentes'][$i]) ? ($l['attentes'][$i]['valider'] ? ' a-valider' : ' a-noter') : '' ?>">
                                <span class="statut"><?= ['a_faire' => $e['ouverte'] ? 'À faire' : '🔒', 'commence' => 'En cours', 'termine' => '✓ Terminé'][$e['statut']] ?></span>
                                <?php if ($e['texte'] !== ''): ?><small><?= h($e['texte']) ?></small><?php endif; ?>
                                <?php if ($parcours['deblocage'] === 'validation' && $i < count($etats) - 1 && $e['ouverte'] && empty($l['ancienne'])): ?>
                                    <?= bouton('valider_etape', $e['validee'] ? '✓ Validée' : 'Valider',
                                        ['parcours_id' => $parcours['id'], 'proprietaire' => $l['cle'], 'ordre' => $i, 'classe_id' => $classe_id]
                                        + ($e['validee'] ? ['annuler' => 1] : []),
                                        $e['validee'] ? 'secondaire valide' : 'secondaire', '', $e['validee'] ? 'Annuler la validation' : 'Ouvrir l’étape suivante') ?>
                                <?php endif; ?>
                            </td>
                        <?php endforeach; ?>
                        <td class="fichiers-projet">
                            <?php foreach ($fichiers as $f): ?>
                                <a href="./?p=projet_fichier&id=<?= (int) $f['id'] ?>" title="Version <?= (int) $f['version'] ?> · <?= h(date('d/m H:i', (int) $f['maj'])) ?>"><?= h($f['nom']) ?></a>
                            <?php endforeach; ?>
                            <?php if (!$fichiers): ?><span class="discret">—</span><?php endif; ?>
                            <?php if (!empty($l['ancienne']) && $actuels): ?>
                                <form method="post" class="copier-dossier">
                                    <?= csrf() ?>
                                    <input type="hidden" name="action" value="dossier_copier">
                                    <input type="hidden" name="parcours_id" value="<?= (int) $parcours['id'] ?>">
                                    <input type="hidden" name="classe_id" value="<?= $classe_id ?>">
                                    <input type="hidden" name="de" value="<?= h($l['cle']) ?>">
                                    <select name="vers" aria-label="Recopier ce dossier dans"><?= options_html($actuels, '', 'Recopier dans…') ?></select>
                                    <button class="petit secondaire" title="Recopie les fichiers et les étapes validées dans le dossier choisi ; celui-ci est gardé">Recopier</button>
                                </form>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table></div>
        <?php endif; ?>
    </main>
    <?php
    pied();
}

/**
 * Vue « À valider » / « À évaluer » : toutes classes confondues, le plus ancien d'abord, avec les fichiers de l'étape,
 * la grille des compétences de l'étape (MI · MF · MS · TBM) et le bouton Valider ou Enregistrer.
 */
function liste_a_valider(array $parcours, array $items): void
{
    if (!$items) {
        echo '<p class="message ok" style="margin-top:16px">Rien à traiter pour l’instant : aucun élève n’attend de validation ni d’évaluation.</p>';
        return;
    }
    $index = index_competences();
    $echelle = echelle_maitrise();
    ?>
    <p class="aide" style="margin-top:12px">Les élèves ou équipes qui ont terminé une étape, le plus ancien en premier. Ouvrez leurs fichiers,
        notez les compétences de l’étape si elle en a (un clic par compétence, facultatif), puis « Valider » (ouvre l’étape suivante) ou « Enregistrer ».
        En équipe, la note va à chaque membre.</p>
    <div class="defile"><table class="table-a-valider" id="a-valider">
        <thead><tr><th>Terminé</th><th>Classe</th><th><?= $parcours['mode'] === 'equipe' ? 'Équipe' : 'Élève' ?></th><th>Étape terminée</th><th>Fichiers</th><th>Compétences</th><th></th></tr></thead>
        <tbody>
        <?php foreach ($items as $n => $it):
            $l = $it['ligne']; $e = $l['etats'][$it['ordre']]; $et = $parcours['etapes'][$it['ordre']];
            $suivante = $parcours['etapes'][$it['ordre'] + 1] ?? null;
            $codes = liste_codes_competences((string) ($et['competences'] ?? ''));
            $notes = notes_etape((int) $parcours['id'], $it['ordre'], $l['proprio']['membres']);
            $form = 'f-av-' . $n; ?>
            <tr>
                <td class="discret" title="<?= h(quand($it['depuis'] ?: null)) ?>"><?= h(depuis_texte($it['depuis'])) ?></td>
                <td><?= pastille_classe($it['classe']) ?></td>
                <td><?php if ($l['titre'] !== ''): ?><strong><?= h($l['titre']) ?></strong><br><?php endif; ?>
                    <?php foreach ($l['membres'] as $m): ?><span class="membre"><span class="numero"><?= h($m['etiquette']) ?></span> <?= nom_eleve($it['classe']['nom'], $m['etiquette']) ?></span> <?php endforeach; ?></td>
                <td><span class="num-etape"><?= $it['ordre'] + 1 ?></span> <?= h($et['titre']) ?><?= $e['texte'] !== '' ? ' <small class="discret">' . h($e['texte']) . '</small>' : '' ?></td>
                <td class="fichiers-projet"><?php $vus = 0; foreach ($e['deposees'] as $nom): if (!isset($l['fichiers'][$nom])) continue; $vus++; ?>
                    <a href="./?p=projet_fichier&id=<?= (int) $l['fichiers'][$nom]['id'] ?>"><?= h($nom) ?></a>
                <?php endforeach; ?><?= $vus ? '' : '<span class="discret">—</span>' ?></td>
                <td class="grille-notes"><?php if (!$codes): ?><span class="discret">—</span><?php endif; ?>
                    <?php foreach ($codes as $code): $k = $index[$code] ?? null; ?>
                        <div class="note-ligne">
                            <?= puce_competence($code) ?>
                            <span class="choix-maitrise" role="radiogroup" aria-label="<?= h($code) ?>">
                                <?php foreach ($echelle as $niv => $m): ?>
                                    <label title="<?= h($m['libelle']) ?>" style="--m:<?= h($m['couleur']) ?>"><input type="radio" form="<?= $form ?>" name="notes[<?= h($code) ?>]" value="<?= $niv ?>"
                                        <?= ($notes[$code] ?? 0) === $niv ? 'checked' : '' ?>><span><?= h($m['code']) ?></span></label>
                                <?php endforeach; ?>
                            </span>
                        </div>
                    <?php endforeach; ?></td>
                <td class="actions">
                    <form method="post" id="<?= $form ?>"><?= csrf() ?>
                        <input type="hidden" name="action" value="valider_etape">
                        <input type="hidden" name="parcours_id" value="<?= (int) $parcours['id'] ?>">
                        <input type="hidden" name="proprietaire" value="<?= h($l['cle']) ?>">
                        <input type="hidden" name="ordre" value="<?= (int) $it['ordre'] ?>">
                        <input type="hidden" name="classe_id" value="<?= (int) $it['classe']['id'] ?>">
                        <input type="hidden" name="retour" value="a_valider">
                        <?php if (!$it['valider']): ?><input type="hidden" name="noter_seulement" value="1"><?php endif; ?>
                        <button class="petit" title="<?= h($it['valider'] ? ($suivante ? 'Enregistrer les notes et ouvrir l’étape ' . ($it['ordre'] + 2) . ' : ' . $suivante['titre'] : '') : 'Enregistrer les notes de cette étape') ?>"><?= $it['valider'] ? 'Valider' : 'Enregistrer' ?></button>
                    </form>
                </td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table></div>
    <?php
}

/** Téléchargement par l'enseignant d'un fichier de dossier de projet, ou d'un fichier fourni. */
function telecharger_fichier_projet(string $table, int $id): never
{
    $st = db()->prepare($table === 'fournis' ? 'SELECT * FROM parcours_fournis WHERE id = ?' : 'SELECT * FROM projet_fichiers WHERE id = ?');
    $st->execute([$id]);
    $f = $st->fetch();
    if (!$f) {
        http_response_code(404);
        exit('Fichier introuvable.');
    }
    servir_fichier($f['chemin'], $f['nom'], $f['type']);
}
