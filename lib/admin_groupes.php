<?php
/**
 * Centrale élèves — groupes d'une classe (demi-groupes GR1 / GR2…).
 * Un élève appartient à un groupe au plus. Les cours de l'emploi du temps et les plans de classe
 * peuvent viser un groupe ; le suivi peut être filtré par groupe.
 */
declare(strict_types=1);

function nom_groupe_valide(string $nom): bool
{
    return (bool) preg_match('/^[\p{L}0-9 _-]{1,20}$/u', $nom);
}

function action_groupes(string $action): bool
{
    if (in_array($action, ['equipes_former', 'equipes_ilots', 'equipes_roles', 'equipe_ajouter', 'equipe_renommer', 'equipe_supprimer', 'equipes_supprimer', 'equipes_repartir'], true)) {
        action_equipes($action);
    }
    if (!in_array($action, ['groupes_creer', 'groupe_ajouter', 'groupe_renommer', 'groupe_supprimer', 'groupes_repartir'], true)) {
        return false;
    }
    $pdo = db();
    $classe_id = (int) ($_POST['classe_id'] ?? 0);
    $retour = './?p=classe&id=' . $classe_id . '#groupes';
    if (!classe_par_id($classe_id)) {
        rediriger('./?p=classes');
    }
    $groupes = groupes_de($classe_id);
    $groupe = null;
    foreach ($groupes as $g) {
        if ((int) $g['id'] === (int) ($_POST['groupe_id'] ?? 0)) {
            $groupe = $g;
        }
    }
    $ajouter = function (string $nom, int $ordre) use ($pdo, $classe_id): void {
        $pdo->prepare('INSERT INTO groupes (classe_id, nom, ordre) VALUES (?, ?, ?)')->execute([$classe_id, $nom, $ordre]);
    };

    switch ($action) {
        case 'groupes_creer':
            if (!$groupes) {
                $ajouter('GR1', 1);
                $ajouter('GR2', 2);
                flash('Classe divisée en deux groupes, GR1 et GR2. Répartissez maintenant les élèves.');
            }
            break;

        case 'groupe_ajouter':
            $noms = array_map(fn($g) => mb_strtoupper($g['nom']), $groupes);
            for ($n = count($groupes) + 1; in_array('GR' . $n, $noms, true); $n++);
            $ajouter('GR' . $n, count($groupes) + 1);
            flash("Groupe GR$n ajouté.");
            break;

        case 'groupe_renommer':
            $nom = trim(preg_replace('/\s+/u', ' ', (string) ($_POST['nom'] ?? '')) ?? '');
            if (!$groupe) {
                break;
            }
            if (!nom_groupe_valide($nom)) {
                flash('Nom de groupe invalide (1 à 20 lettres, chiffres, espaces, - ou _).', 'err');
                break;
            }
            foreach ($groupes as $g) {
                if ((int) $g['id'] !== (int) $groupe['id'] && mb_strtolower($g['nom']) === mb_strtolower($nom)) {
                    flash("La classe a déjà un groupe « $nom ».", 'err');
                    break 2;
                }
            }
            $pdo->prepare('UPDATE groupes SET nom = ? WHERE id = ?')->execute([$nom, $groupe['id']]);
            flash("Groupe renommé en « $nom ».");
            break;

        case 'groupe_supprimer':
            if ($groupe) {
                $pdo->prepare('DELETE FROM placements WHERE groupe_id = ?')->execute([$groupe['id']]);
                // activités proposées au groupe : elles passent à la classe entière
                $pdo->prepare('UPDATE OR IGNORE propositions SET groupe_id = 0 WHERE groupe_id = ?')->execute([$groupe['id']]);
                $pdo->prepare('DELETE FROM propositions WHERE groupe_id = ?')->execute([$groupe['id']]);
                $pdo->prepare('DELETE FROM groupes WHERE id = ?')->execute([$groupe['id']]);   // élèves et cours : groupe retiré
                flash("Groupe « {$groupe['nom']} » supprimé. Ses élèves n'ont plus de groupe ; ses cours sont maintenant ceux de la classe entière.");
            }
            break;

        case 'groupes_repartir':
            $ids = array_map(fn($g) => (int) $g['id'], $groupes);
            $st = $pdo->prepare('SELECT id FROM eleves WHERE classe_id = ?');
            $st->execute([$classe_id]);
            $maj = $pdo->prepare('UPDATE eleves SET groupe_id = ? WHERE id = ?');
            $pdo->beginTransaction();
            foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $eid) {
                $gid = (int) ($_POST['g-' . $eid] ?? 0);
                $maj->execute([in_array($gid, $ids, true) ? $gid : null, $eid]);
            }
            // Un élève qui change de groupe quitte le plan de classe de son ancien groupe
            $pdo->prepare('DELETE FROM placements WHERE classe_id = ? AND groupe_id <> 0
                           AND groupe_id <> COALESCE((SELECT groupe_id FROM eleves WHERE eleves.id = placements.eleve_id), -1)')->execute([$classe_id]);
            $pdo->commit();
            $resume = implode(', ', array_map(fn($g) => $g['nom'] . ' : ' . groupe_effectif((int) $g['id']), groupes_de($classe_id)));
            flash('Répartition enregistrée (' . $resume . ').');
            break;
    }
    rediriger($retour);
}

