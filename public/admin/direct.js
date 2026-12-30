/*
 * Suivi en direct de la classe en cours (accueil : #direct dans la colonne de gauche ; page Suivi : #direct au-dessus du tableau).
 * Données : lib/suivi_direct.php, dans la page (#json-direct) puis ?p=direct toutes les 20 s (page visible seulement).
 * Les noms et les photos viennent du navigateur (CentraleNoms) : le serveur n'envoie que des numéros.
 */
(function () {
  'use strict';
  var boite = document.getElementById('direct'), source = document.getElementById('json-direct');
  if (!boite || !source) return;
  var INTERVALLE = 20000, INACTIF = 60000;
  var ETATS = {
    travaille: { court: 'au travail', un: 'travaille' },
    arrete:    { court: 'sans activité', un: 'connecté, sans activité' },
    fini:      { court: 'a fini', pluriel: 'ont fini', un: 'a terminé, attend la suite' },
    parti:     { court: 'déconnecté', pluriel: 'déconnectés', un: 's’est déconnecté' },
    absent:    { court: 'pas connecté', pluriel: 'pas connectés', un: 'pas connecté' },
  };
  var ORDRE = ['travaille', 'fini', 'arrete', 'parti', 'absent'];
  var accueil = boite.dataset.accueil === '1';
  var donnees = JSON.parse(source.textContent), coursInitial = donnees.cours ? donnees.cours.cle : '';
  var choix = accueil ? null : { classe_id: +boite.dataset.classe, groupe_id: +boite.dataset.groupe || 0 };   // null : la classe qui a cours
  var demande = 0, enPanne = false, dernierGeste = Date.now();

  function creer(tag, classe, texte) {
    var e = document.createElement(tag);
    if (classe) e.className = classe;
    if (texte != null) e.textContent = texte;
    return e;
  }
  function nom(d, e) {
    var n = window.CentraleNoms ? CentraleNoms.nomLocal(d.classe, e.numero) : '';
    return n || e.simule || ('n° ' + e.numero);
  }
  /** L'élève marqué absent à l'appel de ce cours, et non connecté : on ne l'attend pas. */
  function absentAppel(d, e) {
    var c = donnees.cours;
    return !!(c && c.classe_id === d.classe_id && window.CentraleNoms && CentraleNoms.presence && (e.etat === 'absent')
      && CentraleNoms.presence(d.classe, e.numero, c.cle.slice(0, 16)) === 'absent');
  }
  function avancement(e) { return e.total ? Math.min(e.faites || 0, e.total) + '/' + e.total : ''; }
  function duree(m) { return m < 1 ? 'à l’instant' : m < 60 ? 'depuis ' + m + ' min' : 'depuis ' + Math.floor(m / 60) + ' h ' + String(m % 60).padStart(2, '0'); }
  function phrase(d, e) {
    if (absentAppel(d, e)) return 'absent (noté à l’appel)';
    var t = ETATS[e.etat].un;
    if (e.etat === 'arrete' || e.etat === 'fini') t += ' ' + duree(e.depuis);
    if (e.texte) t += ' · ' + e.texte + (avancement(e) ? ' (' + avancement(e) + ')' : '');
    if (e.finies > 1) t += ' · ' + e.finies + ' activités terminées pendant ce cours';
    return t;
  }

  function icone(d, e) {
    var b = creer('button', 'direct-eleve etat-' + e.etat + (absentAppel(d, e) ? ' appel-absent' : ''));
    b.type = 'button';
    b.dataset.id = e.id;
    var n = nom(d, e), rond = creer('span', 'direct-rond'), visage = window.CentraleNoms && CentraleNoms.visage ? CentraleNoms.visage(d.classe, e.numero) : null;
    if (visage) CentraleNoms.styleVisage(rond, visage, 34 / visage.l, 34, 34); else rond.textContent = e.numero;
    b.append(rond);
    if (e.etat === 'arrete' || e.etat === 'fini') b.append(creer('span', 'direct-marque', e.etat === 'fini' ? '✓' : '‖'));
    b.append(creer('small', '', e.etat === 'absent' || e.etat === 'parti' ? '' : avancement(e)));
    b.title = n + ' : ' + phrase(d, e);
    b.setAttribute('aria-label', b.title);
    return b;
  }

  function dessiner() {
    var d = donnees.direct, c = donnees.cours;
    var enCours = !!(c && d && c.classe_id === d.classe_id && (!c.groupe_id || !d.groupe_id || c.groupe_id === d.groupe_id));
    var nouveau = accueil && c && c.cle !== coursInitial;   // un autre cours a commencé depuis l'ouverture de la page
    boite.hidden = !d && !nouveau;
    var focus = boite.contains(document.activeElement) ? document.activeElement.dataset.id : null;
    boite.replaceChildren();
    if (nouveau) {
      var bn = creer('button', 'direct-nouveau', 'Le cours de ' + c.classe + ' a commencé : l’afficher');
      bn.type = 'button';
      bn.addEventListener('click', function () { location.reload(); });
      boite.append(bn);
    }
    if (!d) return;
    var presents = d.compte.travaille + d.compte.arrete + d.compte.fini, total = d.eleves.length;
    var tete = creer('div', 'direct-tete');
    tete.append(creer('strong', '', enCours ? 'Classe en cours' : 'Classe affichée'),
      creer('span', 'direct-classe', d.classe + (d.groupe ? ' ' + d.groupe : '') + (enCours ? ' · ' + c.debut + '–' + c.fin : '')));
    var chiffre = creer('p', 'direct-chiffre');
    chiffre.append(creer('b', '', presents + ' / ' + total), ' connecté' + (presents > 1 ? 's' : ''));
    if (enPanne) { var hl = creer('span', 'direct-panne', 'pas à jour'); hl.title = 'La Centrale ne répond pas : nouvel essai dans quelques secondes.'; chiffre.append(' ', hl); }
    boite.append(tete, chiffre);
    if (d.atelier) boite.append(creer('p', 'direct-atelier', d.atelier));

    if (!accueil && !presents && !d.compte.parti) {   // page Suivi hors du cours : une ligne suffit
      chiffre.replaceChildren('Personne n’est connecté en ce moment.');
      boite.querySelectorAll('.direct-atelier').forEach(function (p) { p.remove(); });
      points();
      return;
    }
    var barre = creer('div', 'direct-barre'), legende = creer('p', 'direct-legende');
    barre.setAttribute('aria-hidden', 'true');
    ORDRE.forEach(function (k) {
      if (!d.compte[k]) return;
      var s = creer('i', 'etat-' + k);
      s.style.flexGrow = d.compte[k];
      barre.append(s);
      var l = creer('span', 'etat-' + k);
      l.append(creer('i'), d.compte[k] + ' ' + (d.compte[k] > 1 && ETATS[k].pluriel || ETATS[k].court));
      legende.append(l);
    });
    var grille = creer('div', 'direct-eleves');
    d.eleves.forEach(function (e) { grille.append(icone(d, e)); });
    boite.append(barre, legende, grille);

    // à aller voir : sans activité (le plus long d'abord), puis ceux qui ont fini
    var voir = d.eleves.filter(function (e) { return e.etat === 'arrete' || e.etat === 'fini'; })
      .sort(function (a, b) { return (a.etat === b.etat ? 0 : a.etat === 'arrete' ? -1 : 1) || b.depuis - a.depuis; });
    if (voir.length) {
      var ul = creer('ul', 'direct-voir');
      voir.slice(0, accueil ? 4 : 8).forEach(function (e) {
        var li = creer('li', 'etat-' + e.etat), b = creer('button');
        b.type = 'button';
        b.dataset.id = e.id;
        b.append(creer('strong', '', nom(d, e)), ' ' + ETATS[e.etat].court + ' ' + duree(e.depuis));
        b.title = phrase(d, e);
        li.append(b);
        ul.append(li);
      });
      var reste = voir.length - (accueil ? 4 : 8);
      if (reste > 0) ul.append(creer('li', 'discret', '+ ' + reste + (reste > 1 ? ' autres' : ' autre')));
      boite.append(creer('p', 'direct-sous', 'À aller voir'), ul);
    }
    if (accueil) {
      var lien = creer('a', 'direct-lien', 'Suivi détaillé →');
      lien.href = './?p=suivi&classe=' + d.classe_id + (d.groupe_id ? '&groupe=' + d.groupe_id : '');
      boite.append(lien);
    }
    if (focus) { var f = boite.querySelector('[data-id="' + focus + '"]'); if (f) f.focus({ preventScroll: true }); }
    points();
    /** Page Suivi : le même état devant chaque nom du tableau. */
    function points() {
      document.querySelectorAll('.direct-point').forEach(function (p) {
        var e = d.eleves.filter(function (x) { return x.id === +p.dataset.direct; })[0];
        p.className = 'direct-point' + (e ? ' etat-' + e.etat : '');
        p.title = e ? phrase(d, e) : '';
      });
    }
  }

  function appliquer(rep) {
    donnees = { cours: rep.cours, direct: rep.direct };
    dessiner();
    if (rep.direct) document.dispatchEvent(new CustomEvent('centrale-direct', { detail: rep.direct }));   // plan de classe (plan.js)
    if (accueil && rep.cours && rep.cours.cle !== coursInitial && rienEnCours()) location.reload();
  }
  /** Personne ne touche à la page (ni fiche, ni panneau, ni FicheStudio ouverts) : on peut passer seul au cours suivant. */
  function rienEnCours() {
    var simuler = document.getElementById('simuler-cours');
    return !choix && Date.now() - dernierGeste > INACTIF && !document.fullscreenElement && !document.body.classList.contains('fichestudio-ouvert')
      && !(simuler && simuler.getAttribute('aria-pressed') === 'true')
      && !document.querySelector('dialog[open], .fiche-trois:not([hidden]), #dash-panneau:not([hidden]), details[open]');
  }
  ['pointerdown', 'pointermove', 'keydown', 'wheel', 'touchstart'].forEach(function (n) {
    document.addEventListener(n, function () { dernierGeste = Date.now(); }, { passive: true, capture: true });
  });

  function actualiser() {
    var moi = ++demande;   // une réponse en retard (classe changée entre-temps) est ignorée
    return fetch('./?p=direct' + (choix ? '&classe=' + choix.classe_id + '&groupe=' + (choix.groupe_id || 0) : ''), { credentials: 'same-origin', cache: 'no-store' })
      .then(function (r) { if (!r.ok) throw new Error(r.status); return r.json(); })
      .then(function (rep) { if (moi !== demande) return; enPanne = false; appliquer(rep); return actualiserTableau(); })
      .catch(function () { if (moi === demande) { enPanne = true; dessiner(); } });
  }

  /* Page Suivi : le tableau est relu avec la page et remplacé seulement s'il a changé ; les cases modifiées clignotent. */
  var table = document.getElementById('table-suivi'), dernierTableau = null;
  function actualiserTableau() {
    if (accueil || !table) return;
    if (document.querySelector('.menu-valider, .revue-fond')) return;   // une case est ouverte : on ne change rien dessous
    return fetch(location.href, { credentials: 'same-origin', cache: 'no-store' }).then(function (r) { return r.ok ? r.text() : ''; }).then(function (html) {
      var neuf = html && new DOMParser().parseFromString(html, 'text/html').getElementById('table-suivi');
      if (!neuf || document.querySelector('.menu-valider, .revue-fond')) return;
      if (dernierTableau === neuf.innerHTML) return;
      var avant = {};
      table.querySelectorAll('td.cellule[data-eleve]').forEach(function (td) { avant[cle(td)] = td.className + td.dataset.taux; });
      dernierTableau = neuf.innerHTML;
      table.innerHTML = neuf.innerHTML;
      table.querySelectorAll('td.cellule[data-eleve]').forEach(function (td) { if (avant[cle(td)] !== td.className + td.dataset.taux) td.classList.add('vient-de-changer'); });
      if (window.CentraleNoms && CentraleNoms.afficher) CentraleNoms.afficher();
      dessiner();
    });
    function cle(td) { return [td.dataset.eleve, td.dataset.app, td.dataset.activite, td.dataset.ordre || ''].join('|'); }
  }

  boite.addEventListener('click', function (ev) {
    var b = ev.target.closest('button[data-id]');
    if (!b) return;
    if (accueil && window.PlanSalle && PlanSalle.ficheAccueil && PlanSalle.ficheAccueil(+b.dataset.id)) return;
    location.href = './?p=eleve&id=' + b.dataset.id;
  });
  setInterval(function () { if (document.visibilityState === 'visible') actualiser(); }, INTERVALLE);
  document.addEventListener('visibilitychange', function () { if (document.visibilityState === 'visible') actualiser(); });
  document.addEventListener('centrale-noms', dessiner);    // noms et photos chargés après coup
  document.addEventListener('centrale-appel', dessiner);   // appel modifié

  window.SuiviDirect = {
    /** Accueil : classe à suivre ({ classe_id, groupe_id }), ou null pour revenir à celle qui a cours. */
    suivre: function (c) { choix = c ? { classe_id: c.classe_id, groupe_id: c.groupe_id || 0 } : null; actualiser(); },
  };
  appliquer(donnees);
})();
