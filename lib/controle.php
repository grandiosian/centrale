<?php
/**
 * Centrale élèves — lecture et contrôle de l'état de la Centrale, pour l'outil en ligne de commande outils/centrale.mjs
 * (public/api/lecture.php) : classes, calendrier, catalogue, documents, et la liste de ce qui cloche.
 *
 * Lecture seule : lecture_seule() interdit toute écriture à SQLite pour le reste de la requête.
 * Rien sur les élèves pris un par un : ni numéro, ni surnom, ni code, seulement des effectifs et des moyennes de classe.
 *
 * Un constat : { gravite: erreur|attention|info, domaine: calendrier|ateliers|images, sujet, message }
 *   erreur    : quelque chose manque ou ne marche pas pour les élèves ou l'enseignant
 *   attention : probablement à corriger
 *   info      : normal dans certains cas, bon à savoir
 */
declare(strict_types=1);

require_once __DIR__ . '/simulation.php';
require_once __DIR__ . '/admin_accueil.php';        // atelier_courant_classe(), fiche_pour_atelier(), documents_fichestudio()
require_once __DIR__ . '/reperes.php';              // atelier où travaillent les élèves, à défaut de calendrier
require_once __DIR__ . '/correction_ateliers.php';  // avancement_ateliers_classe()

/** Plus aucune écriture dans la base jusqu'à la fin de la requête (le catalogue est d'abord mis au niveau des fichiers déployés). */
function lecture_seule(): void
{
    synchroniser_ateliers_centrale();
    db()->exec('PRAGMA query_only = ON');
}

/* ---------- Lecture ---------- */

function constat(string $gravite, string $domaine, string $sujet, string $message): array
{
    return ['gravite' => $gravite, 'domaine' => $domaine, 'sujet' => $sujet, 'message' => $message];
}

/** Classes avec leur calendrier et leur atelier en cours. $catalogue : « app|atelier » => ligne de catalogue_ateliers(). */
function lecture_classes(array $catalogue, array $documents): array
{
    $pdo = db();
    $groupes = [];
    foreach ($pdo->query('SELECT classe_id, nom FROM groupes ORDER BY ordre, nom') as $g) {
        $groupes[(int) $g['classe_id']][] = (string) $g['nom'];
    }
    $nb = $pdo->query('SELECT classe_id, COUNT(*) FROM eleves WHERE actif = 1 GROUP BY classe_id')->fetchAll(PDO::FETCH_KEY_PAIR);
    $cours = $pdo->query('SELECT classe_id, COUNT(*) FROM cours GROUP BY classe_id')->fetchAll(PDO::FETCH_KEY_PAIR);
    $etabs = array_column($pdo->query('SELECT id, nom FROM etablissements')->fetchAll(), 'nom', 'id');
    $fiches = [];
    $res = [];
    foreach ($pdo->query('SELECT * FROM classes ORDER BY nom COLLATE NOCASE')->fetchAll() as $c) {
        $id = (int) $c['id'];
        $etab = (string) ($etabs[$c['etablissement_id'] ?? 0] ?? '');
        $fins = echeances_progression($id);
        $courant = atelier_courant_classe($id);
        $lignes = progression_classe($id);
        $suivi = avancement_ateliers_classe($id, array_intersect_key($catalogue, array_flip(array_map(fn($r) => $r['app'] . '|' . $r['atelier'], $lignes)) + [$courant['cle'] ?? '' => 1]));
        $calendrier = [];
        foreach ($lignes as $r) {
            $cle = $r['app'] . '|' . $r['atelier'];
            $parcours = $r['app'] === APP_PARCOURS ? parcours_par_id((int) $r['atelier']) : null;
            $titre = (string) ($parcours['nom'] ?? $catalogue[$cle]['titre'] ?? $r['atelier']);
            $fiches[$cle] ??= $r['app'] === APP_PARCOURS ? null : lecture_fiche($cle, $titre, $documents);
            $calendrier[] = ['cle' => $cle, 'titre' => $titre, 'seances' => $r['seances'], 'ouvre_le' => (string) $r['ouvre_le'],
                'jusqu_au' => (string) ($fins[$r['app']][$r['atelier']] ?? ''), 'date_fixe' => (bool) $r['date_fixe'], 'revision' => (bool) $r['revision'],
                'fiche' => $fiches[$cle], 'suivi' => $suivi[$cle]['c' . $id] ?? null];
        }
        $res[] = ['id' => $id, 'nom' => (string) $c['nom'], 'niveau' => niveau_classe((string) $c['nom']) ?? '', 'etablissement' => $etab,
            'fictive' => classe_est_fictive((string) $c['nom'], $etab), 'acces_libre' => est_classe_acces_libre((string) $c['nom']),
            'eleves' => (int) ($nb[$id] ?? 0), 'groupes' => $groupes[$id] ?? [], 'cours' => (int) ($cours[$id] ?? 0),
            'en_cours' => $courant ? $courant + ['suivi' => $suivi[$courant['cle']]['c' . $id] ?? null] : null, 'calendrier' => $calendrier];
    }
    return $res;
}