function groupe_effectif(int $gid): int
{
    $st = db()->prepare('SELECT COUNT(*) FROM eleves WHERE groupe_id = ?');
    $st->execute([$gid]);
    return (int) $st->fetchColumn();
}

/** Section « Groupes » de la page d'une classe. */
function section_groupes_classe(array $classe, array $eleves): void
{
    $id = (int) $classe['id'];
    $groupes = groupes_de($id);
    $sans = count(array_filter($eleves, fn($e) => $e['groupe_id'] === null));
    ?>
    <section id="groupes">
        <div class="titre-section">
            <h2>Groupes</h2>
            <?php if ($groupes): ?><?= bouton('groupe_ajouter', 'Ajouter un groupe', ['classe_id' => $id], 'secondaire') ?><?php endif; ?>
        </div>
        <?php if (!$groupes): ?>
            <p class="aide">Pour une classe en demi-groupes : chaque élève est placé dans un groupe. L'emploi du temps,
                les plans de classe et le suivi peuvent ensuite être faits par groupe.</p>
            <?= bouton('groupes_creer', 'Diviser la classe en deux groupes (GR1 et GR2)', ['classe_id' => $id]) ?>
        <?php else: ?>
            <div class="groupes-liste">
                <?php foreach ($groupes as $g): ?>
                    <div class="groupe-carte">
                        <form method="post" class="en-ligne">
                            <?= csrf() ?>
                            <input type="hidden" name="action" value="groupe_renommer">
                            <input type="hidden" name="classe_id" value="<?= $id ?>">
                            <input type="hidden" name="groupe_id" value="<?= (int) $g['id'] ?>">
                            <input name="nom" value="<?= h($g['nom']) ?>" maxlength="20" required aria-label="Nom du groupe">
                            <button class="petit secondaire">Renommer</button>
                        </form>
                        <span class="effectif"><?= (int) $g['nb'] ?> élève<?= $g['nb'] > 1 ? 's' : '' ?></span>
                        <?= bouton('groupe_supprimer', 'Supprimer', ['classe_id' => $id, 'groupe_id' => $g['id']], 'danger',
                            "Supprimer le groupe {$g['nom']} ? Ses élèves n'auront plus de groupe ; ses cours deviendront des cours de la classe entière.") ?>
                    </div>
                <?php endforeach; ?>
            </div>
            <?php if ($eleves): ?>
                <details class="carte repartition" <?= $sans ? 'open' : '' ?>>
                <summary><?= $sans ? 'Répartition des élèves' : 'Modifier la répartition des élèves' ?></summary>
                <form method="post" id="form-groupes">
                    <?= csrf() ?>
                    <input type="hidden" name="action" value="groupes_repartir">
                    <input type="hidden" name="classe_id" value="<?= $id ?>">
                    <div class="ligne-actions">
                        <button type="button" class="secondaire" id="groupes-auto">Répartir par ordre alphabétique</button>
                        <button>Enregistrer la répartition</button>
                        <span class="aide" id="groupes-info" role="status"><?= $sans ? $sans . ' élève' . ($sans > 1 ? 's' : '') . ' sans groupe.' : '' ?></span>
                    </div>
                    <div class="defile"><table class="table-groupes">
                        <thead><tr><th>N°</th><th>Nom (sur cet ordinateur)</th>
                            <?php foreach ($groupes as $g): ?><th class="col-groupe"><?= h($g['nom']) ?> <span class="compte-groupe" data-groupe="<?= (int) $g['id'] ?>"></span></th><?php endforeach; ?>
                            <th class="col-groupe">Aucun <span class="compte-groupe" data-groupe="0"></span></th></tr></thead>
                        <tbody>
                        <?php foreach ($eleves as $e): ?>
                            <tr data-numero="<?= h($e['etiquette']) ?>">
                                <td class="numero"><?= h($e['etiquette']) ?></td>
                                <td><?= nom_eleve($classe['nom'], $e['etiquette']) ?></td>
                                <?php foreach ([...array_map(fn($g) => (int) $g['id'], $groupes), 0] as $gid): ?>
                                    <td class="col-groupe"><input type="radio" name="g-<?= (int) $e['id'] ?>" value="<?= $gid ?>"
                                        aria-label="<?= h($e['etiquette']) ?> : <?= $gid ? h(array_column($groupes, 'nom', 'id')[$gid]) : 'aucun groupe' ?>"
                                        <?= (int) ($e['groupe_id'] ?? 0) === $gid ? 'checked' : '' ?>></td>
                                <?php endforeach; ?>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table></div>
                </form>
                </details>
            <?php endif; ?>
        <?php endif; ?>
    </section>
    <?php
}


/* ======================================================================
   Équipes (pour les ateliers en équipe) : un élève est dans une équipe au plus.
   ====================================================================== */

