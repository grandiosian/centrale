<?php
/**
 * Centrale élèves — frise de l'année, en bas de l'accueil enseignant : une bande par groupe de classes qui avancent ensemble,
 * leurs ateliers du Calendrier de septembre à juillet, et le repère « On est là » à la date du jour.
 *
 * Un atelier passé que la classe n'a pas fait (atelier_fait_classe) est retiré de la bande ; « Voir les non faits » le montre.
 * Le calendrier n'est jamais modifié : tout vient du Calendrier des ateliers (progression_classe) et de l'emploi du temps. L'atelier en cours
 * suit la même règle que « Correction » (atelier_courant_classe) : le dernier ouvert. Un atelier occupe donc la frise
 * jusqu'à l'ouverture du suivant ; le dernier s'arrête à sa dernière séance prévue, ou à aujourd'hui s'il est toujours en cours. Une classe simulée qui suit son niveau
 * (source « niveau ») montre le calendrier de la vraie classe suivie (« comme 5A »).
 */
declare(strict_types=1);

/**
 * Séances de l'année de toutes les classes d'un établissement : [classe_id => [dates]]. Même règle que seances_classe
 * (cours en classe entière et du premier groupe), mais chaque semaine n'est lue qu'une fois pour toutes les classes.
 */
function seances_annee_etablissement(array $etab, string $debut, string $fin): array
{
    $groupes = [];
    $jours = [];
    for ($lundi = lundi_de($debut); $lundi <= $fin; $lundi = ajouter_jours($lundi, 7)) {
        foreach (semaine_emploi_du_temps($etab, $lundi)['seances'] as $s) {
            $c = $s['classe_id'];
            if ($s['statut'] === 'annule' || $s['date'] < $debut || $s['date'] > $fin) {
                continue;
            }
            if ($s['groupe_id'] !== null) {
                $groupes[$c] ??= premier_groupe_cours($c) ?? 0;
                if ($s['groupe_id'] !== $groupes[$c]) {
                    continue;
                }
            }
            $jours[$c][$s['date']] = true;
        }
    }
    return array_map(function (array $j): array { ksort($j); return array_keys($j); }, $jours);
}

/** Réglage où l'enseignant a tranché « fait » (oui / non) pour un atelier passé d'une classe. $cle : « app|atelier ». */
function cle_frise_fait(int $classe_id, string $cle): string
{
    return 'frise_fait:' . $classe_id . ':' . $cle;
}

/**
 * La classe a-t-elle vraiment fait cet atelier passé ? Le choix de l'enseignant d'abord ; sinon une trace de travail :
 * sa fiche papier présentée à la classe dans FicheStudio, ou au moins 15 % des élèves qui y ont travaillé
 * (un élève curieux ne suffit pas). Un parcours sans choix est compté comme fait : ses traces sont dans plusieurs applications.
 */
function atelier_fait_classe(int $classe_id, string $cle, string $titre, array $activites): bool
{
    static $travail = [], $docs = [];
    $choix = reglage(cle_frise_fait($classe_id, $cle), '');
    if ($choix !== '') {
        return $choix === 'oui';
    }
    [$app, $atelier] = explode('|', $cle, 2);
    if ($app === APP_PARCOURS) {
        return true;
    }
    if (!isset($travail[$classe_id])) {
        $st = db()->prepare('SELECT p.app, p.activite, p.eleve_id FROM progression p JOIN eleves e ON e.id = p.eleve_id WHERE e.classe_id = ? AND e.actif = 1');
        $st->execute([$classe_id]);
        $travail[$classe_id] = $st->fetchAll();
        $st = db()->prepare('SELECT DISTINCT doc FROM fichestudio_avancement WHERE cible = ? OR cible LIKE ?');
        $st->execute(['c' . $classe_id, 'c' . $classe_id . 'g%']);
        $docs[$classe_id] = array_map(fn($d) => nom_document_fichestudio((string) $d), $st->fetchAll(PDO::FETCH_COLUMN));
    }
    $fiche = $docs[$classe_id] ? fiche_pour_atelier($cle, $titre) : null;
    if ($fiche && in_array(nom_document_fichestudio($fiche['doc']), $docs[$classe_id], true)) {
        return true;
    }
    $ids = array_flip(array_map(fn($a) => (string) ($a['id'] ?? ''), $activites));
    $eleves = [];
    foreach ($travail[$classe_id] as $t) {
        $a = (string) $t['activite'];
        if ($t['app'] === $app && (isset($ids[$a]) || $a === $atelier || str_starts_with($a, $atelier . '/'))) {
            $eleves[$t['eleve_id']] = true;
        }
    }
    $st = db()->prepare('SELECT COUNT(*) FROM eleves WHERE classe_id = ? AND actif = 1');
    $st->execute([$classe_id]);
    return count($eleves) >= max(1, (int) ceil(0.15 * (int) $st->fetchColumn()));
}

