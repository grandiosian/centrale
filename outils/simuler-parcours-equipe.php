<?php
/**
 * Simulation d'un parcours en équipe : une classe fictive (4SIM, 24 élèves, 6 îlots de 4) dont tous les élèves se
 * connectent et déposent leur travail EN MÊME TEMPS.
 *
 *     php outils/simuler-parcours-equipe.php            vérifie tout, puis efface la copie
 *     php outils/simuler-parcours-equipe.php --garder   laisse la copie et donne la commande pour l'ouvrir dans un navigateur
 *
 * Tout se passe dans une COPIE du dépôt, dans le dossier temporaire, avec une base neuve et sa propre clé : ni data/ ni
 * la clé secrète de ce poste ne sont lus ou modifiés. Il faut PHP avec curl et pdo_sqlite.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit(1);
}
const TOURS = 25;   // dépôts simultanés du même fichier : assez de tours pour qu'une course se voie

/** Le code de la copie, avec ce que public/admin/index.php fournit d'habitude aux actions de l'enseignant. */
final class Redirection extends Exception {}
function rediriger(string $url): never { throw new Redirection($url); }
function flash(string $message, string $type = 'ok'): void { fwrite(STDERR, "  [enseignant] $message\n"); }
function classe_par_id(int $id): ?array
{
    $st = db()->prepare('SELECT * FROM classes WHERE id = ?');
    $st->execute([$id]);
    return $st->fetch() ?: null;
}
function charger_copie(string $copie): void
{
    foreach (['api', 'admin_groupes', 'admin_accueil', 'admin_projets', 'simulation'] as $f) {
        require_once "$copie/lib/$f.php";
    }
}

/* ---------- Étape interne : remplir la base de la copie (autre processus, avec le code de la copie) ---------- */
if (($argv[1] ?? '') === '--remplir') {
    $copie = $argv[2];
    charger_copie($copie);
    $agir = function (string $action, array $post): void {
        $_POST = $post;
        try { action_equipes($action); } catch (Redirection) { /* fin normale d'une action */ }
    };

    $pdo = db();
    simuler_classe('4SIM', 4);
    $cid = (int) $pdo->query("SELECT id FROM classes WHERE nom = '4SIM'")->fetchColumn();
    if (!(int) $pdo->query("SELECT COUNT(*) FROM placements WHERE classe_id = $cid")->fetchColumn()) {
        installer_classe_simulee($cid, '4SIM');
    }
    // Équipes formées comme par l'enseignant : « Une équipe par îlot », puis « Distribuer les rôles »
    $agir('equipes_ilots', ['classe_id' => $cid]);
    $agir('equipes_roles', ['classe_id' => $cid]);

    $pdo->prepare("INSERT INTO parcours (nom, description, classes, cree_le, mode, deblocage) VALUES (?, ?, '4SIM', ?, 'equipe', 'ordre')")
        ->execute(['Réseau de la salle (essai)', 'Parcours en équipe de la simulation', time()]);
    $pid = (int) $pdo->lastInsertId();
    $et = $pdo->prepare('INSERT INTO parcours_etapes (parcours_id, ordre, titre, app, activite, url, sorties) VALUES (?, ?, ?, ?, ?, ?, ?)');
    $et->execute([$pid, 0, 'Dessiner le réseau', 'netsim', '', 'https://exemple.invalid/netsim/', 'part-1.json, part-2.json, part-3.json, part-4.json']);
    $et->execute([$pid, 1, 'Mettre en commun', 'technostudio', '', 'https://exemple.invalid/technostudio/', 'commun.json']);
    $pdo->prepare("INSERT INTO progression_ateliers (classe_id, ordre, app, atelier, ouvre_le) VALUES (?, 0, ?, ?, '2020-01-01')")
        ->execute([$cid, APP_PARCOURS, (string) $pid]);

    $eleves = [];
    $st = $pdo->query("SELECT e.id, e.equipe_id, q.nom AS equipe FROM eleves e LEFT JOIN equipes q ON q.id = e.equipe_id WHERE e.classe_id = $cid ORDER BY e.equipe_id, e.id");
    foreach ($st->fetchAll() as $e) {
        $code = generer_code('4SIM-SIM');
        $pdo->prepare('UPDATE eleves SET code_hash = ? WHERE id = ?')->execute([hash_code($code), $e['id']]);
        $eleves[] = ['id' => (int) $e['id'], 'equipe_id' => (int) $e['equipe_id'], 'equipe' => $e['equipe'], 'code' => $code];
    }
    echo json_encode(['classe' => $cid, 'parcours' => $pid, 'eleves' => $eleves]);
    exit;
}