function equipes_de(int $classe_id): array
{
    $st = db()->prepare('SELECT q.*, (SELECT COUNT(*) FROM eleves e WHERE e.equipe_id = q.id) AS nb FROM equipes q
                         WHERE q.classe_id = ? AND q.archivee = 0 ORDER BY q.ordre, q.id');
    $st->execute([$classe_id]);
    return $st->fetchAll();
}

/** Anciennes équipes de la classe (refaites alors que leur dossier avait du travail), la plus récente d'abord. */
function equipes_anciennes_de(int $classe_id): array
{
    $st = db()->prepare('SELECT * FROM equipes WHERE classe_id = ? AND archivee > 0 ORDER BY archivee DESC, ordre, id');
    $st->execute([$classe_id]);
    return $st->fetchAll();
}

/* ---------- Îlots du plan de classe ---------- */

/** Rectangle d'un objet du plan, tel qu'il est dessiné (largeur et hauteur échangées s'il est tourné d'un quart de tour). */
function rect_objet_plan(array $o): array
{
    $tourne = in_array((int) ($o['r'] ?? 0), [90, 270], true);
    $l = (float) ($o['l'] ?? 1);
    $h = (float) ($o['h'] ?? 1);
    return ['x' => (float) ($o['x'] ?? 0), 'y' => (float) ($o['y'] ?? 0), 'w' => $tourne ? $h : $l, 'h' => $tourne ? $l : $h];
}

/** Distance entre deux rectangles (0 s'ils se touchent ou se chevauchent). */
function distance_rects(array $a, array $b): float
{
    $dx = max(0.0, max($a['x'], $b['x']) - min($a['x'] + $a['w'], $b['x'] + $b['w']));
    $dy = max(0.0, max($a['y'], $b['y']) - min($a['y'] + $a['h'], $b['y'] + $b['h']));
    return sqrt($dx * $dx + $dy * $dy);
}

/**
 * Îlots d'un plan de salle : les tables (et paillasses) qui se touchent forment un îlot ; chaque place d'élève va à
 * l'îlot de la table la plus proche (à moins d'un carreau). Les places loin de toute table (rangée d'ordinateurs…)
 * forment leurs propres îlots, par places voisines.
 * Un numéro choisi à la main (champ « ilot » d'une place, d'une table ou d'une paillasse, peint sur le plan) l'emporte :
 * place > sa table > les autres tables de l'îlot calculé. Les îlots restants gardent leur rang de haut en bas puis de
 * gauche à droite (un rang déjà peint ailleurs : un numéro neuf). Même calcul que ilotsDuPlan (public/admin/plan.js) : les garder ensemble.
 * Renvoie [identifiant de place => numéro d'îlot (1, 2…)].
 */
function ilots_du_plan(array $plan): array
{
    $tables = [];   // [rect, îlot manuel]
    $places = [];   // id => [rect, îlot manuel]
    foreach ($plan['objets'] ?? [] as $o) {
        $manuel = (int) ($o['ilot'] ?? 0) < 0 ? -1 : max(0, (int) ($o['ilot'] ?? 0));   // -1 : hors îlot
        if (in_array($o['type'] ?? '', ['table', 'paillasse'], true)) {
            $tables[] = [rect_objet_plan($o), $manuel];
        } elseif (($o['type'] ?? '') === 'place' && isset($o['id'])) {
            $places[(string) $o['id']] = [rect_objet_plan($o), $manuel];
        }
    }
    // Regroupement (union-find) : d'abord les tables entre elles…
    $parent = [];
    $racine = function (string $k) use (&$parent, &$racine): string {
        return $parent[$k] === $k ? $k : ($parent[$k] = $racine($parent[$k]));
    };
    $unir = function (string $a, string $b) use (&$parent, $racine): void {
        $parent[$racine($a)] = $racine($b);
    };
    foreach ($tables as $i => $t) {
        $parent['t' . $i] = 't' . $i;
    }
    foreach ($tables as $i => $a) {
        foreach ($tables as $j => $b) {
            if ($j > $i && distance_rects($a[0], $b[0]) <= 0.15) {
                $unir('t' . $i, 't' . $j);
            }
        }
    }
    // … puis chaque place à sa table la plus proche, ou aux places voisines si aucune table n'est près d'elle
    $seules = [];
    $table_de = [];
    foreach ($places as $id => [$r]) {
        $parent['p' . $id] = 'p' . $id;
        $meilleure = null;
        $dmin = 1.0;
        foreach ($tables as $i => $t) {
            $d = distance_rects($r, $t[0]);
            if ($d <= $dmin) {
                [$dmin, $meilleure] = [$d, $i];
            }
        }
        if ($meilleure !== null) {
            $unir('p' . $id, 't' . $meilleure);
            $table_de[$id] = $meilleure;
        } else {
            $seules[$id] = $r;
        }
    }
    foreach ($seules as $a => $ra) {
        foreach ($seules as $b => $rb) {
            if ((string) $a < (string) $b && distance_rects($ra, $rb) <= 0.3) {
                $unir('p' . $a, 'p' . $b);
            }
        }
    }
    // Numéros choisis à la main : la place, sinon sa table, sinon le plus petit numéro des tables de son îlot
    $force = [];   // racine => numéro
    foreach ($tables as $i => $t) {
        if ($t[1] > 0) {
            $k = $racine('t' . $i);
            $force[$k] = isset($force[$k]) ? min($force[$k], $t[1]) : $t[1];
        }
    }
    $res = [];
    foreach ($places as $id => [$r, $manuel]) {
        $n = $manuel ?: (isset($table_de[$id]) ? $tables[$table_de[$id]][1] : 0) ?: ($force[$racine('p' . $id)] ?? 0);
        if ($n) {
            $res[(string) $id] = $n;
        }
    }
    // Les autres gardent leur rang (centre de chaque îlot, toutes ses places comptent : de haut en bas puis de gauche à
    // droite), pour que peindre un îlot ne renumérote pas les voisins. Rang déjà peint ailleurs : un numéro neuf, après tous.
    $centres = [];
    $restants = [];
    foreach ($places as $id => [$r]) {
        $k = $racine('p' . $id);
        $centres[$k][] = [$r['x'] + $r['w'] / 2, $r['y'] + $r['h'] / 2];
        if (!isset($res[(string) $id])) {
            $restants[$k] = true;
        }
    }
    $ordre = [];
    foreach ($centres as $k => $pts) {
        $ordre[$k] = [round(array_sum(array_column($pts, 1)) / count($pts)), array_sum(array_column($pts, 0)) / count($pts)];
    }
    uasort($ordre, fn($a, $b) => $a <=> $b);
    $pris = array_flip(array_filter($res, fn($n) => $n > 0));
    $neuf = max([count($ordre), ...array_keys($pris)]);
    $numeros = [];
    $rang = 0;
    foreach (array_keys($ordre) as $k) {
        $rang++;
        if (!isset($restants[$k])) {
            continue;
        }
        $dedans = false;
        foreach ($res as $id => $n) {
            $dedans = $dedans || ($n === $rang && $racine('p' . $id) === $k);
        }
        $numeros[$k] = isset($pris[$rang]) && !$dedans ? ++$neuf : $rang;
    }
    foreach ($places as $id => $x) {
        $res[(string) $id] ??= $numeros[$racine('p' . $id)];
    }
    // Hors îlot (îlot supprimé, ou objet mis à part) : la place reste dans la salle mais ne compte dans aucun îlot
    return array_filter($res, fn($n) => $n > 0);
}

/**
 * Îlots où sont assis les élèves d'une classe, d'après ses plans enregistrés (pour chaque plan, la salle où il y a le
 * plus d'élèves placés).
 * - $par_groupe et classe en groupes (GR1, GR2…) : les équipes ne mélangent jamais deux groupes. Chaque groupe prend
 *   son propre plan s'il existe, sinon le plan de la classe entière réduit à ses élèves (un îlot où sont assis des
 *   élèves de GR1 et de GR2 donne deux équipes, « GR1 · Îlot 3 » et « GR2 · Îlot 3 ») ; les élèves sans groupe suivent
 *   le plan de la classe entière.
 * - Sinon : le plan de la classe entière (à défaut, ceux des groupes).
 * Renvoie ['ilots' => [ ['groupe' => nom ou '', 'salle' => nom, 'ilot' => n, 'eleves' => [ids]] … ],
 *          'non_places' => [ids des élèves actifs sur aucun îlot : pas placés, ou assis hors îlot], 'sources' => ['GR1' => 'plan du groupe'|'plan de la classe'…],
 *          'liens' => ['GR1 · B002' => lien du plan de classe, îlots montrés …]].
 */
function ilots_classe(int $classe_id, bool $par_groupe = true): array
{
    $pdo = db();
    $st = $pdo->prepare('SELECT groupe_id, salle_id, COUNT(*) AS nb FROM placements WHERE classe_id = ? GROUP BY groupe_id, salle_id ORDER BY nb DESC');
    $st->execute([$classe_id]);
    $plans = [];   // groupe_id => salle_id (la plus remplie)
    foreach ($st->fetchAll() as $r) {
        $plans[(int) $r['groupe_id']] ??= (int) $r['salle_id'];
    }
    $noms_groupes = array_column(groupes_de($classe_id), 'nom', 'id');
    $st = $pdo->prepare('SELECT id, groupe_id FROM eleves WHERE classe_id = ? AND actif = 1');
    $st->execute([$classe_id]);
    $groupe_de = [];   // élève => groupe (0 = aucun)
    foreach ($st->fetchAll() as $e) {
        $groupe_de[(int) $e['id']] = isset($noms_groupes[(int) $e['groupe_id']]) ? (int) $e['groupe_id'] : 0;
    }
    $restants = $groupe_de;

    // Lectures à faire : [plan (groupe_id du placement), salle, groupe de l'équipe (0 = sans), filtre sur le groupe des élèves ?]
    $lectures = [];
    $sources = [];
    if ($par_groupe && $noms_groupes) {
        foreach ($noms_groupes as $gid => $nom) {
            if (isset($plans[$gid])) {
                $lectures[] = [$gid, $plans[$gid], $gid, false];
                $sources[$nom] = 'plan du groupe';
            } elseif (isset($plans[0])) {
                $lectures[] = [0, $plans[0], $gid, true];
                $sources[$nom] = 'plan de la classe entière';
            }
        }
        if (isset($plans[0]) && in_array(0, $groupe_de, true)) {
            $lectures[] = [0, $plans[0], 0, true];   // élèves sans groupe
        }
    } elseif (isset($plans[0])) {
        $lectures[] = [0, $plans[0], 0, false];
    } else {
        foreach (array_intersect_key($plans, $noms_groupes) as $gid => $sid) {
            $lectures[] = [$gid, $sid, $gid, false];
            $sources[$noms_groupes[$gid]] = 'plan du groupe';
        }
    }

    $res = [];
    $salles = [];
    $liens = [];   // plans lus : libellé => lien vers le plan de classe, îlots montrés
    foreach ($lectures as [$plan_gid, $sid, $gid, $filtrer]) {
        if (!isset($salles[$sid])) {
            $ss = $pdo->prepare('SELECT * FROM salles WHERE id = ?');
            $ss->execute([$sid]);
            $salle = $ss->fetch();
            $salles[$sid] = $salle ? ['nom' => (string) $salle['nom'], 'ilots' => ilots_du_plan(plan_de($salle))] : null;
        }
        if (!$salles[$sid]) {
            continue;
        }
        $num = $salles[$sid]['ilots'];
        $liens[($plan_gid ? $noms_groupes[$plan_gid] . ' · ' : '') . $salles[$sid]['nom']] = './?p=placement&classe=' . $classe_id . '&salle=' . $sid
            . ($plan_gid ? '&groupe=' . $plan_gid : '') . '&ilots=1';
        $sp = $pdo->prepare('SELECT place, eleve_id FROM placements WHERE classe_id = ? AND groupe_id = ? AND salle_id = ?');
        $sp->execute([$classe_id, $plan_gid, $sid]);
        $paquets = [];
        foreach ($sp->fetchAll() as $p) {
            $e = (int) $p['eleve_id'];
            if (isset($num[(string) $p['place']], $restants[$e]) && (!$filtrer || $groupe_de[$e] === $gid)) {
                $paquets[$num[(string) $p['place']]][] = $e;
                unset($restants[$e]);
            }
        }
        ksort($paquets);
        foreach ($paquets as $n => $ids) {
            $res[] = ['groupe' => $gid ? (string) $noms_groupes[$gid] : '', 'salle' => $salles[$sid]['nom'], 'ilot' => $n, 'eleves' => $ids];
        }
    }
    return ['ilots' => $res, 'non_places' => array_keys($restants), 'sources' => $sources, 'liens' => $liens];
}

function action_equipes(string $action): never
{
    $pdo = db();
    $classe_id = (int) ($_POST['classe_id'] ?? 0);
    $retour = './?p=classe&id=' . $classe_id . '#equipes';
    if (!classe_par_id($classe_id)) {
        rediriger('./?p=classes');
    }
    $equipes = equipes_de($classe_id);
    $equipe = null;
    foreach ($equipes as $q) {
        if ((int) $q['id'] === (int) ($_POST['equipe_id'] ?? 0)) {
            $equipe = $q;
        }
    }
    $nouvelle = function (int $n) use ($pdo, $classe_id): int {
        $pdo->prepare('INSERT INTO equipes (classe_id, nom, ordre) VALUES (?, ?, ?)')->execute([$classe_id, 'Équipe ' . $n, $n]);
        return (int) $pdo->lastInsertId();
    };

    switch ($action) {
        case 'equipes_former':
            // Équipes tirées au hasard, de N élèves, à l'intérieur de chaque groupe si demandé (remplace les équipes actuelles)
            $taille = max(2, min(8, (int) ($_POST['taille'] ?? 3)));
            $par_groupe = !empty($_POST['par_groupe']);
            $st = $pdo->prepare('SELECT id, groupe_id FROM eleves WHERE classe_id = ? AND actif = 1');
            $st->execute([$classe_id]);
            $paquets = [];
            foreach ($st->fetchAll() as $e) {
                $paquets[$par_groupe ? (int) $e['groupe_id'] : 0][] = (int) $e['id'];
            }
            ksort($paquets);
            $pdo->beginTransaction();
            $gardees = retirer_equipes(array_column($equipes, 'id'));
            $n = 0;
            $maj = $pdo->prepare('UPDATE eleves SET equipe_id = ? WHERE id = ?');
            foreach ($paquets as $ids) {
                shuffle($ids);
                $nb = max(1, (int) round(count($ids) / $taille));   // tailles équilibrées (ex. 26 élèves → 9 équipes de 2 ou 3… selon N)
                $qs = [];
                for ($i = 0; $i < $nb; $i++) {
                    $qs[] = $nouvelle(++$n);
                }
                foreach ($ids as $i => $eid) {
                    $maj->execute([$qs[$i % $nb], $eid]);
                }
            }
            $pdo->commit();
            flash("$n équipes formées au hasard" . ($par_groupe ? ' dans chaque groupe' : '') . '. Ajustez si besoin, puis enregistrez.'
                . texte_anciennes($gardees));
            break;

        case 'equipes_ilots':
            // Une équipe par îlot du plan de classe (par groupe si la classe a des plans par groupe)
            $lus = ilots_classe($classe_id, !empty($_POST['par_groupe']));
            if (!$lus['ilots']) {
                flash('Aucun élève n’est placé sur un plan de classe : placez d’abord les élèves (Plan de classe), puis recommencez.', 'err');
                break;
            }
            $pdo->beginTransaction();
            $gardees = retirer_equipes(array_column($equipes, 'id'));
            $maj = $pdo->prepare('UPDATE eleves SET equipe_id = ? WHERE id = ?');
            $plusieurs = count(array_unique(array_column($lus['ilots'], 'groupe'))) > 1;
            foreach ($lus['ilots'] as $i => $il) {
                $nom = ($plusieurs && $il['groupe'] !== '' ? $il['groupe'] . ' · ' : '') . 'Îlot ' . $il['ilot'];
                $pdo->prepare('INSERT INTO equipes (classe_id, nom, ordre, ilot) VALUES (?, ?, ?, ?)')
                    ->execute([$classe_id, mb_substr($nom, 0, 30), $i + 1, $il['salle'] . ' · îlot ' . $il['ilot']]);
                $qid = (int) $pdo->lastInsertId();
                foreach ($il['eleves'] as $eid) {
                    $maj->execute([$qid, $eid]);
                }
            }
            $pdo->commit();
            $np = count($lus['non_places']);
            $seuls = count(array_filter($lus['ilots'], fn($il) => count($il['eleves']) === 1));
            flash(count($lus['ilots']) . ' équipes formées d’après les îlots du plan de classe'
                . ($lus['sources'] ? ', sans mélanger les groupes (' . implode(', ', array_map(fn($g, $src) => "$g : $src", array_keys($lus['sources']), $lus['sources'])) . ')' : '') . '.'
                . ($seuls ? " $seuls équipe" . ($seuls > 1 ? 's' : '') . ' d’un seul élève (îlot partagé entre groupes ou presque vide) : à regrouper si besoin.' : '')
                . ($np ? " $np élève" . ($np > 1 ? 's actifs ne sont' : ' actif n’est') . ' pas placé' . ($np > 1 ? 's' : '') . ' ou assis hors îlot : choisissez leur équipe ci-dessous.' : '')
                . texte_anciennes($gardees));
            break;

        case 'equipes_roles':
            // Distribuer les rôles (membres sans rôle) ou les faire tourner d'un cran dans chaque équipe
            $tourner = !empty($_POST['tourner']);
            $st = $pdo->prepare('SELECT id, etiquette, role_equipe FROM eleves WHERE equipe_id = ? AND actif = 1');
            $maj = $pdo->prepare('UPDATE eleves SET role_equipe = ? WHERE id = ?');
            $pdo->beginTransaction();
            foreach ($equipes as $q) {
                $st->execute([$q['id']]);
                foreach (roles_tournes($st->fetchAll(), $tourner) as $eid => $role) {
                    $maj->execute([$role, $eid]);
                }
            }
            $pdo->commit();
            flash($tourner ? 'Les rôles ont tourné d’un cran dans chaque équipe.' : 'Rôles distribués dans chaque équipe.');
            break;

        case 'equipe_ajouter':
            $nouvelle(max([0, ...array_map('numero_equipe', $equipes)]) + 1);   // jamais un numéro déjà porté par une équipe
            flash('Équipe ajoutée.');
            break;

        case 'equipe_renommer':
            $nom = mb_substr(trim(preg_replace('/\s+/u', ' ', (string) ($_POST['nom'] ?? '')) ?? ''), 0, 30);
            if ($equipe && $nom !== '') {
                $pdo->prepare('UPDATE equipes SET nom = ? WHERE id = ?')->execute([$nom, $equipe['id']]);
                flash("Équipe renommée en « $nom ».");
            }
            break;

        case 'equipe_supprimer':
            if ($equipe) {
                $gardees = retirer_equipes([$equipe['id']]);
                flash("« {$equipe['nom']} » supprimée." . ($gardees ? ' Son dossier de projet est gardé : « Dossiers de projet », anciennes équipes.' : ''));
            }
            break;

        case 'equipes_supprimer':
            $gardees = retirer_equipes(array_column($equipes, 'id'));
            flash('Toutes les équipes de la classe ont été supprimées.' . texte_anciennes($gardees));
            break;

        case 'equipes_repartir':
            $ids = array_map(fn($q) => (int) $q['id'], $equipes);
            $st = $pdo->prepare('SELECT id FROM eleves WHERE classe_id = ?');
            $st->execute([$classe_id]);
            $maj = $pdo->prepare('UPDATE eleves SET equipe_id = ?, role_equipe = ? WHERE id = ?');
            $pdo->beginTransaction();
            foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $eid) {
                $qid = (int) ($_POST['q-' . $eid] ?? 0);
                $role = (string) ($_POST['r-' . $eid] ?? '');
                $dans = in_array($qid, $ids, true);
                $maj->execute([$dans ? $qid : null, $dans && isset(ROLES_EQUIPE[$role]) ? $role : '', $eid]);
            }
            $pdo->commit();
            flash('Équipes enregistrées.');
            break;
    }
    rediriger($retour);
}