/** Version papier d'un atelier : { doc, devine (trouvée par ressemblance du nom), present } ou null. */
function lecture_fiche(string $cle, string $titre, array $documents): ?array
{
    $f = fiche_pour_atelier($cle, $titre);
    if (!$f) {
        return null;
    }
    $doc = nom_document_fichestudio((string) $f['doc']);
    return ['doc' => $doc, 'devine' => (bool) $f['devine'], 'present' => in_array($doc, $documents, true)];
}

function lecture_catalogue(array $catalogue, array $documents): array
{
    return array_values(array_map(fn($r) => [
        'cle' => $r['app'] . '|' . $r['atelier'], 'app' => (string) $r['app'], 'atelier' => (string) $r['atelier'], 'titre' => (string) $r['titre'],
        'niveau' => (string) $r['niveau'], 'etat' => (string) $r['etat'], 'source' => (string) $r['source'], 'version' => (string) $r['version'],
        'duree' => (string) $r['duree'], 'resume' => (string) $r['resume'], 'competences' => $r['codes'],
        'activites' => array_map(fn($a) => ['id' => (string) ($a['id'] ?? ''), 'titre' => (string) ($a['titre'] ?? '')], $r['activites']),
        'fiche' => lecture_fiche($r['app'] . '|' . $r['atelier'], (string) $r['titre'], $documents),
    ], $catalogue));
}

function lecture_documents(array $documents): array
{
    return array_map(function (string $d): array {
        $f = DOSSIER_DATA . '/fichestudio/' . $d . '.fstudio';
        return ['nom' => $d, 'octets' => (int) @filesize($f), 'maj' => (int) @filemtime($f)];
    }, $documents);
}

/** Mots qui peuvent porter une majuscule dans un repère sans être un nom (comparés en minuscules, sans accents). */
const MOTS_REPERE = 'a absence absent absente absents activite afaire algorithme apres arret arrete arretes attention au aucun aussi autre avant avec avance bien bilan bloc blocs bonne but cahier capteur ce cette chaque classe classes commence commencer commences compris consigne controle copier correction corrige corriger corriges cours dans de debut demain depuis dernier derniere des deux difficile distribuer document donner donc du elle eleve eleves en encore encours ensuite entre equipe est et etape etapes evaluation exercice exercices faire fait faite faites faits fiche fiches feuille feuilles fin fini finie finir finis finition groupe groupes heure hors ici il ils ilot incident internet jamais jeudi jour jusqu la lancer le lecture les lire lundi mais manque mardi mercredi mettre mise moitie montrer ne noel non note noter nous on ordi ordinateur ordinateurs ou oral oublie page pages panne papier par partie pas passer peu plus portables pour pourquoi premiere presque prevoir prochain prochaine prochains programme projet quand que question questions qui rapide rappel rappeler ramasser refaire relire rendre reprendre reprise reseau ressource ressources restait reste rester retard retour reunion revenir revoir rien robot robots salle samedi sans scratch seance seances segpa si sortie suite suivant suivante sujet sur synthese tablettes tableau technologie temps termine terminer test tous tout toute toutes tp travail trois trop un une vacances vendredi verifier vers video voir vu vue toussaint paques hiver printemps janvier fevrier mars avril mai juin juillet septembre octobre novembre decembre arduino microbit hautiers camus';

