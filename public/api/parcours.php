<?php
/**
 * GET /api/parcours.php (en-tête X-Jeton)
 * Parcours de la classe de l'élève, avec son avancement à chaque étape.
 *
 * → { ok, parcours: [ { id, nom, description, mode, deblocage, equipe, coequipiers, sans_equipe, role, fichiers, taux, etapes: [
 *        { ordre, titre, app, activite, url, consigne, entrees, sorties, deposees,
 *          statut: a_faire|commence|termine, taux, texte, ouverte, ouvre_le, fermee } ] } ] }
 * Une étape dont l'atelier est hors de ses périodes de disponibilité reste fermée (ouverte = false) tant que l'élève
 * ne l'a pas commencée : ouvre_le (AAAA-MM-JJ) si une période doit venir, fermee = true si toutes sont passées.
 * role : rôle de l'élève dans son équipe (identifiant de ROLES_EQUIPE : chef, secretaire, materiel, porte_parole, temps) ou null.
 */
declare(strict_types=1);

require __DIR__ . '/../../lib/api.php';

appliquer_cors();
$eleve = eleve_connecte();

$prog = progression_eleves([$eleve['id']])[$eleve['id']] ?? [];
$catalogue = catalogue_activites();

// Les étapes pointent vers une adresse d'atelier (souvent GitHub) : on la remplace par le meilleur emplacement
// (copie locale si la Centrale tourne en local, sinon le premier qui répond dans l'ordre de préférence).
$ateliers = db()->query('SELECT * FROM ateliers')->fetchAll();
$adresse = fn(string $url): string => lien_vers_meilleure_adresse($url, $ateliers);

$dispos = disponibilites_classe((int) $eleve['classe_id']);
$res = [];
foreach (parcours_pour_classe($eleve['classe']) as $p) {
    // Avancement du dossier de projet : celui de l'élève, ou de son équipe (parcours en équipe)
    $proprio = proprietaire_projet($eleve, $p);
    $etats = etapes_projet($p, $proprio, $proprio['type'] === 'eleve' ? [$eleve['id'] => $prog] : null, $catalogue);
    $etapes = [];
    $somme = 0.0;
    foreach ($p['etapes'] as $i => $et) {
        $e = $etats[$i];
        $somme += $e['taux'];
        $d = disponibilite_activite($dispos, (string) $et['app'], (string) $et['activite'], false);
        $hors_periode = $d['etat'] !== 'ouvert' && $e['statut'] === 'a_faire';
        $etapes[] = [
            'ordre'    => $i,
            'titre'    => $et['titre'],
            'app'      => $et['app'],
            'activite' => $et['activite'],
            'url'      => $adresse($et['url']),
            'consigne' => $et['consigne'],
            'entrees'  => $e['entrees'],
            'sorties'  => $e['sorties'],
            'deposees' => $e['deposees'],
            'statut'   => $e['statut'],
            'taux'     => round($e['taux'], 3),
            'texte'    => $e['texte'],
            'ouverte'  => $e['ouverte'] && !$hors_periode,
            'ouvre_le' => $hors_periode ? $d['ouvre_le'] : null,
            'fermee'   => $hors_periode && $d['etat'] === 'ferme',
        ];
    }
    $membres = $proprio['type'] === 'equipe' ? identifiants_eleves(array_diff($proprio['membres'], [$eleve['id']])) : [];
    $res[] = [
        'id'          => (int) $p['id'],
        'nom'         => $p['nom'],
        'description' => $p['description'],
        'mode'        => $p['mode'],
        'deblocage'   => $p['deblocage'],
        'equipe'      => $proprio['equipe']['nom'] ?? null,
        'coequipiers' => array_values($membres),
        'sans_equipe' => !empty($proprio['sans_equipe']),
        'role'        => ($r = (string) ($proprio['roles'][(int) $eleve['id']] ?? '')) !== '' && isset(ROLES_EQUIPE[$r]) ? $r : null,
        'fichiers'    => count(fichiers_projet((int) $p['id'], $proprio['cle'])),
        'taux'        => $etapes ? round($somme / count($etapes), 3) : 0,
        'etapes'      => $etapes,
    ];
}

envoyer_json(200, ['ok' => true, 'parcours' => $res]);