/** « 2 anciennes équipes avaient du travail : leurs dossiers sont gardés… » (vide si aucune). */
function texte_anciennes(int $n): string
{
    return $n ? ' ' . $n . ($n > 1 ? ' anciennes équipes avaient' : ' ancienne équipe avait') . ' déjà du travail dans un parcours : '
        . ($n > 1 ? 'leurs dossiers sont gardés' : 'son dossier est gardé') . ' (Dossiers de projet, « Anciennes équipes »).' : '';
}

/** Section « Équipes » de la page d'une classe. */
function section_equipes_classe(array $classe, array $eleves): void
{
    $id = (int) $classe['id'];
    $equipes = equipes_de($id);
    $groupes = groupes_de($id);
    $noms_groupes = array_column($groupes, 'nom', 'id');
    $sans = count(array_filter($eleves, fn($e) => $e['equipe_id'] === null && $e['actif']));
    $ilots = ilots_classe($id, true);
    $anciennes = equipes_anciennes_de($id);
    $avec_travail = count(array_filter($equipes, fn($q) => equipe_a_du_travail((int) $q['id'])));
    $prevenir = $avec_travail ? ' ' . $avec_travail . ' équipe' . ($avec_travail > 1 ? 's ont' : ' a') . ' déjà du travail dans un parcours : '
        . ($avec_travail > 1 ? 'leurs dossiers seront gardés' : 'son dossier sera gardé') . ' (Dossiers de projet, « Anciennes équipes »), où vous pourrez le recopier dans une nouvelle équipe.' : '';
    $par_equipe = [];
    foreach ($eleves as $e) {
        if ($e['equipe_id'] !== null && $e['actif']) {
            $par_equipe[(int) $e['equipe_id']][] = $e;
        }
    }
    ?>
    <section id="equipes">
        <div class="titre-section">
            <h2>Équipes</h2>
            <?php if ($equipes): ?>
                <div class="boutons">
                    <?= bouton('equipe_ajouter', 'Ajouter une équipe', ['classe_id' => $id], 'secondaire') ?>
                    <?= bouton('equipes_supprimer', 'Supprimer les équipes', ['classe_id' => $id], 'danger', 'Supprimer toutes les équipes de cette classe ?' . $prevenir) ?>
                </div>
            <?php endif; ?>
        </div>
        <p class="aide">Pour les parcours <strong>en équipe</strong> (travail en îlot) : chaque équipe partage un dossier de projet. Les élèves voient leurs coéquipiers
            par leur identifiant (jamais par leur nom) et leur rôle dans l’équipe.</p>
        <?php if ($eleves): ?>
            <form method="post" class="formulaire-ligne carte" <?= $equipes ? 'data-confirmer="Les équipes actuelles seront remplacées par une équipe par îlot du plan de classe.' . h($prevenir) . '"' : '' ?>>
                <?= csrf() ?>
                <input type="hidden" name="action" value="equipes_ilots">
                <input type="hidden" name="classe_id" value="<?= $id ?>">
                <?php if ($ilots['ilots']): ?>
                    <span>Plan de classe : <strong><?= count($ilots['ilots']) ?> îlot<?= count($ilots['ilots']) > 1 ? 's' : '' ?></strong>
                        (<?= h(implode(', ', array_unique(array_map(fn($i) => ($i['groupe'] !== '' ? $i['groupe'] . ' · ' : '') . $i['salle'], $ilots['ilots'])))) ?>)
                        <?php if ($ilots['non_places']): ?><span class="discret">· <?= count($ilots['non_places']) ?> élève<?= count($ilots['non_places']) > 1 ? 's' : '' ?> pas placé<?= count($ilots['non_places']) > 1 ? 's' : '' ?> ou hors îlot</span><?php endif; ?></span>
                    <?php if ($groupes): ?><label class="case" title="Une équipe ne mélange jamais deux groupes : chaque groupe prend son plan, sinon le plan de la classe entière réduit à ses élèves">
                        <input type="checkbox" name="par_groupe" value="1" checked> Dans chaque groupe (<?= h(implode(', ', $noms_groupes)) ?>)</label><?php endif; ?>
                    <button class="<?= $equipes ? 'secondaire' : '' ?>">Une équipe par îlot</button>
                    <span class="liens-ilots">Voir et modifier les îlots :
                        <?php foreach ($ilots['liens'] as $libelle => $lien): ?><a href="<?= h($lien) ?>"><?= h($libelle) ?></a> <?php endforeach; ?></span>
                <?php else: ?>
                    <span class="discret">Pas encore d’élèves placés sur un plan de classe : les équipes par îlot viendront du
                        <a href="<?= h(lien_placement_classe($id, 0)) ?>">plan de classe</a>.</span>
                <?php endif; ?>
            </form>
            <form method="post" class="formulaire-ligne carte" <?= $equipes ? 'data-confirmer="Les équipes actuelles seront remplacées par de nouvelles équipes tirées au hasard.' . h($prevenir) . '"' : '' ?>>
                <?= csrf() ?>
                <input type="hidden" name="action" value="equipes_former">
                <input type="hidden" name="classe_id" value="<?= $id ?>">
                <label>Élèves par équipe<select name="taille"><?= options_html([2 => '2', 3 => '3', 4 => '4', 5 => '5'], 3) ?></select></label>
                <?php if ($groupes): ?><label class="case"><input type="checkbox" name="par_groupe" value="1" checked> Dans chaque groupe (<?= h(implode(', ', $noms_groupes)) ?>)</label><?php endif; ?>
                <button class="<?= $equipes ? 'secondaire' : '' ?>"><?= $equipes ? 'Refaire les équipes au hasard' : 'Former les équipes au hasard' ?></button>
            </form>
        <?php endif; ?>
        <?php if ($equipes && $eleves): ?>
            <div class="groupes-liste">
                <?php foreach ($equipes as $q): ?>
                    <div class="groupe-carte">
                        <form method="post" class="en-ligne">
                            <?= csrf() ?>
                            <input type="hidden" name="action" value="equipe_renommer">
                            <input type="hidden" name="classe_id" value="<?= $id ?>">
                            <input type="hidden" name="equipe_id" value="<?= (int) $q['id'] ?>">
                            <input name="nom" value="<?= h($q['nom']) ?>" maxlength="30" required aria-label="Nom de l'équipe" class="nom-equipe">
                            <button class="petit secondaire">Renommer</button>
                        </form>
                        <span class="effectif"><?= (int) $q['nb'] ?></span>
                        <?= bouton('equipe_supprimer', '×', ['classe_id' => $id, 'equipe_id' => $q['id']], 'lien-bouton', "Supprimer « {$q['nom']} » ?", 'Supprimer l’équipe') ?>
                        <?php if ($q['ilot'] !== '' || !empty($par_equipe[(int) $q['id']])): ?>
                            <div class="membres-equipe">
                                <?php if ($q['ilot'] !== ''): ?><span class="discret"><?= h($q['ilot']) ?></span><?php endif; ?>
                                <?php foreach ($par_equipe[(int) $q['id']] ?? [] as $m): ?>
                                    <span class="membre" title="<?= h(role_equipe_texte($m['role_equipe'], false)) ?>"><span class="numero"><?= h($m['etiquette']) ?></span><?=
                                        isset(ROLES_EQUIPE[$m['role_equipe']]) ? ' ' . ROLES_EQUIPE[$m['role_equipe']][1] : '' ?></span>
                                <?php endforeach; ?>
                            </div>
                        <?php endif; ?>
                    </div>
                <?php endforeach; ?>
            </div>
            <div class="ligne-actions">
                <?= bouton('equipes_roles', 'Distribuer les rôles', ['classe_id' => $id], 'secondaire') ?>
                <?= bouton('equipes_roles', 'Faire tourner les rôles ↻', ['classe_id' => $id, 'tourner' => 1], 'secondaire') ?>
                <span class="aide">« Distribuer » donne un rôle à chaque élève qui n’en a pas ; « Faire tourner » passe à chacun le rôle de son voisin
                    (à chaque séance, par exemple). Rôles : <?= implode(' · ', array_map(fn($r) => $r[1] . ' ' . h($r[0]), ROLES_EQUIPE)) ?>.</span>
            </div>
            <details class="carte repartition" <?= $sans ? 'open' : '' ?>>
                <summary><?= $sans ? 'Composition des équipes (' . $sans . ' élève' . ($sans > 1 ? 's' : '') . ' sans équipe)' : 'Modifier la composition des équipes' ?></summary>
                <form method="post" id="form-equipes">
                    <?= csrf() ?>
                    <input type="hidden" name="action" value="equipes_repartir">
                    <input type="hidden" name="classe_id" value="<?= $id ?>">
                    <div class="defile"><table>
                        <thead><tr><th>N°</th><th>Nom (sur cet ordinateur)</th><?php if ($groupes): ?><th>Groupe</th><?php endif; ?><th>Équipe</th><th>Rôle</th></tr></thead>
                        <tbody>
                        <?php foreach ($eleves as $e): ?>
                            <tr class="<?= $e['actif'] ? '' : 'inactif' ?>">
                                <td class="numero"><?= h($e['etiquette']) ?></td>
                                <td><?= nom_eleve($classe['nom'], $e['etiquette']) ?></td>
                                <?php if ($groupes): ?><td><?= h($noms_groupes[$e['groupe_id']] ?? '—') ?></td><?php endif; ?>
                                <td><select name="q-<?= (int) $e['id'] ?>" aria-label="Équipe de l'élève <?= h($e['etiquette']) ?>">
                                    <?= options_html(array_column($equipes, 'nom', 'id'), (string) ($e['equipe_id'] ?? ''), 'Aucune') ?></select></td>
                                <td><select name="r-<?= (int) $e['id'] ?>" aria-label="Rôle de l'élève <?= h($e['etiquette']) ?>">
                                    <?= options_html(array_map(fn($r) => $r[1] . ' ' . $r[0], ROLES_EQUIPE), (string) $e['role_equipe'], '—') ?></select></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table></div>
                    <div class="ligne-actions" style="margin-top:10px"><button>Enregistrer les équipes</button></div>
                </form>
            </details>
        <?php endif; ?>
        <?php if ($anciennes): ?>
            <p class="aide"><?= count($anciennes) ?> ancienne<?= count($anciennes) > 1 ? 's' : '' ?> équipe<?= count($anciennes) > 1 ? 's' : '' ?> gardée<?= count($anciennes) > 1 ? 's' : '' ?>
                pour leur travail (dossiers de projet) : vous les retrouvez dans <a href="./?p=projets">Dossiers de projet</a>.</p>
        <?php endif; ?>
    </section>
    <?php
}