/**
 * Texte d'un repère, sans ce qui ressemble à un nom d'élève : la Centrale ne connaît aucun nom, elle masque donc tout mot
 * à majuscule qui n'est ni courant (MOTS_REPERE), ni dans un titre du catalogue, ni une référence (P05, R1).
 * Un prénom écrit sans majuscule n'est pas reconnu.
 */
function texte_repere_sans_nom(string $texte): string
{
    static $connus = null;
    $simple = fn(string $m): string => strtr(mb_strtolower($m), ['é' => 'e', 'è' => 'e', 'ê' => 'e', 'ë' => 'e', 'à' => 'a', 'â' => 'a', 'î' => 'i', 'ï' => 'i', 'ô' => 'o', 'û' => 'u', 'ù' => 'u', 'ç' => 'c', 'œ' => 'oe']);
    if ($connus === null) {
        $titres = implode(' ', array_column(catalogue_ateliers(), 'titre'));
        $connus = array_flip(array_map($simple, preg_split('/[^\p{L}\p{M}]+/u', MOTS_REPERE . ' ' . $titres, -1, PREG_SPLIT_NO_EMPTY)));
    }
    return (string) preg_replace_callback('/(?<![\p{L}\p{N}])\p{Lu}[\p{L}\p{M}]+(?!\p{N})/u', fn($m) => isset($connus[$simple($m[0])]) ? $m[0] : '(mot masqué)', mb_substr(trim($texte), 0, 500));
}

/**
 * Correction projetée avec FicheStudio, par classe ou groupe et par document : feuilles vues et repères « Fin de cours ».
 * « texte » : ce que l'enseignant a écrit sur le repère (retard, partie non faite…), '' s'il a gardé « Fin de cours JJ/MM » ;
 * les mots qui pourraient être des noms d'élèves sont masqués (texte_repere_sans_nom).
 * Les dates sont en secondes.
 */
function lecture_correction(): array
{
    $noms = [];
    foreach (db()->query('SELECT id, nom FROM classes')->fetchAll() as $c) {
        $noms['c' . $c['id']] = [(string) $c['nom'], ''];
    }
    foreach (db()->query('SELECT g.id, g.classe_id, g.nom, c.nom AS classe FROM groupes g JOIN classes c ON c.id = g.classe_id')->fetchAll() as $g) {
        $noms['c' . $g['classe_id'] . 'g' . $g['id']] = [(string) $g['classe'], (string) $g['nom']];
    }
    $position = fn(array $p): array => ['etape' => (int) ($p['shown'] ?? 0), 'total' => (int) ($p['total'] ?? 0), 'le' => intdiv((int) ($p['at'] ?? 0), 1000)];
    $documents = documents_fichestudio();
    $res = [];
    foreach (db()->query('SELECT cible, doc, valeur FROM fichestudio_avancement ORDER BY cible, doc')->fetchAll() as $r) {
        $v = json_decode((string) $r['valeur'], true);
        if (!isset($noms[$r['cible']]) || !is_array($v)) {
            continue;
        }
        $reperes = array_filter((array) ($v['reperes'] ?? (empty($v['mark']) ? [] : [$v['mark']])), 'is_array');
        $doc = nom_document_fichestudio((string) $r['doc']);
        $res[] = ['classe' => $noms[$r['cible']][0], 'groupe' => $noms[$r['cible']][1], 'doc' => $doc, 'present' => in_array($doc, $documents, true),
            'feuilles' => array_map($position, array_filter((array) ($v['pages'] ?? []), 'is_array')),
            'reperes' => array_values(array_map(fn($p) => ['feuille' => (string) ($p['page'] ?? ''), 'texte' => texte_repere_sans_nom((string) ($p['t'] ?? $p['pt']['t'] ?? ''))] + $position($p), $reperes))];
    }
    return $res;
}

