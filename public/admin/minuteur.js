/**
 * Minuteur d'évaluation — autonome (aucune dépendance, aucun appel au serveur).
 *
 * Utilisé par la page « Minuteur » de l'espace enseignant (?p=minuteur) et recopié tel quel dans la
 * Centrale de secours (fichier HTML téléchargé) : il doit marcher ouvert depuis le disque, sans internet.
 *
 * Minuteur.monter(element) dessine le minuteur dans l'élément. Durée choisie (boutons ou saisie), Lancer,
 * Pause / Reprendre, Relancer (repart du début), ± 1 min pendant l'épreuve, heure de fin, tiers-temps
 * (fin à 4/3 de la durée), plein écran, son à la fin. L'état est gardé dans le navigateur (localStorage) :
 * recharger la page ne perd pas le temps en cours. Raccourcis : Espace = lancer / pause, R = relancer,
 * F = plein écran, + / − = une minute de plus / de moins.
 */
(function () {
  'use strict';

  var CLE = 'centrale-minuteur';
  var DUREES = [5, 10, 15, 20, 30, 45, 50, 55, 60];   // minutes
  var CSS = [
    '.mnt{--mnt-fond:#f6f5f2;--mnt-surface:#fff;--mnt-texte:#1d1f24;--mnt-doux:#62666f;--mnt-bord:#dedbd3;--mnt-accent:#1f5f8b;',
    '--mnt-ok:#1f6b3a;--mnt-alerte:#b26a00;--mnt-fin:#b3261e;font-family:system-ui,-apple-system,"Segoe UI",Roboto,sans-serif;color:var(--mnt-texte);',
    'display:flex;flex-direction:column;gap:14px;box-sizing:border-box}',
    '@media (prefers-color-scheme:dark){.mnt{--mnt-fond:#16181c;--mnt-surface:#1f2228;--mnt-texte:#e8e6e1;--mnt-doux:#a2a5ad;--mnt-bord:#343841;',
    '--mnt-accent:#6aa9d6;--mnt-ok:#8fd3a5;--mnt-alerte:#f0b35a;--mnt-fin:#ff8a7a}}',
    '.mnt *{box-sizing:border-box}',
    '.mnt-ecran{background:var(--mnt-surface);border:1px solid var(--mnt-bord);border-radius:16px;padding:22px 20px 18px;text-align:center;position:relative;overflow:hidden}',
    '.mnt .mnt-titre{width:100%;display:block;border:0;background:transparent;color:var(--mnt-texte);font:inherit;font-size:clamp(1.1rem,3vw,2rem);font-weight:600;text-align:center;padding:2px 6px;border-radius:8px}',
    '.mnt-titre:hover,.mnt-titre:focus{background:color-mix(in srgb,var(--mnt-accent) 8%,transparent);outline:none}',
    '.mnt-titre::placeholder{color:var(--mnt-doux);font-weight:400}',
    '.mnt-temps{font-variant-numeric:tabular-nums;font-weight:700;letter-spacing:-.02em;line-height:1;font-size:clamp(4.5rem,19vw,15rem);margin:10px 0 6px;color:var(--mnt-texte);transition:color .3s}',
    '.mnt[data-phase="alerte"] .mnt-temps{color:var(--mnt-alerte)}',
    '.mnt[data-phase="derniere"] .mnt-temps,.mnt[data-phase="fini"] .mnt-temps,.mnt[data-phase="tiers"] .mnt-temps{color:var(--mnt-fin)}',
    '.mnt[data-phase="fini"] .mnt-ecran{animation:mnt-clignote 1s steps(2) 6}',
    '@keyframes mnt-clignote{50%{background:color-mix(in srgb,var(--mnt-fin) 18%,var(--mnt-surface))}}',
    '.mnt-etat{font-size:clamp(1rem,2.4vw,1.5rem);color:var(--mnt-doux);min-height:1.5em}',
    '.mnt[data-phase="fini"] .mnt-etat,.mnt[data-phase="tiers"] .mnt-etat{color:var(--mnt-fin);font-weight:600}',
    '.mnt-barre{height:12px;border-radius:999px;background:color-mix(in srgb,var(--mnt-texte) 8%,transparent);margin:16px 0 8px;overflow:hidden;position:relative}',
    '.mnt-barre>i{position:absolute;inset:0 auto 0 0;background:var(--mnt-ok);border-radius:999px;transition:width .4s linear,background .3s}',
    '.mnt[data-phase="alerte"] .mnt-barre>i{background:var(--mnt-alerte)}',
    '.mnt[data-phase="derniere"] .mnt-barre>i,.mnt[data-phase="fini"] .mnt-barre>i,.mnt[data-phase="tiers"] .mnt-barre>i{background:var(--mnt-fin)}',
    '.mnt-barre>b{position:absolute;top:0;bottom:0;width:3px;background:var(--mnt-texte);opacity:.55}',
    '.mnt-heures{display:flex;justify-content:center;gap:28px;flex-wrap:wrap;font-size:clamp(.95rem,2vw,1.25rem);color:var(--mnt-doux)}',
    '.mnt-heures strong{color:var(--mnt-texte)}',
    '.mnt-commandes{display:flex;justify-content:center;gap:10px;flex-wrap:wrap}',
    '.mnt button{font:inherit;font-weight:500;cursor:pointer;border-radius:10px;border:1px solid var(--mnt-bord);background:var(--mnt-surface);color:var(--mnt-texte);padding:10px 18px;font-size:1.05rem}',
    '.mnt button:hover{border-color:var(--mnt-accent)}',
    '.mnt button:disabled{opacity:.45;cursor:default}',
    '.mnt button.mnt-principal{background:var(--mnt-accent);border-color:var(--mnt-accent);color:#fff;font-weight:600;min-width:10em;font-size:1.2rem}',
    '@media (prefers-color-scheme:dark){.mnt button.mnt-principal{color:#0d1520}}',
    '.mnt-reglages{background:var(--mnt-surface);border:1px solid var(--mnt-bord);border-radius:12px;padding:14px 16px;display:flex;flex-direction:column;gap:12px}',
    '.mnt-ligne{display:flex;align-items:center;gap:8px;flex-wrap:wrap}',
    '.mnt-ligne>span:first-child{min-width:7.5em;color:var(--mnt-doux)}',
    '.mnt .mnt-duree{padding:6px 12px;font-size:.95rem}',
    '.mnt .mnt-duree[aria-pressed="true"]{background:var(--mnt-accent);border-color:var(--mnt-accent);color:#fff}',
    '.mnt input[type=number]{width:4.5em!important;font:inherit;padding:6px 8px;border-radius:8px;border:1px solid var(--mnt-bord);background:var(--mnt-fond);color:var(--mnt-texte)}',
    '.mnt label{display:inline-flex;flex-direction:row;align-items:center;gap:6px;cursor:pointer;margin:0 10px 0 0;font-weight:400;font-size:1rem}',
    '.mnt input{display:inline-block;margin:0}.mnt input[type=checkbox]{width:auto}',
    '.mnt-aide{font-size:.82rem;color:var(--mnt-doux)}',
    '.mnt kbd{font:inherit;font-size:.78rem;border:1px solid var(--mnt-bord);border-bottom-width:2px;border-radius:4px;padding:0 4px}',
    /* plein écran : seul l'écran et les commandes, en grand */
    '.mnt:fullscreen{background:var(--mnt-fond);padding:3vh 4vw;justify-content:center}',
    '.mnt:fullscreen .mnt-reglages,.mnt:fullscreen .mnt-aide{display:none}',
    '.mnt:fullscreen .mnt-ecran{border:0;background:transparent}',
    '.mnt:fullscreen .mnt-temps{font-size:min(30vw,52vh)}',
    '.mnt:-webkit-full-screen{background:var(--mnt-fond);padding:3vh 4vw;justify-content:center}',
    '.mnt:-webkit-full-screen .mnt-reglages,.mnt:-webkit-full-screen .mnt-aide{display:none}',
    '.mnt:-webkit-full-screen .mnt-temps{font-size:min(30vw,52vh)}',
    '@media print{.mnt{display:none}}',
  ].join('\n');

  function lireEtat() {
    try { return JSON.parse(localStorage.getItem(CLE)) || null; } catch (e) { return null; }
  }
  function ecrireEtat(e) {
    try { localStorage.setItem(CLE, JSON.stringify(e)); } catch (x) { /* stockage bloqué : le minuteur marche quand même */ }
  }

  /** 754 s → « 12:34 » ; 3 754 s → « 1:02:34 ». */
  function format(s) {
    s = Math.max(0, Math.round(s));
    var h = Math.floor(s / 3600), m = Math.floor(s % 3600 / 60), x = s % 60;
    return (h ? h + ':' + (m < 10 ? '0' : '') : '') + m + ':' + (x < 10 ? '0' : '') + x;
  }
  function heure(ms) {
    var d = new Date(ms);
    return d.getHours() + ' h ' + (d.getMinutes() < 10 ? '0' : '') + d.getMinutes();
  }
  function el(tag, attrs, enfants) {
    var n = document.createElement(tag);
    Object.keys(attrs || {}).forEach(function (k) {
      if (k === 'texte') n.textContent = attrs[k];
      else if (k === 'classe') n.className = attrs[k];
      else n.setAttribute(k, attrs[k]);
    });
    (enfants || []).forEach(function (c) { if (c) n.appendChild(c); });
    return n;
  }

  /* ---------- Son : trois bips (Web Audio, rien à télécharger) ---------- */
  var audio = null;
  function bips(n, aigu) {
    try {
      audio = audio || new (window.AudioContext || window.webkitAudioContext)();
      if (audio.state === 'suspended') audio.resume();
      for (var i = 0; i < n; i++) {
        var o = audio.createOscillator(), g = audio.createGain(), t = audio.currentTime + i * 0.45;
        o.type = 'sine';
        o.frequency.value = aigu ? 1046 : 784;
        g.gain.setValueAtTime(0.0001, t);
        g.gain.exponentialRampToValueAtTime(0.35, t + 0.02);
        g.gain.exponentialRampToValueAtTime(0.0001, t + 0.35);
        o.connect(g); g.connect(audio.destination);
        o.start(t); o.stop(t + 0.4);
      }
    } catch (e) { /* pas de son possible */ }
  }

  function monter(racine) {
    if (!racine || racine.dataset.minuteur) return;
    racine.dataset.minuteur = '1';
    if (!document.getElementById('mnt-style')) {
      var st = document.createElement('style');
      st.id = 'mnt-style';
      st.textContent = CSS;
      document.head.appendChild(st);
    }

    /* état : duree (s), depart (ms, si en marche), ecoule (s déjà passées avant la dernière pause), titre, options */
    var e = Object.assign({ duree: 30 * 60, depart: null, ecoule: 0, titre: '', tiers: false, son: true, alerte: 5, lance: false, sonne: {} }, lireEtat() || {});

    var boite = el('div', { classe: 'mnt' });
    var titre = el('input', { classe: 'mnt-titre', type: 'text', maxlength: '80', placeholder: 'Titre affiché (ex. Évaluation — 4e B)', 'aria-label': 'Titre affiché' });
    titre.value = e.titre || '';
    var temps = el('div', { classe: 'mnt-temps', role: 'timer', 'aria-live': 'off' });
    var etat = el('div', { classe: 'mnt-etat', 'aria-live': 'polite' });
    var remplissage = el('i'), repereTiers = el('b', { hidden: '' });
    var barre = el('div', { classe: 'mnt-barre', 'aria-hidden': 'true' }, [remplissage, repereTiers]);
    var hDebut = el('span'), hFin = el('span'), hTiers = el('span');
    var heures = el('div', { classe: 'mnt-heures' }, [hDebut, hFin, hTiers]);
    var ecran = el('div', { classe: 'mnt-ecran' }, [titre, temps, etat, barre, heures]);

    var bLancer = el('button', { type: 'button', classe: 'mnt-principal' });
    var bRelancer = el('button', { type: 'button', texte: '↺ Relancer', title: 'Repartir du début de la durée choisie (R)' });
    var bMoins = el('button', { type: 'button', texte: '− 1 min', title: 'Une minute de moins (touche −)' });
    var bPlus = el('button', { type: 'button', texte: '+ 1 min', title: 'Une minute de plus (touche +)' });
    var bEcran = el('button', { type: 'button', texte: '⛶ Plein écran', title: 'Afficher en grand pour la classe (F)' });
    var commandes = el('div', { classe: 'mnt-commandes' }, [bLancer, bRelancer, bMoins, bPlus, bEcran]);

    var boutonsDurees = DUREES.map(function (m) {
      var b = el('button', { type: 'button', classe: 'mnt-duree', texte: m + ' min' });
      b.addEventListener('click', function () { choisirDuree(m * 60); });
      b._s = m * 60;
      return b;
    });
    var saisieMin = el('input', { type: 'number', min: '0', max: '300', step: '1', 'aria-label': 'Minutes' });
    var saisieSec = el('input', { type: 'number', min: '0', max: '59', step: '5', 'aria-label': 'Secondes' });
    var ligneDurees = el('div', { classe: 'mnt-ligne' }, [el('span', { texte: 'Durée' })].concat(boutonsDurees, [
      el('span', { texte: ' ou ' }), saisieMin, el('span', { texte: 'min' }), saisieSec, el('span', { texte: 's' })]));
    var caseTiers = el('input', { type: 'checkbox' }), caseSon = el('input', { type: 'checkbox' });
    var saisieAlerte = el('input', { type: 'number', min: '0', max: '60', step: '1', 'aria-label': 'Minutes avant la fin' });
    var ligneOptions = el('div', { classe: 'mnt-ligne' }, [el('span', { texte: 'Options' }),
      el('label', {}, [caseTiers, document.createTextNode('Tiers-temps (+ 1/3 du temps)')]),
      el('label', {}, [caseSon, document.createTextNode('Son à la fin')]),
      el('label', {}, [document.createTextNode('Orange à'), saisieAlerte, document.createTextNode('min de la fin')])]);
    var reglages = el('div', { classe: 'mnt-reglages' }, [ligneDurees, ligneOptions]);
    var aide = el('p', { classe: 'mnt-aide' });
    aide.innerHTML = 'Raccourcis : <kbd>Espace</kbd> lancer / pause · <kbd>R</kbd> relancer · <kbd>F</kbd> plein écran · <kbd>+</kbd> / <kbd>−</kbd> une minute. '
      + 'Le temps continue si la page est rechargée ou fermée puis rouverte sur cet ordinateur.';

    boite.appendChild(ecran);
    boite.appendChild(commandes);
    boite.appendChild(reglages);
    boite.appendChild(aide);
    racine.appendChild(boite);

    function enMarche() { return e.depart !== null; }
    function ecoule() { return e.ecoule + (enMarche() ? (Date.now() - e.depart) / 1000 : 0); }
    function dureeTiers() { return Math.round(e.duree * 4 / 3); }
    function sauver() { ecrireEtat(e); }

    function choisirDuree(s) {
      s = Math.max(5, Math.min(300 * 60, Math.round(s)));
      e.duree = s;
      if (!e.lance) e.ecoule = 0;
      sauver(); afficher();
    }
    function lancerOuPause() {
      if (enMarche()) {               // pause
        e.ecoule = ecoule(); e.depart = null;
      } else {                        // lancer / reprendre
        if (!e.lance || ecoule() >= (e.tiers ? dureeTiers() : e.duree)) { e.ecoule = 0; e.sonne = {}; e.debut = Date.now(); }   // premier lancement, ou déjà fini : on repart du début
        e.depart = Date.now(); e.lance = true;
        bips(0);                      // débloque le son (il faut un clic de l'utilisateur)
        garderEcranAllume();
      }
      sauver(); afficher();
    }
    function relancer() {
      if (e.lance && ecoule() > 5 && !confirm('Relancer le minuteur depuis le début (' + format(e.duree) + ') ?')) return;
      e.ecoule = 0; e.sonne = {}; e.depart = Date.now(); e.debut = e.depart; e.lance = true;
      bips(0); garderEcranAllume();
      sauver(); afficher();
    }
    function ajuster(s) {
      e.duree = Math.max(60, e.duree + s);
      if (ecoule() < e.duree) delete e.sonne.fin;
      sauver(); afficher();
    }
    function pleinEcran() {
      var fs = document.fullscreenElement || document.webkitFullscreenElement;
      if (fs) (document.exitFullscreen || document.webkitExitFullscreen).call(document);
      else (boite.requestFullscreen || boite.webkitRequestFullscreen || function () {}).call(boite);
    }

    /* Écran allumé pendant l'épreuve (Chrome, Edge, Safari récents) */
    var verrou = null;
    function garderEcranAllume() {
      if (!navigator.wakeLock || verrou) return;
      navigator.wakeLock.request('screen').then(function (v) { verrou = v; v.addEventListener('release', function () { verrou = null; }); }).catch(function () {});
    }
    document.addEventListener('visibilitychange', function () { if (!document.hidden && enMarche()) garderEcranAllume(); });

    function afficher() {
      var t = ecoule(), fin = e.tiers ? dureeTiers() : e.duree;
      var reste = e.duree - t, phase;
      if (!e.lance) phase = 'pret';
      else if (reste > 0) phase = reste <= 60 ? 'derniere' : (reste <= e.alerte * 60 ? 'alerte' : 'normal');
      else if (e.tiers && t < fin) phase = 'tiers';
      else phase = 'fini';
      boite.dataset.phase = phase;

      // Grand chiffre : temps restant ; tiers-temps : ce qui reste aux élèves concernés ; fini : dépassement
      if (phase === 'tiers') temps.textContent = format(fin - t);
      else if (phase === 'fini') temps.textContent = format(0);
      else temps.textContent = format(reste);

      var texte;
      if (phase === 'pret') texte = 'Prêt : ' + format(e.duree) + (e.tiers ? ' (tiers-temps : ' + format(dureeTiers()) + ')' : '');
      else if (phase === 'tiers') texte = 'Temps écoulé — tiers-temps : encore ' + format(fin - t);
      else if (phase === 'fini') texte = 'Temps écoulé' + (t - fin >= 1 ? ' (depuis ' + format(t - fin) + ')' : '') + ' — posez les stylos';
      else texte = enMarche() ? (phase === 'derniere' ? 'Dernière minute' : 'En cours') : 'En pause';
      if (!enMarche() && e.lance && phase !== 'fini') texte = 'En pause — ' + (phase === 'tiers' ? 'tiers-temps : encore ' + format(fin - t) : 'reste ' + format(reste));
      etat.textContent = texte;

      // Barre : part écoulée de la durée (repère du tiers-temps quand il est affiché)
      var total = e.tiers ? fin : e.duree;
      remplissage.style.width = Math.min(100, (t / total) * 100) + '%';
      repereTiers.hidden = !e.tiers;
      repereTiers.style.left = (e.duree / total * 100) + '%';

      // Heures : début, fin, fin du tiers-temps (calculées depuis maintenant si en marche ou en pause)
      var maintenant = Date.now();
      if (e.lance) {
        var debutMs = e.debut || (maintenant - t * 1000);
        hDebut.innerHTML = 'Début <strong>' + heure(debutMs) + '</strong>';
        hFin.innerHTML = 'Fin <strong>' + heure(maintenant + Math.max(0, reste) * 1000) + '</strong>' + (enMarche() ? '' : ' <small>(si on reprend maintenant)</small>');
        hTiers.innerHTML = e.tiers ? 'Fin tiers-temps <strong>' + heure(maintenant + Math.max(0, fin - t) * 1000) + '</strong>' : '';
      } else {
        hDebut.innerHTML = '';
        hFin.innerHTML = 'Si on lance maintenant : fin à <strong>' + heure(maintenant + e.duree * 1000) + '</strong>';
        hTiers.innerHTML = e.tiers ? 'tiers-temps à <strong>' + heure(maintenant + dureeTiers() * 1000) + '</strong>' : '';
      }

      bLancer.textContent = enMarche() ? (phase === 'fini' ? '■ Arrêter' : '⏸ Pause') : (e.lance && phase !== 'fini' ? '▶ Reprendre' : '▶ Lancer');
      bLancer.title = 'Raccourci : touche Espace';
      bRelancer.disabled = !e.lance;
      boutonsDurees.forEach(function (b) { b.setAttribute('aria-pressed', b._s === e.duree ? 'true' : 'false'); });
      if (document.activeElement !== saisieMin && document.activeElement !== saisieSec) {
        saisieMin.value = Math.floor(e.duree / 60);
        saisieSec.value = e.duree % 60;
      }
      caseTiers.checked = !!e.tiers;
      caseSon.checked = !!e.son;
      if (document.activeElement !== saisieAlerte) saisieAlerte.value = e.alerte;
      document.title = (e.lance ? temps.textContent + ' · ' : '') + (e.titre || 'Minuteur');

      // Sons : fin du temps, fin du tiers-temps (une seule fois chacun)
      if (e.lance && e.son) {
        if (t >= e.duree && !e.sonne.fin) { e.sonne.fin = 1; sauver(); bips(3, true); }
        if (e.tiers && t >= fin && !e.sonne.tiers) { e.sonne.tiers = 1; sauver(); bips(3, false); }
        if (reste <= 60 && reste > 58 && !e.sonne.minute) { e.sonne.minute = 1; sauver(); bips(1, false); }
      }
      // Arrêt automatique une fois tout fini (le dépassement reste affiché dans l'état)
      if (enMarche() && t >= fin + 3600) { e.ecoule = t; e.depart = null; sauver(); }
    }

    titre.addEventListener('input', function () { e.titre = titre.value; sauver(); document.title = e.titre || 'Minuteur'; });
    function saisieDuree() {
      var m = parseInt(saisieMin.value, 10) || 0, s = parseInt(saisieSec.value, 10) || 0;
      if (m * 60 + s > 0) choisirDuree(m * 60 + s);
    }
    saisieMin.addEventListener('change', saisieDuree);
    saisieSec.addEventListener('change', saisieDuree);
    caseTiers.addEventListener('change', function () { e.tiers = caseTiers.checked; sauver(); afficher(); });
    caseSon.addEventListener('change', function () { e.son = caseSon.checked; sauver(); if (e.son) bips(1, true); });
    saisieAlerte.addEventListener('change', function () { e.alerte = Math.max(0, Math.min(60, parseInt(saisieAlerte.value, 10) || 0)); sauver(); afficher(); });
    bLancer.addEventListener('click', lancerOuPause);
    bRelancer.addEventListener('click', relancer);
    bMoins.addEventListener('click', function () { ajuster(-60); });
    bPlus.addEventListener('click', function () { ajuster(60); });
    bEcran.addEventListener('click', pleinEcran);
    document.addEventListener('keydown', function (ev) {
      var t = ev.target;
      if (ev.ctrlKey || ev.metaKey || ev.altKey || (t && (t.tagName === 'INPUT' || t.tagName === 'TEXTAREA' || t.isContentEditable))) return;
      if (ev.key === ' ') { ev.preventDefault(); lancerOuPause(); }
      else if (ev.key === 'r' || ev.key === 'R') relancer();
      else if (ev.key === 'f' || ev.key === 'F') pleinEcran();
      else if (ev.key === '+' || ev.key === '=') ajuster(60);
      else if (ev.key === '-' || ev.key === '−') ajuster(-60);
    });
    // Un autre onglet a changé le minuteur : on suit
    window.addEventListener('storage', function (ev) {
      if (ev.key !== CLE) return;
      var n = lireEtat();
      if (n) { e = Object.assign(e, n); titre.value = e.titre || ''; afficher(); }
    });

    afficher();
    setInterval(afficher, 250);
    if (enMarche()) garderEcranAllume();
  }

  window.Minuteur = { monter: monter, format: format };
  document.addEventListener('DOMContentLoaded', function () {
    var r = document.querySelector('[data-minuteur-ici]');
    if (r) monter(r);
  });
  if (document.readyState !== 'loading') {
    var r = document.querySelector('[data-minuteur-ici]');
    if (r) monter(r);
  }
})();