/**
 * Ateliers datés d'une classe, prêts à dessiner : [ {ateliers: [{cle, titre, fait}], debut, fin (incluse), derniere, seances, faites, etat} ].
 * etat : passe | en_cours | a_venir. Deux ateliers ouverts le même jour (0 séance) partagent le même bloc.
 * $lignes : progression_classe ; $seances : dates des cours de la classe ; $infos : (app, atelier) → {titre, activites}.
 */
function blocs_frise(int $classe_id, array $lignes, array $seances, string $date, string $fin_annee, callable $infos): array
{
    $blocs = [];
    foreach ($lignes as $r) {
        $d = (string) $r['ouvre_le'];
        if ($d === '') {
            continue;
        }
        $blocs[$d] ??= ['ateliers' => [], 'debut' => $d, 'seances' => 0];
        $blocs[$d]['ateliers'][] = ['cle' => $r['app'] . '|' . $r['atelier']] + $infos((string) $r['app'], (string) $r['atelier']);
        $blocs[$d]['seances'] += (int) $r['seances'];
    }
    ksort($blocs);
    $blocs = array_values($blocs);
    $debuts = array_column($blocs, 'debut');
    foreach ($blocs as $i => $b) {
        $n = max(1, $b['seances']);
        $suivant = $debuts[$i + 1] ?? null;
        $siennes = array_values(array_filter($seances, fn($s) => $s >= $b['debut'] && ($suivant === null || $s < $suivant)));
        $derniere = $siennes ? $siennes[min($n, count($siennes)) - 1] : null;
        // sans emploi du temps : une séance par semaine, comme le calcul des dates du Calendrier
        $fin = $suivant !== null ? ajouter_jours($suivant, -1) : ($derniere ?? ajouter_jours($b['debut'], 7 * $n - 1));
        $etat = $b['debut'] > $date ? 'a_venir' : ($suivant !== null && $suivant <= $date ? 'passe' : 'en_cours');
        if ($etat === 'en_cours') {
            $fin = max($fin, $date);   // séances prévues finies, rien après : il reste l'atelier de la classe jusqu'à aujourd'hui
        }
        foreach ($b['ateliers'] as $k => $a) {
            $b['ateliers'][$k] = ['cle' => $a['cle'], 'titre' => $a['titre'],
                                  'fait' => $etat !== 'passe' || atelier_fait_classe($classe_id, $a['cle'], $a['titre'], $a['activites'])];
        }
        $blocs[$i] = [
            'seances'  => $n,
            'derniere' => $derniere,
            'faites'   => $siennes ? max(1, min($n, count(array_filter($siennes, fn($s) => $s <= $date)))) : null,
            'fin'      => max($b['debut'], min($fin, $fin_annee)),
            'etat'     => $etat,
        ] + $b;
    }
    return $blocs;
}

/**
 * Classes qui avancent ensemble : même établissement, même niveau, mêmes ateliers dans le même état, à deux semaines près. Une bande par groupe,
 * dessinée avec les dates de sa première classe (celles de chacune sont dans la fiche de l'atelier).
 */