/** Tout l'état lu par l'outil, avec les constats (sauf les images des documents : un appel par document, controle_document). */
function etat_centrale(): array
{
    $catalogue = [];
    foreach (catalogue_ateliers() as $r) {
        $catalogue[$r['app'] . '|' . $r['atelier']] = $r;
    }
    $documents = documents_fichestudio();
    $classes = lecture_classes($catalogue, $documents);
    return ['date' => aujourd_hui(), 'version' => version_deployee(), 'copies' => copies_applications(), 'classes' => $classes,
        'ateliers' => lecture_catalogue($catalogue, $documents), 'documents' => lecture_documents($documents),
        'constats' => [...controle_calendriers($classes, $catalogue), ...controle_niveaux($classes),
            ...controle_ateliers($catalogue, $classes, $documents), ...controle_visuels($catalogue)]];
}

/* ---------- Contrôle du calendrier ---------- */

function controle_calendriers(array $classes, array $catalogue): array
{
    $auj = aujourd_hui();
    $jour = fn(string $d): string => (new DateTimeImmutable($d))->format('d/m/Y');
    $res = [];
    foreach ($classes as $c) {
        if ($c['acces_libre']) {
            continue;   // classe de test : tous les ateliers ouverts, pas de calendrier à respecter
        }
        $dire = function (string $gravite, string $message) use (&$res, $c): void {
            $res[] = constat($gravite, 'calendrier', $c['nom'], $message);
        };
        if (!$c['cours']) {
            $dire('info', 'Pas d’emploi du temps : les dates sont comptées à une séance par semaine.');
        }
        if (!$c['calendrier']) {
            $dire($c['fictive'] ? 'info' : 'attention', 'Pas de calendrier' . ($c['en_cours'] ? ' (en cours : « ' . $c['en_cours']['titre'] . ' », d’après ' . lecture_source($c['en_cours']['source']) . ').' : '.'));
            continue;
        }
        $etab = (int) (classe_par_id_progression($c['id'])['etablissement_id'] ?? 0);
        $dates = array_values(array_filter($c['calendrier'], fn($r) => $r['ouvre_le'] !== ''));
        $seances = $dates && $c['cours'] ? seances_annee_classe($c['id'], max(array_column($dates, 'ouvre_le'))) : [];

        $avant = null;
        foreach ($c['calendrier'] as $r) {
            $t = '« ' . $r['titre'] . ' »';
            [$app, $atelier] = explode('|', $r['cle'], 2);
            if ($app === APP_PARCOURS) {
                $p = parcours_par_id((int) $atelier);
                $pour = array_filter(array_map('trim', explode(',', (string) ($p['classes'] ?? ''))));
                if (!$p) {
                    $dire('erreur', "Le parcours n° $atelier n’existe plus.");
                } elseif (!$p['etapes']) {
                    $dire('erreur', "Le parcours $t n’a aucune étape : il n’est pas montré aux élèves.");
                } elseif ($pour && !in_array(mb_strtoupper($c['nom']), array_map('mb_strtoupper', $pour), true)) {
                    $dire('erreur', "Le parcours $t est au calendrier mais pas réservé à cette classe : il n’est pas montré aux élèves.");
                }
            } elseif (!isset($catalogue[$r['cle']])) {
                $dire('erreur', "L’atelier $t ({$r['cle']}) n’est pas au catalogue.");
            } else {
                if ($catalogue[$r['cle']]['etat'] !== 'actif') {
                    $dire('erreur', "L’atelier $t est retiré du catalogue.");
                }
                $n = (string) $catalogue[$r['cle']]['niveau'];
                if ($n !== '' && $c['niveau'] !== '' && $n !== $c['niveau'] . 'e') {
                    $dire('attention', "L’atelier $t est prévu pour le niveau $n.");
                }
            }
            if ($r['ouvre_le'] === '') {
                $dire('attention', "$t n’a pas de date : les élèves ne le voient pas.");
                continue;
            }
            if ($avant && $r['ouvre_le'] < $avant['ouvre_le']) {
                $dire('attention', "$t s’ouvre le {$jour($r['ouvre_le'])}, avant « {$avant['titre']} » ({$jour($avant['ouvre_le'])}) placé plus haut.");
            }
            $avant = $r;
            if ($r['ouvre_le'] >= $auj && $etab) {
                if (($v = en_vacances($etab, $r['ouvre_le'])) !== null) {
                    $dire('attention', "$t s’ouvre le {$jour($r['ouvre_le'])}, pendant les vacances ($v).");
                } elseif ($seances && !in_array($r['ouvre_le'], $seances, true)) {
                    $dire('attention', "$t s’ouvre le {$jour($r['ouvre_le'])}, un jour sans cours pour cette classe.");
                }
            }
        }

        usort($dates, fn($u, $v) => strcmp($u['ouvre_le'], $v['ouvre_le']));
        foreach ($dates as $i => $r) {   // assez de séances avant l'ouverture du suivant ?
            $suivant = array_values(array_filter(array_slice($dates, $i + 1), fn($s) => $s['ouvre_le'] > $r['ouvre_le']))[0] ?? null;
            if (!$seances || $r['seances'] < 1 || ($suivant ? $suivant['ouvre_le'] : $r['ouvre_le']) < $auj) {
                continue;
            }
            $n = count(array_filter($seances, fn($s) => $s >= $r['ouvre_le'] && (!$suivant || $s < $suivant['ouvre_le'])));
            if ($n < $r['seances']) {
                $dire('attention', "« {$r['titre']} » prévoit {$r['seances']} séances, mais il n’y en a que $n "
                    . ($suivant ? "avant « {$suivant['titre']} » ({$jour($suivant['ouvre_le'])})." : 'd’ici la fin de l’année.'));
            }
        }
        $dernier = end($dates) ?: null;
        if ($dernier && $dernier['jusqu_au'] !== '' && $dernier['jusqu_au'] < $auj) {
            $dire('attention', "Le calendrier est terminé depuis le {$jour($dernier['jusqu_au'])} (« {$dernier['titre']} ») : rien n’est prévu ensuite.");
        }
    }
    return $res;
}

