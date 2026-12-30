<?php
/**
 * Centrale élèves — accueil de l'espace enseignant :
 * la semaine de cours de tous les établissements (une couleur par établissement), les prochains cours,
 * et le récapitulatif des connexions des élèves.
 */
declare(strict_types=1);

/**
 * Classes montrées par l'accueil : 'reelles' (vos vraies classes, par défaut) ou 'simulees' (5SIM, 4SIM, classes TEST…).
 * Choisi avec le gros interrupteur en haut à gauche (?classes=reelles|simulees), gardé par l'ordinateur (cookie).
 * Les deux ne sont jamais mélangées : cours du jour, prochains cours, horloge, « Voir une classe », à valider, calendrier.
 */
function mode_classes_accueil(): string
{
    static $mode = null;
    if ($mode !== null) {
        return $mode;
    }
    $demande = (string) ($_GET['classes'] ?? '');
    if (in_array($demande, ['reelles', 'simulees'], true)) {
        setcookie('centrale_accueil_classes', $demande, ['expires' => time() + 365 * 86400, 'path' => '/', 'samesite' => 'Lax', 'secure' => est_https(), 'httponly' => true]);
        return $mode = $demande;
    }
    return $mode = (($_COOKIE['centrale_accueil_classes'] ?? '') === 'simulees' ? 'simulees' : 'reelles');
}

/** Classe fictive : simulée (5SIM…), de test (TEST, 4TEST…) ou rangée dans le Collège SIM. */
function classe_est_fictive(string $classe, string $etablissement = ''): bool
{
    return est_classe_test($classe) || ($etablissement !== '' && est_etablissement_simule($etablissement));
}

/** Toutes les séances d'une semaine, tous établissements confondus, avec leurs heures réelles. $simulees : seulement le Collège SIM. */
function seances_semaine_tous(string $lundi, bool $simulees = false): array
{
    $res = [];
    $vacances = [];
    $samedi = false;
    foreach (db()->query('SELECT * FROM etablissements ORDER BY nom')->fetchAll() as $e) {
        if (est_etablissement_simule($e['nom']) !== $simulees) {
            continue;   // vraies classes et classes simulées ne se mélangent pas (interrupteur de l'accueil)
        }
        $samedi = $samedi || (bool) $e['samedi'];
        $creneaux = creneaux_de((int) $e['id']);
        $index = [];
        foreach ($creneaux as $i => $c) {
            $index[(int) $c['id']] = $i;
        }
        $semaine = semaine_emploi_du_temps($e, $lundi);
        foreach ($semaine['jours'] as $d => $vac) {
            if ($vac !== null) {
                $vacances[$d][(int) $e['id']] = $vac;
            }
        }
        foreach ($semaine['seances'] as $s) {
            if (!isset($index[$s['creneau_id']])) {
                continue;
            }
            $i = $index[$s['creneau_id']];
            $fin = $creneaux[min(count($creneaux) - 1, $i + max(1, $s['duree']) - 1)]['fin'];
            $res[] = $s + ['etablissement_id' => (int) $e['id'], 'etablissement' => $e['nom'], 'semaine_ab' => $semaine['semaine'],
                           'debut' => $creneaux[$i]['debut'], 'fin' => $fin, 'creneau' => $creneaux[$i]['libelle']];
        }
    }
    usort($res, fn($a, $b) => strcmp($a['date'] . $a['debut'], $b['date'] . $b['debut']));
    return ['seances' => $res, 'vacances' => $vacances, 'samedi' => $samedi];
}

/**
 * Pourquoi un établissement réel n'a aucun cours ce jour-là : vacances, cours arrêtés par leur date « Jusqu'au »,
 * pas encore commencés, ou seulement l'autre semaine (A/B). Une ligne par établissement sans cours (classes simulées à part).
 * Chaque ligne : ['etablissement', 'id', 'texte'].
 */
function pourquoi_pas_de_cours(string $date): array
{
    $res = [];
    $j = jour_semaine($date);
    foreach (db()->query('SELECT * FROM etablissements ORDER BY nom')->fetchAll() as $e) {
        if (est_etablissement_simule($e['nom'])) {
            continue;
        }
        $w = semaine_emploi_du_temps($e, lundi_de($date));
        if (array_filter($w['seances'], fn($s) => $s['date'] === $date)) {
            continue;
        }
        $ligne = fn(string $t) => ['etablissement' => $e['nom'], 'id' => (int) $e['id'], 'texte' => $t];
        if (($w['jours'][$date] ?? null) !== null) {
            $res[] = $ligne('vacances (' . $w['jours'][$date] . ').');
            continue;
        }
        $st = db()->prepare('SELECT co.semaine, co.debut, co.fin FROM cours co JOIN classes cl ON cl.id = co.classe_id WHERE cl.etablissement_id = ? AND co.jour = ?');
        $st->execute([(int) $e['id'], $j]);
        $finis = $a_venir = $autre = [];
        foreach ($st->fetchAll() as $c) {
            if ($c['semaine'] !== '' && $w['semaine'] !== '' && $c['semaine'] !== $w['semaine']) {
                $autre[] = $c;
            } elseif ($c['fin'] !== '' && $c['fin'] < $date) {
                $finis[] = $c['fin'];
            } elseif ($c['debut'] !== '' && $c['debut'] > $date) {
                $a_venir[] = $c['debut'];
            }
        }
        $jour = mb_strtolower(JOURS[$j] ?? '');
        $sem = $w['semaine'] !== '' ? ' en semaine ' . $w['semaine'] : '';
        if ($finis) {
            $t = count($finis) . ' cours du ' . $jour . $sem . ' se sont arrêtés le ' . date_lisible(max($finis), false)
                . ' (date « Jusqu’au » de l’emploi du temps).';
        } elseif ($a_venir) {
            $t = count($a_venir) . ' cours du ' . $jour . $sem . ' ne commencent que le ' . date_lisible(min($a_venir), false) . '.';
        } else {
            $t = 'aucun cours le ' . $jour . $sem . ($autre ? ' (' . count($autre) . ' en semaine ' . ($w['semaine'] === 'A' ? 'B' : 'A') . ')' : '') . '.';
        }
        $res[] = $ligne($t);
    }
    return $res;
}

function minutes(string $hhmm): int
{
    [$h, $m] = array_map('intval', explode(':', $hhmm . ':0'));
    return $h * 60 + $m;
}

/** Libellé de groupe d'une séance (« 4C-HAUTIERS · GR1 » → « GR1 »). */
function groupe_seance(array $s): string
{
    return str_contains($s['classe'], ' · ') ? explode(' · ', $s['classe'], 2)[1] : '';
}

