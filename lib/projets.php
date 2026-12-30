<?php
/**
 * Centrale élèves — ateliers transversaux (parcours en plusieurs logiciels).
 *
 * Un parcours est « individuel » ou « en équipe ». Chaque élève (ou chaque équipe) a un DOSSIER DE PROJET
 * pour ce parcours, partagé par toutes les applications : l'étape 2 (Établi 3D) y dépose « support.stl »,
 * une étape suivante le relit. Les étapes déclarent ce qu'elles reçoivent (entrées) et produisent
 * (sorties) ; l'enseignant peut fournir des fichiers de départ, et choisir comment les étapes se débloquent.
 */
declare(strict_types=1);

const MODES_PARCOURS = ['individuel' => 'Individuel', 'equipe' => 'En équipe'];
/**
 * Rôles dans une équipe (travail en îlot) : posés par l'enseignant sur la page de la classe, montrés à l'élève sur la carte
 * du parcours. L'ordre est celui de la distribution (« Distribuer / faire tourner les rôles »). Identifiants stables.
 */
const ROLES_EQUIPE = [
    'chef'         => ['Chef de projet', '🧭', 'organise le travail et vérifie que chacun avance'],
    'secretaire'   => ['Secrétaire', '📝', 'note les décisions et dépose les fichiers de l’équipe'],
    'materiel'     => ['Responsable matériel', '🧰', 'prend, vérifie et range le matériel'],
    'porte_parole' => ['Porte-parole', '📣', 'présente le travail de l’équipe à la classe'],
    'temps'        => ['Maître du temps', '⏱', 'surveille l’heure et les étapes à finir'],
];

/** « 🧭 Chef de projet » (vide si le rôle est inconnu). */
function role_equipe_texte(string $role, bool $icone = true): string
{
    $r = ROLES_EQUIPE[$role] ?? null;
    return $r ? ($icone ? $r[1] . ' ' : '') . $r[0] : '';
}
/** Où mènent les boutons des applications dans un parcours : « ← » en haut (avant) et le bouton du bas (après). */
const NAVIGATION_AVANT = [
    'etape'   => '« ← Étape précédente » : revient à l’étape d’avant',
    'portail' => '« ← Mes ateliers » : revient à la Centrale',
];
const NAVIGATION_APRES = [
    'etape'   => '« Étape suivante → » : ouvre l’étape d’après',
    'portail' => '« Mes ateliers → » : revient à la Centrale (la suite y est)',
];

/** « avant : ateliers », « après : étape »… → 'portail', 'etape' ou '' (valeur inconnue : réglage du parcours). */
function navigation_lue(string $texte): string
{
    $t = mb_strtolower(trim($texte));
    if (preg_match('/atelier|portail|centrale|accueil/u', $t)) {
        return 'portail';
    }
    return preg_match('/[ée]tape|pr[ée]c[ée]dent|suivant/u', $t) ? 'etape' : '';
}

/** Réglage effectif d'une étape : le sien, sinon celui du parcours. $sens = 'avant' ou 'apres'. */
function navigation_etape(array $parcours, array $etape, string $sens): string
{
    $v = (string) ($etape[$sens] ?? '');
    return $v !== '' ? $v : (((string) ($parcours[$sens] ?? '')) === 'portail' ? 'portail' : 'etape');
}

const DEBLOCAGES = [
    'libre'      => 'Toutes les étapes sont ouvertes',
    'ordre'      => 'Dans l’ordre : une étape s’ouvre quand la précédente est terminée',
    'validation' => 'Après validation : une étape s’ouvre quand vous avez validé la précédente',
];

/** « cahier.json, chassis.glb » → ['cahier.json', 'chassis.glb'] */
function liste_noms(string $texte): array
{
    $noms = array_map(fn($n) => nom_fichier_propre(trim($n)), preg_split('/[,;]/', $texte) ?: []);
    return array_values(array_unique(array_filter($noms, fn($n) => $n !== '')));
}

function parcours_par_id(int $id): ?array
{
    $st = db()->prepare('SELECT * FROM parcours WHERE id = ?');
    $st->execute([$id]);
    $p = $st->fetch();
    if (!$p) {
        return null;
    }
    $st = db()->prepare('SELECT * FROM parcours_etapes WHERE parcours_id = ? ORDER BY ordre, id');
    $st->execute([$id]);
    $p['etapes'] = $st->fetchAll();
    return $p;
}

/**
 * À qui appartient le dossier de projet : l'élève (parcours individuel) ou son équipe (parcours en équipe).
 * Un élève sans équipe dans un parcours en équipe travaille seul en attendant (et on le signale).
 */
