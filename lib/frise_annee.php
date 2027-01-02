<?php
/**
 * Centrale élèves — frise de l'année, en bas de l'accueil enseignant : une ligne par classe, ses ateliers du Calendrier
 * de septembre à juillet, et le repère « On est là » à la date du jour.
 *
 * Lecture seule : tout vient du Calendrier des ateliers (progression_classe) et de l'emploi du temps. L'atelier en cours
 * suit la même règle que « Correction » (atelier_courant_classe) : le dernier ouvert. Un atelier occupe donc la frise
 * jusqu'à l'ouverture du suivant ; le dernier s'arrête à sa dernière séance prévue. Une classe simulée qui suit son niveau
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

/**
 * Ateliers datés d'une classe, prêts à dessiner : [ {titres, debut, fin (incluse), derniere, seances, faites, etat} ].
 * etat : passe | en_cours | a_venir. Deux ateliers ouverts le même jour (0 séance) partagent le même bloc.
 * $lignes : progression_classe ; $seances : dates des cours de la classe ; $titre_de : (app, atelier) → titre.
 */
function blocs_frise(array $lignes, array $seances, string $date, string $fin_annee, callable $titre_de): array
{
    $blocs = [];
    foreach ($lignes as $r) {
        $d = (string) $r['ouvre_le'];
        if ($d === '') {
            continue;
        }
        $blocs[$d] ??= ['titres' => [], 'debut' => $d, 'seances' => 0];
        $blocs[$d]['titres'][] = $titre_de((string) $r['app'], (string) $r['atelier']);
        $blocs[$d]['seances'] += (int) $r['seances'];
    }
    ksort($blocs);
    $blocs = array_values($blocs);
    foreach ($blocs as $i => $b) {
        $n = max(1, $b['seances']);
        $suivant = $blocs[$i + 1]['debut'] ?? null;
        $siennes = array_values(array_filter($seances, fn($s) => $s >= $b['debut'] && ($suivant === null || $s < $suivant)));
        $derniere = $siennes ? $siennes[min($n, count($siennes)) - 1] : null;
        // sans emploi du temps : une séance par semaine, comme le calcul des dates du Calendrier
        $fin = $suivant !== null ? ajouter_jours($suivant, -1) : ($derniere ?? ajouter_jours($b['debut'], 7 * $n - 1));
        $blocs[$i] = [
            'seances'  => $n,
            'derniere' => $derniere,
            'faites'   => $siennes ? min($n, count(array_filter($siennes, fn($s) => $s <= $date))) : null,
            'fin'      => max($b['debut'], min($fin, $fin_annee)),
            'etat'     => $b['debut'] > $date ? 'a_venir' : ($suivant !== null && $suivant <= $date ? 'passe' : 'en_cours'),
        ] + $b;
    }
    return $blocs;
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
    $titre_de = function (string $app, string $atelier) use ($catalogue): string {
        if ($app === APP_PARCOURS) {
            return (string) (parcours_par_id((int) $atelier)['nom'] ?? 'Parcours');
        }
        return (string) (($catalogue[$app . '|' . $atelier]['titre'] ?? '') ?: $atelier);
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
        $lignes[] = ['classe' => $c, 'modele' => $modele, 'blocs' => blocs_frise($prog, $seances[$eid][(int) $source['id']] ?? [], $aujourdhui, $fin, $titre_de),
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
    ?>
    <section class="frise" id="frise-annee" aria-label="Ateliers de l’année <?= h($annee) ?>">
        <div class="frise-tete">
            <h2>L’année des ateliers <span><?= h($annee) ?></span></h2>
            <div class="frise-resume">
                <?php foreach ($lignes as $l):
                    $en_cours = array_values(array_filter($l['blocs'], fn($b) => $b['etat'] === 'en_cours'))[0] ?? null;
                    if ($en_cours): ?>
                        <span><?= pastille_classe($l['classe']) ?> <?= h(implode(' + ', $en_cours['titres'])) ?></span>
                    <?php endif;
                endforeach; ?>
            </div>
            <button type="button" class="frise-plier" id="frise-plier" aria-expanded="true" aria-controls="frise-corps">Réduire</button>
        </div>
        <div class="frise-corps" id="frise-corps">
            <?php if ($lignes): ?>
            <div class="frise-grille">
                <div class="frise-mois"><div class="frise-piste">
                    <?php foreach ($mois as $m): ?><span style="<?= $style($m['debut'], $m['fin']) ?>"><?= h($m['nom']) ?></span><?php endforeach; ?>
                    <b class="frise-ici<?= $pos($aujourdhui) > 90 ? ' a-gauche' : ($pos($aujourdhui) < 8 ? ' a-droite' : '') ?>" style="left:<?= $pos($aujourdhui) ?>%">On est là · <?= h(date_lisible($aujourdhui, false)) ?></b>
                </div></div>
                <?php foreach ($lignes as $l): $url = './?p=calendrier&classe=' . (int) ($l['modele'] ?? $l['classe'])['id']; ?>
                    <div class="frise-ligne">
                        <a class="frise-classe" href="<?= h($url) ?>"><?= pastille_classe($l['classe']) ?><?php if ($l['modele']): ?><small>comme <?= h(preg_replace('/-[A-Z]{3}$/', '', nom_court_classe($l['modele'])) ?? '') ?></small><?php endif; ?></a>
                        <div class="frise-piste">
                            <?php foreach ($l['vacances'] as $v):
                                if ($v['fin'] <= $debut || $v['debut'] > $fin) { continue; } ?>
                                <i class="frise-vacances" style="<?= $style(max($debut, $v['debut']), min($fin, ajouter_jours($v['fin'], -1))) ?>" title="<?= h($v['libelle']) ?>"></i>
                            <?php endforeach; ?>
                            <?php foreach ($l['blocs'] as $b):
                                if ($b['fin'] < $debut) { continue; }
                                $titre = implode(' + ', $b['titres']);
                                $etat = ['passe' => 'passé', 'en_cours' => 'en cours', 'a_venir' => 'à venir'][$b['etat']];
                                $info = $titre . ' — ' . $etat . ($b['etat'] === 'a_venir' ? "\nS’ouvre le " : "\nOuvert le ") . date_lisible($b['debut']) . ($b['derniere'] ? ', dernière séance prévue le ' . date_lisible($b['derniere']) : '')
                                    . "\n" . ($b['etat'] === 'en_cours' && $b['faites'] !== null ? 'Séance ' . max(1, $b['faites']) . ' sur ' . $b['seances'] : $b['seances'] . ' séance' . ($b['seances'] > 1 ? 's' : '')); ?>
                                <a class="frise-bloc <?= $b['etat'] ?>" href="<?= h($url) ?>" style="<?= $style(max($debut, $b['debut']), $b['fin']) ?>" title="<?= h($info) ?>"<?= $b['etat'] === 'en_cours' ? ' aria-current="date"' : '' ?>><span><?= h($titre) ?></span></a>
                            <?php endforeach; ?>
                            <i class="frise-trait" style="left:<?= $pos($aujourdhui) ?>%"></i>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
            <?php endif; ?>
            <?php if ($sans): ?>
                <p class="frise-sans"><?= $lignes ? 'Sans calendrier cette année :' : 'Aucune de ces classes n’a d’atelier daté cette année. Choisissez une classe pour remplir son calendrier :' ?>
                    <?php foreach ($sans as $c): ?><a href="./?p=calendrier&amp;classe=<?= (int) $c['classe']['id'] ?>"><?= pastille_classe($c['classe']) ?><?= $c['courant'] !== '' ? ' ' . h($c['courant']) : '' ?></a><?php endforeach; ?></p>
            <?php endif; ?>
        </div>
    </section>
    <script>
    (function () {   // Réduire / Afficher : retenu sur cet ordinateur
        var f = document.getElementById('frise-annee'), b = document.getElementById('frise-plier'), CLE = 'centrale-frise-reduite';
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
        // téléphone : la frise défile en largeur, on la place sur aujourd'hui
        var g = f.querySelector('.frise-corps'), ici = f.querySelector('.frise-ici');
        if (ici && g.scrollWidth > g.clientWidth) g.scrollLeft = Math.max(0, ici.offsetLeft - g.clientWidth / 2);
    })();
    </script>
    <?php
}