function lecture_source(string $source): string
{
    return ['calendrier' => 'son calendrier', 'niveau' => 'les vraies classes de son niveau', 'parcours' => 'son parcours', 'plateforme' => 'le travail des élèves'][$source] ?? $source;
}

/** Classes dont l'atelier en cours n'est pas celui de la plupart des vraies classes de leur niveau (5SIM comprise). */
function controle_niveaux(array $classes): array
{
    $compte = [];
    $titres = [];
    foreach ($classes as $c) {
        if (!$c['fictive'] && $c['niveau'] !== '' && $c['en_cours']) {
            $compte[$c['niveau']][$c['en_cours']['cle']] = ($compte[$c['niveau']][$c['en_cours']['cle']] ?? 0) + 1;
            $titres[$c['en_cours']['cle']] = $c['en_cours']['titre'];
        }
    }
    $res = [];
    foreach ($classes as $c) {
        $n = $compte[$c['niveau']] ?? [];
        arsort($n);
        $cle = (string) array_key_first($n);
        if ($c['acces_libre'] || !$c['en_cours'] || !$n || $c['en_cours']['cle'] === $cle || ($n[$c['en_cours']['cle']] ?? 0) === $n[$cle]) {
            continue;
        }
        $res[] = constat('info', 'calendrier', $c['nom'], "En cours : « {$c['en_cours']['titre']} » (d’après " . lecture_source($c['en_cours']['source'])
            . "), alors que la plupart des {$c['niveau']}e en sont à « {$titres[$cle]} » ({$n[$cle]} classe" . ($n[$cle] > 1 ? 's' : '') . ' sur ' . array_sum($n) . ').');
    }
    return $res;
}