function proprietaire_projet(array $eleve, array $parcours): array
{
    if ($parcours['mode'] === 'equipe') {
        $st = db()->prepare('SELECT q.* FROM equipes q JOIN eleves e ON e.equipe_id = q.id WHERE e.id = ? AND q.archivee = 0');
        $st->execute([(int) $eleve['id']]);
        if ($q = $st->fetch()) {
            $st = db()->prepare('SELECT id, role_equipe FROM eleves WHERE equipe_id = ? AND actif = 1 ORDER BY etiquette');
            $st->execute([$q['id']]);
            $roles = array_map('strval', array_column($st->fetchAll(), 'role_equipe', 'id'));
            return ['cle' => 'q' . $q['id'], 'type' => 'equipe', 'equipe' => $q,
                    'membres' => array_map('intval', array_keys($roles)), 'roles' => $roles];
        }
    }
    return ['cle' => 'e' . (int) $eleve['id'], 'type' => 'eleve', 'equipe' => null, 'membres' => [(int) $eleve['id']],
            'sans_equipe' => $parcours['mode'] === 'equipe'];
}

/** Fichiers du dossier de projet, indexés par nom. */
function fichiers_projet(int $parcours_id, string $proprietaire): array
{
    $st = db()->prepare('SELECT * FROM projet_fichiers WHERE parcours_id = ? AND proprietaire = ? ORDER BY nom');
    $st->execute([$parcours_id, $proprietaire]);
    $res = [];
    foreach ($st->fetchAll() as $f) {
        $res[$f['nom']] = $f;
    }
    return $res;
}

/** Fichiers fournis par l'enseignant, indexés par nom. */
function fichiers_fournis(int $parcours_id): array
{
    $st = db()->prepare('SELECT * FROM parcours_fournis WHERE parcours_id = ? ORDER BY nom');
    $st->execute([$parcours_id]);
    $res = [];
    foreach ($st->fetchAll() as $f) {
        $res[$f['nom']] = $f;
    }
    return $res;
}

function validations_projet(int $parcours_id, string $proprietaire): array
{
    $st = db()->prepare('SELECT ordre, valide_le FROM parcours_validations WHERE parcours_id = ? AND proprietaire = ?');
    $st->execute([$parcours_id, $proprietaire]);
    return array_map('intval', array_column($st->fetchAll(), 'valide_le', 'ordre'));
}

/**
 * État de chaque étape pour un dossier de projet : avancement (progression des membres + sorties déposées),
 * étape ouverte ou verrouillée selon le mode de déblocage, validation par l'enseignant.
 */
function etapes_projet(array $parcours, array $proprio, ?array $prog_membres = null, ?array $catalogue = null): array
{
    $catalogue ??= catalogue_activites();
    $prog_membres ??= progression_eleves($proprio['membres']);
    $fichiers = fichiers_projet((int) $parcours['id'], $proprio['cle']);
    $validations = validations_projet((int) $parcours['id'], $proprio['cle']);
    $rang = ['a_faire' => 0, 'commence' => 1, 'termine' => 2];
    $res = [];
    foreach ($parcours['etapes'] as $i => $et) {
        // Le meilleur avancement parmi les membres (en équipe, l'étape avance pour tous)
        $etat = ['statut' => 'a_faire', 'taux' => 0.0, 'texte' => '', 'maj' => null];
        foreach ($proprio['membres'] as $m) {
            $e = etat_etape($et['activite'], $prog_membres[$m][$et['app']] ?? [], $catalogue[$et['app']] ?? []);
            if ($rang[$e['statut']] > $rang[$etat['statut']] || ($e['statut'] === $etat['statut'] && $e['taux'] > $etat['taux'])) {
                $etat = $e;
            }
        }
        // Les fichiers attendus (sorties) déposés comptent aussi
        $sorties = liste_noms($et['sorties']);
        $deposees = array_values(array_filter($sorties, fn($n) => isset($fichiers[$n])));
        if ($sorties && count($deposees) === count($sorties)) {
            $etat['statut'] = 'termine';
            $etat['taux'] = 1.0;
        } elseif ($deposees && $etat['statut'] === 'a_faire') {
            $etat['statut'] = 'commence';
            $etat['taux'] = max($etat['taux'], count($deposees) / count($sorties) / 2);
        }
        // Étape « tout l'atelier » qui attend des fichiers : ce sont eux qui comptent, pas les activités de l'application
        if ($sorties && ($etat['texte'] === '' || $et['activite'] === '')) {
            $etat['texte'] = count($deposees) . '/' . count($sorties) . ' fichier' . (count($sorties) > 1 ? 's' : '');
        }
        // Étape validée par l'enseignant (Suivi, projets) : elle compte comme terminée
        if (isset($validations[$i])) {
            $etat['prof'] = $validations[$i];
            if ($etat['statut'] !== 'termine') {
                $etat['statut'] = 'termine';
                $etat['taux'] = 1.0;
            }
        }
        $ouverte = match ($parcours['deblocage']) {
            'ordre'      => $i === 0 || $res[$i - 1]['statut'] === 'termine',
            'validation' => $i === 0 || isset($validations[$i - 1]),
            default      => true,
        };
        $res[] = $etat + [
            'ordre' => $i, 'ouverte' => $ouverte, 'validee' => $validations[$i] ?? null,
            'entrees' => liste_noms($et['entrees']), 'sorties' => $sorties, 'deposees' => $deposees,
        ];
    }
    return $res;
}