/** Liste « élèves à valider » d'une classe (réutilisée par « En cours » réel et simulé). */
/** Trombinoscope d'une classe en cours, sur l'accueil : photo, nom, et « Mot de passe » (la fiche s'ouvre au clic). */
function trombi_accueil(int $classe_id): void
{
    $classe = classe_par_id($classe_id);
    if (!$classe) {
        return;
    }
    $st = db()->prepare("SELECT etiquette, surnom FROM eleves WHERE classe_id = ? AND actif = 1
        ORDER BY CASE WHEN etiquette GLOB '[0-9]*' THEN CAST(etiquette AS INTEGER) ELSE 9999 END, etiquette");
    $st->execute([$classe_id]);
    $eleves = array_filter($st->fetchAll(), fn($e) => est_pseudonyme($e['etiquette']));
    if (!$eleves) {
        return;
    }
    $nom = $classe['nom'];
    $prefixe = prefixe_codes($classe);
    ?>
    <div class="ec-trombi">
        <div class="ec-sous-titre">Trombinoscope · <?= h($nom) ?></div>
        <ul class="trombi trombi-accueil">
            <?php foreach ($eleves as $e): ?>
                <li data-numero="<?= h($e['etiquette']) ?>">
                    <div class="trombi-photo photo-accueil sans-photo" data-classe="<?= h($nom) ?>" data-numero="<?= h($e['etiquette']) ?>"></div>
                    <div class="trombi-nom"><span class="numero"><?= h($e['etiquette']) ?></span> <?= nom_eleve($nom, $e['etiquette']) ?></div>
                    <span class="surnom" data-classe="<?= h($nom) ?>" data-numero="<?= h($e['etiquette']) ?>" hidden><span class="discret"><?= h($prefixe) ?>-</span><?= h((string) $e['surnom']) ?></span>
                    <button type="button" class="lien-bouton voir-mdp" data-classe="<?= h($nom) ?>" data-numero="<?= h($e['etiquette']) ?>">Mot de passe</button>
                </li>
            <?php endforeach; ?>
        </ul>
    </div>
    <?php
}

function rendu_file_valider(array $items): void
{
    if (!$items) {
        echo '<p class="vide" style="margin:0">Rien à valider pour cette classe.</p>';
        return;
    }
    echo '<ol class="file-valider">';
    foreach (array_slice($items, 0, 6) as $it) {
        $l = $it['ligne'];
        $qui = ($l['titre'] ?? '') !== '' ? $l['titre'] : implode(', ', array_map(fn($m) => $m['etiquette'], $l['membres'] ?? []));
        printf('<li><a href="./?p=projets&amp;parcours=%d&amp;vue=a_valider"><span class="qui">%s</span> <span class="quoi">%s · ét. %d</span> <span class="quand discret">%s</span> <span class="tag %s">%s</span></a></li>',
            (int) $it['pid'], h($qui), h($it['pnom']), (int) $it['ordre'] + 1, h(depuis_texte((int) $it['depuis'])),
            $it['valider'] ? 't-valider' : 't-noter', $it['valider'] ? 'à valider' : 'à évaluer');
    }
    echo '</ol>';
    if (count($items) > 6) {
        printf('<p class="discret" style="margin:4px 0 0">+ %d autre(s).</p>', count($items) - 6);
    }
}

/** Pastille d'une classe pour l'étiquette 3D : nom court, fond = couleur du niveau, bord = couleur de l'établissement. */
function couleurs_pastille(array $classe, string $salle = ''): array
{
    $niv = niveau_classe($classe['nom']);
    $etab = isset($classe['etablissement_id']) ? etablissement_par_id((int) $classe['etablissement_id']) : null;
    return [
        'texte' => nom_court_classe($classe),
        'fond'  => $niv ? COULEURS_NIVEAUX[$niv] : '#dee2e6',
        'bord'  => couleur_etablissement(isset($classe['etablissement_id']) ? (int) $classe['etablissement_id'] : null) ?: null,
        'infos' => implode(' - ', array_filter([$salle, $etab['nom'] ?? ''], fn($x) => $x !== '')),
    ];
}

/** Délai sans nouvelle d'une session après lequel l'élève n'est plus montré « connecté » (les applications appellent chaque minute). */
const CONNECTE_DELAI = 180;

/**
 * Élèves d'une classe connectés en ce moment : une session ouverte qui a parlé à la Centrale depuis CONNECTE_DELAI
 * (sessions d'essai de l'enseignant exclues). Un élève peut avoir plusieurs postes ; il compte une fois.
 */
function eleves_connectes(int $classe_id): array
{
    $st = db()->prepare('SELECT DISTINCT s.eleve_id FROM sessions s JOIN eleves e ON e.id = s.eleve_id
                         WHERE e.classe_id = ? AND s.expire >= ? AND s.vu >= ? AND s.essai = 0');
    $st->execute([$classe_id, time(), time() - CONNECTE_DELAI]);
    return array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
}

/**
 * Accueil : un élève change de place (glissé sur la vue 3D, ou « ⇄ » dans la fiche d'un îlot). Si la place est prise,
 * les deux élèves échangent leurs places. Plan en cours de la classe (table placements) ; equipe > 0 : l'élève rejoint
 * cette équipe (celle de l'îlot d'arrivée), rôle à redonner ; l'élève échangé, s'il était de cette équipe, prend
 * l'ancienne équipe du premier. Réponse JSON : { ok, parcours_ilots } (équipes à jour pour la fiche de l'îlot).
 */
function deplacer_eleve_ilot(): never
{
    $pdo = db();
    $cid = (int) ($_POST['classe_id'] ?? 0);
    $gid = (int) ($_POST['groupe_id'] ?? 0);
    $sid = (int) ($_POST['salle_id'] ?? 0);
    $eid = (int) ($_POST['eleve_id'] ?? 0);
    $place = (string) ($_POST['place'] ?? '');
    $equipe = (int) ($_POST['equipe'] ?? 0);
    $repondre = function (array $r): never {
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        echo json_encode($r);
        exit;
    };
    $st = $pdo->prepare('SELECT id, equipe_id FROM eleves WHERE id = ? AND classe_id = ?');
    $st->execute([$eid, $cid]);
    $eleve = $st->fetch();
    $st = $pdo->prepare('SELECT * FROM salles WHERE id = ?');
    $st->execute([$sid]);
    $salle = $st->fetch();
    $places = $salle ? array_map('strval', array_column(array_filter(plan_de($salle)['objets'], fn($o) => in_array($o['type'], TYPES_PLACES, true)), 'id')) : [];
    if (!$eleve || !in_array($place, $places, true) || !salle_compatible($pdo, $cid, $sid)) {
        $repondre(['ok' => false, 'erreur' => 'Élève ou place inconnus.']);
    }
    if ($equipe) {
        $st = $pdo->prepare('SELECT id FROM equipes WHERE id = ? AND classe_id = ? AND archivee = 0');
        $st->execute([$equipe, $cid]);
        $equipe = (int) $st->fetchColumn();
    }
    $st = $pdo->prepare('SELECT place, eleve_id FROM placements WHERE classe_id = ? AND groupe_id = ? AND salle_id = ?');
    $st->execute([$cid, $gid, $sid]);
    $carte = [];
    foreach ($st->fetchAll() as $r) {
        $carte[(string) $r['place']] = (int) $r['eleve_id'];
    }
    $depart = array_search($eid, $carte, true);
    $autre = $carte[$place] ?? null;
    $pdo->beginTransaction();
    $suppr = $pdo->prepare('DELETE FROM placements WHERE classe_id = ? AND groupe_id = ? AND salle_id = ? AND place = ?');
    $ins = $pdo->prepare('INSERT INTO placements (classe_id, groupe_id, salle_id, place, eleve_id) VALUES (?, ?, ?, ?, ?)');
    $suppr->execute([$cid, $gid, $sid, $place]);
    if ($depart !== false) {
        $suppr->execute([$cid, $gid, $sid, (string) $depart]);
    }
    $ins->execute([$cid, $gid, $sid, $place, $eid]);
    if ($autre && $autre !== $eid && $depart !== false) {
        $ins->execute([$cid, $gid, $sid, (string) $depart, $autre]);
    }
    $ancienne = (int) ($eleve['equipe_id'] ?? 0);
    if ($equipe && $equipe !== $ancienne) {
        $pdo->prepare("UPDATE eleves SET equipe_id = ?, role_equipe = '' WHERE id = ?")->execute([$equipe, $eid]);
        if ($autre && $autre !== $eid) {   // l'élève échangé quitte l'équipe d'arrivée pour celle du premier
            $pdo->prepare("UPDATE eleves SET equipe_id = ?, role_equipe = '' WHERE id = ? AND classe_id = ? AND equipe_id = ?")
                ->execute([$ancienne ?: null, $autre, $cid, $equipe]);
        }
    }
    $pdo->commit();
    $repondre(['ok' => true, 'echange' => $autre && $autre !== $eid ? $autre : null, 'parcours_ilots' => parcours_ilots_classe($cid)]);
}

/** ?p=connectes&classes=3,8 : élèves connectés de ces classes, pour le plan de l'accueil (rafraîchi toutes les 30 s). */
function envoyer_eleves_connectes(): never
{
    $res = [];
    foreach (array_slice(array_unique(array_map('intval', explode(',', (string) ($_GET['classes'] ?? '')))), 0, 40) as $cid) {
        if ($cid > 0) {
            $res[$cid] = eleves_connectes($cid);
        }
    }
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode(['ok' => true, 'connectes' => (object) $res]);
    exit;
}

/**
 * Données d'un plan de classe (salle + élèves placés) pour une séance, ou null si pas de salle.
 * $exiger_placement = false : renvoie quand même la salle (pièce) si aucun élève n'y est placé (simulation).
 */
function donnees_plan_seance(array $s, bool $exiger_placement = true): ?array
{
    $salle_id = (int) ($s['salle_id'] ?? 0);
    if (!$salle_id) {
        return null;
    }
    $st = db()->prepare('SELECT * FROM salles WHERE id = ?');
    $st->execute([$salle_id]);
    $salle = $st->fetch();
    if (!$salle) {
        return null;
    }
    $classe_id = (int) $s['classe_id'];
    $groupe_id = (int) ($s['groupe_id'] ?? 0);
    $st = db()->prepare("SELECT id, etiquette, actif FROM eleves WHERE classe_id = ?" . ($groupe_id ? ' AND groupe_id = ?' : '') . "
        ORDER BY CASE WHEN etiquette GLOB '[0-9]*' THEN CAST(etiquette AS INTEGER) ELSE 9999 END, etiquette");
    $st->execute($groupe_id ? [$classe_id, $groupe_id] : [$classe_id]);
    $eleves = $st->fetchAll();
    $st = db()->prepare('SELECT place, eleve_id FROM placements WHERE classe_id = ? AND groupe_id = ? AND salle_id = ?');
    $st->execute([$classe_id, $groupe_id, $salle_id]);
    $placement = array_map('intval', array_column($st->fetchAll(), 'eleve_id', 'place'));
    if ($exiger_placement && !$placement) {
        return null;   // salle sans plan de classe enregistré pour cette classe : rien à montrer
    }
    $college = db()->prepare('SELECT e.nom FROM classes c JOIN etablissements e ON e.id = c.etablissement_id WHERE c.id = ?');
    $college->execute([$classe_id]);
    return [
        'plan'      => plan_de($salle),
        'etablissement' => (string) $college->fetchColumn(),
        'pastille'  => pastille_classe($classe_id),
        'etiquette' => ($c = classe_par_id($classe_id)) ? couleurs_pastille($c, (string) $salle['nom']) : null,
        'classe'    => classe_par_id($classe_id)['nom'] ?? '',
        'eleves'    => array_map(fn($e) => ['id' => (int) $e['id'], 'numero' => $e['etiquette'], 'actif' => (bool) $e['actif'],
                                        'reperes' => reperes_classe($classe_id)[(int) $e['id']] ?? [],
                                        'stats' => statistiques_classe($classe_id)[(int) $e['id']] ?? null,   // feuille de séance : colonnes de la plateforme
                                        // classe simulée : le profil tient lieu de nom (« Retardataire 1 »)
                                        'simule' => ($pr = profil_simule((string) (classe_par_id($classe_id)['nom'] ?? ''), $e['etiquette'])) !== null ? str_replace(' · simulé', '', $pr) : null], $eleves),
        'placement' => (object) $placement,
        'salle'     => $salle['nom'],
        'salle_id'  => $salle_id,
        'classe_id' => $classe_id,
        'groupe_id' => $groupe_id,
        'stats_classe' => statistiques_classe($classe_id)['classe'] ?? null,
        'fiche'     => fiche_en_cours($classe_id, $groupe_id),
        'parcours_ilots' => parcours_ilots_classe($classe_id),
        'csrf'      => $_SESSION['csrf'] ?? '',   // déplacer un élève d'un îlot à l'autre depuis l'accueil
        'connectes' => eleves_connectes($classe_id),   // élèves connectés en ce moment (rafraîchi par ?p=connectes)   // parcours en équipe, suivis par îlot sur le plan   // atelier papier (FicheStudio) : présentation et correction
        // séance de l'appel (absences, retards) : le cours, s'il est connu ; sinon la journée (choisi dans le navigateur)
        'seance'    => isset($s['date'], $s['debut']) ? ['cle' => $s['date'] . ' ' . $s['debut'],
            'libelle' => 'cours de ' . $s['debut'] . ($s['date'] !== aujourd_hui() ? ' le ' . date('d/m', (int) strtotime($s['date'])) : '')] : null,
    ];
}

/**
 * Atelier courant d'une classe : le dernier atelier (ou parcours) ouvert dans son calendrier ; sinon le parcours de la classe
 * (le plus récent) ; sinon ce sur quoi les élèves ont travaillé ces dernières semaines (atelier_en_cours, lib/reperes.php).
 * ['cle' => « app|atelier » (« *parcours|3 »), 'titre', 'source' => calendrier|parcours|plateforme] ou null.
 */
function atelier_courant_classe(int $classe_id): ?array
{
    $classe = classe_par_id_progression($classe_id);
    if (!$classe) {
        return null;
    }
    $titre_de = function (string $app, string $atelier): string {
        if ($app === APP_PARCOURS) {
            return (string) (parcours_par_id((int) $atelier)['nom'] ?? 'Parcours');
        }
        $st = db()->prepare('SELECT titre FROM catalogue_ateliers WHERE app = ? AND atelier = ?');
        $st->execute([$app, $atelier]);
        return (string) ($st->fetchColumn() ?: $atelier);
    };
    // 1. calendrier : l'atelier ouvert le plus récemment (date d'ouverture passée)
    $ouverts = array_filter(progression_classe($classe_id), fn($r) => (string) $r['ouvre_le'] !== '' && (string) $r['ouvre_le'] <= aujourd_hui());
    if ($ouverts) {
        usort($ouverts, fn($u, $v) => strcmp((string) $v['ouvre_le'], (string) $u['ouvre_le']) ?: ((int) $v['ordre'] <=> (int) $u['ordre']));
        $r = reset($ouverts);
        return ['cle' => $r['app'] . '|' . $r['atelier'], 'titre' => $titre_de((string) $r['app'], (string) $r['atelier']), 'source' => 'calendrier'];
    }
    // 2. parcours proposés à la classe : le plus récent
    $parcours = parcours_pour_classe((string) $classe['nom']);
    if ($parcours) {
        usort($parcours, fn($u, $v) => (int) $v['cree_le'] <=> (int) $u['cree_le']);
        return ['cle' => APP_PARCOURS . '|' . $parcours[0]['id'], 'titre' => (string) $parcours[0]['nom'], 'source' => 'parcours'];
    }
    // 3. sur la plateforme : l'atelier où les élèves travaillent
    $at = statistiques_classe($classe_id)['classe']['atelier'] ?? null;
    if ($at) {
        return ['cle' => $at['app'] . '|' . $at['atelier'], 'titre' => (string) ($at['titre'] ?: $at['atelier']), 'source' => 'plateforme'];
    }
    return null;
}

/** Nom d'un document FicheStudio tel qu'il est rangé sur la Centrale (même règle que FicheStudio : nomDocumentCentrale). */
function nom_document_fichestudio(string $doc): string
{
    return mb_substr(ltrim(preg_replace('/[^\p{L}\p{N} _.()\'-]+/u', '_', preg_replace('/\.fstudio$/i', '', $doc)) ?? '', ". \t"), 0, 120) ?: 'Document';
}

/** Documents FicheStudio rangés sur la Centrale (data/fichestudio/*.fstudio), par nom. */
function documents_fichestudio(): array
{
    $res = array_map(fn($f) => basename($f, '.fstudio'), glob(DOSSIER_DATA . '/fichestudio/*.fstudio') ?: []);
    natcasesort($res);
    return array_values($res);
}

/**
 * Version papier (document FicheStudio) d'un atelier : celle associée par l'enseignant (réglage « fiche_atelier:<cle> »),
 * sinon le document rangé dont le nom ressemble le plus au titre de l'atelier (au moins deux mots en commun) : 'devine' => true.
 */
function fiche_pour_atelier(string $cle, string $titre): ?array
{
    $associe = (string) reglage('fiche_atelier:' . $cle, '');
    if ($associe !== '') {
        return ['doc' => $associe, 'devine' => false];
    }
    $mots = function (string $t): array {
        $t = strtolower(sans_accents_maj($t));
        $t = preg_replace('/([a-z])([A-Z])/', '$1 $2', $t) ?? $t;
        return array_values(array_unique(array_filter(preg_split('/[^a-z0-9]+/', $t) ?: [], fn($m) => strlen($m) >= 3 && !in_array($m, ['les', 'des', 'une', 'pour', 'avec', 'dans', 'atelier'], true))));
    };
    $cherches = $mots($titre . ' ' . explode('|', $cle, 2)[1]);
    $meilleur = null;
    foreach (documents_fichestudio() as $doc) {
        $d = $mots(preg_replace('/([a-z])([A-Z])/', '$1 $2', $doc) ?? $doc);
        $communs = count(array_intersect($cherches, $d));
        if ($communs >= 2 && (!$meilleur || $communs > $meilleur[1])) {
            $meilleur = [$doc, $communs];
        }
    }
    return $meilleur ? ['doc' => $meilleur[0], 'devine' => true] : null;
}

/**
 * Atelier papier à présenter à une classe (présentation et correction dans FicheStudio) : la version papier de son atelier
 * courant (atelier_courant_classe, fiche_pour_atelier) ; à défaut, le document présenté le plus récemment à cette classe.
 * La position (où la classe s'est arrêtée) vient de l'avancement enregistré par FicheStudio (table fichestudio_avancement),
 * pour ce document et cette cible (« c5 », « c5g2 ») ; d'un autre groupe, elle n'est pas reprise (la présentation part du début).
 */
function fiche_en_cours(int $classe_id, int $groupe_id): array
{
    $cible = 'c' . $classe_id . ($groupe_id ? 'g' . $groupe_id : '');
    $atelier = atelier_courant_classe($classe_id);
    $fiche = $atelier ? fiche_pour_atelier($atelier['cle'], $atelier['titre']) : null;
    $res = ['cible' => $cible, 'doc' => null, 'atelier' => $atelier, 'devine' => (bool) ($fiche['devine'] ?? false), 'documents' => documents_fichestudio()];
    try {
        // avancements de la classe : le demi-groupe d'abord, puis la classe entière, puis n'importe quel groupe ; le plus récent
        $st = db()->prepare("SELECT cible, doc, valeur, maj FROM fichestudio_avancement WHERE cible = ? OR cible = ? OR cible LIKE ?
            ORDER BY CASE WHEN cible = ? THEN 0 WHEN cible = ? THEN 1 ELSE 2 END, maj DESC");
        $st->execute([$cible, 'c' . $classe_id, 'c' . $classe_id . 'g%', $cible, 'c' . $classe_id]);
        $lignes = $st->fetchAll();
    } catch (Throwable $e) {
        $lignes = [];
    }
    if ($fiche) {   // la version papier de l'atelier courant : son avancement s'il y en a un
        $fichier = nom_document_fichestudio($fiche['doc']);
        $r = null;
        foreach ($lignes as $l) {
            if (nom_document_fichestudio((string) $l['doc']) === $fichier) {
                $r = $l;
                break;
            }
        }
        $doc = $r ? (string) $r['doc'] : $fiche['doc'];
    } else {          // pas d'atelier papier connu : le dernier présenté à la classe
        $r = $lignes[0] ?? null;
        if (!$r) {
            return $res;
        }
        $doc = (string) $r['doc'];
        $fichier = nom_document_fichestudio($doc);
    }
    $pos = null;
    $autre = $r && (string) $r['cible'] !== $cible;
    if ($r && !$autre) {
        $v = json_decode((string) $r['valeur'], true) ?: [];
        // dernier repère de fin de cours (📍) s'il est du dernier cours, sinon dernière position vue (même règle que FicheStudio)
        $mk = $v['mark'] ?? null;
        $ls = $v['last'] ?? null;
        $p = $mk && (!$ls || empty($ls['session']) || ($mk['session'] ?? null) === $ls['session']) ? $mk : ($ls ?? $mk);
        $pos = is_array($p) ? ['feuille' => (string) ($p['page'] ?? ''), 'etape' => (int) ($p['shown'] ?? 0), 'total' => (int) ($p['total'] ?? 0),
            'fin_cours' => $p === $mk, 'quand' => isset($p['at']) ? (int) round($p['at'] / 1000) : null] : null;
    }
    return ['doc' => $doc, 'fichier' => $fichier, 'present' => is_file(DOSSIER_DATA . '/fichestudio/' . $fichier . '.fstudio'),
            'autre' => $autre ? (string) $r['cible'] : null, 'maj' => $r ? (int) $r['maj'] : 0, 'position' => $pos] + $res;
}

/** Actions de l'accueil : associer une version papier (document FicheStudio) à un atelier. */
function action_accueil(string $action): void
{
    if ($action === 'deplacer_eleve_ilot') {
        deplacer_eleve_ilot();
    }
    if ($action !== 'associer_fiche_atelier') {
        return;
    }
    $cle = (string) ($_POST['cle'] ?? '');
    $doc = (string) ($_POST['doc'] ?? '');
    if (!preg_match('/^[*A-Za-z0-9_-]+\|[A-Za-z0-9_.\/-]+$/', $cle)) {
        flash('Atelier inconnu.', 'err');
        rediriger('./');
    }
    if ($doc !== '' && !in_array($doc, documents_fichestudio(), true)) {
        flash('Document FicheStudio introuvable sur la Centrale.', 'err');
        rediriger('./');
    }
    definir_reglage('fiche_atelier:' . $cle, $doc);
    flash($doc !== '' ? 'Version papier associée : « ' . $doc . ' ».' : 'Association retirée.');
    // depuis la page Ateliers (panneau Détail) : on y revient
    $retour = (string) ($_POST['retour'] ?? '');
    rediriger(preg_match('#^\./\?p=[a-z_]+[A-Za-z0-9_=&%.-]*$#', $retour) ? $retour : './');
}

/** Icône de trait pour les widgets du tableau de bord (couleur héritée du bouton). */
function dash_icone(string $nom): string
{
    $formes = [
        'alerte'   => '<path d="M12 3 2 20.5h20L12 3z"/><path d="M12 10v4.5M12 17.5v.01"/>',
        'valider'  => '<circle cx="12" cy="12" r="9"/><path d="m8 12.2 2.8 2.8L16 9.5"/>',
        'simuler'  => '<path d="M7.3 4.5v15l9.4-7.5z"/>',
        'calendrier' => '<rect x="3.5" y="5" width="17" height="15.5" rx="2"/><path d="M3.5 10h17M8 3v4M16 3v4"/>',
        'cours'    => '<path d="M3 20.5V9l9-5.5 9 5.5v11.5"/><path d="M9 20.5v-6h6v6"/>',
        'connexions' => '<circle cx="9" cy="8" r="3.6"/><path d="M2.5 20c.8-3.6 3.4-5.6 6.5-5.6s5.7 2 6.5 5.6"/><path d="M16 4.6a3.6 3.6 0 0 1 0 6.8"/>',
        'prochain' => '<path d="M4 12h14M13 6l6 6-6 6"/>',
        'presentation' => '<rect x="3" y="4" width="18" height="12" rx="1.5"/><path d="M12 16v4M8.5 20h7M7.5 12.5l3-3 2.5 2 3.5-4"/>',
        'ts_prof'  => '<rect x="3" y="4" width="18" height="12" rx="2"/><path d="M8 20h8M12 16v4"/><path d="M9 10l2 2 4-4"/>',
        'ts_eleve' => '<rect x="3" y="4" width="18" height="12" rx="2"/><path d="M8 20h8M12 16v4"/><circle cx="12" cy="9" r="2"/><path d="M8.5 14c.6-1.6 2-2.4 3.5-2.4s2.9.8 3.5 2.4"/>',
        'fiche'    => '<path d="M6 2.5h8.5L19 7v14.5H6z"/><path d="M14.5 2.5V7H19"/><path d="M9 11h7M9 14.5h7M9 18h4"/>',
        'oeil'     => '<path d="M2 12s3.6-6.5 10-6.5S22 12 22 12s-3.6 6.5-10 6.5S2 12 2 12z"/><circle cx="12" cy="12" r="3"/>',
        'theme'    => '<circle cx="8.5" cy="8.5" r="3.2"/><path d="M8.5 2v1.6M2 8.5h1.6M3.7 3.7l1.1 1.1M13.3 3.7l-1.1 1.1"/><path d="M8 19.5h9.5a3.2 3.2 0 0 0 0-6.4 4.6 4.6 0 0 0-8.7 1.4A2.7 2.7 0 0 0 8 19.5z"/>',
        'soleil'   => '<circle cx="12" cy="12" r="4"/><path d="M12 2.5v2.2M12 19.3v2.2M2.5 12h2.2M19.3 12h2.2M5.3 5.3l1.6 1.6M17.1 17.1l1.6 1.6M5.3 18.7l1.6-1.6M17.1 6.9l1.6-1.6"/>',
        'nuage'    => '<path d="M7 18.5h10a4 4 0 0 0 0-8 5.5 5.5 0 0 0-10.4 1.6A3.2 3.2 0 0 0 7 18.5z"/>',
        'pluie'    => '<path d="M7 15.5h10a4 4 0 0 0 0-8 5.5 5.5 0 0 0-10.4 1.6A3.2 3.2 0 0 0 7 15.5z"/><path d="M8 18.5l-1 2.5M12 18.5l-1 2.5M16 18.5l-1 2.5"/>',
        'neige'    => '<path d="M12 3v18M4.2 7.5l15.6 9M4.2 16.5l15.6-9"/>',
        'orage'    => '<path d="M7 15.5h10a4 4 0 0 0 0-8 5.5 5.5 0 0 0-10.4 1.6A3.2 3.2 0 0 0 7 15.5z"/><path d="M12.5 15l-2 4.5h3l-1.5 3"/>',
        'lune'     => '<path d="M20 14.5A8 8 0 1 1 9.5 4a6.5 6.5 0 0 0 10.5 10.5z"/>',
        'pause'    => '<rect x="6" y="5" width="4" height="14" rx="1"/><rect x="14" y="5" width="4" height="14" rx="1"/>',
    ];
    return '<svg class="ico" viewBox="0 0 24 24" aria-hidden="true">' . ($formes[$nom] ?? '') . '</svg>';
}

/** Pastille du menu « Voir une classe » : seulement le nom de la classe (4B), le groupe en petit. */
function pastille_menu(array $classe, string $groupe = ''): string
{
    $html = pastille_classe($classe, $groupe, $groupe !== '' ? 'petite' : '');   // les groupes ont une pastille plus petite
    $court = preg_replace('/-[A-Z]{3}$/', '', nom_court_classe($classe)) ?? '';
    return str_replace('>' . h(nom_court_classe($classe)) . '<', '>' . h($court) . '<', $html);
}

/** Ambiances de l'accueil : « auto » suit le moment ; les autres sont choisies dans le menu Thème. */
function themes_apercu(): array
{
    return [
        'auto'      => ['nom' => 'Automatique', 'groupe' => 'Réglages'],
        'neutre'    => ['nom' => 'Neutre', 'groupe' => 'Réglages'],
        'classique' => ['nom' => 'Classique', 'groupe' => 'Réglages'],
        'printemps' => ['nom' => 'Printemps', 'groupe' => 'Saisons', 'meteo' => ['t' => 14, 'ciel' => 'Doux', 'icone' => 'soleil']],
        'ete'       => ['nom' => 'Été', 'groupe' => 'Saisons', 'meteo' => ['t' => 27, 'ciel' => 'Ensoleillé', 'icone' => 'soleil']],
        'automne'   => ['nom' => 'Automne', 'groupe' => 'Saisons', 'meteo' => ['t' => 11, 'ciel' => 'Couvert', 'icone' => 'nuage']],
        'hiver'     => ['nom' => 'Hiver', 'groupe' => 'Saisons', 'meteo' => ['t' => -1, 'ciel' => 'Neige', 'icone' => 'neige']],
        'pluie'     => ['nom' => 'Pluie', 'groupe' => 'Météo', 'meteo' => ['t' => 9, 'ciel' => 'Pluie', 'icone' => 'pluie']],
        'orage'     => ['nom' => 'Orage', 'groupe' => 'Météo', 'meteo' => ['t' => 19, 'ciel' => 'Orage', 'icone' => 'orage']],
        'nuit'      => ['nom' => 'Nuit étoilée', 'groupe' => 'Météo', 'meteo' => ['t' => 8, 'ciel' => 'Nuit claire', 'icone' => 'lune']],
    ];
}

function page_tableau_de_bord(): void
{
    completer_classes_simulees();   // classes simulées sans Collège SIM ni plan : on les y range
    $simu = mode_classes_accueil() === 'simulees';
    $garder = fn(string $classe, string $etab = '') => classe_est_fictive(explode(' · ', $classe)[0], $etab) === $simu;   // l'accueil ne montre qu'un des deux mondes
    $pdo = db();
    $aujourdhui = aujourd_hui();
    $lundi = lundi_de(date_valide((string) ($_GET['semaine'] ?? '')) ? (string) $_GET['semaine'] : $aujourdhui);
    $etabs = $pdo->query('SELECT * FROM etablissements ORDER BY nom')->fetchAll();
    $sem = seances_semaine_tous($lundi, $simu);
    $maintenant = new DateTimeImmutable('now', fuseau());
    $heure = $maintenant->format('H:i');

    // Prochains cours : à partir de maintenant, sur trois semaines
    $prochains = [];
    foreach ([$lundi === lundi_de($aujourdhui) ? $sem : seances_semaine_tous(lundi_de($aujourdhui), $simu),
              seances_semaine_tous(ajouter_jours(lundi_de($aujourdhui), 7), $simu),
              seances_semaine_tous(ajouter_jours(lundi_de($aujourdhui), 14), $simu)] as $bloc) {
        foreach ($bloc['seances'] as $s) {
            if ($s['date'] > $aujourdhui || ($s['date'] === $aujourdhui && $s['fin'] > $heure)) {
                $prochains[$s['cle'] . $s['etablissement_id']] = $s;
            }
        }
    }
    $prochains_tous = array_values($prochains);   // widget « Correction » : le prochain cours de la classe choisie
    $prochains = array_slice($prochains_tous, 0, 8);

    // En cours maintenant : séance d'aujourd'hui dont l'heure courante est dans [début, fin[ (la plus proche de la fin d'abord)
    $en_cours_maintenant = array_values(array_filter($sem['seances'],
        fn($s) => $s['date'] === $aujourdhui && $s['statut'] !== 'annule' && $s['debut'] <= $heure && $s['fin'] > $heure));
    usort($en_cours_maintenant, fn($a, $b) => strcmp($a['fin'], $b['fin']));

    // File des élèves à valider / à évaluer, tous parcours confondus, le plus ancien d'abord
    $a_valider = [];
    foreach ($pdo->query('SELECT id FROM parcours')->fetchAll(PDO::FETCH_COLUMN) as $pid) {
        $parc = parcours_par_id((int) $pid);
        if (!$parc) {
            continue;
        }
        foreach (a_valider_parcours($parc) as $it) {
            if (!$garder((string) ($it['classe']['nom'] ?? ''))) {
                continue;
            }
            $a_valider[] = $it + ['pid' => (int) $pid, 'pnom' => $parc['nom'],
                                  'etape_titre' => $parc['etapes'][$it['ordre']]['titre'] ?? ('Étape ' . ($it['ordre'] + 1))];
        }
    }
    usort($a_valider, fn($a, $b) => ($a['depuis'] ?: PHP_INT_MAX) <=> ($b['depuis'] ?: PHP_INT_MAX));
    $a_valider_tous = $a_valider;                 // liste complète, pour filtrer par classe dans « En cours »
    $total_av = count($a_valider);
    $a_valider = array_slice($a_valider, 0, 8);

    // Prochain cours (le premier à venir qui n'a pas encore commencé), pour le message d'info de « En cours »
    $suivant = null;
    foreach ($prochains as $p) {
        if ($p['date'] > $aujourdhui || $p['debut'] > $heure) {
            $suivant = $p;
            break;
        }
    }

    // « Simuler un cours » : une vraie classe au hasard, de préférence avec un plan de classe (élèves placés),
    // sinon une classe qui a un cours dans une salle dessinée (on montre la pièce), sinon n'importe quelle classe.
    $simulation = null;
    $exige_plac = true;
    // (seulement parmi les classes de l'interrupteur : vraies ou simulées)
    $du_mode = fn(array $lignes) => array_values(array_filter($lignes, fn($l) => $garder((string) $l['nom'], (string) $l['etab'])))[0] ?? null;
    $cand = $du_mode($pdo->query("SELECT p.classe_id, p.salle_id, p.groupe_id, cl.nom, COALESCE(e.nom, '') AS etab FROM placements p
                                  JOIN classes cl ON cl.id = p.classe_id LEFT JOIN etablissements e ON e.id = cl.etablissement_id
                                  GROUP BY p.classe_id, p.salle_id, p.groupe_id ORDER BY RANDOM()")->fetchAll());
    if (!$cand) {
        $exige_plac = false;
        $cand = $du_mode($pdo->query("SELECT DISTINCT c.classe_id, c.salle_id, COALESCE(c.groupe_id, 0) AS groupe_id, cl.nom, COALESCE(e.nom, '') AS etab
                             FROM cours c JOIN salles s ON s.id = c.salle_id JOIN classes cl ON cl.id = c.classe_id LEFT JOIN etablissements e ON e.id = cl.etablissement_id
                             WHERE COALESCE(s.plan, '') <> '' ORDER BY RANDOM()")->fetchAll());
    }
    if (!$cand) {
        $c = $du_mode($pdo->query("SELECT cl.id, cl.nom, COALESCE(e.nom, '') AS etab FROM classes cl LEFT JOIN etablissements e ON e.id = cl.etablissement_id
                                   WHERE cl.nom <> 'TEST' ORDER BY RANDOM()")->fetchAll());
        if ($c) {
            $cand = ['classe_id' => (int) $c['id'], 'salle_id' => 0, 'groupe_id' => 0];
        }
    }
    if ($cand) {
        $simulation = [
            'classe_id' => (int) $cand['classe_id'],
            'groupe_id' => (int) $cand['groupe_id'],
            'plan'      => donnees_plan_seance(['classe_id' => (int) $cand['classe_id'], 'salle_id' => (int) $cand['salle_id'], 'groupe_id' => (int) $cand['groupe_id']], $exige_plac),
            'a_valider' => array_values(array_filter($a_valider_tous, fn($it) => (int) $it['classe']['id'] === (int) $cand['classe_id'])),
        ];
    }

    entete('Accueil');
    // Thème de l'accueil : une icône dans la barre du haut (le menu se déplie dessous)
    ob_start(); ?>
    <div class="theme-menu" id="theme-menu">
        <button type="button" class="barre-icone" id="theme-apercu" aria-haspopup="menu" aria-expanded="false" aria-controls="theme-liste" title="Thème de l’accueil (ambiance du plan)"><?= dash_icone('theme') ?><span class="visuellement-cache">Thème : <span id="theme-apercu-nom">Automatique</span></span></button>
        <ul class="theme-liste" id="theme-liste" role="menu" hidden>
            <?php $groupe_precedent = null; ?>
            <?php foreach (themes_apercu() as $cle => $theme): ?>
                <?php if ($theme['groupe'] !== $groupe_precedent): ?>
                    <li role="presentation" class="theme-groupe"><?= h($theme['groupe']) ?></li>
                    <?php $groupe_precedent = $theme['groupe']; ?>
                <?php endif; ?>
                <li role="none"><button type="button" role="menuitemradio" aria-checked="<?= $cle === 'auto' ? 'true' : 'false' ?>" class="theme-option" data-theme="<?= h($cle) ?>"><?= h($theme['nom']) ?></button></li>
            <?php endforeach; ?>
        </ul>
    </div>
    <?php
    barre('accueil', ob_get_clean());
    ?>
    <main class="large accueil-dash">
        <?php messages(); ?>

        <?php
        $plan_suivant = !$en_cours_maintenant && $suivant ? donnees_plan_seance($suivant, false) : null;
        // toutes les classes : chaque plan de classe posé (classe, salle, groupe) est une entrée ; ses versions enregistrées
        // en sont les dérivés (sous-menu) ; les classes sans plan ont une entrée à part
        $contextes = [];
        $avec_plan = [];
        $nouveau_contexte = fn(array $l) => ['classe_id' => (int) $l['classe_id'], 'groupe_id' => (int) ($l['groupe_id'] ?? 0), 'classe' => $l['classe'], 'college' => (string) ($l['college'] ?? ''), 'libelle' => $l['salle'],
            'pastille' => pastille_menu(['nom' => $l['classe'], 'etablissement_id' => $l['etablissement_id']], (string) ($l['groupe'] ?? '')),
            'donnees' => null, 'versions' => []];
        foreach (db()->query('SELECT DISTINCT p.classe_id, p.groupe_id, p.salle_id, c.nom AS classe, c.etablissement_id, s.nom AS salle, g.nom AS groupe, e.nom AS college
                              FROM placements p JOIN classes c ON c.id = p.classe_id JOIN salles s ON s.id = p.salle_id
                              LEFT JOIN groupes g ON g.id = p.groupe_id LEFT JOIN etablissements e ON e.id = c.etablissement_id
                              ORDER BY c.nom, g.nom, s.nom')->fetchAll() as $ligne) {
            $donnees = donnees_plan_seance(['classe_id' => $ligne['classe_id'], 'groupe_id' => $ligne['groupe_id'], 'salle_id' => $ligne['salle_id']]);
            if ($donnees) {
                $cle = $ligne['classe_id'] . '-' . $ligne['groupe_id'] . '-' . $ligne['salle_id'];
                $contextes[$cle] ??= $nouveau_contexte($ligne);
                $contextes[$cle]['donnees'] = $donnees;
                $avec_plan[(int) $ligne['classe_id']] = true;
            }
        }
        foreach (db()->query('SELECT v.classe_id, v.groupe_id, v.salle_id, v.nom AS version, v.carte, v.cree_le, c.nom AS classe, c.etablissement_id,
                              s.nom AS salle, g.nom AS groupe, e.nom AS college
                              FROM plans_versions v JOIN classes c ON c.id = v.classe_id JOIN salles s ON s.id = v.salle_id
                              LEFT JOIN groupes g ON g.id = v.groupe_id LEFT JOIN etablissements e ON e.id = c.etablissement_id
                              ORDER BY c.nom, g.nom, s.nom, v.id')->fetchAll() as $v) {
            $donnees = donnees_plan_seance(['classe_id' => $v['classe_id'], 'groupe_id' => $v['groupe_id'], 'salle_id' => $v['salle_id']], false);
            if ($donnees) {
                $donnees['placement'] = (object) (json_decode((string) $v['carte'], true) ?: []);
                $cle = $v['classe_id'] . '-' . $v['groupe_id'] . '-' . $v['salle_id'];
                $contextes[$cle] ??= $nouveau_contexte($v);
                $contextes[$cle]['versions'][] = ['nom' => $v['version'], 'cree_le' => date('d/m/Y', strtotime($v['cree_le'])), 'donnees' => $donnees];
                $avec_plan[(int) $v['classe_id']] = true;
            }
        }
        foreach (db()->query('SELECT c.id, c.nom, c.etablissement_id, e.nom AS college FROM classes c LEFT JOIN etablissements e ON e.id = c.etablissement_id')->fetchAll() as $classe) {
            if (empty($avec_plan[(int) $classe['id']])) {
                $contextes['sans-' . $classe['id']] = ['classe_id' => (int) $classe['id'], 'groupe_id' => 0, 'classe' => $classe['nom'], 'college' => (string) ($classe['college'] ?? ''), 'libelle' => 'sans plan de classe',
                    'pastille' => pastille_menu($classe), 'donnees' => null, 'versions' => []];
            }
        }
        // plan appliqué = celui dont le placement est identique au plan en cours ; sinon le plan en cours lui-même
        $norme = function ($placement) { $c = array_map('intval', (array) $placement); ksort($c); return $c; };
        foreach ($contextes as $k => $ctx) {
            $contextes[$k]['applique'] = null;
            if ($ctx['donnees'] !== null) {
                $actuel = $norme($ctx['donnees']['placement']);
                $contextes[$k]['applique'] = 'live';
                for ($j = count($ctx['versions']) - 1; $j >= 0; $j--) {
                    if ($norme($ctx['versions'][$j]['donnees']['placement']) === $actuel) {
                        $contextes[$k]['applique'] = (string) $j;
                        break;
                    }
                }
            }
        }
        // widget « Correction » : atelier papier de chaque classe et son cours (en cours, sinon le prochain), pour suivre la classe choisie
        foreach ($contextes as $k => $ctx) {
            $cid = $ctx['classe_id'];
            $gid = $ctx['groupe_id'];
            $cours_ctx = null;
            foreach (array_merge($en_cours_maintenant, $prochains_tous) as $sc) {
                if ((int) $sc['classe_id'] === $cid && (!$gid || !(int) ($sc['groupe_id'] ?? 0) || (int) $sc['groupe_id'] === $gid) && $sc['statut'] !== 'annule') {
                    $cours_ctx = $sc;
                    break;
                }
            }
            $fi_ctx = $ctx['donnees']['fiche'] ?? ($ctx['versions'][0]['donnees']['fiche'] ?? fiche_en_cours($cid, $gid));
            unset($fi_ctx['documents']);
            $contextes[$k]['correction'] = ['fiche' => $fi_ctx,
                'seance' => $cours_ctx ? $cours_ctx['date'] . ' ' . $cours_ctx['debut'] : '',
                'moment' => !$cours_ctx ? 'aucun cours prévu'
                    : (in_array($cours_ctx, $en_cours_maintenant, true) ? 'cours en cours'
                    : 'prochain cours, ' . mb_strtolower(quand_seance($cours_ctx['date'], $aujourdhui)) . ' à ' . $cours_ctx['debut'])];
        }
        $contextes = array_values(array_filter($contextes, fn($ctx) => $garder($ctx['classe'], $ctx['college'])));
        usort($contextes, fn($a, $b) => strcasecmp($a['college'], $b['college']) ?: strcasecmp($a['classe'], $b['classe']) ?: strcasecmp($a['pastille'], $b['pastille']));
        $plans_classes = $contextes;
        $suivant_jours = $suivant ? (int) round((strtotime($suivant['date']) - strtotime($aujourdhui)) / 86400) : 0;
        $suivant_debut = $suivant ? minutes($suivant['debut']) * 60 : 0;
        $sec_maintenant = (int) $maintenant->format('H') * 3600 + (int) $maintenant->format('i') * 60 + (int) $maintenant->format('s');
        $cours_classes = [];
        foreach (array_merge($en_cours_maintenant, $suivant ? [$suivant] : []) as $c) {
            $classe = classe_par_id((int) $c['classe_id']);
            if ($classe) {
                $cours_classes[(int) $classe['id']] = ['nom' => $classe['nom'], 'id' => (int) $classe['id'], 'html' => pastille_classe($classe)];
            }
        }
        // Les cours aujourd'hui : grille horaire de chaque établissement qui a cours, et plan de classe de chaque séance.
        // Chaque jour de la semaine en cours a sa grille (lundi → vendredi, samedi s'il y a cours, et aujourd'hui s'il tombe
        // un week-end) ; seule celle d'aujourd'hui est montrée, les autres s'affichent avec ‹ › ou les jours (JS plus bas).
        $cours_jour = [];
        $jours_cj = [];
        $lundi_cj = lundi_de($aujourdhui);
        $dates_cj = array_map(fn($i) => ajouter_jours($lundi_cj, $i), range(0, 4));
        if (array_filter(seances_du_jour(ajouter_jours($lundi_cj, 5)), fn($s) => $garder((string) $s['classe'], (string) $s['etablissement']))) {
            $dates_cj[] = ajouter_jours($lundi_cj, 5);
        }
        if (!in_array($aujourdhui, $dates_cj, true)) {
            $dates_cj[] = $aujourdhui;
        }
        foreach ($dates_cj as $date_cj) {
            $grilles_jour = [];
            foreach (seances_du_jour($date_cj) as $s) {
                if (!$garder((string) $s['classe'], (string) $s['etablissement'])) {
                    continue;   // l'autre monde (vraies classes / classes simulées) : interrupteur de l'accueil
                }
                $k = count($cours_jour);
                $plan = donnees_plan_seance($s) ?? donnees_plan_seance($s, false);   // sans élèves placés : la salle vide
                if ($plan) {
                    $plan['atelier'] = $s['intitule'] ?: 'Cours';
                }
                $classe = classe_par_id((int) $s['classe_id']);
                $cours_jour[$k] = ['classe' => $s['classe'], 'debut' => $s['debut'], 'fin' => $s['fin'], 'salle' => $s['salle'], 'cle' => $s['date'] . ' ' . $s['debut'],
                    'date' => $date_cj, 'jour' => date_lisible($date_cj),
                    'classe_id' => (int) $s['classe_id'], 'groupe_id' => (int) ($s['groupe_id'] ?? 0),   // retour de FicheStudio (#feuille=c<classe>g<groupe>)
                    'intitule' => $s['intitule'], 'annule' => $s['statut'] === 'annule', 'plan' => $plan,
                    'places' => $plan ? count((array) $plan['placement']) : 0,
                    'ouvrir' => $s['salle_id'] ? './?p=placement&classe=' . (int) $s['classe_id'] . '&salle=' . (int) $s['salle_id']
                        . ($s['groupe_id'] ? '&groupe=' . (int) $s['groupe_id'] : '') : './?p=classe&id=' . (int) $s['classe_id'],
                    'pastille' => $classe ? pastille_classe($classe, groupe_seance($s)) : h($s['classe']),
                    'classe_nom' => $classe ? (string) $classe['nom'] : (string) $s['classe']];   // les notes de la feuille sont rangées sous le nom de la classe
                $eid = (int) $s['etablissement_id'];
                $grilles_jour[$eid] ??= ['nom' => $s['etablissement'], 'simule' => est_etablissement_simule((string) $s['etablissement']),
                                         'creneaux' => creneaux_de($eid), 'seances' => []];
                $grilles_jour[$eid]['seances'][] = ['k' => $k, 'creneau_id' => (int) $s['creneau_id'], 'duree' => (int) $s['duree']];
            }
            // grille resserrée : du premier au dernier créneau occupé (les créneaux libres entre deux cours restent visibles)
            foreach ($grilles_jour as $eid => $g) {
                $rangs = [];
                foreach ($g['creneaux'] as $i => $c) {
                    foreach ($g['seances'] as $x) {
                        if ($x['creneau_id'] === (int) $c['id']) {
                            $rangs[] = $i;
                            $rangs[] = $i + max(1, $x['duree']) - 1;
                        }
                    }
                }
                $grilles_jour[$eid]['creneaux'] = $rangs ? array_slice($g['creneaux'], min($rangs), max($rangs) - min($rangs) + 1) : [];
            }
            // les vraies classes d'abord ; les classes simulées (cours tous les jours) à la fin, sous leur propre titre
            uasort($grilles_jour, fn($a, $b) => $a['simule'] <=> $b['simule']);
            $jour_reel = (bool) $grilles_jour;   // un seul monde à la fois : il y a cours, ou pas
            $ks = array_merge(...array_values(array_map(fn($g) => array_column($g['seances'], 'k'), $grilles_jour)) ?: [[]]);
            $jours_cj[$date_cj] = ['grilles' => $grilles_jour, 'jour_reel' => $jour_reel,
                'sans_cours' => $jour_reel || $simu ? [] : pourquoi_pas_de_cours($date_cj),
                'n' => count(array_filter($ks, fn($k) => !$cours_jour[$k]['annule'])),
                'court' => JOURS_COURTS[jour_semaine($date_cj)] ?? 'Dim',
                'titre' => $date_cj === $aujourdhui ? 'Les cours aujourd’hui'
                    : ($date_cj === ajouter_jours($aujourdhui, 1) ? 'Les cours de demain'
                    : ($date_cj === ajouter_jours($aujourdhui, -1) ? 'Les cours d’hier' : 'Les cours du ' . date_lisible($date_cj)))];
        }
        ?>
        <div class="dashboard" id="dashboard">
            <div class="dash-vue<?= $simu ? ' mode-simule' : '' ?>" id="dash-vue">
                <div class="dash-plan" id="dash-plan"></div>
                <?php if ($simu): ?><p class="bandeau-simule" role="status">Classes simulées — élèves fictifs, rien de réel ici</p><?php endif; ?>
                <div class="dash-vide" id="dash-vide">
                    <div>
                        <p class="dash-vide-titre">Pas de cours en ce moment</p>
                        <?php if ($suivant): ?>
                            <p class="discret">Prochain : <strong><?= h(quand_seance($suivant['date'], $aujourdhui)) ?></strong> à <?= h($suivant['debut']) ?> — <?= h($suivant['intitule'] ?: 'Cours') ?></p>
                        <?php endif; ?>
                    </div>
                </div>
                <nav class="dash-widgets" aria-label="Accès rapide">
                    <?php /* Deux colonnes de même largeur, qui défilent : à gauche les cours et le suivi, à droite l'heure, le
                             prochain cours, à valider, la correction puis les outils. Les anciennes zones (dz-…) y sont rangées telles quelles (display: contents). */ ?>
                    <?php /* En haut au centre : quelles classes (vraies / simulées), quelle classe et quelle version de son plan */ ?>
                    <div class="dz dz-haut-milieu">
                        <?php /* Gros interrupteur : l'accueil montre soit les vraies classes, soit les classes simulées (jamais les deux) */ ?>
                        <div class="interrupteur-classes" role="radiogroup" aria-label="Classes affichées sur l'accueil">
                            <a href="./?classes=reelles" role="radio" aria-checked="<?= $simu ? 'false' : 'true' ?>" class="ic-choix ic-reelles<?= $simu ? '' : ' actif' ?>"
                               title="Vos classes : cours, plans, élèves à valider">
                                <span class="ic-icone" aria-hidden="true">🏫</span><span><strong>Mes classes</strong><small>vrais élèves</small></span></a>
                            <a href="./?classes=simulees" role="radio" aria-checked="<?= $simu ? 'true' : 'false' ?>" class="ic-choix ic-simulees<?= $simu ? ' actif' : '' ?>"
                               title="Classes simulées et de test (5SIM, 4SIM, TEST…) : pour essayer sans toucher aux vraies">
                                <span class="ic-icone" aria-hidden="true">🧪</span><span><strong>Simulées</strong><small>élèves fictifs</small></span></a>
                        </div>
                        <?php if ($plans_classes): ?>
                            <div class="dash-choix-classe" id="choix-classe">
                                <button type="button" class="dash-widget choix-bouton" id="choix-bouton" aria-haspopup="listbox" aria-expanded="false">
                                    <?= dash_icone('cours') ?><span class="choix-courant" id="choix-courant">Voir une classe…</span>
                                </button>
                                <ul class="choix-liste" id="choix-liste" role="listbox" hidden>
                                    <li role="option" data-valeur="">Voir une classe…</li>
                                    <?php $etablissement_precedent = null; ?>
                                    <?php foreach ($plans_classes as $i => $p): ?>
                                        <?php $etablissement = $p['college'] !== '' ? $p['college'] : 'Sans établissement'; ?>
                                        <?php if ($etablissement !== $etablissement_precedent): ?>
                                            <li role="presentation" class="choix-etablissement"><?= h($etablissement) ?></li>
                                            <?php $etablissement_precedent = $etablissement; ?>
                                        <?php endif; ?>
                                        <li role="option" data-valeur="<?= $i ?>"><?= $p['pastille'] ?> <span><?= h($p['libelle']) ?></span></li>
                                    <?php endforeach; ?>
                                </ul>
                                <div class="choix-versions" id="choix-versions" hidden>
                                    <p class="choix-versions-titre">Versions</p>
                                    <ul class="choix-versions-liste" id="choix-versions-liste" role="listbox"></ul>
                                </div>
                            </div>
                        <?php endif; ?>
                    </div>
                    <div class="dz-colonne dz-colonne-gauche">
                        <div class="dz dz-haut-centre">
                            <button type="button" class="dash-widget dash-alerte" id="dash-alerte" data-panneau="alerte-detail" data-titre="Session non désanonymisée" hidden>
                                <?= dash_icone('alerte') ?>
                                <span><strong>Session non désanonymisée</strong><small>Charger les noms des classes</small></span>
                            </button>
                            <?php /* Classe en cours : qui est connecté, qui avance, qui attend (lib/suivi_direct.php, dessiné par direct.js) */
                            $cours_dir = cours_direct(); ?>
                            <section class="direct-carte" id="direct" aria-label="Suivi en direct de la classe" data-accueil="1" hidden></section>
                            <script type="application/json" id="json-direct"><?= json_encode(['cours' => $cours_dir,
                                'direct' => $cours_dir ? direct_classe($cours_dir['classe_id'], $cours_dir['groupe_id']) : null], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?></script>
                            <?php if ($etabs): ?>
                                <div class="cours-jour" id="cours-jour">
                                    <?php $cj_auj = $jours_cj[$aujourdhui]; ?>
                                    <button type="button" class="dash-widget cj-tete" id="cj-tete" aria-expanded="true" aria-controls="cj-corps">
                                        <?= dash_icone('calendrier') ?><span id="cj-titre"><?= h($cj_auj['titre']) ?></span>
                                        <b class="compte-pastille" id="cj-compte"<?= $cj_auj['n'] ? '' : ' hidden' ?>><?= (int) $cj_auj['n'] ?></b>
                                    </button>
                                    <div class="cj-corps" id="cj-corps">
                                        <nav class="cj-nav" aria-label="Changer de jour">
                                            <button type="button" class="cj-fleche" data-pas="-1" title="Jour précédent" aria-label="Jour précédent">‹</button>
                                            <span class="cj-jours">
                                                <?php foreach ($jours_cj as $date_cj => $j): ?>
                                                    <button type="button" class="cj-choix-jour<?= $date_cj === $aujourdhui ? ' cj-auj' : '' ?>" data-jour="<?= h($date_cj) ?>"
                                                            data-titre="<?= h($j['titre']) ?>" data-n="<?= (int) $j['n'] ?>" aria-pressed="<?= $date_cj === $aujourdhui ? 'true' : 'false' ?>"
                                                            title="<?= h(ucfirst(date_lisible($date_cj)) . ' : ' . ($j['n'] ? $j['n'] . ' cours' : 'pas de cours')) ?>"><?= h($j['court']) ?><small><?= (int) substr($date_cj, 8, 2) ?></small></button>
                                                <?php endforeach; ?>
                                            </span>
                                            <button type="button" class="cj-fleche" data-pas="1" title="Jour suivant" aria-label="Jour suivant">›</button>
                                            <button type="button" class="cj-retour" id="cj-retour" hidden>Aujourd’hui</button>
                                        </nav>
                                        <?php foreach ($jours_cj as $date_cj => $jcj): $grilles_jour = $jcj['grilles']; ?>
                                        <div class="cj-jour" data-jour="<?= h($date_cj) ?>"<?= $date_cj === $aujourdhui ? '' : ' hidden' ?>>
                                        <?php if (!$jcj['jour_reel']): ?>
                                            <div class="cj-rien">
                                                <p><?= $simu ? ($date_cj === $aujourdhui ? 'Pas de cours simulé aujourd’hui.' : 'Pas de cours simulé ce jour-là.')
                                                    : ($date_cj === $aujourdhui ? 'Pas de cours de vos classes aujourd’hui.' : 'Pas de cours de vos classes ce jour-là.') ?></p>
                                                <?php if ($jcj['sans_cours']): ?>
                                                    <ul class="cj-pourquoi">
                                                        <?php foreach ($jcj['sans_cours'] as $x): ?>
                                                            <li><strong><?= h($x['etablissement']) ?></strong> : <?= h($x['texte']) ?>
                                                                <a href="./?p=edt&amp;etab=<?= (int) $x['id'] ?>">Emploi du temps</a></li>
                                                        <?php endforeach; ?>
                                                    </ul>
                                                <?php endif; ?>
                                            </div>
                                        <?php endif; ?>
                                        <?php foreach ($grilles_jour as $g): ?>
                                            <?php if ($g['simule']): ?><p class="cj-etab cj-etab-simule"><?= h($g['nom']) ?> · classes simulées</p>
                                            <?php elseif (count($grilles_jour) > 1): ?><p class="cj-etab"><?= h($g['nom']) ?></p><?php endif; ?>
                                            <ol class="cj-grille">
                                                <?php $couvert = 0; foreach ($g['creneaux'] as $i => $c):
                                                    $ici = array_values(array_filter($g['seances'], fn($x) => $x['creneau_id'] === (int) $c['id']));
                                                    $etat = $date_cj < $aujourdhui ? 'passe' : ($date_cj > $aujourdhui ? '' : ($c['fin'] <= $heure ? 'passe' : ($c['debut'] <= $heure ? 'maintenant' : '')));
                                                    foreach ($ici as $x) { $couvert = max($couvert, $i + max(1, $x['duree']) - 1); } ?>
                                                    <li class="cj-ligne <?= $etat ?>">
                                                        <span class="cj-heure"><?= h($c['debut']) ?><small><?= h($c['libelle']) ?></small></span>
                                                        <span class="cj-cases">
                                                        <?php if ($ici): foreach ($ici as $x): $cj = $cours_jour[$x['k']]; ?>
                                                            <button type="button" class="cj-cours<?= $cj['annule'] ? ' annule' : '' ?>" data-cours="<?= (int) $x['k'] ?>" aria-pressed="false"
                                                                    title="<?= h($cj['classe'] . ' · ' . $cj['debut'] . '–' . $cj['fin'] . ($cj['salle'] !== '' ? ' · salle ' . $cj['salle'] : '') . ($cj['annule'] ? ' · annulé' : '') . ' : afficher le plan de classe') ?>">
                                                                <?= $cj['pastille'] ?>
                                                                <span class="cj-infos"><?= h($cj['salle'] !== '' ? $cj['salle'] : 'sans salle') ?><?= $cj['intitule'] !== '' ? ' · ' . h($cj['intitule']) : '' ?></span>
                                                                <span class="cj-fin"><?= $cj['annule'] ? 'annulé' : '→ ' . h($cj['fin']) ?></span>
                                                                <?php if (!$cj['annule']): ?><span class="cj-statut" data-cours="<?= (int) $x['k'] ?>" hidden></span><?php endif; ?>
                                                            </button>
                                                        <?php endforeach; elseif ($i <= $couvert && $i > 0): ?>
                                                            <span class="cj-suite" aria-hidden="true"></span>
                                                        <?php else: ?>
                                                            <span class="cj-libre">—</span>
                                                        <?php endif; ?>
                                                        </span>
                                                    </li>
                                                <?php endforeach; ?>
                                            </ol>
                                        <?php endforeach; ?>
                                        </div>
                                        <?php endforeach; ?>
                                    </div>
                                </div>
                                <script type="application/json" id="json-cours-jour"><?= json_encode($cours_jour, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?></script>
                            <?php endif; ?>
                            <?php if ($plans_classes || $cours_jour || $en_cours_maintenant): ?>
                                <button type="button" class="dash-widget feuille-bouton" id="feuille-bouton"
                                        title="Tous les élèves d'un coup, comme une feuille d'appel : absent, retard, critères de −− à ++, oubli de matériel, commentaire">
                                    <?= dash_icone('calendrier') ?><span><strong>Feuille de séance</strong><small id="feuille-statut">appel, observations, oublis : tout d’un coup</small></span>
                                </button>
                                <div class="reperes-widget" id="reperes-widget">
                                    <button type="button" class="dash-widget reperes-tete" id="reperes-tete" aria-expanded="false" aria-controls="reperes-panneau"
                                            title="Icônes au-dessus des élèves : ce qui est observé en classe (appel, cartons) et ce que montre la plateforme (activité dans les ateliers)">
                                        <?= dash_icone('oeil') ?><span>Repères des élèves</span><span class="reperes-fleche" aria-hidden="true">▾</span>
                                    </button>
                                    <div class="reperes-panneau" id="reperes-panneau" hidden>
                                        <div class="reperes-source">
                                            <label class="reperes-afficher"><input type="checkbox" id="classe-afficher" checked> <strong>Observé en classe</strong></label>
                                            <p class="discret reperes-aide">Ce que vous notez : appel, notes de séance, cartons. Enregistré sur la Centrale, par numéro. Ronds et cartons, sous le nom.</p>
                                            <ul class="reperes-legende" id="classe-legende"></ul>
                                        </div>
                                        <div class="reperes-source">
                                            <label class="reperes-afficher"><input type="checkbox" id="reperes-afficher" checked> <strong>Sur la plateforme</strong></label>
                                            <p class="discret reperes-aide">Calculé d’après l’activité dans les ateliers, en comparant l’élève à sa classe. ☁ puis carrés, au-dessus de la photo.</p>
                                            <ul class="reperes-legende" id="reperes-legende"></ul>
                                        </div>
                                        <div class="reperes-source">
                                            <label class="reperes-afficher"><input type="checkbox" id="liens-afficher" checked> <strong>Liens entre élèves</strong></label>
                                            <p class="discret reperes-aide">Un arc relie les élèves notés ensemble (feuille de séance, cartons « avec qui ? »). Au survol d’un élève, seuls ses liens restent.</p>
                                            <ul class="reperes-legende liens-legende">
                                                <li><span class="lien-pastille lien-altercation">⚔️</span> Altercation : à séparer</li>
                                                <li><span class="lien-pastille lien-dissipation">💬</span> Bavardage, dissipation : à séparer</li>
                                                <li><span class="lien-pastille lien-entente">🤝</span> Bonne dynamique : à garder ensemble</li>
                                            </ul>
                                        </div>
                                        <div class="reperes-source">
                                            <label class="reperes-afficher"><input type="checkbox" id="ilots-afficher" checked> <strong>Îlots et équipes</strong></label>
                                            <p class="discret reperes-aide">Un tapis de couleur par îlot. Son étiquette donne l’étape où en est l’équipe dans le parcours en équipe (bord jaune : une étape à valider). Clic sur l’étiquette : l’équipe, ses rôles et ses étapes, à valider sans quitter l’accueil.</p>
                                        </div>
                                        <p class="discret reperes-aide">Le détail chiffré est dans la fiche de l’élève (clic sur l’élève).</p>
                                    </div>
                                </div>
                            <?php endif; ?>
                        </div>
                        <div class="dz dz-bas-gauche">
                            <?php if ($etabs): ?>
                                <button type="button" class="dash-widget" data-panneau="calendrier" data-titre="Semaine de cours"><?= dash_icone('calendrier') ?><span>Calendrier</span></button>
                            <?php endif; ?>
                            <button type="button" class="dash-widget" data-panneau="connexions" data-titre="Monitoring"><?= dash_icone('connexions') ?><span>Monitoring</span></button>
                        </div>
                    </div>
                    <div class="dz-colonne dz-colonne-droite">
                        <div class="dz dz-bas-centre">
                            <div class="compte-carte<?= $suivant ? '' : ' vide' ?>">
                            <?php if ($suivant): ?>
                                <button type="button" class="dash-compte" id="dash-compte" data-panneau="prochains" data-titre="Prochains cours"
                                    data-jours="<?= $suivant_jours ?>" data-debut="<?= $suivant_debut ?>">
                                    <span class="compte-cadran">
                                        <svg class="compte-anneau" viewBox="-100 -100 200 200" aria-hidden="true">
                                            <circle class="cadran-fond" r="96"/>
                                            <path id="compte-secteur" class="cadran-secteur" d=""/>
                                            <g id="compte-graduations"></g>
                                            <line id="compte-aig-h" class="aiguille aiguille-h" x1="0" y1="0" x2="0" y2="-48"/>
                                            <line id="compte-aig-m" class="aiguille aiguille-m" x1="0" y1="0" x2="0" y2="-70"/>
                                            <line id="compte-aig-s" class="aiguille aiguille-s" x1="0" y1="0" x2="0" y2="-80"/>
                                            <circle r="4" class="cadran-centre"/>
                                        </svg>
                                    </span>
                                    <dl class="horloge-infos compte-infos">
                                        <div><dt>Heure</dt><dd id="compte-heure">--:--</dd></div>
                                        <div><dt>Début</dt><dd><?= h($suivant['debut']) ?></dd></div>
                                        <div><dt>Fin</dt><dd><?= h($suivant['fin']) ?></dd></div>
                                        <div><dt>Reste</dt><dd id="compte-reste">--</dd></div>
                                    </dl>
                                    <span class="compte-texte">
                                        <small>Prochain cours · <?= h(quand_seance($suivant['date'], $aujourdhui)) ?> <?= h($suivant['debut']) ?>–<?= h($suivant['fin']) ?></small>
                                        <strong><?= h($suivant['intitule'] ?: 'Cours') ?> · <?= pastille_classe($suivant['classe_id'], groupe_seance($suivant)) ?></strong>
                                        <em><?= $suivant['salle'] ? 'Salle ' . h($suivant['salle']) . ' · ' : '' ?><?= h($suivant['etablissement']) ?></em>
                                    </span>
                                </button>
                            <?php else: ?>
                                <p class="dash-compte-vide">Aucun cours prévu</p>
                            <?php endif; ?>
                            <div class="dz-simuler">
                                <button type="button" class="dash-simuler-rond" id="simuler-cours" aria-pressed="false"
                                    title="Afficher un cours de démonstration avec un compte à rebours, sans toucher à l'emploi du temps" aria-label="Simuler un cours">
                                    <span class="icone-play"><?= dash_icone('simuler') ?></span>
                                    <span class="icone-pause"><?= dash_icone('pause') ?></span>
                                </button>
                                <span class="simuler-titre" id="simuler-titre">Simuler un cours</span>
                            </div>
                            </div>
                        </div>
                        <div class="dz dz-haut-droite">
                            <div class="dash-horloge" id="dash-horloge" hidden
                             data-debut="<?= $en_cours_maintenant ? minutes($en_cours_maintenant[0]['debut']) * 60 : '' ?>"
                             data-fin="<?= $en_cours_maintenant ? minutes($en_cours_maintenant[0]['fin']) * 60 : '' ?>"
                             data-maintenant="<?= $sec_maintenant ?>">
                            <svg class="dash-cadran" viewBox="-100 -100 200 200" aria-hidden="true">
                                <circle r="96" class="cadran-fond"/>
                                <path id="horloge-secteur" class="cadran-secteur" d=""/>
                                <g id="horloge-graduations"></g>
                                <line id="aig-h" class="aiguille aiguille-h" x1="0" y1="0" x2="0" y2="-50"/>
                                <line id="aig-m" class="aiguille aiguille-m" x1="0" y1="0" x2="0" y2="-74"/>
                                <line id="aig-s" class="aiguille aiguille-s" x1="0" y1="0" x2="0" y2="-84"/>
                                <circle r="4" class="cadran-centre"/>
                            </svg>
                            <dl class="horloge-infos">
                                <div><dt>Heure</dt><dd id="horloge-heure">--:--</dd></div>
                                <div><dt>Début</dt><dd id="barre-debut">--:--</dd></div>
                                <div><dt>Fin</dt><dd id="barre-fin">--:--</dd></div>
                                <div><dt>Reste</dt><dd id="barre-reste">--</dd></div>
                            </dl>
                            <div class="barre-piste"><div class="barre-remplie" id="barre-fill"></div></div>
                            <p class="horloge-meteo" id="horloge-meteo" hidden>
                                <?php foreach (['soleil', 'nuage', 'pluie', 'neige', 'orage', 'lune'] as $icone): ?><span class="meteo-ico" data-icone="<?= $icone ?>" hidden><?= dash_icone($icone) ?></span><?php endforeach; ?>
                                <span id="horloge-temp"></span><span id="horloge-ciel"></span><small>aperçu</small>
                            </p>
                        </div>
                        </div>
                        <div class="dz dz-bas-droite">
                            <?php if ($a_valider): ?>
                                <button type="button" class="dash-widget dash-valider" data-panneau="a-valider" data-titre="À valider sur la plateforme">
                                    <?= dash_icone('valider') ?>
                                    <span>À valider sur la plateforme</span><b class="compte-pastille"><?= (int) $total_av ?></b>
                                </button>
                            <?php endif; ?>
                            <?php
                            // Présentation de l'atelier courant de la classe, version papier (FicheStudio), pour la correction : le cours en cours,
                            // sinon le prochain. Même lien que « Correction en cours → » de la feuille de séance (plan.js) ; même onglet :
                            // « Feuille d'appel » y ramène. ✎ : associer (ou changer) le document FicheStudio de cet atelier.
                            $cours_pres = $en_cours_maintenant[0] ?? $suivant;
                            if (!$cours_pres): ?>
                                <div class="dash-presentation-groupe" id="dash-correction" hidden>
                                    <a class="dash-widget dash-presentation sans-fiche" href="appli.php/fichestudio/"><?= dash_icone('presentation') ?><span></span></a>
                                    <details class="dash-associer" hidden>
                                        <summary class="dash-widget" aria-label="Choisir la version papier">✎</summary>
                                        <form method="post" class="dash-associer-form">
                                            <?= csrf() ?>
                                            <input type="hidden" name="action" value="associer_fiche_atelier">
                                            <input type="hidden" name="cle" value="">
                                            <p><strong></strong><br><span class="discret"></span></p>
                                            <select name="doc">
                                                <option value="">— aucune —</option>
                                                <?php foreach (documents_fichestudio() as $d): ?><option value="<?= h($d) ?>"><?= h($d) ?></option><?php endforeach; ?>
                                            </select>
                                            <button class="petit">Associer</button>
                                        </form>
                                    </details>
                                </div>
                            <?php else:
                                $fi = fiche_en_cours((int) $cours_pres['classe_id'], (int) ($cours_pres['groupe_id'] ?? 0));
                                $at_pres = $fi['atelier'];
                                $seance_pres = $cours_pres['date'] . ' ' . $cours_pres['debut'];
                                $pastille_pres = pastille_classe((int) $cours_pres['classe_id'], groupe_seance($cours_pres));
                                $moment = $en_cours_maintenant ? 'cours en cours' : 'prochain cours, ' . mb_strtolower(quand_seance($cours_pres['date'], $aujourdhui)) . ' à ' . $cours_pres['debut'];
                                $source_pres = $at_pres ? ['calendrier' => 'calendrier de la classe', 'parcours' => 'parcours de la classe', 'plateforme' => 'travail des élèves'][$at_pres['source']] : '';
                                $libelle_pres = $at_pres ? $at_pres['titre'] : ($fi['doc'] ? preg_replace('/\.fstudio$/i', '', $fi['doc']) : 'choisir');
                                if ($fi['doc']):
                                    $doc_pres = preg_replace('/\.fstudio$/i', '', $fi['doc']);
                                    $po = $fi['position'];
                                    $ou = $po ? $po['feuille'] . ($po['total'] ? ', étape ' . $po['etape'] . ' / ' . $po['total'] : ($po['etape'] ? ', étape ' . $po['etape'] : '')) : '';
                                    $href_pres = 'appli.php/fichestudio/#presenter=' . rawurlencode($fi['fichier']) . '&classe=' . rawurlencode($fi['cible'])
                                        . '&lancer=correction&seance=' . rawurlencode($seance_pres);
                                    $titre_pres = 'Correction papier (' . $moment . ')' . ($at_pres ? ' · atelier courant : ' . $at_pres['titre'] . ' (' . $source_pres . ')' : '')
                                        . ' · FicheStudio : ' . $doc_pres . ($fi['devine'] ? ' (trouvé par son nom : ✎ pour confirmer ou changer)' : '')
                                        . ($ou !== '' ? ' · reprise à ' . $ou : ' · depuis le début')
                                        . ($fi['present'] ? '' : ' — ⚠ document pas encore rangé sur la Centrale (☁ Enregistrer dans FicheStudio)') . ' · « Feuille d’appel » ramène ici';
                                else:
                                    $href_pres = 'appli.php/fichestudio/#classe=' . rawurlencode($fi['cible']) . '&seance=' . rawurlencode($seance_pres);
                                    $titre_pres = ($at_pres ? 'Atelier courant : ' . $at_pres['titre'] . ' (' . $source_pres . '), sans version papier associée : ✎ pour choisir son document FicheStudio. '
                                        : 'Aucun atelier courant pour cette classe. ') . 'Le bouton ouvre FicheStudio avec la classe choisie (' . $moment . ').';
                                endif; ?>
                                <div class="dash-presentation-groupe" id="dash-correction">
                                    <?php $liseré_pres = preg_match('/--niv:([^;"]+)/', $pastille_pres, $m_niv) ? $m_niv[1] : ''; ?>
                                    <a class="dash-widget dash-presentation<?= $fi['doc'] ? '' : ' sans-fiche' ?>" href="<?= h($href_pres) ?>" title="<?= h($titre_pres) ?>"<?= $liseré_pres !== '' ? ' style="--liseré:' . h($liseré_pres) . '"' : '' ?>><?= dash_icone('presentation') ?>
                                        <span>Correction <?= $pastille_pres ?> <small><?= h(mb_strimwidth($libelle_pres, 0, 70, '…')) ?></small><?= $fi['doc'] ? '' : ' <em>sans fiche</em>' ?></span></a>
                                    <?php /* toujours là (caché sans atelier courant) : le choix d'une autre classe peut l'afficher */ ?>
                                        <details class="dash-associer"<?= $at_pres ? '' : ' hidden' ?>>
                                            <summary class="dash-widget" title="Version papier de « <?= h($at_pres['titre'] ?? '') ?> » : choisir le document FicheStudio" aria-label="Choisir la version papier">✎</summary>
                                            <form method="post" class="dash-associer-form">
                                                <?= csrf() ?>
                                                <input type="hidden" name="action" value="associer_fiche_atelier">
                                                <input type="hidden" name="cle" value="<?= h($at_pres['cle'] ?? '') ?>">
                                                <p><strong><?= h($at_pres['titre'] ?? '') ?></strong><br><span class="discret">atelier courant (<?= h($source_pres) ?>) · version papier :</span></p>
                                                <select name="doc">
                                                    <option value="">— aucune —</option>
                                                    <?php foreach ($fi['documents'] as $d): ?>
                                                        <option value="<?= h($d) ?>" <?= $fi['doc'] && nom_document_fichestudio((string) $fi['doc']) === $d ? 'selected' : '' ?>><?= h($d) ?></option>
                                                    <?php endforeach; ?>
                                                </select>
                                                <?php if (!$fi['documents']): ?><p class="discret">Aucun document FicheStudio sur ce serveur pour l’instant : envoyez-les ci-dessous.</p><?php endif; ?>
                                                <button class="petit">Associer</button>
                                                <div class="dash-envoyer-fiches">
                                                    <label class="btn petit secondaire">Envoyer des fiches (.fstudio)…
                                                        <input type="file" id="envoi-fiches" accept=".fstudio,application/json" multiple hidden></label>
                                                    <p class="discret" id="envoi-fiches-etat">Depuis cet ordinateur (par exemple le dossier <code>data/fichestudio</code> de la Centrale locale) :
                                                        elles sont rangées sur ce serveur, comme « ☁ Enregistrer » dans FicheStudio. Une fiche du même nom est remplacée.</p>
                                                </div>
                                            </form>
                                            <script>
                                            /* Envoi de fiches FicheStudio vers ce serveur (api/fichestudio.php?document=…, session enseignant), puis rechargement. */
                                            (function () {
                                                var champ = document.getElementById('envoi-fiches'), etat = document.getElementById('envoi-fiches-etat');
                                                if (!champ) return;
                                                champ.addEventListener('change', async function () {
                                                    var fichiers = Array.prototype.slice.call(champ.files || []), ok = 0, erreurs = [];
                                                    for (var i = 0; i < fichiers.length; i++) {
                                                        var f = fichiers[i], nom = f.name.replace(/\.fstudio$/i, '');
                                                        etat.textContent = 'Envoi ' + (i + 1) + ' / ' + fichiers.length + ' : ' + nom + '…';
                                                        try {
                                                            var texte = await f.text();
                                                            if (!/"format"\s*:\s*"fichestudio"/.test(texte.slice(0, 2000))) throw new Error('pas un document FicheStudio');
                                                            var r = await fetch('../api/fichestudio.php?document=' + encodeURIComponent(nom), { method: 'POST', credentials: 'same-origin',
                                                                headers: { 'Content-Type': 'application/json' }, body: texte });
                                                            var j = await r.json().catch(function () { return {}; });
                                                            if (!r.ok || j.ok === false) throw new Error(j.erreur || ('erreur ' + r.status));
                                                            ok++;
                                                        } catch (e) { erreurs.push(nom + ' : ' + e.message); }
                                                    }
                                                    etat.textContent = ok + ' fiche' + (ok > 1 ? 's' : '') + ' envoyée' + (ok > 1 ? 's' : '') + (erreurs.length ? ' · non envoyées : ' + erreurs.join(' ; ') : '') + '.';
                                                    if (ok && !erreurs.length) setTimeout(function () { location.reload(); }, 900);
                                                });
                                            })();
                                            </script>
                                        </details>
                                </div>
                            <?php endif; ?>
                            <?php /* TechnoStudio copié sur ce serveur : il voit la session enseignant (même site) */ ?>
                            <a class="dash-widget" href="../miroir/technostudio/?mode=enseignant" target="_blank" rel="noopener" title="Ouvre TechnoStudio en mode enseignant : toute l’interface, sans verrou (vous êtes connecté ici)"><?= dash_icone('ts_prof') ?><span>TechnoStudio · enseignant</span></a>
                            <a class="dash-widget" href="../miroir/technostudio/?mode=eleve" target="_blank" rel="noopener" title="Ouvre TechnoStudio comme le voient les élèves : parcours guidé, questions débloquées une à une"><?= dash_icone('ts_eleve') ?><span>TechnoStudio · élève</span></a>
                            <?php /* Outil réservé à l'enseignant : copie hors racine web, servie par admin/appli.php à la session enseignant */ ?>
                            <a class="dash-widget" href="appli.php/fichestudio/" target="_blank" rel="noopener" title="Ouvre FicheStudio : mise en page des fiches d’atelier, compatible Affinity (réservé à l’enseignant connecté)"><?= dash_icone('fiche') ?><span>FicheStudio</span></a>
                            <form method="post" target="_blank" id="form-apercu" class="dash-forme">
                                <?= csrf() ?>
                                <input type="hidden" name="action" value="apercu_eleve">
                                <button class="dash-widget" title="Ouvre le portail élève avec le compte test de la classe TEST, sans taper de code"><?= dash_icone('oeil') ?><span>Démo élève</span></button>
                            </form>
                        </div>
                        <div class="dz dz-centre-bas">
                        </div>
                    </div>
                </nav>
                <div class="dash-panneau" id="dash-panneau" hidden>
                    <div class="dash-panneau-tete"><h2 id="dash-titre"></h2><button type="button" class="dash-fermer" id="dash-fermer" aria-label="Fermer">×</button></div>
                    <div class="dash-panneau-corps" id="dash-corps"></div>
                </div>
            </div>
        </div>

        <div id="dash-stock" hidden>
        <script type="application/json" id="json-themes"><?= json_encode(themes_apercu(), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?></script>
        <script type="application/json" id="json-plans-classes"><?= json_encode($plans_classes, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?></script>
        <?php if ($plan_suivant): ?>
        <div class="ec-plan" id="plan-suivant">
            <div class="ec-sous-titre">Pas de cours en ce moment · salle vide pour le prochain cours : <?= h($suivant['intitule'] ?: 'Cours') ?> · <?= h($plan_suivant['salle']) ?> · <?= h(quand_seance($suivant['date'], $aujourdhui)) ?> à <?= h($suivant['debut']) ?></div>
            <svg class="plan-svg apercu-plan" id="plan-suivant-svg" xmlns="http://www.w3.org/2000/svg"></svg>
            <script type="application/json" class="plan-data" data-cible="plan-suivant-svg"><?= json_encode($plan_suivant, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?></script>
        </div>
        <?php endif; ?>
        <section class="carte alerte-panneau" id="alerte-detail">
            <div class="alerte-entete">
                <span class="alerte-icone" aria-hidden="true">!</span>
                <div>
                    <h2>Session non désanonymisée</h2>
                    <p>Les noms des élèves ne sont pas chargés sur cet ordinateur : les places n’affichent que des numéros.</p>
                </div>
            </div>
            <div class="alerte-grille">
                <label class="alerte-option principale">
                    <span class="alerte-option-titre">Charger la sauvegarde complète</span>
                    <span class="alerte-option-texte">Fichier .desanonim (ou ancienne archive .zip) : noms, codes, cartons et trombinoscopes.</span>
                    <input type="file" accept=".desanonim,.zip,application/json,application/zip" class="charger-zip">
                </label>
                <a class="alerte-option" href="./?p=classes">
                    <span class="alerte-option-titre">Classe par classe</span>
                    <span class="alerte-option-texte">Charger le fichier de noms d’une seule classe.</span>
                </a>
                <a class="alerte-option" href="./?p=reglages">
                    <span class="alerte-option-titre">Réglages et sauvegardes</span>
                    <span class="alerte-option-texte">Sauvegarder, restaurer, ou effacer les données de cet ordinateur.</span>
                </a>
            </div>
            <div class="alerte-classes">
                <h3>Classes concernées aujourd’hui</h3>
                <ul class="alerte-liste" id="alerte-liste"></ul>
            </div>
        </section>
        <script type="application/json" id="json-classes-cours"><?= json_encode(array_values($cours_classes), JSON_HEX_TAG | JSON_HEX_AMP) ?></script>
        <section class="carte en-cours-carte" id="encours">
            <div class="ec-tete">
                <h2>En cours</h2>
            </div>
            <?php if ($simulation): ?>
            <div class="ec-bloc" id="demo-bloc" hidden style="--etab:var(--accent)">
                <div class="ec-ligne">
                    <?= pastille_classe($simulation['classe_id']) ?>
                    <span class="intitule">Cours simulé</span>
                    <span class="ou"><?= $simulation['plan'] ? 'Salle ' . h($simulation['plan']['salle']) . ' · ' : '' ?>démonstration (55 min)</span>
                    <span class="rebours" id="rebours-demo">—</span>
                </div>
                <div class="ec-details">
                    <?php if ($simulation['plan']): ?>
                        <div class="ec-plan">
                            <div class="ec-sous-titre">Plan de classe · <?= h($simulation['plan']['salle']) ?>
                                <a class="btn petit secondaire" href="./?p=placement&classe=<?= (int) $simulation['classe_id'] ?>&salle=<?= (int) $simulation['plan']['salle_id'] ?><?= $simulation['plan']['groupe_id'] ? '&groupe=' . (int) $simulation['plan']['groupe_id'] : '' ?>">Ouvrir</a></div>
                            <svg class="plan-svg apercu-plan" id="plan-demo" xmlns="http://www.w3.org/2000/svg"></svg>
                            <script type="application/json" class="plan-data" data-cible="plan-demo"><?= json_encode($simulation['plan'], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?></script>
                        </div>
                    <?php endif; ?>
                    <div class="ec-valider">
                        <div class="ec-sous-titre">Élèves à valider<?= $simulation['a_valider'] ? ' · ' . count($simulation['a_valider']) : '' ?></div>
                        <?php rendu_file_valider($simulation['a_valider']); ?>
                    </div>
                </div>
                <?php if ($suivant): ?>
                    <p class="ec-prochain">➡ Prochain cours : <strong><?= h(quand_seance($suivant['date'], $aujourdhui)) ?></strong> à <?= h($suivant['debut']) ?> — <?= pastille_classe($suivant['classe_id'], groupe_seance($suivant)) ?> <?= h($suivant['intitule'] ?: 'Cours') ?>.</p>
                <?php endif; ?>
            </div>
            <?php else: ?>
            <ul class="en-cours-liste" id="demo-cours" hidden>
                <li style="--etab:var(--accent)">
                    <span class="pastille-classe">DÉMO</span>
                    <span class="intitule">Cours simulé</span>
                    <span class="ou">démonstration (55 min)</span>
                    <span class="rebours" id="rebours-demo">—</span>
                </li>
            </ul>
            <?php endif; ?>
            <div id="en-cours-reel">
            <?php if ($en_cours_maintenant): ?>
                <?php foreach ($en_cours_maintenant as $i => $s):
                    $reste = max(0, (new DateTimeImmutable($aujourdhui . ' ' . $s['fin'], fuseau()))->getTimestamp() - $maintenant->getTimestamp());
                    $av_classe = array_values(array_filter($a_valider_tous, fn($it) => (int) $it['classe']['id'] === (int) $s['classe_id']));
                    $plan = donnees_plan_seance($s);
                    if ($plan) { $plan['atelier'] = $s['intitule'] ?: 'Cours'; }
                    $cle_plan = 'plan-ec-' . $i; ?>
                    <div class="ec-bloc" style="--etab:<?= h(couleur_etablissement($s['etablissement_id'])) ?>">
                        <div class="ec-ligne">
                            <?= pastille_classe($s['classe_id'], groupe_seance($s)) ?>
                            <span class="intitule"><?= h($s['intitule'] ?: 'Cours') ?></span>
                            <span class="ou"><span class="puce-etab"></span><?= h($s['etablissement']) ?><?= $s['salle'] ? ' · ' . h($s['salle']) : '' ?> · <?= h($s['creneau']) ?> (<?= h($s['debut']) ?>–<?= h($s['fin']) ?>)</span>
                            <span class="rebours" data-reste="<?= (int) $reste ?>" title="Temps restant jusqu'à la fin du cours">jusqu'à <?= h($s['fin']) ?></span>
                        </div>
                        <div class="ec-details">
                            <?php if ($plan): ?>
                                <div class="ec-plan">
                                    <div class="ec-sous-titre">Plan de classe · <?= h($plan['salle']) ?>
                                        <a class="btn petit secondaire" href="./?p=placement&classe=<?= (int) $plan['classe_id'] ?>&salle=<?= (int) $plan['salle_id'] ?><?= $plan['groupe_id'] ? '&groupe=' . (int) $plan['groupe_id'] : '' ?>">Ouvrir</a></div>
                                    <svg class="plan-svg apercu-plan" id="<?= $cle_plan ?>" xmlns="http://www.w3.org/2000/svg"></svg>
                                    <script type="application/json" class="plan-data" data-cible="<?= $cle_plan ?>"><?= json_encode($plan, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?></script>
                                </div>
                            <?php endif; ?>
                            <?php trombi_accueil((int) $s['classe_id']); ?>
                            <div class="ec-valider">
                                <div class="ec-sous-titre">Élèves à valider<?= $av_classe ? ' · ' . count($av_classe) : '' ?></div>
                                <?php rendu_file_valider($av_classe); ?>
                            </div>
                        </div>
                    </div>
                <?php endforeach; ?>
                <?php if ($suivant): ?>
                    <p class="ec-prochain">➡ Prochain cours : <strong><?= h(quand_seance($suivant['date'], $aujourdhui)) ?></strong> à <?= h($suivant['debut']) ?> — <?= pastille_classe($suivant['classe_id'], groupe_seance($suivant)) ?> <?= h($suivant['intitule'] ?: 'Cours') ?><?= $suivant['salle'] ? ' · ' . h($suivant['salle']) : '' ?>.</p>
                <?php endif; ?>
            <?php else: ?>
                <p class="vide" style="margin:0">Pas de cours en ce moment.<?php if ($suivant): ?> Prochain : <strong><?= h(quand_seance($suivant['date'], $aujourdhui)) ?></strong> à <?= h($suivant['debut']) ?> — <?= pastille_classe($suivant['classe_id'], groupe_seance($suivant)) ?> <?= h($suivant['intitule'] ?: 'Cours') ?>.<?php endif; ?></p>
            <?php endif; ?>
            </div>
        </section>
        <script>
        (function () {
            function fmt(s) { var h = (s / 3600) | 0, m = ((s % 3600) / 60) | 0, x = s % 60;
                return (h ? h + ' h ' : '') + (h || m ? m + ' min ' : '') + x + ' s'; }
            document.querySelectorAll('.rebours[data-reste]').forEach(function (el) {
                var r = parseInt(el.dataset.reste, 10) || 0;
                (function tick() {
                    if (r <= 0) { el.textContent = 'cours terminé'; el.classList.add('fini'); return; }
                    el.textContent = fmt(r) + ' restantes'; r--; setTimeout(tick, 1000);
                })();
            });
            // Bouton « Simuler un cours » : affiche un cours de démonstration avec compte à rebours.
            var b = document.getElementById('simuler-cours'),
                demo = document.getElementById('demo-bloc') || document.getElementById('demo-cours'),
                reel = document.getElementById('en-cours-reel'),
                eld = document.getElementById('rebours-demo'), tdemo;
            if (b && demo) b.addEventListener('click', function () {
                if (demo.hidden) {
                    demo.hidden = false; if (reel) reel.hidden = true;
                    document.getElementById('dash-vue').classList.add('halo-actif');
                    document.getElementById('simuler-titre').textContent = 'Arrêter la simulation'; b.setAttribute('aria-pressed', 'true');
                    if (window.dashVuePlan) window.dashVuePlan(demo.querySelector('.ec-plan'));
                    if (window.dashHorloge) { var t0 = window.dashHorloge.maintenant(); window.dashHorloge.regler(t0, t0 + 55 * 60); document.getElementById('dash-horloge').hidden = true; }
                    eld.classList.remove('fini');
                    var r = 55 * 60;
                    (function tick() {
                        if (r <= 0) { eld.textContent = 'cours terminé'; eld.classList.add('fini'); return; }
                        eld.textContent = fmt(r) + ' restantes'; r--; tdemo = setTimeout(tick, 1000);
                    })();
                } else {
                    clearTimeout(tdemo); demo.hidden = true; if (reel) reel.hidden = false;
                    document.getElementById('dash-vue').classList.remove('halo-actif');
                    document.getElementById('simuler-titre').textContent = 'Simuler un cours'; b.setAttribute('aria-pressed', 'false');
                    if (window.dashVuePlan) window.dashVuePlan(window.dashPlanParDefaut());
                    if (window.dashHorloge) window.dashHorloge.reelle();
                }
            });
        })();
        </script>
        <?php if ($en_cours_maintenant || ($simulation && $simulation['plan']) || $plan_suivant || $plans_classes || $cours_jour): ?>
        <script src="plan.js?v=<?= @filemtime(__DIR__ . '/../public/admin/plan.js') ?: 1 ?>" data-plan3d="<?= @filemtime(__DIR__ . '/../public/admin/plan3d.js') ?: 1 ?>"></script>
        <script>
        document.querySelectorAll('.plan-data').forEach(function (s) {
            try { PlanSalle.apercu(document.getElementById(s.dataset.cible), JSON.parse(s.textContent)); } catch (e) {}
        });
        </script>
        <?php endif; ?>

        <?php if (!$etabs): ?>
            <section class="carte" style="margin-top:16px">
                <p>Ajoutez vos établissements (grille horaire, vacances, salles) pour voir ici votre semaine de cours.</p>
                <a class="btn" href="./?p=etablissements&nouveau=1">Ajouter un établissement</a>
            </section>
        <?php else: ?>
            <?php section_calendrier($lundi, $sem, $etabs, $aujourdhui, $heure); ?>
        <?php endif; ?>

        <?php if ($a_valider): ?>
            <section class="carte a-valider-accueil" id="a-valider">
                <h2>Élèves à valider <span class="compte-pastille"><?= (int) $total_av ?></span></h2>
                <p class="aide" style="margin:2px 0 10px">Étapes de parcours terminées qui attendent ta validation ou ta notation, le plus ancien d'abord.</p>
                <ol class="file-valider">
                    <?php foreach ($a_valider as $it):
                        $l = $it['ligne'];
                        $qui = ($l['titre'] ?? '') !== '' ? $l['titre']
                             : implode(', ', array_map(fn($m) => $m['etiquette'], $l['membres'] ?? [])); ?>
                        <li>
                            <a href="./?p=projets&amp;parcours=<?= (int) $it['pid'] ?>&amp;vue=a_valider">
                                <?= pastille_classe($it['classe']) ?>
                                <span class="qui"><?= h($qui) ?></span>
                                <span class="quoi"><?= h($it['pnom']) ?> · ét. <?= (int) $it['ordre'] + 1 ?> « <?= h($it['etape_titre']) ?> »</span>
                                <span class="quand discret"><?= h(depuis_texte((int) $it['depuis'])) ?></span>
                                <span class="tag <?= $it['valider'] ? 't-valider' : 't-noter' ?>"><?= $it['valider'] ? 'à valider' : 'à évaluer' ?></span>
                            </a>
                        </li>
                    <?php endforeach; ?>
                </ol>
                <?php if ($total_av > count($a_valider)): ?>
                    <p class="discret" style="margin:8px 0 0">+ <?= (int) ($total_av - count($a_valider)) ?> autre(s) — ouvre un parcours pour tout voir.</p>
                <?php endif; ?>
            </section>
        <?php endif; ?>

        <div class="accueil-colonnes">
            <section class="carte" id="prochains">
                <h2>Prochains cours</h2>
                <?php if (!$prochains): ?>
                    <p class="vide">Aucun cours prévu dans les trois prochaines semaines.</p>
                <?php else: ?>
                    <ol class="prochains">
                        <?php foreach ($prochains as $s):
                            $en_cours = $s['date'] === $aujourdhui && $s['debut'] <= $heure; ?>
                            <li class="<?= $s['statut'] === 'annule' ? 'annule' : '' ?><?= $en_cours ? ' en-cours' : '' ?>" style="--etab:<?= h(couleur_etablissement($s['etablissement_id'])) ?>">
                                <div class="quand">
                                    <strong><?= h(quand_seance($s['date'], $aujourdhui)) ?></strong>
                                    <span><?= h($s['debut']) ?>–<?= h($s['fin']) ?></span>
                                </div>
                                <div class="quoi">
                                    <?= pastille_classe($s['classe_id'], groupe_seance($s)) ?>
                                    <span class="intitule"><?= h($s['intitule']) ?></span>
                                    <span class="ou"><span class="puce-etab"></span><?= h($s['etablissement']) ?><?= $s['salle'] ? ' · ' . h($s['salle']) : '' ?><?= $s['semaine_ab'] ? ' · sem. ' . h($s['semaine_ab']) : '' ?></span>
                                    <?php if ($en_cours): ?><span class="etiquette-en-cours">En cours</span><?php endif; ?>
                                    <?php if ($s['statut'] === 'annule'): ?><span class="alerte">Annulé<?= $s['note'] ? ' : ' . h($s['note']) : '' ?></span>
                                    <?php elseif ($s['note']): ?><span class="discret">📝 <?= h($s['note']) ?></span><?php endif; ?>
                                </div>
                                <div class="actions">
                                    <?php if ($s['salle_id'] && $s['statut'] !== 'annule'): ?>
                                        <a class="btn petit secondaire" href="./?p=placement&classe=<?= (int) $s['classe_id'] ?>&salle=<?= (int) $s['salle_id'] ?><?= !empty($s['groupe_id']) ? '&groupe=' . (int) $s['groupe_id'] : '' ?>">Plan</a>
                                    <?php endif; ?>
                                    <a class="btn petit secondaire" href="./?p=edt&etab=<?= (int) $s['etablissement_id'] ?>&semaine=<?= h(lundi_de($s['date'])) ?>&seance=<?= h($s['cle']) ?>#panneau">Modifier</a>
                                </div>
                            </li>
                        <?php endforeach; ?>
                    </ol>
                <?php endif; ?>
            </section>
            <?php section_connexions_accueil(); ?>
        </div>
        </div>
        <script>
        (function () {
            var vue = document.getElementById('dash-vue'), plan = document.getElementById('dash-plan'),
                vide = document.getElementById('dash-vide'), panneau = document.getElementById('dash-panneau'),
                corps = document.getElementById('dash-corps'), titre = document.getElementById('dash-titre'),
                horloge = document.getElementById('dash-horloge'), alerte = document.getElementById('dash-alerte'),
                liste = document.getElementById('alerte-liste'), ouvert = null, planAffiche = null, reglage = null;

            /* La barre haute est mesurée : le tableau de bord la remplit sous elle, sans dépasser l'écran. */
            function mesurer() {
                var b = document.querySelector('header.barre');
                document.documentElement.style.setProperty('--barre-h', (b ? b.offsetHeight : 60) + 'px');
            }
            mesurer();
            window.addEventListener('resize', mesurer);

            /* Un élément déplacé dans la vue ou un panneau revient à sa place d'origine quand il est remplacé. */
            function sortir(el) {
                el._marque = document.createComment(el.id || 'element');
                el.parentNode.insertBefore(el._marque, el);
                return el;
            }
            function rentrer(el) {
                el._marque.parentNode.insertBefore(el, el._marque);
            }

            /* Plan affiché dans la vue : le cours en cours, sinon la salle vide du prochain cours. */
            function planParDefaut() {
                return document.querySelector('#en-cours-reel .ec-plan') || document.getElementById('plan-suivant');
            }
            function montrerPlan(noeud) {
                if (planAffiche && planAffiche.noeud === noeud) return;
                if (planAffiche) { rentrer(planAffiche.noeud); planAffiche = null; }
                plan.replaceChildren();
                if (noeud) { sortir(noeud); plan.appendChild(noeud); planAffiche = { noeud: noeud }; }
                vide.hidden = !!noeud;
                document.dispatchEvent(new Event('centrale-vue'));   // les plans 3D se redessinent à leur taille
            }
            window.dashVuePlan = montrerPlan;
            window.dashPlanParDefaut = planParDefaut;

            /* Horloge du cours : cadran avec le temps écoulé en secteur, puis barre temporelle dessous. */
            var SVGNS = 'http://www.w3.org/2000/svg', R = 92;
            var base = Number(horloge.dataset.maintenant) || 0, t0 = Date.now();
            var secteur = document.getElementById('horloge-secteur'), graduations = document.getElementById('horloge-graduations');
            var aiguilles = { h: document.getElementById('aig-h'), m: document.getElementById('aig-m'), s: document.getElementById('aig-s') };
            var remplie = document.getElementById('barre-fill'), debutTxt = document.getElementById('barre-debut'),
                finTxt = document.getElementById('barre-fin'), resteTxt = document.getElementById('barre-reste');
            for (var i = 0; i < 12; i++) {
                var a = i * Math.PI / 6, trait = document.createElementNS(SVGNS, 'line');
                trait.setAttribute('class', 'cadran-trait');
                trait.setAttribute('x1', ((i % 3 ? 84 : 76) * Math.sin(a)).toFixed(2)); trait.setAttribute('y1', (-(i % 3 ? 84 : 76) * Math.cos(a)).toFixed(2));
                trait.setAttribute('x2', (88 * Math.sin(a)).toFixed(2)); trait.setAttribute('y2', (-88 * Math.cos(a)).toFixed(2));
                graduations.appendChild(trait);
            }
            /* Couleur du cours selon la durée écoulée : bleu au début, puis vert, orange et rouge à la fin. */
            var PALETTE_DUREE = [[21, 101, 192], [46, 125, 50], [239, 108, 0], [198, 40, 40]];
            function couleurDuree(k) {
                var x = Math.min(0.9999, Math.max(0, k)) * (PALETTE_DUREE.length - 1), i = Math.floor(x), f = x - i;
                var a = PALETTE_DUREE[i], b = PALETTE_DUREE[i + 1];
                return 'rgb(' + a.map(function (v, j) { return Math.round(v + (b[j] - v) * f); }).join(',') + ')';
            }
            function maintenant() { return base + (Date.now() - t0) / 1000; }
            function hm(s) {
                s = Math.floor(s);
                return String(Math.floor(s / 3600)).padStart(2, '0') + ':' + String(Math.floor(s % 3600 / 60)).padStart(2, '0');
            }
            function aiguille(el, angle, longueur) {
                el.setAttribute('x2', (longueur * Math.sin(angle)).toFixed(2));
                el.setAttribute('y2', (-longueur * Math.cos(angle)).toFixed(2));
            }
            function dessinerHorloge() {
                if (!reglage) return;
                var t = maintenant(), debut = reglage.debut, fin = reglage.fin;
                var k = Math.min(1, Math.max(0, (t - debut) / (fin - debut)));
                horloge.style.setProperty('--horloge-c', couleurDuree(k));
                vue.style.setProperty('--halo-c', couleurDuree(k));
                if (k <= 0) secteur.setAttribute('d', '');
                else if (k >= 0.9999) secteur.setAttribute('d', 'M0,-' + R + ' A' + R + ',' + R + ' 0 1,1 0,' + R + ' A' + R + ',' + R + ' 0 1,1 0,-' + R + ' Z');
                else {
                    var fleche = k * 2 * Math.PI;
                    secteur.setAttribute('d', 'M0,0 L0,-' + R + ' A' + R + ',' + R + ' 0 ' + (k > 0.5 ? 1 : 0) + ',1 ' +
                        (R * Math.sin(fleche)).toFixed(2) + ',' + (-R * Math.cos(fleche)).toFixed(2) + ' Z');
                }
                var jour = t % 86400;
                aiguille(aiguilles.h, (jour % 43200) / 43200 * 2 * Math.PI, 50);
                aiguille(aiguilles.m, (jour % 3600) / 3600 * 2 * Math.PI, 74);
                aiguille(aiguilles.s, (jour % 60) / 60 * 2 * Math.PI, 84);
                remplie.style.width = (k * 100).toFixed(2) + '%';
                debutTxt.textContent = hm(debut);
                finTxt.textContent = hm(fin);
                document.getElementById('horloge-heure').textContent = hm(t % 86400);
                resteTxt.textContent = t < fin ? Math.ceil((fin - t) / 60) + ' min' : 'terminé';
            }
            /* Ambiance : la couleur du fond suit le moment (cours, entre les cours, soir à partir de 18 h).
               Le menu « Thème » permet d'essayer les saisons et la météo ; « Automatique » rend la main au moment. */
            var THEMES_APERCU = JSON.parse(document.getElementById('json-themes').textContent), themeCle = 'auto';
            function ambiance() {
                var jour = maintenant() % 86400;
                if (themeCle !== 'auto') { vue.dataset.ambiance = themeCle; return; }
                vue.dataset.ambiance = reglage ? 'cours' : jour >= 18 * 3600 ? 'soir' : 'entre';
            }
            function regler(debut, fin) {
                reglage = debut == null ? null : { debut: debut, fin: fin };
                horloge.hidden = !reglage;
                dessinerHorloge();
                ambiance();
            }
            function reelle() {
                var d = horloge.dataset.debut;
                regler(d ? Number(d) : null, Number(horloge.dataset.fin));
            }
            window.dashHorloge = { maintenant: maintenant, regler: regler, reelle: reelle };
            reelle();
            setInterval(dessinerHorloge, 1000);
            ambiance();
            setInterval(ambiance, 30000);
            /* Menu Thème : choix d'une ambiance, et ligne météo d'aperçu dans le bloc horloge */
            var boutonTheme = document.getElementById('theme-apercu'), listeTheme = document.getElementById('theme-liste');
            function meteoLigne(m) {
                var ligne = document.getElementById('horloge-meteo');
                ligne.hidden = !m;
                if (!m) return;
                document.getElementById('horloge-temp').textContent = m.t + ' °C';
                document.getElementById('horloge-ciel').textContent = m.ciel;
                ligne.querySelectorAll('.meteo-ico').forEach(function (el) { el.hidden = el.dataset.icone !== m.icone; });
            }
            function appliquerTheme(cle) {
                themeCle = cle;
                if (window.PlanSalle3D) PlanSalle3D.ambiance(cle);
                document.getElementById('theme-apercu-nom').textContent = THEMES_APERCU[cle].nom;
                boutonTheme.title = 'Thème de l’accueil : ' + THEMES_APERCU[cle].nom;
                listeTheme.querySelectorAll('[data-theme]').forEach(function (b) { b.setAttribute('aria-checked', b.dataset.theme === cle ? 'true' : 'false'); });
                meteoLigne(THEMES_APERCU[cle].meteo);
                ambiance();
            }
            function ouvrirMenuTheme(ouvrir) {
                listeTheme.hidden = !ouvrir;
                boutonTheme.setAttribute('aria-expanded', ouvrir ? 'true' : 'false');
                if (ouvrir) listeTheme.querySelector('[aria-checked="true"]').focus();
            }
            boutonTheme.addEventListener('click', function (e) { e.stopPropagation(); ouvrirMenuTheme(listeTheme.hidden); });
            listeTheme.addEventListener('click', function (e) {
                var option = e.target.closest('[data-theme]');
                if (!option) return;
                appliquerTheme(option.dataset.theme);
                ouvrirMenuTheme(false);
                boutonTheme.focus();
            });
            document.addEventListener('click', function (e) {
                if (!listeTheme.hidden && !document.getElementById('theme-menu').contains(e.target)) ouvrirMenuTheme(false);
            });
            document.addEventListener('keydown', function (e) {
                if (e.key === 'Escape' && !listeTheme.hidden) { ouvrirMenuTheme(false); boutonTheme.focus(); }
            });
            appliquerTheme('auto');

            /* Prochain cours : l'anneau montre le temps restant (tour par heure), le chiffre le total. */
            var compte = document.getElementById('dash-compte');
            function hms(s) {
                s = Math.floor(s);
                return [Math.floor(s / 3600), Math.floor(s % 3600 / 60), s % 60].map(function (n) { return String(n).padStart(2, '0'); }).join(':');
            }
            var compteSecteur = document.getElementById('compte-secteur'), compteReste = document.getElementById('compte-reste'), compteHeure = document.getElementById('compte-heure');
            var compteAig = { h: document.getElementById('compte-aig-h'), m: document.getElementById('compte-aig-m'), s: document.getElementById('compte-aig-s') };
            var compteGraduations = document.getElementById('compte-graduations');
            if (compteGraduations) {
                for (var g = 0; g < 12; g++) {
                    var angle = g * Math.PI / 6, trait = document.createElementNS('http://www.w3.org/2000/svg', 'line');
                    trait.setAttribute('class', 'cadran-trait');
                    trait.setAttribute('x1', ((g % 3 ? 84 : 76) * Math.sin(angle)).toFixed(2)); trait.setAttribute('y1', (-(g % 3 ? 84 : 76) * Math.cos(angle)).toFixed(2));
                    trait.setAttribute('x2', (88 * Math.sin(angle)).toFixed(2)); trait.setAttribute('y2', (-88 * Math.cos(angle)).toFixed(2));
                    compteGraduations.appendChild(trait);
                }
            }
            /* Cadran du prochain cours : aiguilles = heure actuelle ; secteur coloré = temps restant (sur 12 h, plein au-delà). */
            function dessinerCompte() {
                if (!compte) return;
                var t = maintenant(), reste = Number(compte.dataset.jours) * 86400 + Number(compte.dataset.debut) - t;
                var jour = t % 86400;
                aiguille(compteAig.h, (jour % 43200) / 43200 * 2 * Math.PI, 48);
                aiguille(compteAig.m, (jour % 3600) / 3600 * 2 * Math.PI, 70);
                aiguille(compteAig.s, (jour % 60) / 60 * 2 * Math.PI, 80);
                compteHeure.textContent = hm(jour);
                if (reste <= 0) { compteSecteur.setAttribute('d', ''); compteReste.textContent = 'en cours'; return; }
                var k = Math.min(1, reste / 43200);
                if (k >= 0.9999) compteSecteur.setAttribute('d', 'M0,-' + R + ' A' + R + ',' + R + ' 0 1,1 0,' + R + ' A' + R + ',' + R + ' 0 1,1 0,-' + R + ' Z');
                else {
                    var fleche = k * 2 * Math.PI;
                    compteSecteur.setAttribute('d', 'M0,0 L0,-' + R + ' A' + R + ',' + R + ' 0 ' + (k > 0.5 ? 1 : 0) + ',1 ' +
                        (R * Math.sin(fleche)).toFixed(2) + ',' + (-R * Math.cos(fleche)).toFixed(2) + ' Z');
                }
                compteReste.textContent = reste >= 86400 ? Math.floor(reste / 86400) + ' j ' + Math.floor(reste % 86400 / 3600) + ' h'
                    : reste >= 3600 ? Math.floor(reste / 3600) + ' h ' + String(Math.floor(reste % 3600 / 60)).padStart(2, '0') : Math.floor(reste / 60) + ' min';
            }
            dessinerCompte();
            setInterval(dessinerCompte, 1000);

            /* Alerte : une classe des cours du jour dont les noms ne sont pas chargés sur cet ordinateur. */
            var classes = JSON.parse(document.getElementById('json-classes-cours').textContent);
            function verifierNoms() {
                if (!window.CentraleNoms) return;
                var manque = classes.filter(function (c) { return Object.keys(CentraleNoms.carte(c.nom)).length === 0; });
                alerte.hidden = manque.length === 0;
                liste.replaceChildren();
                manque.forEach(function (c) {
                    var li = document.createElement('li'), lien = document.createElement('a');
                    lien.href = './?p=classe&id=' + c.id;
                    lien.innerHTML = c.html + ' <span>Charger les noms →</span>';
                    li.appendChild(lien);
                    liste.appendChild(li);
                });
            }
            window.addEventListener('load', verifierNoms);
            document.addEventListener('centrale-noms', verifierNoms);

            /* Panneau : une section est sortie de la réserve et posée dans le panneau, sans défilement. */
            function fermer() {
                if (!ouvert) return;
                rentrer(ouvert);
                ouvert = null;
                panneau.hidden = true;
            }
            function ouvrir(id, libelle) {
                var el = document.getElementById(id);
                if (!el) return;
                if (ouvert === el) { fermer(); return; }
                fermer();
                sortir(el);
                corps.appendChild(el);
                ouvert = el;
                titre.textContent = libelle;
                panneau.hidden = false;
                corps.scrollTop = 0;
                document.dispatchEvent(new Event('centrale-vue'));
            }
            document.querySelectorAll('[data-panneau]').forEach(function (b) {
                b.addEventListener('click', function () { ouvrir(b.dataset.panneau, b.dataset.titre); });
            });
            document.getElementById('dash-fermer').addEventListener('click', fermer);
            document.addEventListener('keydown', function (ev) { if (ev.key === 'Escape') fermer(); });

            /* Voir une classe : menu des plans (un par classe, salle et groupe). Les versions du plan choisi
               sont dans le sous-menu « Versions » ; chaque plan se rend à la demande (une fois). */
            var choixBouton = document.getElementById('choix-bouton'), choixListe = document.getElementById('choix-liste'), choixCourant = document.getElementById('choix-courant');
            var choixVersions = document.getElementById('choix-versions'), choixVersionsListe = document.getElementById('choix-versions-liste');
            if (choixBouton) {
                var plansClasses = JSON.parse(document.getElementById('json-plans-classes').textContent), blocs = {}, valeurCourante = null;
                var videTitre = vide.querySelector('.dash-vide-titre'), videTitreDefaut = videTitre.textContent, libelleDefaut = choixCourant.textContent;
                // un bloc de plan par classe et par version (cle « live » = plan en cours)
                function blocPour(valeur, cle, donnees) {
                    var id = valeur + ':' + cle;
                    if (!blocs[id]) {
                        var bloc = document.createElement('div');
                        bloc.className = 'ec-plan';
                        var svg = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
                        svg.setAttribute('class', 'plan-svg apercu-plan');
                        bloc.appendChild(svg);
                        document.getElementById('dash-stock').appendChild(bloc);
                        bloc._donnees = donnees;
                        if (window.PlanSalle) PlanSalle.apercu(svg, donnees);
                        blocs[id] = bloc;
                    }
                    return blocs[id];
                }
                function ajouterVersion(id, nom, cle, date, applique) {
                    var li = document.createElement('li');
                    li.setAttribute('role', 'option');
                    li.dataset.cle = id;
                    li.setAttribute('aria-selected', String(id === cle));
                    li.textContent = nom;
                    if (date) {
                        var quand = document.createElement('span');
                        quand.className = 'choix-versions-date';
                        quand.textContent = date;
                        li.appendChild(quand);
                    }
                    if (applique) {
                        var marque = document.createElement('span');
                        marque.className = 'choix-versions-applique';
                        marque.textContent = 'appliqué';
                        li.appendChild(marque);
                    }
                    choixVersionsListe.appendChild(li);
                }
                // sous-menu « Versions » : le plan en cours, puis les versions (la plus récente d'abord)
                function sousMenu(p, cle) {
                    choixVersionsListe.textContent = '';
                    choixVersions.hidden = !p.versions.length;
                    if (p.donnees && p.applique === 'live') ajouterVersion('live', 'Plan en cours', cle, '', true);
                    for (var i = p.versions.length - 1; i >= 0; i--) ajouterVersion(String(i), p.versions[i].nom, cle, p.versions[i].cree_le, p.applique === String(i));
                }
                function montrerChoix(valeur, cle) {
                    var p = plansClasses[valeur];
                    var donnees = cle === 'live' ? p.donnees : p.versions[cle].donnees;
                    choixCourant.innerHTML = p.pastille;
                    choixCourant.append(' ' + (cle === 'live' ? p.libelle : p.libelle + ' · ' + p.versions[cle].nom));
                    sousMenu(p, cle);
                    if (!donnees) {   // classe sans plan de classe posé
                        montrerPlan(null);
                        videTitre.textContent = p.classe + ' n’a pas encore de plan de classe.';
                        return;
                    }
                    montrerPlan(blocPour(valeur, cle, donnees));
                }
                /* Widget « Correction » : il suit la classe choisie (son atelier papier, son cours) ; « Voir une classe… » le remet
                   sur le cours en cours (ou le prochain). Mêmes liens et textes que le rendu PHP. */
                var corr = document.getElementById('dash-correction'), corrInitial = null;
                function majCorrection(p) {
                    if (!corr) return;
                    var lien = corr.querySelector('a.dash-presentation'), ed = corr.querySelector('details.dash-associer');
                    var f = ed && ed.querySelector('form');
                    if (!corrInitial) corrInitial = { cache: corr.hidden, href: lien.getAttribute('href'), title: lien.title, span: lien.querySelector('span').innerHTML,
                        sans: lien.classList.contains('sans-fiche'), liseré: lien.style.getPropertyValue('--liseré'), ed: ed && { cache: ed.hidden, title: ed.querySelector('summary').title, cle: f.cle.value,
                        p: f.querySelector('p').innerHTML, doc: f.doc.value } };
                    var i = corrInitial;
                    if (!p) {
                        corr.hidden = i.cache; lien.setAttribute('href', i.href); lien.title = i.title; lien.querySelector('span').innerHTML = i.span;
                        if (i.liseré) lien.style.setProperty('--liseré', i.liseré); else lien.style.removeProperty('--liseré');
                        lien.classList.toggle('sans-fiche', i.sans);
                        if (ed) { ed.hidden = i.ed.cache; ed.open = false; ed.querySelector('summary').title = i.ed.title; f.cle.value = i.ed.cle; f.querySelector('p').innerHTML = i.ed.p; f.doc.value = i.ed.doc; }
                        return;
                    }
                    var c = p.correction || {}, fi = c.fiche || {}, at = fi.atelier, esc = function (t) { var d = document.createElement('span'); d.textContent = t; return d.innerHTML; };
                    var source = at ? ({ calendrier: 'calendrier de la classe', parcours: 'parcours de la classe', plateforme: 'travail des élèves' }[at.source] || '') : '';
                    var seance = c.seance ? '&seance=' + encodeURIComponent(c.seance) : '', moment = c.moment || '';
                    var docN = fi.doc ? String(fi.doc).replace(/\.fstudio$/i, '') : '', libelle = at ? at.titre : (docN || 'choisir');
                    if (libelle.length > 70) libelle = libelle.slice(0, 69) + '…';
                    if (fi.doc) {
                        var po = fi.position, ou = po ? po.feuille + (po.total ? ', étape ' + po.etape + ' / ' + po.total : po.etape ? ', étape ' + po.etape : '') : '';
                        lien.setAttribute('href', 'appli.php/fichestudio/#presenter=' + encodeURIComponent(fi.fichier) + '&classe=' + encodeURIComponent(fi.cible) + '&lancer=correction' + seance);
                        lien.title = 'Correction papier (' + p.classe + ', ' + moment + ')' + (at ? ' · atelier courant : ' + at.titre + ' (' + source + ')' : '')
                            + ' · FicheStudio : ' + docN + (fi.devine ? ' (trouvé par son nom : ✎ pour confirmer ou changer)' : '')
                            + (ou ? ' · reprise à ' + ou : ' · depuis le début') + (fi.present ? '' : ' — ⚠ document pas encore rangé sur la Centrale (☁ Enregistrer dans FicheStudio)')
                            + ' · « Feuille d’appel » ramène ici';
                    } else {
                        lien.setAttribute('href', 'appli.php/fichestudio/#classe=' + encodeURIComponent(fi.cible || ('c' + p.classe_id)) + seance);
                        lien.title = (at ? 'Atelier courant : ' + at.titre + ' (' + source + '), sans version papier associée : ✎ pour choisir son document FicheStudio. '
                            : 'Aucun atelier courant pour cette classe. ') + 'Le bouton ouvre FicheStudio avec la classe ' + p.classe + ' (' + moment + ').';
                    }
                    lien.classList.toggle('sans-fiche', !fi.doc);
                    lien.querySelector('span').innerHTML = 'Correction ' + p.pastille + ' <small>' + esc(libelle) + '</small>' + (fi.doc ? '' : ' <em>sans fiche</em>');
                    var niv = /--niv:([^;"]+)/.exec(p.pastille || '');   // liseré de la couleur de la classe
                    if (niv) lien.style.setProperty('--liseré', niv[1]); else lien.style.removeProperty('--liseré');
                    corr.hidden = false;
                    if (ed) {
                        ed.hidden = !at; ed.open = false;
                        if (at) {
                            ed.querySelector('summary').title = 'Version papier de « ' + at.titre + ' » : choisir le document FicheStudio';
                            f.cle.value = at.cle;
                            f.querySelector('p').innerHTML = '<strong>' + esc(at.titre) + '</strong><br><span class="discret">atelier courant (' + esc(source) + ') · version papier :</span>';
                            f.doc.value = fi.doc && fi.fichier && f.doc.querySelector('option[value="' + CSS.escape(fi.fichier) + '"]') ? fi.fichier : '';
                        }
                    }
                }
                function choisir(valeur) {
                    choixListe.hidden = true;
                    choixBouton.setAttribute('aria-expanded', 'false');
                    majCorrection(valeur === '' ? null : plansClasses[valeur]);
                    if (window.SuiviDirect) SuiviDirect.suivre(valeur === '' ? null : plansClasses[valeur]);   // récap de la classe choisie
                    if (valeur === '') {
                        valeurCourante = null;
                        choixCourant.textContent = libelleDefaut;
                        choixVersions.hidden = true;
                        montrerPlan(planParDefaut());
                        videTitre.textContent = videTitreDefaut;
                        return;
                    }
                    var p = plansClasses[valeur];
                    valeurCourante = valeur;
                    montrerChoix(valeur, p.donnees || !p.versions.length ? 'live' : String(p.versions.length - 1));
                }
                window.dashPlansClasses = plansClasses;
                window.dashChoisirClasse = choisir;
                window.dashMajCorrection = majCorrection;
                choixBouton.addEventListener('click', function () {
                    var ouvrir = choixListe.hidden;
                    choixListe.hidden = !ouvrir;
                    choixBouton.setAttribute('aria-expanded', String(ouvrir));
                });
                choixListe.addEventListener('click', function (ev) {
                    var li = ev.target.closest('li[data-valeur]');
                    if (li) choisir(li.dataset.valeur);
                });
                choixVersionsListe.addEventListener('click', function (ev) {
                    var li = ev.target.closest('li[data-cle]');
                    if (li && valeurCourante !== null) montrerChoix(valeurCourante, li.dataset.cle);
                });
                document.addEventListener('click', function (ev) {
                    if (!ev.target.closest('#choix-classe')) { choixListe.hidden = true; choixBouton.setAttribute('aria-expanded', 'false'); }
                });
            }

            /* Les cours aujourd'hui : un clic sur une séance affiche son plan de classe dans la vue (la salle vide s'il n'y a pas
               d'élèves placés) ; un second clic revient au plan par défaut. La grille se replie (réglage gardé sur cet ordinateur). */
            var cjTete = document.getElementById('cj-tete'), cjCorps = document.getElementById('cj-corps');
            if (cjTete) {
                var CLE_CJ = 'centrale-cours-jour-replie', coursJour = JSON.parse(document.getElementById('json-cours-jour').textContent),
                    cjBlocs = {}, cjChoisi = null, cjTitre = vide.querySelector('.dash-vide-titre'), cjTitreDefaut = cjTitre.textContent;
                function cjReplier(replie) {
                    cjCorps.hidden = replie;
                    cjTete.setAttribute('aria-expanded', String(!replie));
                    try { localStorage.setItem(CLE_CJ, replie ? '1' : ''); } catch (e) { /* stockage bloqué */ }
                }
                try { if (localStorage.getItem(CLE_CJ) === '1') cjReplier(true); } catch (e) { /* rien */ }
                cjTete.addEventListener('click', function () { cjReplier(!cjCorps.hidden); });
                /* Autres jours de la semaine : ‹ › ou un jour (Lun → Ven) montrent sa grille ; « Aujourd'hui » y revient. */
                var cjJours = Array.prototype.slice.call(document.querySelectorAll('.cj-choix-jour')),
                    cjAuj = (cjJours.filter(function (b) { return b.classList.contains('cj-auj'); })[0] || {}).dataset;
                function cjMontrerJour(date) {
                    var b = cjJours.filter(function (x) { return x.dataset.jour === date; })[0];
                    if (!b) return;
                    cjJours.forEach(function (x) { x.setAttribute('aria-pressed', String(x === b)); });
                    document.querySelectorAll('.cj-jour').forEach(function (d) { d.hidden = d.dataset.jour !== date; });
                    document.getElementById('cj-titre').textContent = b.dataset.titre;
                    var n = document.getElementById('cj-compte');
                    n.textContent = b.dataset.n;
                    n.hidden = b.dataset.n === '0';
                    document.getElementById('cj-retour').hidden = !cjAuj || date === cjAuj.jour;
                    var i = cjJours.indexOf(b);
                    document.querySelectorAll('.cj-fleche').forEach(function (f) { f.disabled = !cjJours[i + (+f.dataset.pas)]; });
                    cjReplier(false);
                }
                document.querySelector('.cj-nav').addEventListener('click', function (ev) {
                    var b = ev.target.closest('button');
                    if (!b || b.disabled) return;
                    var actuel = cjJours.filter(function (x) { return x.getAttribute('aria-pressed') === 'true'; })[0];
                    if (b.dataset.jour) cjMontrerJour(b.dataset.jour);
                    else if (b.dataset.pas) { var v = cjJours[cjJours.indexOf(actuel) + (+b.dataset.pas)]; if (v) cjMontrerJour(v.dataset.jour); }
                    else if (b.id === 'cj-retour' && cjAuj) cjMontrerJour(cjAuj.jour);
                });
                var cjReplie = cjCorps.hidden;
                if (cjAuj) cjMontrerJour(cjAuj.jour);
                cjReplier(cjReplie);   // au chargement, la grille garde son état replié ou non
                function cjBloc(k) {
                    if (cjBlocs[k]) return cjBlocs[k];
                    var c = coursJour[k], bloc = document.createElement('div'), tete = document.createElement('div'), lien = document.createElement('a');
                    bloc.className = 'ec-plan';
                    tete.className = 'ec-sous-titre';
                    tete.textContent = (cjAuj && c.date !== cjAuj.jour ? c.jour.charAt(0).toUpperCase() + c.jour.slice(1) + ' · ' : '') + c.classe + ' · ' + c.debut + '–' + c.fin + ' · salle ' + c.salle + (c.places ? '' : ' (aucun élève placé) ');
                    lien.className = 'btn petit secondaire';
                    lien.href = c.ouvrir;
                    lien.textContent = c.places ? 'Ouvrir' : 'Placer les élèves';
                    tete.append(' ', lien);
                    var svg = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
                    svg.setAttribute('class', 'plan-svg apercu-plan');
                    bloc.append(tete, svg);
                    document.getElementById('dash-stock').appendChild(bloc);
                    if (window.PlanSalle) PlanSalle.apercu(svg, c.plan);
                    return (cjBlocs[k] = bloc);
                }
                /* Statut de la feuille de séance de chaque cours (d'après ce qui est noté, synchronisé avec la Centrale) ; un clic sur le
                   statut affiche le plan du cours et ouvre sa feuille. */
                function cjStatuts() {
                    if (!window.PlanSalle || !PlanSalle.statutFeuille) return;
                    document.querySelectorAll('.cj-statut').forEach(function (el) {
                        var c = coursJour[el.dataset.cours], st = PlanSalle.statutFeuille(c.classe_nom, c.cle, c.debut, c.fin);
                        el.hidden = !st;
                        if (!st) return;
                        el.className = 'cj-statut statut-' + st.code;
                        el.textContent = st.court;
                        el.title = 'Feuille de séance : ' + st.libelle + (c.plan ? ' · clic pour l’ouvrir' : '');
                    });
                }
                cjStatuts();
                window.dashCoursJour = coursJour;
                ['centrale-noms', 'centrale-appel'].forEach(function (n) { document.addEventListener(n, cjStatuts); });
                setInterval(cjStatuts, 60000);
                document.getElementById('cours-jour').addEventListener('click', function (ev) {
                    var st = ev.target.closest('.cj-statut');
                    if (st) {   // le statut : ouvre la feuille de ce cours
                        var bc = st.closest('.cj-cours'), cs = coursJour[bc.dataset.cours];
                        if (cs.plan) {
                            if (bc.getAttribute('aria-pressed') !== 'true') bc.click();
                            setTimeout(function () { if (window.PlanSalle) PlanSalle.feuilleSeance(cs.plan); }, 0);
                        }
                        ev.stopPropagation();
                        return;
                    }
                    var b = ev.target.closest('.cj-cours');
                    if (!b) return;
                    document.querySelectorAll('.cj-cours[aria-pressed="true"]').forEach(function (x) { x.setAttribute('aria-pressed', 'false'); });
                    cjTitre.textContent = cjTitreDefaut;
                    if (cjChoisi === b.dataset.cours) { cjChoisi = null; montrerPlan(planParDefaut()); if (window.dashMajCorrection) dashMajCorrection(null); if (window.SuiviDirect) SuiviDirect.suivre(null); return; }
                    cjChoisi = b.dataset.cours;
                    b.setAttribute('aria-pressed', 'true');
                    var c = coursJour[cjChoisi];
                    if (window.SuiviDirect) SuiviDirect.suivre(c);
                    // widget « Correction » : la classe de cette séance (son atelier papier), avec cette séance pour « Feuille d'appel »
                    var ctx = (window.dashPlansClasses || []).filter(function (p) { return p.classe_id === c.classe_id && (!c.groupe_id || !p.groupe_id || p.groupe_id === c.groupe_id); })[0];
                    if (ctx && window.dashMajCorrection) dashMajCorrection(Object.assign({}, ctx, { correction: Object.assign({}, ctx.correction, { seance: c.cle, moment: 'cours ' + (cjAuj && c.date !== cjAuj.jour ? 'du ' + c.jour + ' ' : '') + 'de ' + c.debut }) }));
                    if (c.plan) { montrerPlan(cjBloc(cjChoisi)); return; }
                    montrerPlan(null);
                    cjTitre.textContent = c.classe + ' (' + c.debut + '–' + c.fin + ') : pas de salle dans l’emploi du temps, donc pas de plan de classe.';
                });
            }

            /* Repères des élèves : légende des icônes (PlanSalle.REPERES) et bouton pour les montrer ou les cacher sur le plan. */
            var repTete = document.getElementById('reperes-tete');
            if (repTete && window.PlanSalle && PlanSalle.REPERES) {
                // deux légendes : observé en classe (PlanSalle.CLASSE), sur la plateforme (PlanSalle.REPERES)
                [['classe-legende', PlanSalle.CLASSE], ['reperes-legende', PlanSalle.REPERES]].forEach(function (x) {
                    var ul = document.getElementById(x[0]);
                    Object.keys(x[1]).forEach(function (k) {
                        var li = document.createElement('li');
                        li.append(PlanSalle.icone(x[1][k]), ' ' + x[1][k].libelle);
                        ul.appendChild(li);
                    });
                });
                var repPanneau = document.getElementById('reperes-panneau');
                repTete.addEventListener('click', function () {   // la légende se déplie à côté du bouton
                    repPanneau.hidden = !repPanneau.hidden;
                    repTete.setAttribute('aria-expanded', String(!repPanneau.hidden));
                    if (!repPanneau.hidden) repPanneau.scrollIntoView({ block: 'nearest', behavior: 'smooth' });   // menu qui défile : on montre la légende
                });
                // chaque source se montre ou se cache sur le plan (réglage gardé sur cet ordinateur)
                [['classe-afficher', 'sans-classe', 'centrale-classe-cache'], ['reperes-afficher', 'sans-reperes', 'centrale-reperes-caches'],
                 ['liens-afficher', 'sans-liens', 'centrale-liens-caches'], ['ilots-afficher', 'sans-ilots', 'centrale-ilots-caches']].forEach(function (x) {
                    var c = document.getElementById(x[0]);
                    function appliquer(cache) { document.documentElement.classList.toggle(x[1], cache); c.checked = !cache; }
                    try { appliquer(localStorage.getItem(x[2]) === '1'); } catch (e) { /* rien */ }
                    c.addEventListener('change', function () {
                        try { localStorage.setItem(x[2], c.checked ? '' : '1'); } catch (e) { /* rien */ }
                        appliquer(!c.checked);
                        document.dispatchEvent(new Event('centrale-noms'));   // les plans se redessinent
                    });
                });
            }

            // Feuille de séance : tableau de tous les élèves (appel, observations, oubli de matériel, chiffres de la plateforme) — plan.js
            var feuilleBouton = document.getElementById('feuille-bouton');
            if (feuilleBouton) feuilleBouton.addEventListener('click', function () { if (window.PlanSalle) PlanSalle.feuilleSeance(); });


            montrerPlan(planParDefaut());

            /* Retour de FicheStudio (bouton « Feuille d'appel ») : #feuille=c<classe>[g<groupe>][&seance=AAAA-MM-JJ HH:MM]
               rouvre la feuille de séance de ce cours (sinon du cours du jour de cette classe, sinon de la classe). */
            function feuilleDepuisAdresse(adresse) {
                var m = (typeof adresse === 'string' ? adresse : location.hash).match(/^#feuille=c(\d+)(?:g(\d+))?(?:&seance=([^&]*))?/);
                if (!m || !window.PlanSalle) return;
                if (typeof adresse !== 'string') history.replaceState(history.state, '', location.pathname + location.search);
                var cid = +m[1], gid = +(m[2] || 0), seance = m[3] ? decodeURIComponent(m[3]) : '';
                var cj = window.dashCoursJour || {}, ks = Object.keys(cj).filter(function (k) { return cj[k].plan && cj[k].classe_id === cid && cj[k].groupe_id === gid; });
                if (!ks.length) ks = Object.keys(cj).filter(function (k) { return cj[k].plan && cj[k].classe_id === cid; });
                var heure = new Date().toTimeString().slice(0, 5), cle_aujourdhui = <?= json_encode($aujourdhui) ?>;
                var kAuj = ks.filter(function (x) { return cj[x].cle.slice(0, 10) === cle_aujourdhui; });   // autres jours : seulement la séance demandée
                var k = ks.filter(function (x) { return cj[x].cle === seance; })[0];
                ks = kAuj;
                k = k !== undefined ? k : ks.filter(function (x) { return cj[x].debut <= heure && heure <= cj[x].fin; })[0] || ks[ks.length - 1];
                if (k !== undefined) {
                    var bc = document.querySelector('.cj-cours[data-cours="' + k + '"]');
                    if (bc && window.dashCoursJour && cj[k].date) { var bj = document.querySelector('.cj-choix-jour[data-jour="' + cj[k].date + '"]'); if (bj) bj.click(); }
                    if (bc && bc.getAttribute('aria-pressed') !== 'true') bc.click();
                    PlanSalle.feuilleSeance(cj[k].plan);
                    return;
                }
                var pc = window.dashPlansClasses || [], v = -1;
                pc.forEach(function (p, i) { if (v < 0 && p.donnees && p.donnees.classe_id === cid && (p.donnees.groupe_id || 0) === gid) v = i; });
                pc.forEach(function (p, i) { if (v < 0 && p.donnees && p.donnees.classe_id === cid) v = i; });
                if (v >= 0 && window.dashChoisirClasse) { window.dashChoisirClasse(String(v)); PlanSalle.feuilleSeance(pc[v].donnees); }
            }
            feuilleDepuisAdresse();
            window.addEventListener('hashchange', function () { feuilleDepuisAdresse(); });

            /* FicheStudio par-dessus l'accueil : « Correction » (et les liens de la feuille de séance) ouvrent FicheStudio dans un
               cadre plein écran, chargé une seule fois ; « Feuille d'appel » le cache et rouvre la feuille de séance, sans recharger
               ni l'accueil ni FicheStudio. Le plein écran est retenu (sur cet ordinateur) : quitté au retour à la feuille d'appel,
               remis en revenant à la correction. Précédent / Suivant du navigateur ferment / rouvrent le cadre. */
            var cadre = null, CLE_PE = 'centrale-correction-plein-ecran', ignorerRetour = false;
            function cadreOuvert() { return !!cadre && !cadre.hidden; }
            function montrerCadre(adresse) {
                var nouveau = !cadre;
                if (nouveau) {
                    cadre = document.createElement('iframe');
                    cadre.id = 'cadre-fichestudio';
                    cadre.title = 'FicheStudio';
                    cadre.setAttribute('allow', 'fullscreen');
                    cadre.src = adresse;   // premier chargement : pas d'entrée dans l'historique
                    cadre.addEventListener('load', function () {
                        // ancien FicheStudio qui revient à l'accueil dans le cadre : on referme le cadre et on suit son adresse
                        try {
                            var l = cadre.contentWindow.location;
                            if (!/\/appli\.php\//.test(l.pathname)) { var h = l.hash; cadre.remove(); cadre = null; fermerCadre(h); }
                        } catch (e) { /* autre origine : rien */ }
                    });
                    document.body.appendChild(cadre);
                }
                if (adresse && !nouveau) {
                    try { cadre.contentWindow.location.replace(new URL(adresse, location.href).href); }   // FicheStudio déjà ouvert : hashchange
                    catch (e) { cadre.src = adresse; }
                }
                cadre.hidden = false;
                document.body.classList.add('fichestudio-ouvert');
                try { if (localStorage.getItem(CLE_PE) === '1' && !document.fullscreenElement) cadre.requestFullscreen().catch(function () {}); } catch (e) { /* rien */ }
                cadre.focus();
            }
            function fermerCadre(adresse) {
                try { localStorage.setItem(CLE_PE, document.fullscreenElement ? '1' : ''); } catch (e) { /* rien */ }
                if (document.fullscreenElement) document.exitFullscreen().catch(function () {});
                if (cadre) cadre.hidden = true;
                document.body.classList.remove('fichestudio-ouvert');
                document.dispatchEvent(new Event('centrale-vue'));   // la salle 3D se redessine (elle était cachée)
                if (adresse) feuilleDepuisAdresse(adresse);
            }
            window.centraleFicheStudio = {
                /** Appelé par FicheStudio (bouton « Feuille d'appel ») : adresse = « #feuille=c<classe>[g<groupe>][&seance=…] ». */
                retour: function (adresse) {
                    fermerCadre(adresse || '');
                    if (history.state && history.state.correction) { ignorerRetour = true; history.back(); }
                }
            };
            document.addEventListener('click', function (ev) {
                var a = ev.target.closest && ev.target.closest('a[href^="appli.php/fichestudio/#"]');
                if (!a || a.target || ev.button || ev.metaKey || ev.ctrlKey || ev.shiftKey || ev.altKey) return;
                ev.preventDefault();
                montrerCadre(a.getAttribute('href'));
                if (!(history.state && history.state.correction)) history.pushState({ correction: 1 }, '', location.pathname + location.search);
            }, true);
            window.addEventListener('popstate', function (ev) {
                if (ignorerRetour) { ignorerRetour = false; return; }
                if (ev.state && ev.state.correction) { if (cadre && !cadreOuvert()) montrerCadre(''); }   // Suivant : on y retourne
                else if (cadreOuvert()) fermerCadre('');   // Précédent : retour à l'accueil
            });
        })();
        </script>
        <?php script_direct(); ?>
    </main>
    <?php
    pied();
}

/** « Aujourd'hui », « Demain », « Jeudi 5 nov. » */
function quand_seance(string $date, string $aujourdhui): string
{
    if ($date === $aujourdhui) {
        return 'Aujourd’hui';
    }
    if ($date === ajouter_jours($aujourdhui, 1)) {
        return 'Demain';
    }
    return date_lisible($date);
}

/** Semaine de cours, tous établissements : une colonne par jour, les cours placés à leur heure réelle. */
function section_calendrier(string $lundi, array $sem, array $etabs, string $aujourdhui, string $heure): void
{
    $nb = $sem['samedi'] ? 6 : 5;
    $jours = array_map(fn($i) => ajouter_jours($lundi, $i), range(0, $nb - 1));
    // Plage horaire : du premier au dernier créneau de tous les établissements, à l'heure pleine
    $bornes = db()->query('SELECT MIN(debut), MAX(fin) FROM creneaux')->fetch(PDO::FETCH_NUM);
    $debut = (int) floor(minutes($bornes[0] ?: '08:00') / 60) * 60;
    $fin = (int) ceil(minutes($bornes[1] ?: '17:30') / 60) * 60;
    $duree = max(60, $fin - $debut);
    $px = 1.05;   // pixels par minute
    $par_jour = [];
    foreach ($sem['seances'] as $s) {
        $par_jour[$s['date']][] = $s;
    }
    $ab = [];
    foreach ($etabs as $e) {
        if ($e['ab_actif'] && ($x = semaine_ab($e, $lundi)) !== '') {
            $ab[] = h($e['nom']) . ' : semaine ' . h($x);
        }
    }
    ?>
    <section class="carte calendrier" id="calendrier">
        <div class="titre-section">
            <h2>Semaine du <?= h(date_lisible($lundi, false)) ?></h2>
            <div class="boutons">
                <a class="btn petit secondaire" href="./?semaine=<?= h(ajouter_jours($lundi, -7)) ?>#calendrier" aria-label="Semaine précédente">◀</a>
                <?php if ($lundi !== lundi_de($aujourdhui)): ?><a class="btn petit secondaire" href="./#calendrier">Cette semaine</a><?php endif; ?>
                <a class="btn petit secondaire" href="./?semaine=<?= h(ajouter_jours($lundi, 7)) ?>#calendrier" aria-label="Semaine suivante">▶</a>
                <a class="btn petit secondaire" href="./?p=edt">Modifier l’emploi du temps</a>
            </div>
        </div>
        <p class="legende-etabs">
            <?php foreach ($etabs as $e): ?>
                <span><span class="puce-etab" style="--etab:<?= h(couleur_etablissement((int) $e['id'])) ?>"></span><?= h($e['nom']) ?></span>
            <?php endforeach; ?>
            <?php if ($ab): ?><span class="discret"><?= implode(' · ', $ab) ?></span><?php endif; ?>
        </p>
        <div class="cal" style="--jours:<?= $nb ?>;--hauteur:<?= (int) round($duree * $px) ?>px">
            <div class="cal-heures">
                <?php for ($m = $debut; $m <= $fin; $m += 60): ?>
                    <span style="top:<?= round(($m - $debut) * $px) ?>px"><?= sprintf('%02dh', intdiv($m, 60)) ?></span>
                <?php endfor; ?>
            </div>
            <?php foreach ($jours as $d):
                $vac = $sem['vacances'][$d] ?? [];
                $tout_vac = $vac && count($vac) === count($etabs); ?>
                <div class="cal-jour<?= $d === $aujourdhui ? ' aujourdhui' : '' ?><?= $tout_vac ? ' vacances' : '' ?>">
                    <div class="cal-tete"><?= h(JOURS_COURTS[jour_semaine($d)]) ?> <strong><?= (int) substr($d, 8, 2) ?></strong></div>
                    <div class="cal-corps">
                        <?php for ($m = $debut; $m <= $fin; $m += 60): ?><i class="ligne" style="top:<?= round(($m - $debut) * $px) ?>px"></i><?php endfor; ?>
                        <?php if ($vac): ?>
                            <div class="cal-vacances"><?= h(implode(' · ', array_unique($vac))) ?><?= !$tout_vac ? '<br><small>' . h(implode(', ', array_map(fn($id) => etablissement_par_id($id)['nom'] ?? '', array_keys($vac)))) . '</small>' : '' ?></div>
                        <?php endif; ?>
                        <?php if ($d === $aujourdhui && minutes($heure) >= $debut && minutes($heure) <= $fin): ?>
                            <i class="maintenant" style="top:<?= round((minutes($heure) - $debut) * $px) ?>px"></i>
                        <?php endif; ?>
                        <?php
                        // Cours qui se chevauchent (deux établissements, ou une classe et un groupe) : côte à côte
                        $liste = $par_jour[$d] ?? [];
                        $voies = [];
                        foreach ($liste as $k => $s) {
                            $v = 0;
                            while (isset($voies[$v]) && $voies[$v] > minutes($s['debut'])) {
                                $v++;
                            }
                            $voies[$v] = minutes($s['fin']);
                            $liste[$k]['voie'] = $v;
                        }
                        $nb_voies = max(1, count($voies));
                        foreach ($liste as $s):
                            $haut = (minutes($s['debut']) - $debut) * $px;
                            $h = max(22, (minutes($s['fin']) - minutes($s['debut'])) * $px - 2); ?>
                            <a class="cal-cours st-<?= h($s['statut']) ?>" style="top:<?= round($haut) ?>px;height:<?= round($h) ?>px;--etab:<?= h(couleur_etablissement($s['etablissement_id'])) ?>;left:calc(<?= $s['voie'] ?> * 100% / <?= $nb_voies ?>);width:calc(100% / <?= $nb_voies ?> - 3px)"
                               href="./?p=edt&etab=<?= (int) $s['etablissement_id'] ?>&semaine=<?= h($lundi) ?>&seance=<?= h($s['cle']) ?>#panneau"
                               title="<?= h($s['classe'] . ' · ' . $s['debut'] . '–' . $s['fin'] . ($s['salle'] ? ' · ' . $s['salle'] : '') . ' · ' . $s['etablissement'] . ($s['statut'] === 'annule' ? ' · ANNULÉ' : '') . ($s['note'] ? ' — ' . $s['note'] : '')) ?>">
                                <?= pastille_classe($s['classe_id'], groupe_seance($s)) ?>
                                <span class="heure"><?= h($s['debut']) ?></span>
                                <?php if ($s['salle']): ?><span class="salle"><?= h($s['salle']) ?></span><?php endif; ?>
                                <?php if ($s['statut'] === 'annule'): ?><em>Annulé</em><?php elseif ($s['statut'] !== 'normal'): ?><em><?= $s['statut'] === 'ajoute' ? 'Ajouté' : 'Modifié' ?></em><?php endif; ?>
                            </a>
                        <?php endforeach; ?>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
    </section>
    <?php
}

/** Récapitulatif des connexions : maintenant, aujourd'hui, sur 7 jours, par classe, par atelier, les dernières. */
function section_connexions_accueil(): void
{
    $pdo = db();
    $minuit = (new DateTimeImmutable('today', fuseau()))->getTimestamp();
    $q = fn(string $sql, array $p = []) => (function () use ($pdo, $sql, $p) { $st = $pdo->prepare($sql); $st->execute($p); return $st; })();
    $hors = sql_hors_simules('eleve_id');   // les classes simulées ne comptent pas
    $heure = (int) $q('SELECT COUNT(DISTINCT eleve_id) FROM connexions WHERE ts >= ?' . $hors, [time() - 3600])->fetchColumn();
    $jour = (int) $q('SELECT COUNT(DISTINCT eleve_id) FROM connexions WHERE ts >= ?' . $hors, [$minuit])->fetchColumn();
    $sessions = (int) $q('SELECT COUNT(*) FROM sessions WHERE expire > ?' . $hors, [time()])->fetchColumn();
    $semaine = (int) $q('SELECT COUNT(DISTINCT eleve_id) FROM connexions WHERE ts >= ?' . $hors, [$minuit - 6 * 86400])->fetchColumn();
    $total = (int) $pdo->query('SELECT COUNT(*) FROM eleves WHERE actif = 1' . sql_hors_simules('id'))->fetchColumn();
    // 7 derniers jours : élèves différents par jour
    $jours = [];
    for ($i = 6; $i >= 0; $i--) {
        $a = $minuit - $i * 86400;
        $jours[] = ['date' => date('Y-m-d', $a), 'n' => (int) $q('SELECT COUNT(DISTINCT eleve_id) FROM connexions WHERE ts >= ? AND ts < ?' . $hors, [$a, $a + 86400])->fetchColumn()];
    }
    $max = max(1, ...array_column($jours, 'n'));
    $classes = $q('SELECT c.id, c.nom, c.etablissement_id, COUNT(DISTINCT x.eleve_id) AS n,
                       (SELECT COUNT(*) FROM eleves e2 WHERE e2.classe_id = c.id AND e2.actif = 1) AS total
                   FROM connexions x JOIN eleves e ON e.id = x.eleve_id JOIN classes c ON c.id = e.classe_id
                   WHERE x.ts >= ?' . sql_hors_simules('x.eleve_id') . ' GROUP BY c.id ORDER BY n DESC, c.nom', [$minuit - 6 * 86400])->fetchAll();
    $apps = $q('SELECT x.app, COUNT(DISTINCT x.eleve_id) AS n, COUNT(*) AS ouvertures, a.nom, a.icone
                FROM connexions x LEFT JOIN ateliers a ON a.app = x.app WHERE x.ts >= ?' . sql_hors_simules('x.eleve_id') . ' GROUP BY x.app ORDER BY n DESC', [$minuit - 6 * 86400])->fetchAll();
    $dernieres = $pdo->query('SELECT x.ts, x.app, x.moyen, x.origine, e.etiquette, e.surnom, c.id AS classe_id, c.nom AS classe
                              FROM connexions x JOIN eleves e ON e.id = x.eleve_id JOIN classes c ON c.id = e.classe_id
                              WHERE 1 = 1' . sql_hors_simules('x.eleve_id') . ' ORDER BY x.ts DESC LIMIT 10')->fetchAll();
    ?>
    <section class="carte" id="connexions">
        <h2>Connexions des élèves</h2>
        <div class="chiffres">
            <div><strong><?= $heure ?></strong><span>depuis une heure</span></div>
            <div><strong><?= $jour ?></strong><span>aujourd’hui</span></div>
            <div><strong><?= $semaine ?><small> / <?= $total ?></small></strong><span>sur 7 jours</span></div>
            <div><strong><?= $sessions ?></strong><span>session<?= $sessions > 1 ? 's' : '' ?> ouverte<?= $sessions > 1 ? 's' : '' ?></span></div>
        </div>
        <div class="histo" role="img" aria-label="Élèves connectés chaque jour sur 7 jours">
            <?php foreach ($jours as $j): ?>
                <div class="histo-barre" title="<?= h(date_lisible($j['date'])) ?> : <?= $j['n'] ?> élève<?= $j['n'] > 1 ? 's' : '' ?>">
                    <span class="valeur"><?= $j['n'] ?: '' ?></span>
                    <i style="height:<?= round($j['n'] / $max * 100) ?>%"></i>
                    <span class="jour"><?= h(JOURS_COURTS[jour_semaine($j['date'])] ?? 'Dim') ?></span>
                </div>
            <?php endforeach; ?>
        </div>
        <?php if ($classes): ?>
            <h3>Par classe (7 jours)</h3>
            <ul class="par-classe">
                <?php foreach ($classes as $c): $pct = $c['total'] ? round($c['n'] / $c['total'] * 100) : 0; ?>
                    <li><a href="./?p=classe&id=<?= (int) $c['id'] ?>"><?= pastille_classe($c) ?></a>
                        <span class="jauge-classe"><i style="width:<?= $pct ?>%"></i></span>
                        <span class="discret"><?= (int) $c['n'] ?> / <?= (int) $c['total'] ?></span></li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>
        <?php if ($apps): ?>
            <h3>Par atelier (7 jours)</h3>
            <p class="par-atelier">
                <?php foreach ($apps as $a): ?>
                    <span><?= icone_app((string) $a['app'], $a['icone']) ?> <?= h($a['nom'] ?: $a['app']) ?> <strong><?= (int) $a['n'] ?></strong> élève<?= $a['n'] > 1 ? 's' : '' ?></span>
                <?php endforeach; ?>
            </p>
        <?php endif; ?>
        <h3>Dernières connexions</h3>
        <?php if (!$dernieres): ?>
            <p class="vide">Aucune connexion pour l’instant.</p>
        <?php else: ?>
            <table class="dernieres">
                <tbody>
                <?php foreach ($dernieres as $x): ?>
                    <tr>
                        <td class="discret"><?= h(quand((int) $x['ts'])) ?></td>
                        <td><?= pastille_classe((int) $x['classe_id']) ?> <span class="numero"><?= h($x['etiquette']) ?></span> <?= nom_eleve($x['classe'], $x['etiquette']) ?></td>
                        <td><?= h($x['app'] === 'portail' ? 'Portail' : $x['app']) ?> <span class="discret"><?= h($x['moyen'] === 'code' ? 'avec son code' : 'depuis le portail') ?></span></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        <?php endif; ?>
    </section>
    <?php
}
