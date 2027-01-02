<?php
/**
 * Centrale élèves — modifier le Calendrier des ateliers depuis l'outil outils/centrale.mjs (public/api/calendrier.php).
 *
 * Toujours en deux temps : plan_calendrier() calcule l'aperçu (avant / après de chaque classe, et son empreinte) sans rien
 * écrire ; appliquer_calendrier() refait le calcul et n'enregistre que si l'empreinte est celle de l'aperçu accepté.
 * Les dates déjà au calendrier ne bougent jamais, sauf celle que l'on demande de changer. Les calendriers remplacés sont
 * gardés (réglage « calendrier_annulations ») : la dernière modification s'annule, si personne n'y a touché depuis.
 */
declare(strict_types=1);

require_once __DIR__ . '/admin_progression.php';   // ecrire_progression()

const ANNULATIONS_MAX = 20;

final class DemandeInvalide extends RuntimeException {}

/** Lignes enregistrables d'une classe (sans identifiants de table), relues dans la base. */
function lignes_calendrier_classe(int $classe_id): array
{
    $st = db()->prepare('SELECT app, atelier, seances, ouvre_le, date_fixe, revision FROM progression_ateliers WHERE classe_id = ? ORDER BY ordre, id');
    $st->execute([$classe_id]);
    return array_map(fn($r) => ['app' => (string) $r['app'], 'atelier' => (string) $r['atelier'], 'seances' => (int) $r['seances'],
        'ouvre_le' => (string) $r['ouvre_le'], 'date_fixe' => (int) $r['date_fixe'], 'revision' => (int) $r['revision']], $st->fetchAll());
}

/** Titre d'un atelier ou parcours, et séances d'après sa durée ; null s'il n'existe pas ou n'est plus proposé. */
function atelier_proposable(string $cle): ?array
{
    [$app, $atelier] = explode('|', $cle, 2) + [1 => ''];
    if ($app === APP_PARCOURS) {
        $p = parcours_par_id((int) $atelier);
        return $p && $p['etapes'] ? ['titre' => (string) $p['nom'], 'seances' => 1] : null;
    }
    foreach (catalogue_ateliers($app, false) as $r) {
        if ($r['atelier'] === $atelier) {
            return ['titre' => (string) $r['titre'], 'seances' => seances_d_apres_duree((string) $r['duree'])];
        }
    }
    return null;
}

/**
 * Ajoute des ateliers à la suite d'un calendrier. Le premier s'ouvre à la première séance de la classe à partir de $debut,
 * et jamais avant la fin prévue de ce qui est déjà au calendrier ; les suivants s'enchaînent d'après leur nombre de séances.
 */
function ajouter_au_calendrier(int $classe_id, array $lignes, array $ajouts, string $debut): array
{
    $presents = array_map(fn($l) => $l['app'] . '|' . $l['atelier'], $lignes);
    $nouvelles = [];
    foreach ($ajouts as $a) {
        $cle = (string) ($a['cle'] ?? '');
        $infos = atelier_proposable($cle);
        if (!$infos) {
            throw new DemandeInvalide("« $cle » n’est pas au catalogue (ou n’a pas d’étape).");
        }
        if (in_array($cle, $presents, true)) {
            throw new DemandeInvalide("« {$infos['titre']} » est déjà au calendrier de " . classe_par_id_progression($classe_id)['nom'] . '.');
        }
        $presents[] = $cle;
        [$app, $atelier] = explode('|', $cle, 2);
        $n = $a['seances'] ?? $infos['seances'];
        if (!is_int($n) || $n < 0 || $n > 30) {
            throw new DemandeInvalide('Nombre de séances : de 0 à 30.');
        }
        $nouvelles[] = ['app' => $app, 'atelier' => $atelier, 'seances' => $n, 'ouvre_le' => '', 'date_fixe' => 0, 'revision' => 0];
    }
    $seances = seances_annee_classe($classe_id, $debut);
    $depart = $debut;
    $seances_de = [];   // année scolaire => séances
    foreach ($lignes as $l) {   // après la dernière séance prévue de chaque atelier déjà daté
        if ($l['ouvre_le'] === '') {
            continue;
        }
        $n = max(1, $l['seances']);
        $siennes = array_values(array_filter($seances_de[substr(annee_scolaire($l['ouvre_le']), 0, 4)] ??= seances_annee_classe($classe_id, $l['ouvre_le']), fn($s) => $s >= $l['ouvre_le']));
        $fin = $siennes ? $siennes[min($n, count($siennes)) - 1] : ajouter_jours($l['ouvre_le'], 7 * $n - 1);
        $depart = max($depart, ajouter_jours($fin, 1));
    }
    return [...$lignes, ...array_map(fn($l) => ['date_fixe' => 0] + $l, dates_progression($nouvelles, $depart, $seances))];
}