/** L'élève peut-il voir ce parcours (sa classe est concernée) ? */
function parcours_accessible(array $eleve, ?array $parcours): bool
{
    return $parcours !== null && classe_concernee($parcours['classes'], $eleve['classe']);
}

/** Identifiants (4C-LHA-surnom) des élèves, pour les montrer aux coéquipiers sans aucun nom. */
function identifiants_eleves(array $ids): array
{
    if (!$ids) {
        return [];
    }
    $st = db()->prepare('SELECT e.id, e.surnom, c.nom, c.etablissement_id FROM eleves e JOIN classes c ON c.id = e.classe_id
                         WHERE e.id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')');
    $st->execute(array_values($ids));
    $res = [];
    foreach ($st->fetchAll() as $e) {
        $res[(int) $e['id']] = identifiant_eleve(['nom' => $e['nom'], 'etablissement_id' => $e['etablissement_id']], $e['surnom']);
    }
    return $res;
}

function supprimer_fichiers_projet(string $where, array $params): void
{
    $st = db()->prepare("SELECT chemin FROM projet_fichiers WHERE $where");
    $st->execute($params);
    foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $c) {
        effacer_fichier_stocke($c);
    }
    db()->prepare("DELETE FROM projet_fichiers WHERE $where")->execute($params);
}


/* ======================================================================
   Équipes : retrait sans perte de données, rôles
   ====================================================================== */