/* ---------- Contrôle des ateliers ---------- */

function controle_ateliers(array $catalogue, array $classes, array $documents): array
{
    $res = [];
    $nom = fn(array $r): string => $r['app'] . ' · ' . ($r['titre'] !== '' ? $r['titre'] : $r['atelier']);
    $au_calendrier = [];
    foreach ($classes as $c) {
        foreach ($c['calendrier'] as $r) {
            $au_calendrier[$r['cle']][] = $c['nom'];
        }
    }
    foreach ($catalogue as $cle => $r) {
        if ($r['etat'] !== 'actif') {
            continue;
        }
        $manque = array_keys(array_filter(['titre' => trim((string) $r['titre']) === '', 'résumé' => trim((string) $r['resume']) === '', 'compétences' => !$r['codes']]));
        if ($manque) {
            $res[] = constat('info', 'ateliers', $nom($r), 'Fiche du catalogue sans ' . implode(', sans ', $manque) . '.');
        }
        if (!$r['activites']) {
            $res[] = constat('info', 'ateliers', $nom($r), 'Aucune activité déclarée : pas de suivi possible des élèves.');
        }
        $fiche = lecture_fiche($cle, (string) $r['titre'], $documents);
        if ($r['app'] === 'technostudio' && isset($au_calendrier[$cle]) && !$fiche) {
            $res[] = constat('info', 'ateliers', $nom($r), 'Au calendrier (' . implode(', ', $au_calendrier[$cle]) . ') sans fiche papier reliée.');
        }
    }
    foreach (db()->query("SELECT cle, valeur FROM reglages WHERE cle LIKE 'fiche_atelier:%' AND valeur <> ''") as $r) {
        $cle = substr((string) $r['cle'], strlen('fiche_atelier:'));
        $doc = nom_document_fichestudio((string) $r['valeur']);
        if (!in_array($doc, $documents, true)) {
            $res[] = constat('erreur', 'ateliers', isset($catalogue[$cle]) ? $nom($catalogue[$cle]) : $cle, "Sa fiche papier « $doc » n’est pas sur la Centrale.");
        }
    }
    $apps = array_flip(array_column(db()->query('SELECT app FROM ateliers')->fetchAll(), 'app'));
    foreach (db()->query('SELECT e.titre, e.app, e.activite, p.nom FROM parcours_etapes e JOIN parcours p ON p.id = e.parcours_id ORDER BY p.nom, e.ordre')->fetchAll() as $e) {
        if (!isset($apps[$e['app']])) {
            $res[] = constat('erreur', 'ateliers', 'Parcours · ' . $e['nom'], "L’étape « {$e['titre']} » ouvre une application inconnue ({$e['app']}).");
        } elseif ($e['activite'] !== '' && atelier_de_activite((string) $e['app'], (string) $e['activite']) === null) {
            $res[] = constat('attention', 'ateliers', 'Parcours · ' . $e['nom'], "L’étape « {$e['titre']} » ouvre une activité absente du catalogue ({$e['app']} : {$e['activite']}).");
        }
    }
    foreach (apps_ateliers_centrale() as $app) {
        foreach (array_keys(fichiers_ateliers_centrale($app)) as $id) {
            [$j, , $err] = lire_atelier_centrale($app, $id);
            if (!$j) {
                $res[] = constat('erreur', 'ateliers', "$app · $id", $err);
            } elseif ($app === 'technostudio') {
                array_push($res, ...controle_atelier_technostudio($j));
            }
        }
    }
    return $res;
}

