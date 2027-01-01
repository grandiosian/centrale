<?php
/**
 * État de chaque étape d'une activité (champ facultatif « etapes » de la progression, SPECIFICATION.md § etapes) :
 * l'élève a-t-il vraiment réussi l'étape, ou l'a-t-il passée avec « Passer cette étape » (NetSim) ?
 * Gardé dans progression.etapes (JSON : [ { t: texte, e: état } ]), affiché dans le Suivi et sur la page de l'élève.
 */
declare(strict_types=1);

/** États d'une étape : code => [signe, libellé]. '' = pas encore faite. */
const ETATS_ETAPE = [
    'r' => ['✓', 'réussie'],
    'a' => ['✓', 'réussie après coup'],            // passée d'abord, puis réussie
    'd' => ['•', 'déclarée par l’élève'],          // l'application ne sait pas la vérifier
    'p' => ['–', 'passée, pas réussie'],
    'o' => ['', 'validée d’office'],               // sans objet dans ce contexte : jamais comptée ni montrée
    ''  => ['', 'pas encore faite'],
];

function creer_tables_etapes_activite(PDO $pdo): void
{
    ajouter_colonne($pdo, 'progression', 'etapes', 'TEXT');
}

/** Étapes reçues d'une application, vérifiées (100 au plus). null si le champ est absent ou illisible. */
function etapes_recues($etapes): ?array
{
    if (!is_array($etapes) || !$etapes || !array_is_list($etapes)) {
        return null;
    }
    $res = [];
    foreach (array_slice($etapes, 0, 100) as $x) {
        if (!is_array($x)) {
            return null;
        }
        $e = is_string($x['e'] ?? null) ? $x['e'] : '';
        $t = is_string($x['t'] ?? null) ? trim($x['t']) : '';
        $res[] = ['t' => mb_substr($t, 0, 300), 'e' => isset(ETATS_ETAPE[$e]) ? $e : ''];
    }
    return $res;
}

/** Meilleur état d'une étape entre ce qui est gardé et ce qui arrive (même règle dans NetSim : mieuxEtape). */
function mieux_etape(string $a, string $b): string
{
    if ($a === '' || $b === '' || $a === 'r' || $a === 'a') {
        return $a === '' ? $b : $a;
    }
    if ($a === 'p' && $b === 'r') {
        return 'a';
    }
    $rang = ['r' => 4, 'a' => 4, 'd' => 3, 'p' => 2, 'o' => 1];
    return $rang[$b] > $rang[$a] ? $b : $a;
}

/** JSON à garder : une étape réussie le reste ; passée puis réussie, elle devient « réussie après coup ». */
function fusionner_etapes(?string $ancien, ?array $neuf): ?string
{
    if ($neuf === null) {
        return $ancien;
    }
    $avant = json_decode((string) $ancien, true);
    if (is_array($avant) && count($avant) === count($neuf)) {   // sinon l'activité a changé : on repart de ce qui arrive
        foreach ($neuf as $i => $x) {
            $neuf[$i]['e'] = mieux_etape((string) ($avant[$i]['e'] ?? ''), $x['e']);
        }
    }
    return json_encode($neuf, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
}

/**
 * Bilan d'une ligne de progression : ['liste' => étapes, 'reussies', 'apres' (dont après coup), 'passees', 'total' (étapes
 * que l'application sait vérifier), 'ancien' => bool], ou null si l'application n'envoie rien.
 * ancien : atelier terminé avant le suivi étape par étape, seul le nombre d'étapes passées est connu (passees_avant).
 */
function bilan_etapes(?array $p): ?array
{
    if (!$p) {
        return null;
    }
    $b = null;
    $liste = json_decode((string) ($p['etapes'] ?? ''), true);
    $complet = false;
    if (is_array($liste) && $liste) {
        $n = array_count_values(array_column($liste, 'e')) + array_fill_keys(array_keys(ETATS_ETAPE), 0);
        $b = ['liste' => $liste, 'reussies' => $n['r'] + $n['a'], 'apres' => $n['a'], 'passees' => $n['p'],
              'total' => count($liste) - $n['d'] - $n['o'], 'ancien' => false];
        $complet = $n[''] === 0;
    }
    $avant = $p['passees_avant'] ?? null;
    if ($avant && $p['statut'] === 'termine' && (!$b || !$complet || $avant['passees'] < $b['passees'])) {
        return ['liste' => [], 'reussies' => $avant['total'] - $avant['passees'], 'apres' => 0, 'passees' => $avant['passees'],
                'total' => $avant['total'], 'ancien' => true];
    }
    return $b;
}

/**
 * Ateliers terminés avant que l'application envoie ses étapes : le nombre d'étapes passées est dans la preuve des constats
 * (« Atelier « … » : 5 étapes, 1 indice ouvert, 2 étapes passées »). Le meilleur essai compte.
 * $prog : progression_eleves() ; ajoute passees_avant => ['total', 'passees'] aux lignes concernées.
 */
function ajouter_passees_avant(array &$prog): void
{
    if (!$prog) {
        return;
    }
    $st = db()->prepare("SELECT eleve_id, details FROM evaluations WHERE source = 'netsim' AND eleve_id IN ("
        . implode(',', array_fill(0, count($prog), '?')) . ')');
    $st->execute(array_keys($prog));
    foreach ($st->fetchAll() as $x) {
        $d = json_decode((string) $x['details'], true) ?: [];
        $id = (int) $x['eleve_id'];
        $act = (string) ($d['activite'] ?? '');
        if (!isset($prog[$id]['netsim'][$act]) || !preg_match('/: (\d+) étapes?, .*?(\d+) étapes? passées?$/u', (string) ($d['preuve'] ?? ''), $m)) {
            continue;
        }
        $a = ['total' => (int) $m[1], 'passees' => min((int) $m[1], (int) $m[2])];
        $deja = $prog[$id]['netsim'][$act]['passees_avant'] ?? null;
        if (!$deja || $a['passees'] < $deja['passees']) {
            $prog[$id]['netsim'][$act]['passees_avant'] = $a;
        }
    }
}

/** « 4 étapes réussies sur 6, dont 1 après coup · 2 passées ». */
function texte_bilan_etapes(array $b): string
{
    $s = fn(int $n) => $n > 1 ? 's' : '';
    return $b['reussies'] . ' étape' . $s($b['reussies']) . ' réussie' . $s($b['reussies']) . ' sur ' . $b['total']
        . ($b['apres'] ? ', dont ' . $b['apres'] . ' après coup' : '')
        . ($b['passees'] ? ' · ' . $b['passees'] . ' passée' . $s($b['passees']) : '')
        . ($b['ancien'] ? ' (travail plus ancien : on ne sait pas lesquelles)' : '');
}

/** Liste des étapes avec leur état (page de l'élève ; le Suivi la dessine dans admin.js, mêmes classes). */
function liste_etapes(array $liste): string
{
    $h = '<ol class="etapes-eleve">';
    foreach ($liste as $x) {
        if ($x['e'] !== 'o') {
            $h .= '<li class="et-' . ($x['e'] ?: 'vide') . '"><b>' . ETATS_ETAPE[$x['e']][0] . '</b><span>' . h($x['t'])
                . ' <em>' . h(ETATS_ETAPE[$x['e']][1]) . '</em></span></li>';
        }
    }
    return $h . '</ol>';
}