function grouper_lignes_frise(array $lignes): array
{
    $groupes = [];
    foreach ($lignes as $l) {
        $cle = (int) $l['classe']['etablissement_id'] . '|' . niveau_classe((string) $l['classe']['nom']) . json_encode(array_map(fn($b) => [$b['etat'], $b['ateliers']], $l['blocs'])) . ($l['modele'] ? 'm' : '');
        foreach ($groupes as $i => $g) {
            if ($g['cle'] !== $cle) {
                continue;   // pas les mêmes ateliers : rien à comparer (ni le même nombre de blocs)
            }
            $ecarts = array_map(fn($a, $b) => abs(strtotime($a['debut']) - strtotime($b['debut'])), $g['membres'][0]['blocs'], $l['blocs']);
            if (max($ecarts) <= 14 * 86400) {
                $groupes[$i]['membres'][] = $l;
                continue 2;
            }
        }
        $groupes[] = ['cle' => $cle, 'membres' => [$l]];
    }
    return array_column($groupes, 'membres');
}

/** Action « Fait » / « Pas fait » de la fiche d'un atelier de la frise. Le calendrier et le travail des élèves ne changent pas. */
function action_frise(string $action): void
{
    if ($action !== 'frise_fait') {
        return;
    }
    $cle = (string) ($_POST['cle'] ?? '');
    $fait = (string) ($_POST['fait'] ?? '');
    if (!preg_match('/^[*A-Za-z0-9_-]+\|[A-Za-z0-9_.\/-]+$/', $cle) || !in_array($fait, ['oui', 'non'], true)) {
        flash('Atelier inconnu.', 'err');
        rediriger('./');
    }
    foreach (array_unique(array_map('intval', (array) ($_POST['classes'] ?? []))) as $id) {
        if (classe_par_id_progression($id)) {
            definir_reglage(cle_frise_fait($id, $cle), $fait);
        }
    }
    rediriger('./#frise-annee');
}

/** Vraie classe du même niveau qu'une classe simulée dont l'atelier en cours, au calendrier, est $cle ; null si aucune. */
function classe_modele_frise(array $simulee, string $cle): ?array
{
    foreach (db()->query("SELECT c.*, COALESCE(e.nom, '') AS college FROM classes c LEFT JOIN etablissements e ON e.id = c.etablissement_id ORDER BY c.nom")->fetchAll() as $c) {
        if (niveau_classe((string) $c['nom']) !== niveau_classe((string) $simulee['nom']) || classe_est_fictive((string) $c['nom'], (string) $c['college'])) {
            continue;
        }
        $a = atelier_courant_classe((int) $c['id']);
        if ($a && $a['source'] === 'calendrier' && $a['cle'] === $cle) {
            return $c;
        }
    }
    return null;
}

