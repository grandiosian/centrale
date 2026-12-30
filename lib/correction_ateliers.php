<?php
/**
 * Centrale élèves — ateliers proposés dans l'espace Présentation (« Correction ») de FicheStudio :
 * pour chaque classe, tous ses ateliers avec leur fiche papier et celui en cours ; et le cours du moment avec son atelier.
 * Lecture seule : ni le calendrier, ni les fiches, ni l'avancement de la correction ne sont modifiés ici.
 * Appelé par public/api/fichestudio.php?ateliers (fonctions de lib/admin_accueil.php et lib/reperes.php).
 */
declare(strict_types=1);

/** Niveau (« 5 ») écrit dans le nom d'un document : « AT_Reseau_5e_ILOTS » ; null s'il n'y en a pas. */
function niveau_document(string $doc): ?string
{
    return preg_match('/(?<!\d)([3-6]) ?(?:e|è|ème|eme)(?!\p{L})/iu', $doc, $m) ? $m[1] : null;
}

/**
 * Cours du moment, d'après l'emploi du temps (hors classes simulées) : celui en cours, sinon celui terminé depuis moins de
 * 10 min, sinon le prochain du jour. 'moment' => encours|fini|prochain.
 */
function cours_correction(): ?array
{
    $maintenant = new DateTimeImmutable('now', fuseau());
    $hm = $maintenant->format('H:i');
    $il_y_a_10 = $maintenant->modify('-10 minutes');
    $limite = $il_y_a_10->format('Y-m-d') === $maintenant->format('Y-m-d') ? $il_y_a_10->format('H:i') : '00:00';
    $trouve = [];
    foreach (seances_du_jour(aujourd_hui()) as $s) {   // triées par heure de début
        if ($s['statut'] === 'annule' || est_etablissement_simule($s['etablissement'])) {
            continue;
        }
        $moment = $s['debut'] > $hm ? 'prochain' : ($s['fin'] > $hm ? 'encours' : ($s['fin'] > $limite ? 'fini' : ''));
        if ($moment !== '') {
            $trouve[$moment] ??= $s;
        }
    }
    foreach (['encours', 'fini', 'prochain'] as $moment) {
        if (isset($trouve[$moment])) {
            $s = $trouve[$moment];
            return ['cible' => 'c' . $s['classe_id'] . ($s['groupe_id'] ? 'g' . $s['groupe_id'] : ''), 'intitule' => (string) $s['intitule'],
                    'debut' => $s['debut'], 'fin' => $s['fin'], 'moment' => $moment];
        }
    }
    return null;
}

/**
 * Tous les ateliers d'une classe : son calendrier (dans l'ordre), les autres ateliers de son niveau, puis les fiches papier
 * de son niveau (ou déjà corrigées avec elle) qui ne sont reliées à aucun de ces ateliers.
 * [ { cle, titre, groupe: calendrier|niveau|fiche, etat: encours|passe|avenir|'', ouvre_le, jusqu_au,
 *     fichier (nom du document, '' sans fiche), devine, present } ]
 */
function ateliers_correction_classe(array $classe): array
{
    static $catalogue = null, $documents = null, $fiches = [];
    if ($catalogue === null) {
        $catalogue = [];
        foreach (catalogue_ateliers() as $r) {
            $catalogue[$r['app'] . '|' . $r['atelier']] = $r;
        }
        $documents = documents_fichestudio();
    }
    $id = (int) $classe['id'];
    $niveau = niveau_classe((string) $classe['nom']);   // null (classe TEST) : tous les niveaux
    $courant = atelier_courant_classe($id);
    $fins = echeances_progression($id);
    $res = [];
    $ajouter = function (string $cle, string $titre, string $groupe, string $etat = '', string $ouvre_le = '', string $jusqu_au = '') use (&$res, &$fiches, $documents): void {
        $fiches[$cle] ??= fiche_pour_atelier($cle, $titre) ?? ['doc' => '', 'devine' => false];
        $fichier = $fiches[$cle]['doc'] !== '' ? nom_document_fichestudio($fiches[$cle]['doc']) : '';
        $res[$cle] = ['cle' => $cle, 'titre' => $titre, 'groupe' => $groupe, 'etat' => $etat, 'ouvre_le' => $ouvre_le, 'jusqu_au' => $jusqu_au,
                      'fichier' => $fichier, 'devine' => $fiches[$cle]['devine'], 'present' => in_array($fichier, $documents, true)];
    };

    foreach (progression_classe($id) as $r) {
        $cle = $r['app'] . '|' . $r['atelier'];
        $titre = $r['app'] === APP_PARCOURS ? (string) (parcours_par_id((int) $r['atelier'])['nom'] ?? 'Parcours') : (string) ($catalogue[$cle]['titre'] ?? $r['atelier']);
        $ouvre = (string) $r['ouvre_le'];
        $ajouter($cle, $titre, 'calendrier', $cle === ($courant['cle'] ?? '') ? 'encours' : ($ouvre !== '' && $ouvre <= aujourd_hui() ? 'passe' : 'avenir'),
            $ouvre, (string) ($fins[$r['app']][$r['atelier']] ?? ''));
    }
    if ($courant && !isset($res[$courant['cle']])) {   // en cours sans être au calendrier (parcours, ou atelier ouvert par les élèves)
        $ajouter($courant['cle'], $courant['titre'], 'calendrier', 'encours');
    }
    foreach ($catalogue as $cle => $r) {
        $n = (string) $r['niveau'];
        if (!isset($res[$cle]) && $r['etat'] === 'actif' && ($niveau === null || $n === '' || $n === $niveau . 'e')) {
            $ajouter($cle, (string) $r['titre'], 'niveau');
        }
    }

    $relies = array_flip(array_column($res, 'fichier'));
    $restants = array_filter($documents, fn($d) => $niveau === null || in_array(niveau_document($d), [null, $niveau], true));
    $st = db()->prepare('SELECT DISTINCT doc FROM fichestudio_avancement WHERE cible = ? OR cible LIKE ?');
    $st->execute(['c' . $id, 'c' . $id . 'g%']);
    foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $doc) {   // déjà corrigées avec la classe, même d'un autre niveau
        $restants[] = nom_document_fichestudio((string) $doc);
    }
    foreach (array_unique($restants) as $d) {
        if (!isset($relies[$d])) {
            $res['fiche:' . $d] = ['cle' => '', 'titre' => $d, 'groupe' => 'fiche', 'etat' => '', 'ouvre_le' => '', 'jusqu_au' => '',
                                   'fichier' => $d, 'devine' => false, 'present' => in_array($d, $documents, true)];
        }
    }
    return array_values($res);
}