/** Feuilles vides, exercices sans réponse prévue et images absentes d'un atelier TechnoStudio transféré par la Centrale. */
function controle_atelier_technostudio(array $w): array
{
    $res = [];
    $sujet = 'technostudio · ' . $w['title'];
    $codes = codes_feuilles_technostudio($w);
    foreach ($w['steps'] as $i => $s) {
        $blocs = array_filter((array) ($s['blocks'] ?? []), 'is_array');
        if (!$blocs) {
            $res[] = constat('attention', 'ateliers', $sujet, "Feuille {$codes[$i]} vide.");
        }
        foreach ($blocs as $n => $b) {
            $ou = "Feuille {$codes[$i]}, bloc " . ($n + 1) . ' (' . ($b['type'] ?? '?') . ')';
            $type = (string) ($b['type'] ?? '');
            $src = trim((string) ($b['src'] ?? ''));
            if (($type === 'image' && $src === '') || ($type === 'label' && $src === '' && trim((string) ($b['svg'] ?? '')) === '')) {
                $res[] = constat('erreur', 'images', $sujet, "$ou : image absente.");
            } elseif ($src !== '' && !preg_match('#^(data:image/[\w.+-]+[;,].{40}|https?://)#s', $src)
                && !is_file(__DIR__ . '/../public/miroir/technostudio/' . ltrim(explode('?', $src)[0], './'))) {
                $res[] = constat('erreur', 'images', $sujet, "$ou : image introuvable (" . mb_substr($src, 0, 60) . ').');
            }
            $sans = match ($type) {
                'qcm' => !array_filter((array) ($b['options'] ?? []), fn($o) => !empty($o['correct'])),
                'cloze' => !str_contains((string) ($b['text'] ?? ''), '[['),
                'match' => empty($b['pairs']),
                'label' => empty($b['points']),
                'vraifaux', 'order' => empty($b['items']),
                default => false,
            };
            if ($sans && empty($b['demo'])) {
                $res[] = constat('attention', 'ateliers', $sujet, "$ou : aucune bonne réponse prévue.");
            }
        }
    }
    return $res;
}

/* ---------- Contrôle des images ---------- */

/** Exercices sans visuel dans la Présentation de FicheStudio (prive/miroir/fichestudio/exercices/<app>/<id>.webp). */
function controle_visuels(array $catalogue): array
{
    $dossier = __DIR__ . '/../prive/miroir/fichestudio/exercices';
    if (!is_dir($dossier)) {
        return [];   // copie locale sans FicheStudio
    }
    $res = [];
    foreach ($catalogue as $r) {
        if ($r['etat'] === 'actif' && is_dir("$dossier/{$r['app']}") && !is_file("$dossier/{$r['app']}/{$r['atelier']}.webp")
            && !fiche_pour_atelier($r['app'] . '|' . $r['atelier'], (string) $r['titre'])) {
            $res[] = constat('info', 'images', $r['app'] . ' · ' . $r['titre'], 'Pas de visuel dans la Présentation (le logo de l’application est montré).');
        }
    }
    return $res;
}

/**
 * Document FicheStudio sans le contenu de ses images : « data:image/png;base64,iVBO… » devient « data:image/png;base64,+ »
 * (ou reste vide). Un document pèse des dizaines de Mo, presque tout en images : on le décode sans elles.
 */