/* ---------- Étape interne : agir dans la copie comme l'enseignant pendant que les élèves sont connectés ---------- */
if (($argv[1] ?? '') === '--enseignant') {
    [, , $copie, $quoi, $cid] = $argv;
    charger_copie($copie);
    if ($quoi === 'connectes') {
        echo json_encode(count(eleves_connectes((int) $cid)));
    } elseif ($quoi === 'deplacer') {      // un élève passe dans une autre équipe
        db()->prepare("UPDATE eleves SET equipe_id = ?, role_equipe = '' WHERE id = ?")->execute([(int) $argv[6], (int) $argv[5]]);
    } elseif ($quoi === 'remplacer') {     // supprimer une équipe puis en ajouter une : les numéros doivent rester différents
        foreach (['equipe_supprimer' => ['equipe_id' => $argv[5]], 'equipe_ajouter' => []] as $action => $post) {
            $_POST = $post + ['classe_id' => $cid];
            try { action_equipes($action); } catch (Redirection) { /* fin normale */ }
        }
        echo json_encode(array_column(equipes_de((int) $cid), 'nom'));
    }
    exit;
}

/* ---------- Programme principal ---------- */
$echecs = 0;
function verifier(bool $ok, string $quoi, string $detail = ''): void
{
    global $echecs;
    $echecs += $ok ? 0 : 1;
    echo ($ok ? '  ok     ' : '  ÉCHEC  ') . $quoi . ($detail !== '' ? " ($detail)" : '') . "\n";
}

$racine = dirname(__DIR__);
$copie = sys_get_temp_dir() . '/centrale-simulation-' . getmypid();
mkdir($copie, 0700);
$serveur = null;
register_shutdown_function(function () use ($copie, $argv, &$serveur): void {   // même si la simulation s'arrête en route
    if ($serveur) {
        proc_terminate($serveur);
    }
    if (!in_array('--garder', $argv, true)) {
        passthru('rm -rf ' . escapeshellarg($copie));
    }
});
foreach (['lib', 'public', 'ateliers'] as $d) {
    passthru('cp -R ' . escapeshellarg("$racine/$d") . ' ' . escapeshellarg("$copie/$d"));
}
$env = ['HOME' => $copie, 'PATH' => (string) getenv('PATH'), 'PHP_CLI_SERVER_WORKERS' => '12'];   // HOME : la clé secrète de la copie y est créée
$executer = function (array $args) use ($env): string {
    $p = proc_open([PHP_BINARY, __FILE__, ...array_map('strval', $args)], [1 => ['pipe', 'w'], 2 => STDERR], $tubes, null, $env);
    $sortie = (string) stream_get_contents($tubes[1]);
    if (proc_close($p) !== 0) {
        fwrite(STDERR, $sortie . "\nLa préparation a échoué.\n");
        exit(1);
    }
    return $sortie;
};
$enseignant = fn(...$a) => json_decode($executer(['--enseignant', $copie, ...$a]), true);

echo "Copie : $copie\n";
$monde = json_decode($executer(['--remplir', $copie]), true);
$eleves = $monde['eleves'];
$pid = $monde['parcours'];
$cid = $monde['classe'];

$prise = stream_socket_server('tcp://127.0.0.1:0');   // un port libre
$port = (int) substr(strrchr(stream_socket_get_name($prise, false), ':'), 1);
fclose($prise);
$serveur = proc_open([PHP_BINARY, '-S', "127.0.0.1:$port", '-t', "$copie/public"], [1 => ['file', "$copie/serveur.log", 'w'], 2 => ['file', "$copie/serveur.log", 'a']], $rien, null, $env);
$base = "http://127.0.0.1:$port";
for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $port); $i++) {
    usleep(100000);
}