/**
 * Aperçu d'une demande : { action: ajouter|retirer|modifier|annuler, classes: [noms], … }
 *   ajouter  : ateliers [{ cle, seances? }], debut? (AAAA-MM-JJ, aujourd'hui par défaut)
 *   retirer  : atelier (cle)
 *   modifier : atelier (cle), seances?, ouvre_le? (la date est alors fixée à la main)
 *   annuler  : (ni classes ni atelier) remet les calendriers d'avant la dernière modification faite par l'outil
 * → { classes: [{ id, nom, avant, apres, remarques }], empreinte }. Lève DemandeInvalide.
 */
function plan_calendrier(array $d): array
{
    $action = (string) ($d['action'] ?? '');
    $plan = [];
    if ($action === 'annuler') {
        $derniere = annulations_calendrier()[0] ?? null;
        if (!$derniere) {
            throw new DemandeInvalide('Aucune modification à annuler.');
        }
        foreach ($derniere['classes'] as $x) {
            $c = classe_par_id_progression((int) $x['id']);
            if (!$c || lignes_calendrier_classe((int) $x['id']) !== $x['apres']) {
                throw new DemandeInvalide('Annulation impossible : le calendrier de ' . ($c['nom'] ?? 'une classe') . ' a changé depuis. Modifiez-le dans la page Calendrier.');
            }
            $plan[] = ['id' => (int) $x['id'], 'nom' => (string) $c['nom'], 'avant' => $x['apres'], 'apres' => $x['avant']];
        }
    } else {
        $noms = array_values(array_unique(array_filter((array) ($d['classes'] ?? []), 'is_string')));
        if (!$noms) {
            throw new DemandeInvalide('Aucune classe choisie.');
        }
        $debut = (string) ($d['debut'] ?? aujourd_hui());
        foreach (['debut' => $debut, 'ouvre_le' => (string) ($d['ouvre_le'] ?? $debut)] as $date) {
            if (!date_valide($date)) {
                throw new DemandeInvalide("Date invalide : $date (attendu : AAAA-MM-JJ).");
            }
        }
        $cle = (string) ($d['atelier'] ?? '');
        $n = $d['seances'] ?? null;
        if ($n !== null && (!is_int($n) || $n < 0 || $n > 30)) {
            throw new DemandeInvalide('Nombre de séances : de 0 à 30.');
        }
        foreach ($noms as $nom) {
            $st = db()->prepare('SELECT id, nom FROM classes WHERE nom = ? COLLATE NOCASE');
            $st->execute([$nom]);
            $c = $st->fetch();
            if (!$c) {
                throw new DemandeInvalide("Classe inconnue : $nom.");
            }
            if (est_classe_acces_libre((string) $c['nom'])) {
                throw new DemandeInvalide("{$c['nom']} est une classe de test : elle n’a pas de calendrier.");
            }
            $avant = lignes_calendrier_classe((int) $c['id']);
            $rang = array_search($cle, array_map(fn($l) => $l['app'] . '|' . $l['atelier'], $avant), true);
            if ($action === 'ajouter') {
                if (empty($d['ateliers']) || !is_array($d['ateliers'])) {
                    throw new DemandeInvalide('Aucun atelier à ajouter.');
                }
                $apres = ajouter_au_calendrier((int) $c['id'], $avant, $d['ateliers'], $debut);
            } elseif (!in_array($action, ['retirer', 'modifier'], true)) {
                throw new DemandeInvalide('Action inconnue : ajouter, retirer, modifier ou annuler.');
            } elseif ($rang === false) {
                throw new DemandeInvalide("« $cle » n’est pas au calendrier de {$c['nom']}.");
            } elseif ($action === 'retirer') {
                $apres = $avant;
                array_splice($apres, $rang, 1);
            } else {
                if ($n === null && !isset($d['ouvre_le'])) {
                    throw new DemandeInvalide('Rien à modifier : précisez une date ou un nombre de séances.');
                }
                $apres = $avant;
                $apres[$rang]['seances'] = $n ?? $avant[$rang]['seances'];
                if (isset($d['ouvre_le'])) {
                    $apres[$rang]['ouvre_le'] = (string) $d['ouvre_le'];
                    $apres[$rang]['date_fixe'] = 1;
                }
            }
            $plan[] = ['id' => (int) $c['id'], 'nom' => (string) $c['nom'], 'avant' => $avant, 'apres' => $apres];
        }
    }
    foreach ($plan as $k => $p) {
        $plan[$k]['remarques'] = remarques_calendrier($p);
    }
    return ['classes' => $plan, 'empreinte' => substr(hash('sha256', json_encode(array_map(fn($p) => [$p['id'], $p['avant'], $p['apres']], $plan))), 0, 12)];
}