/** Frise de l'année des classes de l'accueil. $classes : lignes de la table classes (vraies ou simulées, jamais mélangées). */
function section_frise_annee(array $classes, string $aujourdhui): void
{
    if (!$classes) {
        return;
    }
    $annee = annee_scolaire($aujourdhui);
    [$a1, $a2] = explode('-', $annee);
    $debut = min("$a1-09-01", max("$a1-08-01", $aujourdhui));   // fin août : la frise commence aujourd'hui
    $fin = max("$a2-07-07", $aujourdhui);

    $catalogue = ateliers_catalogue_par_cle();
    $infos = function (string $app, string $atelier) use ($catalogue): array {
        if ($app === APP_PARCOURS) {
            return ['titre' => (string) (parcours_par_id((int) $atelier)['nom'] ?? 'Parcours'), 'activites' => []];
        }
        $r = $catalogue[$app . '|' . $atelier] ?? [];
        return ['titre' => (string) (($r['titre'] ?? '') ?: $atelier), 'activites' => (array) ($r['activites'] ?? [])];
    };
    $seances = [];
    $lignes = [];
    $sans = [];
    foreach ($classes as $c) {
        $courant = atelier_courant_classe((int) $c['id']);
        // classe simulée qui suit son niveau : le calendrier de la vraie classe qui a cet atelier en cours
        $modele = $courant && $courant['source'] === 'niveau' ? classe_modele_frise($c, $courant['cle']) : null;
        $source = $modele ?? $c;
        $prog = array_filter(progression_classe((int) $source['id']), fn($r) => $r['ouvre_le'] !== '' && $r['ouvre_le'] >= "$a1-08-01" && $r['ouvre_le'] <= $fin);
        if (!$prog) {
            $sans[] = ['classe' => $c, 'courant' => $courant['titre'] ?? ''];
            continue;
        }
        $eid = (int) ($source['etablissement_id'] ?? 0);
        if ($eid && !isset($seances[$eid])) {
            $etab = etablissement_par_id($eid);
            $seances[$eid] = $etab ? seances_annee_etablissement($etab, "$a1-08-01", $fin) : [];
        }
        $lignes[] = ['classe' => $c, 'modele' => $modele, 'blocs' => blocs_frise((int) $source['id'], $prog, $seances[$eid][(int) $source['id']] ?? [], $aujourdhui, $fin, $infos),
                     'vacances' => $eid ? vacances_de($eid) : []];
    }

    // place d'une date sur la frise, en % (jours comptés en UTC : pas de décalage au changement d'heure)
    $jour = fn(string $d): int => intdiv((int) strtotime($d . ' UTC'), 86400);
    $total = $jour($fin) - $jour($debut) + 1;
    $pos = fn(string $d): float => round(max(0, min($total, $jour($d) - $jour($debut))) / $total * 100, 3);
    $style = fn(string $d1, string $d2): string => 'left:' . $pos($d1) . '%;width:' . round($pos(ajouter_jours($d2, 1)) - $pos($d1), 3) . '%';

    $mois = [];
    for ($m = substr($debut, 0, 7) . '-01'; $m <= $fin; $m = (new DateTimeImmutable($m))->modify('+1 month')->format('Y-m-d')) {
        $mois[] = ['debut' => max($m, $debut), 'fin' => min($fin, (new DateTimeImmutable($m))->format('Y-m-t')), 'nom' => MOIS[(int) substr($m, 5, 2)]];
    }
    $vacances = [];   // mêmes dates dans deux établissements : une seule bande
    foreach ($lignes as $l) {
        foreach ($l['vacances'] as $v) {
            if ($v['fin'] > $debut && $v['debut'] <= $fin) {
                $vacances[$v['debut'] . $v['fin']] = $v;
            }
        }
    }
    $groupes = grouper_lignes_frise($lignes);
    // par établissement : ses bandes, puis ses classes sans calendrier (regroupées par niveau et atelier en cours)
    $etabs = [];
    foreach ($groupes as $g) {
        $etabs[(int) $g[0]['classe']['etablissement_id']]['groupes'][] = $g;
    }
    foreach ($sans as $x) {
        $etabs[(int) $x['classe']['etablissement_id']]['sans'][niveau_classe((string) $x['classe']['nom']) . '|' . $x['courant']][] = $x;
    }
    $nom_etab = fn(int $id): string => $id ? ucfirst(preg_replace('/^coll[èe]ge\s+/iu', '', (string) (etablissement_par_id($id)['nom'] ?? 'Établissement')) ?? '') : 'Sans établissement';
    uksort($etabs, fn($a, $b) => [$a === 0, $nom_etab($a)] <=> [$b === 0, $nom_etab($b)]);
    $non_faits = false;
    $fiches = [];
    ?>
    <section class="frise" id="frise-annee" aria-label="Ateliers de l’année <?= h($annee) ?>">
        <?php ob_start(); ?>
        <div class="frise-corps" id="frise-corps">
            <div class="frise-grille">
                <div class="frise-fond" aria-hidden="true">
                    <?php foreach ($vacances as $v): ?><i class="frise-vacances" style="<?= $style(max($debut, $v['debut']), min($fin, ajouter_jours($v['fin'], -1))) ?>"></i><?php endforeach; ?>
                    <i class="frise-trait" style="left:<?= $pos($aujourdhui) ?>%"></i>
                </div>
                <div class="frise-echelle"><div class="frise-piste">
                    <?php foreach ($mois as $m): ?><span style="<?= $style($m['debut'], $m['fin']) ?>"><?= h($m['nom']) ?></span><?php endforeach; ?>
                    <b class="frise-ici<?= $pos($aujourdhui) > 90 ? ' a-gauche' : ($pos($aujourdhui) < 8 ? ' a-droite' : '') ?>" style="left:<?= $pos($aujourdhui) ?>%">On est là · <?= h(date_lisible($aujourdhui, false)) ?></b>
                </div></div>
                <?php foreach ($etabs as $eid => $e): ?>
                <div class="frise-etab" data-etab="<?= $eid ?>">
                <?php if (count($etabs) > 1): ?><h3 style="--etab:<?= h(couleur_etablissement($eid) ?: 'var(--doux)') ?>"><?= h($nom_etab($eid)) ?></h3><?php endif; ?>
                <?php foreach ($e['groupes'] ?? [] as $membres): $l = $membres[0]; $niv = niveau_classe((string) $l['classe']['nom']); ?>
                    <div class="frise-ligne" style="--niv:<?= h($niv ? COULEURS_NIVEAUX[$niv] : '#adb5bd') ?>">
                        <div class="frise-classes">
                            <?php foreach ($membres as $x): ?><span><?= pastille_menu($x['classe']) ?><?php if ($x['modele']): ?><small>comme <?= h(preg_replace('/-[A-Z]{3}$/', '', nom_court_classe($x['modele'])) ?? '') ?></small><?php endif; ?></span><?php endforeach; ?>
                        </div>
                        <div class="frise-piste">
                            <?php foreach ($l['blocs'] as $i => $b):
                                if ($b['fin'] < $debut) { continue; }
                                $faits = array_filter($b['ateliers'], fn($a) => $a['fait']);
                                foreach ($b['ateliers'] as $a) { if (!$a['fait']) { $non_faits = true; } }
                                $montres = $faits ?: $b['ateliers'];
                                $fiches[] = ['etat' => $b['etat'], 'ateliers' => $b['ateliers'],
                                    'classes' => array_map(fn($x) => ['id' => (int) ($x['modele'] ?? $x['classe'])['id'], 'nom' => nom_court_classe($x['modele'] ?? $x['classe']),
                                        'dates' => ($b['etat'] === 'a_venir' ? 'à partir du ' : 'du ') . date_lisible($x['blocs'][$i]['debut'])
                                            . ($x['blocs'][$i]['derniere'] ? ($b['etat'] === 'a_venir' ? ', jusqu’au ' : ' au ') . date_lisible($x['blocs'][$i]['derniere']) : ''),
                                        'seances' => $x['blocs'][$i]['seances'], 'seance' => $b['etat'] === 'en_cours' ? $x['blocs'][$i]['faites'] : null], $membres)];
                                $rangs = array_filter(array_map(fn($x) => $x['blocs'][$i]['faites'], $membres)); ?>
                                <button type="button" class="frise-bloc <?= $b['etat'] ?><?= $faits ? '' : ' non-fait' ?>" data-fiche="<?= count($fiches) - 1 ?>" style="<?= $style(max($debut, $b['debut']), $b['fin']) ?>"<?= $b['etat'] === 'en_cours' ? ' aria-current="date"' : '' ?>
                                    title="<?= h(implode(' + ', array_column($montres, 'titre')) . ($faits ? '' : ' (pas fait)')) ?>"><span><?= h(implode(' + ', array_column($montres, 'titre'))) ?></span><?php
                                    if ($b['etat'] === 'en_cours' && $rangs && count(array_unique(array_map(fn($x) => $x['blocs'][$i]['seances'], $membres))) === 1): ?><small>séance <?= min($rangs) === max($rangs) ? min($rangs) : min($rangs) . '-' . max($rangs) ?>/<?= $b['seances'] ?></small><?php endif; ?></button>
                            <?php endforeach;
                            $dernier = end($l['blocs']);
                            if ($dernier['etat'] === 'en_cours' && $pos($dernier['fin']) < 80): ?>
                                <a class="frise-suite" href="./?p=calendrier&amp;classe=<?= (int) ($l['modele'] ?? $l['classe'])['id'] ?>" style="left:<?= $pos(ajouter_jours($dernier['fin'], 1)) ?>%">Rien de prévu ensuite · compléter le calendrier</a>
                            <?php endif; ?>
                        </div>
                    </div>
                <?php endforeach; ?>
                <?php foreach ($e['sans'] ?? [] as $xs): ?>
                    <div class="frise-ligne sans-calendrier">
                        <div class="frise-classes"><?php foreach ($xs as $x): ?><a href="./?p=calendrier&amp;classe=<?= (int) $x['classe']['id'] ?>" title="Remplir son calendrier"><?= pastille_menu($x['classe']) ?></a><?php endforeach; ?></div>
                        <p><?= $xs[0]['courant'] !== '' ? 'En ce moment : <strong>' . h($xs[0]['courant']) . '</strong> · pas' : 'Pas' ?> d’atelier daté au calendrier.
                            <a href="./?p=calendrier&amp;classe=<?= (int) $xs[0]['classe']['id'] ?>">Remplir</a></p>
                    </div>
                <?php endforeach; ?>
                </div>
                <?php endforeach; ?>
            </div>
        </div>
        <?php $corps = ob_get_clean(); ?>
        <div class="frise-tete">
            <h2>L’année des ateliers</h2>
            <?php if (count($etabs) > 1): ?>
            <div class="frise-filtre" id="frise-filtre" role="group" aria-label="Établissement affiché">
                <button type="button" data-etab="" aria-pressed="true">Tous</button>
                <?php foreach (array_keys($etabs) as $eid): ?><button type="button" data-etab="<?= $eid ?>" aria-pressed="false"><?= h($nom_etab($eid)) ?></button><?php endforeach; ?>
            </div>
            <?php endif; ?>
            <p class="frise-legende" aria-hidden="true"><span class="l-passe">fait</span><span class="l-cours">en cours</span><span class="l-venir">à venir</span><span class="l-vacances">vacances</span></p>
            <div class="frise-resume">
                <?php foreach ($groupes as $membres):
                    $en_cours = array_values(array_filter($membres[0]['blocs'], fn($b) => $b['etat'] === 'en_cours'))[0] ?? null;
                    if ($en_cours): ?>
                        <span data-etab="<?= (int) $membres[0]['classe']['etablissement_id'] ?>"><?php foreach ($membres as $x) { echo pastille_menu($x['classe']); } ?> <?= h(implode(' + ', array_column($en_cours['ateliers'], 'titre'))) ?></span>
                    <?php endif;
                endforeach; ?>
            </div>
            <?php if ($non_faits): ?><button type="button" class="frise-outil" id="frise-non-faits" aria-pressed="false" title="Ateliers du calendrier dont la date est passée, sans travail d’élèves ni fiche présentée">Voir les non faits</button><?php endif; ?>
            <button type="button" class="frise-outil" id="frise-plier" aria-expanded="true" aria-controls="frise-corps">Réduire</button>
        </div>
        <?= $corps ?>
        <dialog class="frise-fiche" id="frise-fiche" aria-labelledby="frise-fiche-titre">
            <button type="button" class="frise-fermer" aria-label="Fermer">×</button>
            <h3 id="frise-fiche-titre"></h3>
            <ul id="frise-fiche-classes"></ul>
            <form method="post" id="frise-fiche-faits"><?= csrf() ?><input type="hidden" name="action" value="frise_fait"><input type="hidden" name="cle"><input type="hidden" name="fait"></form>
        </dialog>
        <script type="application/json" id="frise-donnees"><?= json_encode($fiches, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?></script>
    </section>
    <script>
    (function () {
        var f = document.getElementById('frise-annee'), b = document.getElementById('frise-plier'), CLE = 'centrale-frise-reduite';
        // Réduire / Afficher : retenu sur cet ordinateur
        function appliquer(reduite) {
            f.classList.toggle('reduite', reduite);
            b.setAttribute('aria-expanded', reduite ? 'false' : 'true');
            b.textContent = reduite ? 'Afficher' : 'Réduire';
        }
        try { appliquer(localStorage.getItem(CLE) === '1'); } catch (e) { /* rien */ }
        b.addEventListener('click', function () {
            var reduite = !f.classList.contains('reduite');
            appliquer(reduite);
            try { localStorage.setItem(CLE, reduite ? '1' : ''); } catch (e) { /* rien */ }
            document.dispatchEvent(new Event('centrale-vue'));   // la salle 3D prend la place libérée
        });
        var nf = document.getElementById('frise-non-faits');
        if (nf) {
            var texte = nf.textContent;
            nf.addEventListener('click', function () {
                var oui = f.classList.toggle('avec-non-faits');
                nf.setAttribute('aria-pressed', oui ? 'true' : 'false');
                nf.textContent = oui ? texte.replace('Voir', 'Cacher') : texte;
            });
        }
        // Filtre par établissement : retenu sur cet ordinateur
        var filtre = document.getElementById('frise-filtre'), CLE_E = 'centrale-frise-etab';
        function filtrer(etab) {
            var bouton = filtre.querySelector('[data-etab="' + etab + '"]');
            if (!bouton) { etab = ''; bouton = filtre.querySelector('[data-etab=""]'); }   // établissement supprimé depuis
            filtre.querySelectorAll('button').forEach(function (x) { x.setAttribute('aria-pressed', x === bouton ? 'true' : 'false'); });
            f.querySelectorAll('.frise-etab, .frise-resume > span').forEach(function (x) { x.hidden = etab !== '' && x.dataset.etab !== etab; });
        }
        if (filtre) {
            try { filtrer((localStorage.getItem(CLE_E) || '').replace(/\D/g, '')); } catch (e) { /* rien */ }
            filtre.addEventListener('click', function (ev) {
                var x = ev.target.closest('button');
                if (!x) return;
                filtrer(x.dataset.etab);
                try { localStorage.setItem(CLE_E, x.dataset.etab); } catch (e) { /* rien */ }
                document.dispatchEvent(new Event('centrale-vue'));   // la hauteur de la frise change
            });
        }
        // Fiche d'un atelier : dates de chaque classe, et « fait » / « pas fait » s'il est passé
        var fiches = JSON.parse(document.getElementById('frise-donnees').textContent), d = document.getElementById('frise-fiche'),
            liste = document.getElementById('frise-fiche-classes'), form = document.getElementById('frise-fiche-faits');
        function el(nom, texte, classe) { var e = document.createElement(nom); if (texte) e.textContent = texte; if (classe) e.className = classe; return e; }
        f.addEventListener('click', function (ev) {
            var bloc = ev.target.closest('.frise-bloc');
            if (!bloc) return;
            var x = fiches[bloc.dataset.fiche];
            document.getElementById('frise-fiche-titre').textContent = x.ateliers.map(function (a) { return a.titre; }).join(' + ');
            liste.replaceChildren.apply(liste, x.classes.map(function (c) {
                var li = el('li'), a = el('a', 'Calendrier');
                li.append(el('strong', c.nom), el('span', c.dates + (c.seance ? ' · séance ' + c.seance + ' sur ' + c.seances : ' · ' + c.seances + ' séance' + (c.seances > 1 ? 's' : ''))), a);
                a.href = './?p=calendrier&classe=' + c.id;
                return li;
            }));
            form.querySelectorAll('.frise-choix, [name="classes[]"]').forEach(function (e) { e.remove(); });
            form.hidden = x.etat !== 'passe';
            if (x.etat === 'passe') {
                x.classes.forEach(function (c) { var i = el('input'); i.type = 'hidden'; i.name = 'classes[]'; i.value = c.id; form.append(i); });
                x.ateliers.forEach(function (a) {
                    var p = el('p', '', 'frise-choix');
                    p.append(el('span', x.ateliers.length > 1 ? a.titre + ' :' : 'Cet atelier a été :'));
                    [['oui', 'Fait'], ['non', 'Pas fait']].forEach(function (c) {
                        var bt = el('button', c[1]);
                        bt.type = 'button';
                        bt.setAttribute('aria-pressed', a.fait === (c[0] === 'oui') ? 'true' : 'false');
                        bt.addEventListener('click', function () { form.elements.cle.value = a.cle; form.elements.fait.value = c[0]; form.submit(); });
                        p.append(bt);
                    });
                    form.append(p);
                });
            }
            d.showModal();
        });
        d.addEventListener('click', function (ev) { if (ev.target === d || ev.target.closest('.frise-fermer')) d.close(); });
        // téléphone : la frise défile en largeur, on la place sur aujourd'hui
        var g = f.querySelector('.frise-corps'), ici = f.querySelector('.frise-ici');
        if (ici && g.scrollWidth > g.clientWidth) g.scrollLeft = Math.max(0, ici.offsetLeft - g.clientWidth / 2);
    })();
    </script>
    <?php
}