/** Toutes les requêtes partent ensemble. $r = [[chemin, élève ou null, champs à envoyer ou null, JSON ?]…] → [[statut, réponse, secondes]…] */
$ensemble = function (array $r) use ($base): array {
    $m = curl_multi_init();
    $cs = [];
    foreach ($r as $k => [$chemin, $eleve, $corps, $json]) {
        $c = curl_init("$base/api/$chemin");
        $en_tetes = $eleve ? ['X-Jeton: ' . $eleve['jeton']] : [];
        if ($corps !== null) {
            curl_setopt($c, CURLOPT_POSTFIELDS, $json ? json_encode($corps) : $corps);
            if ($json) {
                $en_tetes[] = 'Content-Type: application/json';
            }
        }
        curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => $en_tetes, CURLOPT_TIMEOUT => 60, CURLOPT_PROXY => '']);
        curl_multi_add_handle($m, $c);
        $cs[$k] = $c;
    }
    do {
        curl_multi_exec($m, $actifs);
        curl_multi_select($m, 0.05);
    } while ($actifs);
    $res = [];
    foreach ($cs as $k => $c) {
        $texte = (string) curl_multi_getcontent($c);
        $res[$k] = [curl_getinfo($c, CURLINFO_RESPONSE_CODE), json_decode($texte, true) ?? $texte, curl_getinfo($c, CURLINFO_TOTAL_TIME)];
    }
    return $res;
};
$statuts = fn(array $res) => implode(' ', array_map(fn($n, $s) => "$n × $s", array_count_values(array_column($res, 0)), array_keys(array_count_values(array_column($res, 0)))));
$tous200 = fn(array $res) => array_unique(array_column($res, 0)) === [200];
$lent = fn(array $res) => sprintf('le plus lent : %.2f s', max(array_column($res, 2)));
$depot = fn(array $e, string $nom, string $contenu, int $etape, $version = null) => ['projet.php', $e,
    ['parcours' => $pid, 'nom' => $nom, 'etape' => $etape, 'fichier' => new CURLStringFile($contenu, $nom, 'application/json')]
    + ($version === null ? [] : ['version' => $version]), false];
$numero = fn(?string $nom) => (int) preg_replace('/\D+/', '', (string) $nom);
$cartes = function (array $res) use ($pid): array {   // carte du parcours dans la réponse d'api/ateliers.php, par élève
    return array_map(fn($r) => array_values(array_filter($r[1]['ateliers'] ?? [], fn($a) => ($a['parcours'] ?? 0) === $pid))[0] ?? null, $res);
};

$par_equipe = [];
foreach ($eleves as $k => $e) {
    $par_equipe[$e['equipe_id']][] = $k;
}
echo count($eleves) . ' élèves, ' . count($par_equipe) . ' équipes de ' . implode(', ', array_map('count', $par_equipe)) . "\n\n";

echo "1. Toute la classe se connecte en même temps\n";
$res = $ensemble(array_map(fn($e) => ['login.php', null, ['code' => $e['code'], 'app' => 'portail'], true], $eleves));
verifier($tous200($res), 'connexions acceptées', $statuts($res) . ', ' . $lent($res));
foreach ($res as $k => $r) {
    $eleves[$k] += ['jeton' => $r[1]['jeton'] ?? '', 'identifiant' => $r[1]['identifiant'] ?? ''];
}
$faux = array_filter($res, fn($r, $k) => ($r[1]['equipe']['numero'] ?? null) !== $numero($eleves[$k]['equipe']), ARRAY_FILTER_USE_BOTH);
verifier(!$faux, 'chacun reçoit son numéro de groupe', count($eleves) - count($faux) . '/' . count($eleves));
verifier($enseignant('connectes', $cid) === count($eleves), 'l’accueil de l’enseignant les compte tous connectés');

echo "2. Le portail de chaque élève\n";
$res = $ensemble(array_map(fn($e) => ['ateliers.php', $e, null, false], $eleves));
verifier($tous200($res), 'portails chargés ensemble', $statuts($res) . ', ' . $lent($res));
$ok = 0;
foreach ($cartes($res) as $k => $a) {
    $attendus = array_map(fn($i) => $eleves[$i]['identifiant'], array_values(array_diff($par_equipe[$eleves[$k]['equipe_id']], [$k])));
    $vus = array_column($a['equipe']['coequipiers'] ?? [], 'identifiant');
    sort($attendus);
    sort($vus);
    $ok += $a && $a['equipe']['nom'] === $eleves[$k]['equipe'] && $attendus === $vus && !empty($a['equipe']['role']) ? 1 : 0;
}
verifier($ok === count($eleves), 'bon groupe, bons coéquipiers, un rôle', "$ok/" . count($eleves));

echo "3. Étape 1 : chaque membre dépose sa part, tous en même temps\n";
$envois = [];
foreach ($par_equipe as $q => $ks) {
    foreach ($ks as $i => $k) {
        $envois[$k] = $depot($eleves[$k], 'part-' . ($i + 1) . '.json', json_encode(['equipe' => $q, 'part' => $i + 1]), 0);
    }
}
$premier = array_key_first($par_equipe);
$attend = array_pop($par_equipe[$premier]);   // un seul élève n'a pas encore déposé : son équipe reste bloquée, pas les autres
$retenu = [$attend => $envois[$attend]];
unset($envois[$attend]);
$res = $ensemble($envois);
verifier($tous200($res), 'dépôts acceptés', $statuts($res) . ', ' . $lent($res));
$etat2 = fn(?array $a) => $a !== null && empty(($a['activites'] ?? [])[1]['verrou']);
$c = $cartes($ensemble(array_map(fn($e) => ['ateliers.php', $e, null, false], $eleves)));
$ouverts = array_keys(array_filter($c, $etat2));
$du_premier = array_merge($par_equipe[$premier], [$attend]);
verifier(!array_intersect($ouverts, $du_premier) && count($ouverts) === count($eleves) - count($du_premier),
    'étape 2 ouverte aux équipes complètes, fermée à celle où il manque une part');