/** Ce qu'il faut savoir avant d'accepter : jour sans cours, pas assez de séances, sans date, calendrier vidé. */
function remarques_calendrier(array $p): array
{
    $c = classe_par_id_progression($p['id']);
    $etab = (int) ($c['etablissement_id'] ?? 0);
    $seances = seances_annee_classe($p['id'], aujourd_hui());
    $jour = fn(string $d): string => (new DateTimeImmutable($d))->format('d/m/Y');
    $res = [];
    if (!$p['apres'] && $p['avant']) {
        $res[] = est_classe_simulee((string) $c['nom']) ? 'Calendrier vide : la classe suivra les vraies classes de son niveau.' : 'Calendrier vide : les élèves n’ont plus d’atelier imposé.';
    }
    if ($p['apres'] && !$p['avant'] && est_classe_simulee((string) $c['nom'])) {
        $res[] = 'Cette classe simulée ne suivra plus les vraies classes de son niveau.';
    }
    if (!$seances && $p['apres']) {
        $res[] = 'Pas d’emploi du temps : dates comptées à une séance par semaine.';
    }
    foreach ($p['apres'] as $l) {
        if (in_array($l, $p['avant'], true)) {
            continue;
        }
        $titre = '« ' . titre_ligne_calendrier($l) . ' »';
        $d = $l['ouvre_le'];
        if ($d === '') {
            $res[] = "$titre : plus de séance disponible cette année, donc sans date (pas montré aux élèves).";
            continue;
        }
        if ($etab && ($v = en_vacances($etab, $d)) !== null) {
            $res[] = "$titre s’ouvre le {$jour($d)}, pendant les vacances ($v).";
        } elseif ($seances && !in_array($d, $seances, true)) {
            $res[] = "$titre s’ouvre le {$jour($d)}, un jour sans cours.";
        }
        $suivants = array_filter(array_column($p['apres'], 'ouvre_le'), fn($x) => $x > $d);
        $reste = count(array_filter($seances, fn($s) => $s >= $d && (!$suivants || $s < min($suivants))));
        if ($seances && $reste < $l['seances']) {
            $res[] = "$titre prévoit {$l['seances']} séances, mais il n’en reste que $reste " . ($suivants ? 'avant l’atelier suivant.' : 'd’ici la fin de l’année.');
        }
    }
    return $res;
}

function titre_ligne_calendrier(array $l): string
{
    if ($l['app'] === APP_PARCOURS) {
        return (string) (parcours_par_id((int) $l['atelier'])['nom'] ?? 'Parcours');
    }
    $st = db()->prepare('SELECT titre FROM catalogue_ateliers WHERE app = ? AND atelier = ?');
    $st->execute([$l['app'], $l['atelier']]);
    return (string) ($st->fetchColumn() ?: $l['atelier']);
}

/** Modifications annulables, la plus récente d'abord : [{ le, classes: [{ id, avant, apres }] }]. */
function annulations_calendrier(): array
{
    return json_decode((string) reglage('calendrier_annulations', '[]'), true) ?: [];
}

/** Enregistre la demande si son aperçu est toujours celui qui a été accepté ($empreinte). Tout ou rien. */
function appliquer_calendrier(array $d, string $empreinte): array
{
    $pdo = db();
    $pdo->exec('BEGIN IMMEDIATE');
    try {
        $plan = plan_calendrier($d);
        if (!hash_equals($plan['empreinte'], $empreinte)) {
            throw new DemandeInvalide('L’aperçu ne correspond plus (calendrier, emploi du temps ou date changés). Refaites l’aperçu.');
        }
        foreach ($plan['classes'] as $p) {
            ecrire_progression($p['id'], $p['apres'], false);
        }
        $annulations = annulations_calendrier();
        if ($d['action'] === 'annuler') {
            array_shift($annulations);
        } else {   // « apres » relu dans la base : c'est lui qui dira si le calendrier a changé depuis
            array_unshift($annulations, ['le' => time(), 'classes' => array_map(fn($p) => ['id' => $p['id'], 'avant' => $p['avant'],
                'apres' => lignes_calendrier_classe($p['id'])], $plan['classes'])]);
        }
        definir_reglage('calendrier_annulations', json_encode(array_slice($annulations, 0, ANNULATIONS_MAX)));
        $pdo->exec('COMMIT');
    } catch (Throwable $e) {
        $pdo->exec('ROLLBACK');
        throw $e;
    }
    return $plan;
}