function alleger_document(string $brut): string
{
    $res = '';
    $pos = 0;
    while (($p = strpos($brut, ';base64,', $pos)) !== false) {
        $p += 8;
        $n = strspn($brut, 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789+/=\\', $p);
        $res .= substr($brut, $pos, $p - $pos) . ($n > 40 ? '+' : '');
        $pos = $p + $n;
    }
    return $res . substr($brut, $pos);
}

/** Document de l'enseignant sans le contenu de ses images (textes, calques, barème : relus par outils/contenu.mjs) ; null s'il n'existe pas. */
function lecture_contenu(string $nom): ?array
{
    if (!in_array($nom, documents_fichestudio(), true)) {
        return null;
    }
    $d = json_decode(alleger_document((string) file_get_contents(DOSSIER_DATA . '/fichestudio/' . $nom . '.fstudio')), true);
    return is_array($d) ? ['nom' => $nom, 'contenu' => ['name' => (string) ($d['name'] ?? ''), 'pages' => (array) ($d['pages'] ?? [])]] : null;
}

/**
 * Images d'un document de l'enseignant : { nom, pages, images (différentes, utilisées), constats }, ou null s'il n'existe pas.
 * Sur la Centrale, les images doivent être dans le document : une image liée au disque du Mac ne s'affiche pas ailleurs.
 */
function controle_document(string $nom): ?array
{
    if (!in_array($nom, documents_fichestudio(), true)) {
        return null;
    }
    $d = json_decode(alleger_document((string) file_get_contents(DOSSIER_DATA . '/fichestudio/' . $nom . '.fstudio')), true);
    if (!is_array($d) || !is_array($d['pages'] ?? null)) {
        return ['nom' => $nom, 'pages' => 0, 'images' => 0, 'constats' => [constat('erreur', 'images', $nom, 'Document illisible.')]];
    }
    $uses = [];   // image => [feuille => visible]
    $vides = [];
    $parcourir = function (array $noeuds, string $page, bool $visible) use (&$parcourir, &$uses): int {
        $n = 0;
        foreach ($noeuds as $x) {
            if (!is_array($x)) {
                continue;
            }
            $v = $visible && ($x['visible'] ?? true) !== false;
            if (($x['type'] ?? '') === 'image') {
                $uses[(string) ($x['asset'] ?? '')][$page] = ($uses[(string) ($x['asset'] ?? '')][$page] ?? false) || $v;
            }
            $n += ($x['type'] ?? '') === 'group' ? $parcourir((array) ($x['children'] ?? []), $page, $v) + (empty($x['mask']) ? 0 : $parcourir([$x['mask']], $page, $v)) : 1;
        }
        return $n;
    };
    foreach ($d['pages'] as $i => $p) {
        $titre = (string) (($p['name'] ?? '') ?: 'Feuille ' . ($i + 1));
        if (!$parcourir((array) ($p['layers'] ?? []), $titre, true)) {
            $vides[] = $titre;
        }
    }
    foreach ((array) ($d['masters'] ?? []) as $m) {
        $parcourir((array) ($m['layers'] ?? []), 'Gabarit ' . ($m['name'] ?? ''), true);
    }
    $res = [];
    foreach ($uses as $k => $pages) {
        $a = $d['assets'][$k] ?? null;
        $data = (string) ($a['data'] ?? '');
        $lien = (string) ($a['link']['url'] ?? $a['link']['path'] ?? '');
        // « data: » d'un SVG écrit en clair : pas de base64, il suffit qu'il ne soit pas vide
        $ok = $data !== '' && !str_ends_with($data, ';base64,') && !str_ends_with($data, ',');
        if ($ok || (($a['link']['kind'] ?? '') === 'url' && preg_match('#^https?://#', $lien))) {
            continue;
        }
        $vues = array_keys(array_filter($pages));
        $res[] = constat($vues ? 'erreur' : 'info', 'images', $nom, 'Image « ' . basename((string) (($a['name'] ?? '') ?: ($lien ?: $k))) . ' » '
            . ($lien !== '' ? 'liée à un fichier du Mac, pas dans le document' : 'absente du document') . ' : '
            . implode(', ', array_slice($vues ?: array_keys($pages), 0, 3)) . (count($vues ?: $pages) > 3 ? '…' : '') . ($vues ? '.' : ' (calque masqué).'));
    }
    if ($vides) {
        $res[] = constat('info', 'ateliers', $nom, (count($vides) > 1 ? 'Feuilles vides : ' : 'Feuille vide : ') . implode(', ', $vides) . '.');
    }
    return ['nom' => $nom, 'pages' => count($d['pages']), 'feuilles' => array_map(fn($p, $i) => (string) (($p['name'] ?? '') ?: '#' . ($i + 1)), $d['pages'], array_keys($d['pages'])), 'images' => count($uses), 'constats' => $res];
}