$ensemble($retenu);
$par_equipe[$premier][] = $attend;
$c = $cartes($ensemble(array_map(fn($e) => ['ateliers.php', $e, null, false], $eleves)));
verifier(count(array_filter($c, $etat2)) === count($eleves), 'la dernière part déposée ouvre l’étape 2 à toute l’équipe');
$res = $ensemble(array_map(fn($e) => ["projet.php?parcours=$pid&nom=part-1.json", $e, null, false], $eleves));
$etrangers = array_filter($res, fn($r, $k) => ($r[1]['equipe'] ?? 0) !== $eleves[$k]['equipe_id'], ARRAY_FILTER_USE_BOTH);
verifier(!$etrangers, 'chacun lit le dossier de son équipe, jamais celui d’une autre');

echo '4. Étape 2 : toute l’équipe enregistre le même fichier au même moment (' . TOURS . " tours)\n";
$perdus = 0;
$erreurs = 0;
$version = array_fill_keys(array_keys($par_equipe), 0);   // 0 : le fichier n'existait pas quand l'élève l'a lu
for ($t = 0; $t < TOURS; $t++) {
    $envois = [];
    foreach ($par_equipe as $q => $ks) {
        foreach ($ks as $k) {
            $envois[$k] = $depot($eleves[$k], 'commun.json', json_encode(['tour' => $t, 'eleve' => $k]), 1, $version[$q]);
        }
    }
    $res = $ensemble($envois);
    $lus = $ensemble(array_map(fn($ks) => ["projet.php?parcours=$pid&nom=commun.json", $eleves[$ks[0]], null, false], $par_equipe));
    foreach ($par_equipe as $q => $ks) {
        $gagnants = array_values(array_filter($ks, fn($k) => $res[$k][0] === 200));
        $erreurs += count(array_filter($ks, fn($k) => !in_array($res[$k][0], [200, 409], true)));
        $perdus += max(0, count($gagnants) - 1);   // « enregistré » dit à l'élève alors qu'un coéquipier l'a écrasé
        if (($lus[$q][1]['eleve'] ?? null) !== ($gagnants[0] ?? -1) && count($gagnants) === 1) {
            $erreurs++;
        }
        $version[$q] = max(array_map(fn($k) => (int) ($res[$k][1]['fichier']['version'] ?? $res[$k][1]['version'] ?? 0), $ks));
    }
}
verifier($perdus === 0, 'aucun travail écrasé en silence', "$perdus perdu(s)");
verifier($erreurs === 0, 'les autres sont prévenus (conflit), sans erreur du serveur', "$erreurs erreur(s)");
$disque = count(glob("$copie/data/projets/$pid/*.bin") ?: []);
verifier($disque === count($eleves) + count($par_equipe), 'aucun fichier orphelin sur le disque', "$disque fichiers");

echo "5. L’enseignant change les équipes pendant la séance\n";
$k = $par_equipe[$premier][0];
$cible = array_keys($par_equipe)[1];
$enseignant('deplacer', $cid, $eleves[$k]['id'], $cible);
[$r] = $ensemble([['ateliers.php', $eleves[$k], null, false]]);
$nouvelle = $eleves[$par_equipe[$cible][0]]['equipe'];
verifier(($r[1]['equipe']['numero'] ?? null) === $numero($nouvelle), 'le numéro de groupe suit, sans se reconnecter', "→ $nouvelle");
$noms = $enseignant('remplacer', $cid, array_keys($par_equipe)[2]);
$nums = array_map($numero, $noms);
verifier(count(array_unique($nums)) === count($nums), 'une équipe ajoutée ne reprend pas un numéro déjà utilisé', implode(', ', $noms));

$log = (string) file_get_contents("$copie/serveur.log");
verifier(!preg_match('/PHP (Fatal|Warning|Notice|Deprecated)|database is locked/i', $log), 'aucune erreur PHP');

echo $echecs ? "\n$echecs vérification(s) en échec.\n" : "\nTout est bon.\n";
if (in_array('--garder', $argv, true)) {
    file_put_contents("$copie/eleves.json", json_encode($eleves, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
    echo "Copie gardée ; codes des élèves fictifs : $copie/eleves.json\n  HOME=$copie php -S 127.0.0.1:8099 -t $copie/public\n";
}
exit($echecs ? 1 : 0);