/** Le dossier « q<id> » a-t-il du travail (fichiers déposés ou étapes validées) dans au moins un parcours ? */
function equipe_a_du_travail(int $equipe_id): bool
{
    $cle = 'q' . $equipe_id;
    $st = db()->prepare('SELECT EXISTS (SELECT 1 FROM projet_fichiers WHERE proprietaire = ?)
                              OR EXISTS (SELECT 1 FROM parcours_validations WHERE proprietaire = ?)');
    $st->execute([$cle, $cle]);
    return (bool) $st->fetchColumn();
}

/**
 * Retire des équipes (refaites, supprimées) sans perdre de travail : une équipe dont le dossier de projet a des fichiers
 * ou des étapes validées devient « ancienne » (archivee = date, membres d'alors gardés), les autres sont effacées.
 * Les élèves quittent l'équipe (et leur rôle). Renvoie le nombre d'équipes gardées comme anciennes.
 */
function retirer_equipes(array $ids): int
{
    $pdo = db();
    $gardees = 0;
    $membres = $pdo->prepare('SELECT id FROM eleves WHERE equipe_id = ? ORDER BY id');
    foreach (array_unique(array_map('intval', $ids)) as $id) {
        $membres->execute([$id]);
        $liste = array_map('intval', $membres->fetchAll(PDO::FETCH_COLUMN));
        $pdo->prepare("UPDATE eleves SET equipe_id = NULL, role_equipe = '' WHERE equipe_id = ?")->execute([$id]);
        if (equipe_a_du_travail($id)) {
            $pdo->prepare('UPDATE equipes SET archivee = ?, membres = ? WHERE id = ? AND archivee = 0')
                ->execute([time(), json_encode($liste), $id]);
            $gardees++;
        } else {
            $pdo->prepare('DELETE FROM equipes WHERE id = ?')->execute([$id]);
        }
    }
    return $gardees;
}

/**
 * Numéro de groupe montré à l'élève à côté de son identifiant : celui que l'enseignant lit dans le nom (« Îlot 3 »,
 * « GR1 · Îlot 3 », « Équipe 3 »), sinon l'îlot d'où vient l'équipe (renommée), sinon son rang.
 */
function numero_equipe(array $equipe): int
{
    foreach ([$equipe['nom'], $equipe['ilot'] ?? ''] as $texte) {
        if (preg_match('/(?:îlot|équipe|groupe)\s*(\d+)$/iu', trim((string) $texte), $m)) {
            return (int) $m[1];
        }
    }
    return (int) $equipe['ordre'];
}

/** Équipe actuelle de l'élève pour la barre du portail : { numero, nom }, ou null s'il n'en a pas. */
function equipe_affichee(int $eleve_id): ?array
{
    $st = db()->prepare('SELECT q.* FROM equipes q JOIN eleves e ON e.equipe_id = q.id WHERE e.id = ? AND q.archivee = 0');
    $st->execute([$eleve_id]);
    $q = $st->fetch();
    return $q ? ['numero' => numero_equipe($q), 'nom' => (string) $q['nom']] : null;
}

/** Membres d'une équipe : les élèves actuels, ou ceux d'alors pour une ancienne équipe. */
function membres_equipe(array $equipe): array
{
    if ((int) ($equipe['archivee'] ?? 0)) {
        $ids = json_decode((string) $equipe['membres'], true);
        return is_array($ids) ? array_map('intval', $ids) : [];
    }
    $st = db()->prepare('SELECT id FROM eleves WHERE equipe_id = ? AND actif = 1 ORDER BY id');
    $st->execute([(int) $equipe['id']]);
    return array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
}

/**
 * Distribue les rôles dans une équipe, ou les fait tourner : chaque membre prend le rôle du précédent (ordre des numéros),
 * les membres sans rôle reçoivent les rôles libres, dans l'ordre de ROLES_EQUIPE. $membres = [[id, etiquette, role_equipe]].
 * Renvoie [eleve_id => role].
 */
function roles_tournes(array $membres, bool $tourner): array
{
    usort($membres, fn($a, $b) => strnatcmp((string) $a['etiquette'], (string) $b['etiquette']));
    $n = count($membres);
    $roles = array_map(fn($m) => isset(ROLES_EQUIPE[$m['role_equipe']]) ? $m['role_equipe'] : '', $membres);
    if ($tourner && $n > 1) {
        array_unshift($roles, array_pop($roles));   // le rôle du dernier passe au premier, etc.
    }
    $libres = array_values(array_diff(array_keys(ROLES_EQUIPE), $roles));
    foreach ($roles as $i => $r) {
        if ($r === '' && $libres) {
            $roles[$i] = array_shift($libres);
        }
    }
    $res = [];
    foreach ($membres as $i => $m) {
        $res[(int) $m['id']] = $roles[$i];
    }
    return $res;
}

/**
 * Ce que l'élève voit de son équipe et du dossier de projet sur la carte du parcours (portail) :
 * { nom, ilot, role: {id, nom, icone, texte} | null, coequipiers: [{identifiant, role, icone}], sans_equipe,
 *   fichiers: [{nom, auteur, maj, version, fourni}] }. Jamais de nom d'élève : les identifiants (4C-LHA-surnom).
 */
function equipe_pour_eleve(array $eleve, array $parcours, array $proprio): array
{
    $moi = (int) $eleve['id'];
    $fichiers = fichiers_projet((int) $parcours['id'], $proprio['cle']);
    $ids = array_unique(array_merge($proprio['membres'], array_filter(array_map(fn($f) => (int) $f['auteur_id'], $fichiers))));
    $noms = identifiants_eleves($ids);
    $role = function (string $r): ?array {
        $d = ROLES_EQUIPE[$r] ?? null;
        return $d ? ['id' => $r, 'nom' => $d[0], 'icone' => $d[1], 'texte' => $d[2]] : null;
    };
    $liste = [];
    foreach ($fichiers as $f) {
        $liste[] = ['nom' => $f['nom'], 'maj' => (int) $f['maj'], 'version' => (int) $f['version'], 'fourni' => false,
                    'auteur' => $f['auteur_id'] ? ((int) $f['auteur_id'] === $moi ? 'toi' : ($noms[(int) $f['auteur_id']] ?? null)) : null];
    }
    foreach (fichiers_fournis((int) $parcours['id']) as $n => $f) {
        if (!isset($fichiers[$n])) {
            $liste[] = ['nom' => $n, 'maj' => (int) $f['maj'], 'version' => 0, 'fourni' => true, 'auteur' => 'ton professeur'];
        }
    }
    $roles = $proprio['roles'] ?? [];
    return [
        'nom' => $proprio['equipe']['nom'] ?? null,
        'ilot' => (string) ($proprio['equipe']['ilot'] ?? ''),
        'role' => $role((string) ($roles[$moi] ?? '')),
        'coequipiers' => array_values(array_map(fn($i) => ['identifiant' => $noms[$i] ?? '', 'role' => $role((string) ($roles[$i] ?? ''))],
            array_values(array_diff($proprio['membres'], [$moi])))),
        'sans_equipe' => !empty($proprio['sans_equipe']),
        'fichiers' => $liste,
    ];
}
