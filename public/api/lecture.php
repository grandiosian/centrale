<?php
/**
 * État de la Centrale, en lecture seule, pour l'outil outils/centrale.mjs (lib/controle.php).
 *
 * GET ?etat            → { ok, date, version, copies, classes, ateliers, documents, constats }
 * GET ?correction      → { ok, correction: [{ classe, groupe, doc, feuilles, reperes }] } : où en est la correction projetée
 * GET ?document=<nom>  → { ok, nom, pages, feuilles, images, constats } : images d'un document FicheStudio (fiche papier)
 * GET ?contenu=<nom>   → { ok, nom, contenu: { name, pages } } : le document sans ses images, pour relire textes, corrigés et barème
 *
 * Accès : clé de lecture (Réglages de l'espace enseignant), en-tête X-Cle-Lecture ou Authorization: Bearer ; ou session
 * enseignant. La clé ne permet que ces lectures. Pas d'en-tête CORS : aucun autre site ne peut lire.
 * Rien sur les élèves pris un par un : des effectifs et des moyennes de classe.
 */
declare(strict_types=1);

require __DIR__ . '/../../lib/api.php';
require_once __DIR__ . '/../../lib/cle_lecture.php';
require_once __DIR__ . '/../../lib/controle.php';

header('X-Content-Type-Options: nosniff');

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
    envoyer_json(405, ['ok' => false, 'erreur' => 'Lecture seule : GET.']);
}
$cle = cle_outil_recue('lecture');
if (!cle_outil_valide('lecture', $cle) && !session_enseignant()) {
    envoyer_json(401, ['ok' => false, 'cle' => $cle === '' ? 'absente' : 'refusee', 'erreur' => $cle === ''
        ? 'Clé de lecture absente : créez-la dans l’espace enseignant, page Réglages.'
        : 'Clé de lecture refusée : elle a été remplacée ou supprimée dans les Réglages.']);
}
lecture_seule();

if (isset($_GET['etat'])) {
    envoyer_json(200, ['ok' => true] + etat_centrale());
}
if (isset($_GET['correction'])) {
    envoyer_json(200, ['ok' => true, 'correction' => lecture_correction()]);
}
if (isset($_GET['document'])) {
    $d = controle_document((string) $_GET['document']);
    envoyer_json($d ? 200 : 404, $d ? ['ok' => true] + $d : ['ok' => false, 'erreur' => 'Document introuvable.']);
}
if (isset($_GET['contenu'])) {
    $d = lecture_contenu((string) $_GET['contenu']);
    envoyer_json($d ? 200 : 404, $d ? ['ok' => true] + $d : ['ok' => false, 'erreur' => 'Document introuvable ou illisible.']);
}
envoyer_json(400, ['ok' => false, 'erreur' => 'Demande inconnue : ?etat, ?correction, ?document=<nom> ou ?contenu=<nom>.']);
