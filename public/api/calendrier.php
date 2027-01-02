<?php
/**
 * Modifier le Calendrier des ateliers depuis l'outil outils/centrale.mjs (lib/modifier_calendrier.php).
 *
 * POST { demande: { action, classes, … } }              → { ok, enregistre: false, empreinte, classes } : aperçu, rien n'est écrit
 * POST { demande: { … }, confirmer: "<empreinte>" }     → { ok, enregistre: true, … } si l'aperçu est toujours le même (409 sinon)
 *
 * Accès : clé du calendrier seulement (Réglages), en-tête X-Cle-Calendrier. Pas d'en-tête CORS, aucune session.
 */
declare(strict_types=1);

require __DIR__ . '/../../lib/api.php';
require_once __DIR__ . '/../../lib/simulation.php';
require_once __DIR__ . '/../../lib/cle_lecture.php';
require_once __DIR__ . '/../../lib/modifier_calendrier.php';

header('X-Content-Type-Options: nosniff');

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || !str_contains($_SERVER['CONTENT_TYPE'] ?? '', 'application/json')) {
    envoyer_json(405, ['ok' => false, 'erreur' => 'POST en JSON attendu.']);
}
$cle = cle_outil_recue('calendrier');
if (!cle_outil_valide('calendrier', $cle)) {
    envoyer_json(401, ['ok' => false, 'erreur' => $cle === ''
        ? 'Clé du calendrier absente : créez-la dans l’espace enseignant, page Réglages.'
        : 'Clé du calendrier refusée : elle a été remplacée ou supprimée dans les Réglages.']);
}
$e = json_decode((string) file_get_contents('php://input', false, null, 0, 64 * 1024), true);
$demande = is_array($e) && is_array($e['demande'] ?? null) ? $e['demande'] : [];
$confirmer = is_array($e) && is_string($e['confirmer'] ?? null) ? $e['confirmer'] : '';
synchroniser_ateliers_centrale();   // avant la transaction
try {
    $plan = $confirmer !== '' ? appliquer_calendrier($demande, $confirmer) : plan_calendrier($demande);
} catch (DemandeInvalide $x) {
    envoyer_json($confirmer !== '' ? 409 : 400, ['ok' => false, 'erreur' => $x->getMessage()]);
}
foreach ($plan['classes'] as $k => $p) {
    foreach (['avant', 'apres'] as $q) {
        $plan['classes'][$k][$q] = array_map(fn($l) => ['cle' => $l['app'] . '|' . $l['atelier'], 'titre' => titre_ligne_calendrier($l)] + $l, $p[$q]);
    }
}
envoyer_json(200, ['ok' => true, 'enregistre' => $confirmer !== ''] + $plan);
