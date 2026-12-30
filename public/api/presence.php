<?php
/**
 * GET /api/presence.php (en-tête X-Jeton) : « je suis toujours là ».
 *
 * Appelé chaque minute par le module (js/centrale-client.js) tant que la page de l'élève est visible, sur le portail comme
 * dans les applications. eleve_connecte() note l'heure du dernier appel (sessions.vu) : c'est elle qui dit à l'enseignant qui
 * est connecté (eleves_connectes, lib/admin_accueil.php). N'ajoute rien au journal des connexions, à la différence de session.php.
 */
declare(strict_types=1);

require __DIR__ . '/../../lib/api.php';

appliquer_cors();
eleve_connecte();
envoyer_json(200, ['ok' => true]);
