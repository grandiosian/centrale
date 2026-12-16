/**
 * Centrale de secours — fabrique, dans le navigateur de l'enseignant, un seul fichier HTML qui s'ouvre sans internet.
 *
 * 1. Lit les données du serveur (./?p=secours_donnees : rien de nominatif).
 * 2. Ajoute, si la case est cochée, les noms et PAP/PPS/PAI gardés dans ce navigateur (jamais envoyés au serveur).
 * 3. Recopie minuteur.js et la visionneuse ci-dessous (visionneuse.toString()) dans le fichier.
 *
 * La visionneuse ne doit rien charger de l'extérieur : tout est dans le fichier.
 */
(function () {
  'use strict';

  var CLE_DERNIERE = 'centrale-secours-derniere';

  function aujourdhui() {
    var d = new Date();
    return d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0');
  }
  function lireLocal(cle) {
    try { return JSON.parse(localStorage.getItem(cle)) || {}; } catch (e) { return {}; }
  }
  function etat(texte, erreur) {
    var p = document.getElementById('secours-etat');
    if (p) { p.textContent = texte; p.style.color = erreur ? 'var(--danger)' : ''; }
  }

  /* ======================================================================
     Visionneuse : exécutée DANS le fichier téléchargé (window.SECOURS).
     Écrite comme une fonction normale pour être recopiée par toString() : aucune variable d'ici n'y est visible.
     ====================================================================== */
  function visionneuse() {
    var D = window.SECOURS, L = D.local || {}, NOMS = L.noms || {}, BESOINS = L.besoins || {};
    var CLE_APPEL = 'centrale-secours-appel';
    var JOURS = ['dimanche', 'lundi', 'mardi', 'mercredi', 'jeudi', 'vendredi', 'samedi'];
    var MOIS = ['janv.', 'févr.', 'mars', 'avr.', 'mai', 'juin', 'juil.', 'août', 'sept.', 'oct.', 'nov.', 'déc.'];
    var NOMS_APPS = { netsim: 'NetSim', technostudio: 'TechnoStudio', etabli3d: 'Établi 3D', fichestudio: 'FicheStudio' };

    function el(tag, attrs, enfants) {
      var n = document.createElement(tag);
      Object.keys(attrs || {}).forEach(function (k) {
        if (k === 'texte') n.textContent = attrs[k];
        else if (k === 'classe') n.className = attrs[k];
        else if (k.slice(0, 2) === 'on') n.addEventListener(k.slice(2), attrs[k]);
        else n.setAttribute(k, attrs[k]);
      });
      (enfants || []).forEach(function (c) { if (c !== null && c !== undefined) n.appendChild(typeof c === 'string' ? document.createTextNode(c) : c); });
      return n;
    }
    function iso(d) { return d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0'); }
    function dateDe(s) { var p = s.split('-'); return new Date(+p[0], +p[1] - 1, +p[2]); }
    function lisible(s, avecJour) {
      if (!s) return '';
      var d = dateDe(s);
      return (avecJour === false ? '' : JOURS[d.getDay()] + ' ') + d.getDate() + ' ' + MOIS[d.getMonth()];
    }
    function nomApp(a) { var x = (D.applications || []).filter(function (p) { return p.app === a; })[0]; return x ? x.nom : (NOMS_APPS[a] || a); }
    function nomEleve(classe, num) { return (NOMS[classe] || {})[num] || ''; }
    function besoins(classe, num) { return (BESOINS[classe] || {})[num] || []; }
    function lireAppel() { try { return JSON.parse(localStorage.getItem(CLE_APPEL)) || {}; } catch (e) { return {}; } }
    function ecrireAppel(a) { try { localStorage.setItem(CLE_APPEL, JSON.stringify(a)); } catch (e) { alert('Impossible d’enregistrer dans ce navigateur.'); } }

    var AUJ = iso(new Date());
    var classesParId = {};
    D.classes.forEach(function (c) { classesParId[c.id] = c; });

    /* ---------- Bandeau ---------- */
    var age = Math.round((dateDe(AUJ) - dateDe(D.genere_le.slice(0, 10))) / 86400000);
    var avecNoms = Object.keys(NOMS).length > 0;
    var tete = el('header', { classe: 'sc-tete' }, [
      el('div', { classe: 'sc-marque' }, [el('strong', { texte: 'Centrale de secours' }),
        el('span', { texte: 'copie du ' + lisible(D.genere_le.slice(0, 10)) + ' à ' + D.genere_le.slice(11) + (avecNoms ? ' · avec les noms' : ' · sans les noms') })]),
      el('nav', { classe: 'sc-onglets', role: 'tablist' }),
    ]);
    if (age > 7) tete.appendChild(el('p', { classe: 'sc-alerte', texte: 'Attention : cette copie date de ' + age + ' jours. L’emploi du temps ou le calendrier ont pu changer depuis.' }));
    var principal = el('main', { classe: 'sc-main' });
    document.body.appendChild(tete);
    document.body.appendChild(principal);
    document.body.appendChild(el('footer', { classe: 'sc-pied', texte: 'Centrale ' + (D.centrale.version || '') + ' · ' + D.centrale.adresse + ' · ce fichier marche sans internet ; rangez-le dans un endroit privé' + (avecNoms ? ' (il contient les noms des élèves).' : '.') }));

    var ONGLETS = [['jour', 'Aujourd’hui'], ['edt', 'Emploi du temps'], ['classes', 'Classes'], ['apps', 'Applications'], ['minuteur', 'Minuteur']];
    var nav = tete.querySelector('.sc-onglets'), courant = null, classeChoisie = null, vueClasse = 'eleves';
    ONGLETS.forEach(function (o) {
      nav.appendChild(el('button', { type: 'button', role: 'tab', 'data-o': o[0], texte: o[1], onclick: function () { aller(o[0]); } }));
    });
    function aller(o, params) {
      courant = o;
      Array.prototype.forEach.call(nav.children, function (b) { b.setAttribute('aria-selected', b.getAttribute('data-o') === o ? 'true' : 'false'); });
      principal.innerHTML = '';
      ({ jour: vueJour, edt: vueEdt, classes: vueClasses, apps: vueApps, minuteur: vueMinuteur })[o](params || {});
      try { history.replaceState(null, '', '#' + o + (o === 'classes' && classeChoisie ? '=' + classeChoisie : '')); } catch (e) { /* fichier local */ }
      window.scrollTo(0, 0);
    }

    /* ---------- Séances ---------- */
    function seancesDu(date) { return D.seances.filter(function (s) { return s.date === date; }); }
    function ligneSeance(s, avecDate) {
      if (s.vacances) return el('div', { classe: 'sc-seance sc-vac' }, [el('span', { classe: 'sc-h', texte: '' }), el('span', { texte: s.vacances + ' (' + s.etablissement + ')' })]);
      var c = classesParId[s.classe_id];
      var b = el('button', { type: 'button', classe: 'sc-seance' + (s.statut === 'annule' ? ' sc-annule' : '') + (c && c.simule ? ' sc-simule' : ''),
        onclick: function () { if (c) { classeChoisie = c.id; aller('classes'); } } }, [
        el('span', { classe: 'sc-h', texte: (avecDate ? lisible(s.date) + ' · ' : '') + s.debut + '–' + s.fin }),
        el('strong', { texte: s.classe }),
        el('span', { texte: [s.salle, s.intitule].filter(Boolean).join(' · ') }),
        s.statut === 'annule' ? el('em', { texte: 'annulé' }) : (s.statut === 'modifie' ? el('em', { texte: 'déplacé' }) : (s.statut === 'ajoute' ? el('em', { texte: 'ajouté' }) : null)),
        s.note ? el('span', { classe: 'sc-note', texte: s.note }) : null,
      ]);
      return b;
    }
    function atelierEnCours(c, date) {
      var avant = (c.calendrier || []).filter(function (r) { return r.ouvre_le && r.ouvre_le <= date; });
      avant.sort(function (a, b) { return a.ouvre_le < b.ouvre_le ? -1 : 1; });
      return avant.length ? avant[avant.length - 1] : null;
    }

    function vueJour() {
      var dates = D.seances.map(function (s) { return s.date; });
      var derniere = dates.length ? dates[dates.length - 1] : '';
      principal.appendChild(el('h1', { texte: 'Aujourd’hui, ' + lisible(AUJ) }));
      var liste = seancesDu(AUJ).filter(function (s) { return !s.vacances || true; });
      if (derniere && AUJ > derniere) {
        principal.appendChild(el('p', { classe: 'sc-alerte', texte: 'Cette copie ne va que jusqu’au ' + lisible(derniere) + ' : téléchargez-en une plus récente dès que la Centrale répond.' }));
      }
      if (!liste.length) principal.appendChild(el('p', { classe: 'sc-doux', texte: 'Pas de cours prévu aujourd’hui dans cette copie.' }));
      var boite = el('div', { classe: 'sc-liste' });
      liste.forEach(function (s) {
        var ligne = ligneSeance(s);
        var c = classesParId[s.classe_id];
        var at = c && atelierEnCours(c, AUJ);
        if (at) ligne.appendChild(el('span', { classe: 'sc-atelier', texte: 'Atelier : ' + at.titre + ' (' + nomApp(at.app) + ')' }));
        boite.appendChild(ligne);
      });
      principal.appendChild(boite);
      // Prochains cours
      var suite = D.seances.filter(function (s) { return s.date > AUJ && !s.vacances; }).slice(0, 8);
      if (suite.length) {
        principal.appendChild(el('h2', { texte: 'Ensuite' }));
        var b2 = el('div', { classe: 'sc-liste' });
        suite.forEach(function (s) { b2.appendChild(ligneSeance(s, true)); });
        principal.appendChild(b2);
      }
      principal.appendChild(el('p', { classe: 'sc-doux', texte: 'Cliquez sur un cours pour ouvrir la classe : liste, plan, appel, calendrier des ateliers.' }));
    }

    function vueEdt() {
      principal.appendChild(el('h1', { texte: 'Emploi du temps' }));
      var parDate = {};
      D.seances.forEach(function (s) { (parDate[s.date] = parDate[s.date] || []).push(s); });
      var dates = Object.keys(parDate).sort();
      if (!dates.length) { principal.appendChild(el('p', { classe: 'sc-doux', texte: 'Aucun cours dans cette copie (emploi du temps non rempli sur la Centrale).' })); return; }
      var semaine = '';
      dates.forEach(function (d) {
        var lundi = dateDe(d); lundi.setDate(lundi.getDate() - ((lundi.getDay() + 6) % 7));
        var cle = iso(lundi);
        if (cle !== semaine) {
          semaine = cle;
          var ab = (parDate[d].filter(function (s) { return s.semaine_ab; })[0] || {}).semaine_ab;
          principal.appendChild(el('h2', { texte: 'Semaine du ' + lisible(cle, false) + (ab ? ' (semaine ' + ab + ')' : '') }));
        }
        var jour = el('section', { classe: 'sc-jour' + (d === AUJ ? ' sc-auj' : '') }, [el('h3', { texte: lisible(d) + (d === AUJ ? ' — aujourd’hui' : '') })]);
        var l = el('div', { classe: 'sc-liste' });
        parDate[d].forEach(function (s) { l.appendChild(ligneSeance(s)); });
        jour.appendChild(l);
        principal.appendChild(jour);
      });
    }

    /* ---------- Classes ---------- */
    function vueClasses() {
      var reelles = D.classes;
      if (!classeChoisie && reelles.length) {
        var prochaine = D.seances.filter(function (s) { return s.date >= AUJ && s.classe_id; })[0];
        classeChoisie = prochaine ? prochaine.classe_id : reelles[0].id;
      }
      var choix = el('div', { classe: 'sc-choix-classes' });
      var etab = null;
      reelles.forEach(function (c) {
        if (c.etablissement !== etab) { etab = c.etablissement; choix.appendChild(el('span', { classe: 'sc-etab', texte: etab || 'Sans établissement' })); }
        choix.appendChild(el('button', { type: 'button', 'aria-pressed': c.id === classeChoisie ? 'true' : 'false', texte: c.nom,
          onclick: function () { classeChoisie = c.id; aller('classes'); } }));
      });
      principal.appendChild(choix);
      var c = classesParId[classeChoisie];
      if (!c) { principal.appendChild(el('p', { classe: 'sc-doux', texte: 'Aucune classe dans cette copie.' })); return; }

      principal.appendChild(el('h1', { texte: c.nom + (c.etablissement ? ' · ' + c.etablissement : '') }));
      var sous = el('nav', { classe: 'sc-sous' });
      [['eleves', 'Élèves et appel'], ['plan', 'Plan de classe'], ['calendrier', 'Calendrier des ateliers'], ['avancement', 'Avancement']].forEach(function (o) {
        sous.appendChild(el('button', { type: 'button', 'aria-pressed': vueClasse === o[0] ? 'true' : 'false', texte: o[1],
          onclick: function () { vueClasse = o[0]; aller('classes'); } }));
      });
      sous.appendChild(el('button', { type: 'button', classe: 'sc-imprimer', texte: '🖨 Imprimer', onclick: function () { window.print(); } }));
      principal.appendChild(sous);
      ({ eleves: classeEleves, plan: classePlan, calendrier: classeCalendrier, avancement: classeAvancement })[vueClasse](c);
    }

    function absencesServeur(c, num) {
      var n = 0, p = (c.suivi || {}).presences || {};
      Object.keys(p).forEach(function (k) { if (k.split('|')[0] === num && p[k]) n++; });
      return n;
    }
    function cartonsServeur(c, num) {
      var x = ((c.suivi || {}).cartons || {})[num];
      return Array.isArray(x) ? x : [];
    }

    function classeEleves(c) {
      var appel = lireAppel(), cle = c.nom + '|' + AUJ, jour = appel[cle] || {};
      var actifs = c.eleves.filter(function (e) { return e.actif; });
      var resume = el('p', { classe: 'sc-resume' });
      function majResume() {
        var a = Object.keys(jour).filter(function (k) { return jour[k] === 'absent'; }), r = Object.keys(jour).filter(function (k) { return jour[k] === 'retard'; });
        resume.textContent = 'Appel du ' + lisible(AUJ) + ' : ' + actifs.length + ' élèves · ' + a.length + ' absent(s)' + (a.length ? ' (n° ' + a.join(', ') + ')' : '')
          + ' · ' + r.length + ' retard(s)' + (r.length ? ' (n° ' + r.join(', ') + ')' : '');
      }
      principal.appendChild(el('p', { classe: 'sc-doux sc-ecran', texte: 'L’appel noté ici reste dans ce navigateur : recopiez-le sur la Centrale ou Pronote quand ils répondent (bouton « Copier »).' }));
      var corps = el('tbody');
      var table = el('table', { classe: 'sc-table' }, [el('thead', {}, [el('tr', {}, [
        el('th', { texte: 'N°' }), el('th', { texte: 'Nom' }), el('th', { texte: 'Identifiant' }), el('th', { texte: 'Groupe' }),
        el('th', { texte: 'Besoins' }), el('th', { texte: 'Absences notées', title: 'Absences et retards notés sur la Centrale avant la copie' }),
        el('th', { classe: 'sc-ecran', texte: 'Appel du jour' })])]), corps]);
      actifs.forEach(function (e) {
        var b = besoins(c.nom, e.num), cartons = cartonsServeur(c, e.num);
        var boutons = el('td', { classe: 'sc-appel sc-ecran' });
        [['', 'Présent'], ['absent', 'Absent'], ['retard', 'Retard']].forEach(function (v) {
          boutons.appendChild(el('button', { type: 'button', texte: v[1], 'aria-pressed': (jour[e.num] || '') === v[0] ? 'true' : 'false', 'data-v': v[0],
            onclick: function (ev) {
              if (v[0]) jour[e.num] = v[0]; else delete jour[e.num];
              appel = lireAppel(); appel[cle] = jour; ecrireAppel(appel);
              Array.prototype.forEach.call(ev.target.parentNode.children, function (x) { x.setAttribute('aria-pressed', x === ev.target ? 'true' : 'false'); });
              ev.target.closest('tr').className = v[0] ? 'sc-' + v[0] : '';
              majResume();
            } }));
        });
        corps.appendChild(el('tr', { classe: jour[e.num] ? 'sc-' + jour[e.num] : '' }, [
          el('td', { texte: e.num }), el('td', { texte: nomEleve(c.nom, e.num) || '—' }), el('td', {}, [el('code', { texte: e.identifiant })]),
          el('td', { texte: e.groupe }),
          el('td', {}, b.map(function (x) { return el('span', { classe: 'sc-besoin', texte: x }); })),
          el('td', { texte: (absencesServeur(c, e.num) || '') + (cartons.length ? ' · ' + cartons.length + ' carton(s)' : '') }),
          boutons]));
      });
      principal.appendChild(table);
      majResume();
      principal.appendChild(resume);
      principal.appendChild(el('p', { classe: 'sc-ecran' }, [el('button', { type: 'button', texte: 'Copier le récapitulatif de l’appel', onclick: function () {
        var a = lireAppel(), lignes = [];
        Object.keys(a).sort().forEach(function (k) {
          var p = k.split('|'), j = a[k];
          Object.keys(j).sort().forEach(function (n) { lignes.push(p[1] + '\t' + p[0] + '\t' + n + '\t' + (nomEleve(p[0], n) || '') + '\t' + j[n]); });
        });
        var texte = 'Date\tClasse\tN°\tNom\tAppel\n' + lignes.join('\n');
        (navigator.clipboard ? navigator.clipboard.writeText(texte) : Promise.reject()).then(function () { alert(lignes.length + ' ligne(s) copiée(s) (toutes les classes).'); },
          function () { window.prompt('Copiez ce texte :', texte); });
      } })]));
    }

    function classePlan(c) {
      var ids = Object.keys(c.placements || {});
      if (!ids.length) { principal.appendChild(el('p', { classe: 'sc-doux', texte: 'Pas de plan de classe enregistré pour cette classe.' })); return; }
      ids.forEach(function (sid) {
        var salle = (D.salles || []).filter(function (s) { return String(s.id) === sid; })[0];
        if (!salle) return;
        principal.appendChild(el('h2', { texte: 'Salle ' + salle.nom }));
        var NS = 'http://www.w3.org/2000/svg', U = 40;
        var svg = document.createElementNS(NS, 'svg');
        svg.setAttribute('class', 'sc-plan');
        // Présentation (comme plan.js) : portrait = salle tournée de 90°, miroirs ; celle de cet ordinateur d'abord
        var v = (L.vue && L.vue.vue) || salle.vue || {}, portrait = !!v.portrait, mx = !!v.miroirX, my = !!v.miroirY;
        if (!('portrait' in v) && salle.hauteur > salle.largeur * 1.2) portrait = true;   // salle en longueur, sans réglage : couchée, pour l'écran
        var LL = portrait ? salle.hauteur : salle.largeur, HH = portrait ? salle.largeur : salle.hauteur;
        function boite(o) {
          var t = o.r === 90 || o.r === 270, w = t ? o.h : o.l, h = t ? o.l : o.h;
          var pts = [[o.x, o.y], [o.x + w, o.y + h]].map(function (p) {
            var vx = portrait ? salle.hauteur - p[1] : p[0], vy = portrait ? p[0] : p[1];
            return [mx ? LL - vx : vx, my ? HH - vy : vy];
          });
          return { x: Math.min(pts[0][0], pts[1][0]), y: Math.min(pts[0][1], pts[1][1]), w: Math.abs(pts[1][0] - pts[0][0]), h: Math.abs(pts[1][1] - pts[0][1]) };
        }
        // Cadrage sur les meubles (la salle peut être plus grande que la zone occupée)
        var x0 = Infinity, y0 = Infinity, x1 = -Infinity, y1 = -Infinity;
        salle.objets.forEach(function (o) { var b = boite(o); x0 = Math.min(x0, b.x); y0 = Math.min(y0, b.y); x1 = Math.max(x1, b.x + b.w); y1 = Math.max(y1, b.y + b.h); });
        if (!isFinite(x0)) { x0 = 0; y0 = 0; x1 = LL; y1 = HH; }
        x0 = Math.max(0, x0 - 0.5); y0 = Math.max(0, y0 - 0.5); x1 = Math.min(LL, x1 + 0.5); y1 = Math.min(HH, y1 + 0.5);
        svg.setAttribute('viewBox', (x0 * U) + ' ' + (y0 * U) + ' ' + ((x1 - x0) * U) + ' ' + ((y1 - y0) * U));
        function n(tag, a) { var x = document.createElementNS(NS, tag); Object.keys(a).forEach(function (k) { x.setAttribute(k, a[k]); }); svg.appendChild(x); return x; }
        n('rect', { x: 0, y: 0, width: LL * U, height: HH * U, class: 'sc-sol' });
        var places = c.placements[sid];
        // Les tables d'abord, les places par-dessus
        salle.objets.slice().sort(function (a, b) { return (a.type === 'place') - (b.type === 'place'); }).forEach(function (o) {
          var b = boite(o), w = b.w * U, h = b.h * U, x = b.x * U, y = b.y * U;
          n('rect', { x: x + 1, y: y + 1, width: w - 2, height: h - 2, rx: 5, class: 'sc-o sc-p-' + o.type });
          var num = places[o.id], t = num ? (nomEleve(c.nom, num) || 'n° ' + num) : (o.type === 'place' ? '' : (o.label || ({ tableau: 'Tableau', bureau: 'Bureau', porte: 'Porte' })[o.type] || ''));
          if (t) {
            t = t.length > 12 ? t.slice(0, 11) + '…' : t;
            var fs = num ? 12 : Math.max(9, Math.min(14, (w - 4) / (t.length * 0.58), h * 0.5));   // un nom peut déborder de sa place : il reste lisible
            var deux = num && nomEleve(c.nom, num);
            var tx = n('text', { x: x + w / 2, y: y + h / 2 + fs * 0.35 - (deux ? fs * 0.45 : 0), 'text-anchor': 'middle', 'font-size': fs.toFixed(1), class: num ? 'sc-t-eleve' : 'sc-t' });
            tx.textContent = t;
            if (deux) { var t2 = n('text', { x: x + w / 2, y: y + h / 2 + fs * 1.1, 'text-anchor': 'middle', 'font-size': (fs * 0.8).toFixed(1), class: 'sc-t' }); t2.textContent = num; }
          }
        });
        principal.appendChild(svg);
      });
    }

    function classeCalendrier(c) {
      var cal = (c.calendrier || []).slice();
      if (!cal.length) { principal.appendChild(el('p', { classe: 'sc-doux', texte: 'Pas de calendrier des ateliers pour cette classe.' })); return; }
      var enCours = atelierEnCours(c, AUJ);
      var corps = el('tbody');
      cal.forEach(function (r) {
        var at = (D.ateliers || []).filter(function (a) { return a.app === r.app && a.atelier === r.atelier; })[0];
        corps.appendChild(el('tr', { classe: r === enCours ? 'sc-courant' : (r.ouvre_le && r.ouvre_le > AUJ ? '' : 'sc-passe') }, [
          el('td', { texte: r.ouvre_le ? lisible(r.ouvre_le) : 'pas daté' }),
          el('td', { texte: r.jusqu_au ? lisible(r.jusqu_au) : '' }),
          el('td', {}, [el('strong', { texte: r.titre }), r.revision ? el('em', { texte: ' (révision)' }) : null,
            at && at.activites.length ? el('div', { classe: 'sc-doux', texte: at.activites.map(function (x) { return x.titre; }).join(' · ') }) : null]),
          el('td', { texte: nomApp(r.app) }), el('td', { texte: r.seances + ' séance(s)' })]));
      });
      principal.appendChild(el('table', { classe: 'sc-table' }, [el('thead', {}, [el('tr', {}, [el('th', { texte: 'Ouvre le' }), el('th', { texte: 'À finir pour' }),
        el('th', { texte: 'Atelier' }), el('th', { texte: 'Application' }), el('th', { texte: 'Durée' })])]), corps]));
    }

    function classeAvancement(c) {
      var cal = (c.calendrier || []).filter(function (r) { return r.ouvre_le && r.ouvre_le <= AUJ; });
      var colonnes = cal.length ? cal.map(function (r) { return { app: r.app, atelier: r.atelier, titre: r.titre }; }) : [];
      if (!colonnes.length) {   // pas de calendrier : les ateliers où les élèves ont travaillé
        var vus = {};
        Object.keys(c.avancement || {}).forEach(function (n) { c.avancement[n].forEach(function (p) { if (p.atelier) vus[p.app + '|' + p.atelier] = { app: p.app, atelier: p.atelier, titre: p.atelier }; }); });
        colonnes = Object.keys(vus).map(function (k) { var a = (D.ateliers || []).filter(function (x) { return x.app + '|' + x.atelier === k; })[0]; vus[k].titre = a ? a.titre : vus[k].atelier; return vus[k]; });
      }
      if (!colonnes.length) { principal.appendChild(el('p', { classe: 'sc-doux', texte: 'Aucun travail enregistré pour cette classe.' })); return; }
      principal.appendChild(el('p', { classe: 'sc-doux', texte: 'Activités terminées / activités de l’atelier, au moment de la copie. ✓ = validé par vous.' }));
      var tete = el('tr', {}, [el('th', { texte: 'N°' }), el('th', { texte: 'Élève' })].concat(colonnes.map(function (k) { return el('th', { classe: 'sc-col', texte: k.titre, title: nomApp(k.app) }); })));
      var corps = el('tbody');
      c.eleves.filter(function (e) { return e.actif; }).forEach(function (e) {
        var lignes = (c.avancement || {})[e.num] || [];
        corps.appendChild(el('tr', {}, [el('td', { texte: e.num }), el('td', { texte: nomEleve(c.nom, e.num) || e.surnom })].concat(colonnes.map(function (k) {
          var a = (D.ateliers || []).filter(function (x) { return x.app === k.app && x.atelier === k.atelier; })[0];
          var ps = lignes.filter(function (p) { return p.app === k.app && p.atelier === k.atelier; });
          var finies = ps.filter(function (p) { return p.statut === 'termine' || p.valide; }).length;
          var total = a && a.activites.length ? a.activites.length : Math.max(ps.length, 1);
          var valide = ps.some(function (p) { return p.valide; });
          var td = el('td', { classe: 'sc-case' + (!ps.length ? ' sc-vide' : (finies >= total ? ' sc-fini' : ' sc-encours')),
            title: ps.map(function (p) { return (p.titre || p.activite) + ' : ' + (p.statut === 'termine' ? 'terminé' : 'commencé') + (p.total ? ' (' + (p.faites || 0) + '/' + p.total + ')' : ''); }).join('\n') });
          td.textContent = ps.length ? finies + '/' + total + (valide ? ' ✓' : '') : '·';
          return td;
        }))));
      });
      principal.appendChild(el('div', { classe: 'sc-defile' }, [el('table', { classe: 'sc-table sc-grille' }, [el('thead', {}, [tete]), corps])]));
    }

    /* ---------- Applications ---------- */
    function vueApps() {
      principal.appendChild(el('h1', { texte: 'Applications sans la Centrale' }));
      principal.appendChild(el('p', { texte: 'Ces adresses marchent même si la Centrale est en panne : les élèves travaillent sans se connecter, leur travail reste dans leur navigateur (ou ils téléchargent leur fichier). Si le réseau du collège est coupé, rien ne marche en ligne : utilisez les fichiers hors ligne préparés à l’avance.' }));
      var grille = el('div', { classe: 'sc-apps' });
      (D.applications || []).filter(function (a) { return a.actif; }).forEach(function (a) {
        var liens = a.adresses.filter(function (x) { return x.type !== 'alwaysdata' && x.type !== 'domaine'; });
        var autres = a.adresses.filter(function (x) { return x.type === 'alwaysdata' || x.type === 'domaine'; });
        grille.appendChild(el('div', { classe: 'sc-app' }, [el('h2', { texte: a.nom }), a.description ? el('p', { classe: 'sc-doux', texte: a.description }) : null,
          el('ul', {}, liens.map(function (x) { return el('li', {}, [el('a', { href: x.url, target: '_blank', rel: 'noopener', texte: x.libelle }), el('br'), el('code', { texte: x.url })]); })
            .concat(autres.map(function (x) { return el('li', { classe: 'sc-doux' }, [el('a', { href: x.url, target: '_blank', rel: 'noopener', texte: x.libelle + ' (en panne si la Centrale l’est)' })]); })))]));
      });
      principal.appendChild(grille);
      var ats = (D.ateliers || []);
      if (ats.length) {
        principal.appendChild(el('h2', { texte: 'Ouvrir un atelier directement' }));
        principal.appendChild(el('p', { classe: 'sc-doux', texte: 'Lien vers l’atelier dans l’application (GitHub Pages), sans connexion.' }));
        var parApp = {};
        ats.forEach(function (a) { (parApp[a.app] = parApp[a.app] || []).push(a); });
        Object.keys(parApp).forEach(function (app) {
          var base = ((D.applications || []).filter(function (x) { return x.app === app; })[0] || { adresses: [] }).adresses.filter(function (x) { return x.type === 'github' || x.type === 'gitlab'; })[0];
          var det = el('details', { classe: 'sc-details' }, [el('summary', { texte: nomApp(app) + ' — ' + parApp[app].length + ' atelier(s)' })]);
          var ul = el('ul');
          parApp[app].sort(function (a, b) { return (a.niveau + a.titre).localeCompare(b.niveau + b.titre); }).forEach(function (a) {
            var act = a.ouvrir || (a.activites[0] && a.activites[0].id) || a.atelier;
            ul.appendChild(el('li', {}, [base ? el('a', { href: base.url.replace(/#.*$/, '') + '#activite=' + encodeURIComponent(act), target: '_blank', rel: 'noopener', texte: a.titre }) : el('span', { texte: a.titre }),
              a.niveau ? el('span', { classe: 'sc-doux', texte: ' · ' + a.niveau }) : null]));
          });
          det.appendChild(ul);
          principal.appendChild(det);
        });
      }
    }

    function vueMinuteur() {
      var ici = el('div');
      principal.appendChild(ici);
      if (window.Minuteur) window.Minuteur.monter(ici);
    }

    var depart = (location.hash || '').replace('#', '').split('=');
    if (depart[0] === 'classes' && depart[1]) classeChoisie = +depart[1];
    aller(ONGLETS.some(function (o) { return o[0] === depart[0]; }) ? depart[0] : 'jour');
  }

  var CSS_VISIONNEUSE = [
    ':root{--fond:#f6f5f2;--surface:#fff;--texte:#1d1f24;--doux:#62666f;--bord:#dedbd3;--accent:#1f5f8b;--alerte:#9a5b00;--alerte-fond:#fff4e0;--ok:#1f6b3a;--ok-fond:#e6f2ea;--err:#a8321f;--err-fond:#fbe9e6;color-scheme:light dark}',
    '@media (prefers-color-scheme:dark){:root{--fond:#16181c;--surface:#1f2228;--texte:#e8e6e1;--doux:#a2a5ad;--bord:#343841;--accent:#6aa9d6;--alerte:#f0b35a;--alerte-fond:#3a2d17;--ok:#8fd3a5;--ok-fond:#1b3324;--err:#f08a77;--err-fond:#3a1f1b}}',
    '*{box-sizing:border-box}body{margin:0;font:16px/1.45 system-ui,-apple-system,"Segoe UI",Roboto,sans-serif;background:var(--fond);color:var(--texte)}',
    'button{font:inherit;cursor:pointer;color:inherit}',
    '.sc-tete{position:sticky;top:0;z-index:5;background:var(--surface);border-bottom:1px solid var(--bord);padding:8px 16px;display:flex;flex-wrap:wrap;align-items:center;gap:8px 20px}',
    '.sc-marque{display:flex;flex-direction:column}.sc-marque strong{font-size:1.1rem;color:var(--accent)}.sc-marque span{font-size:.8rem;color:var(--doux)}',
    '.sc-onglets{display:flex;gap:4px;flex-wrap:wrap}.sc-onglets button{border:0;background:none;padding:8px 12px;border-radius:8px}',
    '.sc-onglets button[aria-selected=true]{background:var(--accent);color:#fff}',
    '.sc-alerte{flex-basis:100%;margin:6px 0 0;padding:8px 12px;border-radius:8px;background:var(--alerte-fond);color:var(--alerte);font-weight:600}',
    '.sc-main{max-width:1100px;margin:0 auto;padding:16px 16px 60px}h1{font-size:1.5rem;margin:.4em 0}h2{font-size:1.15rem;margin:1.2em 0 .4em}h3{font-size:1rem;margin:.2em 0 .4em}',
    '.sc-doux{color:var(--doux);font-size:.9rem}',
    '.sc-liste{display:flex;flex-direction:column;gap:6px}',
    '.sc-seance{display:flex;flex-wrap:wrap;align-items:baseline;gap:4px 14px;text-align:left;width:100%;background:var(--surface);border:1px solid var(--bord);border-radius:10px;padding:10px 14px}',
    'button.sc-seance:hover{border-color:var(--accent)}.sc-seance strong{font-size:1.1rem}.sc-h{font-variant-numeric:tabular-nums;color:var(--doux);min-width:7.5em}',
    '.sc-seance em{color:var(--err);font-style:normal;font-weight:600}.sc-annule{opacity:.6}.sc-annule strong{text-decoration:line-through}.sc-simule{opacity:.7;border-style:dashed}',
    '.sc-vac{color:var(--doux);font-style:italic}.sc-note{flex-basis:100%;font-size:.88rem;color:var(--alerte)}.sc-atelier{flex-basis:100%;font-size:.9rem;color:var(--accent)}',
    '.sc-jour{margin-bottom:12px}.sc-auj h3{color:var(--accent)}',
    '.sc-choix-classes{display:flex;flex-wrap:wrap;gap:6px;align-items:center;margin-bottom:6px}',
    '.sc-etab{font-size:.8rem;color:var(--doux);margin-left:8px}.sc-etab:first-child{margin-left:0}',
    '.sc-choix-classes button,.sc-sous button,.sc-appel button,.sc-main>p>button{border:1px solid var(--bord);background:var(--surface);border-radius:8px;padding:5px 11px}',
    '.sc-choix-classes button[aria-pressed=true],.sc-sous button[aria-pressed=true]{background:var(--accent);border-color:var(--accent);color:#fff}',
    '.sc-sous{display:flex;flex-wrap:wrap;gap:6px;margin:4px 0 12px}.sc-imprimer{margin-left:auto}',
    '.sc-table{border-collapse:collapse;width:100%;background:var(--surface);font-size:.93rem}',
    '.sc-table th,.sc-table td{border:1px solid var(--bord);padding:5px 8px;text-align:left;vertical-align:top}.sc-table th{background:color-mix(in srgb,var(--accent) 8%,var(--surface))}',
    '.sc-table code{font-size:.85rem}.sc-besoin{display:inline-block;font-size:.75rem;font-weight:700;padding:0 6px;border-radius:999px;background:var(--alerte-fond);color:var(--alerte);margin-right:3px}',
    '.sc-appel{white-space:nowrap}.sc-appel button{padding:3px 8px;font-size:.85rem}',
    '.sc-appel button[aria-pressed=true]{background:var(--ok-fond);border-color:var(--ok);color:var(--ok);font-weight:600}',
    '.sc-appel button[data-v=absent][aria-pressed=true]{background:var(--err-fond);border-color:var(--err);color:var(--err)}',
    '.sc-appel button[data-v=retard][aria-pressed=true]{background:var(--alerte-fond);border-color:var(--alerte);color:var(--alerte)}',
    'tr.sc-absent td{background:var(--err-fond)}tr.sc-retard td{background:var(--alerte-fond)}',
    '.sc-resume{font-weight:600}',
    'tr.sc-courant td{background:var(--ok-fond);font-weight:600}tr.sc-passe td{color:var(--doux)}',
    '.sc-defile{overflow-x:auto}.sc-grille th.sc-col{font-size:.78rem;max-width:9em}.sc-case{text-align:center!important;font-variant-numeric:tabular-nums;white-space:nowrap}',
    '.sc-fini{background:var(--ok-fond);color:var(--ok);font-weight:600}.sc-encours{background:var(--alerte-fond);color:var(--alerte)}.sc-vide{color:var(--doux)}',
    '.sc-plan{width:100%;max-height:75vh;background:var(--surface);border:1px solid var(--bord);border-radius:10px}',
    '.sc-sol{fill:color-mix(in srgb,var(--texte) 3%,var(--surface))}.sc-o{fill:var(--surface);stroke:var(--bord);stroke-width:2}',
    '.sc-p-place{fill:color-mix(in srgb,var(--accent) 10%,var(--surface));stroke:var(--accent)}',
    '.sc-p-tableau{fill:#2f4f3f;stroke:#2f4f3f}.sc-p-porte{fill:var(--alerte-fond);stroke:var(--alerte)}.sc-p-fenetre{fill:#cfe9f7;stroke:#7fb5d5}',
    '.sc-t{fill:var(--doux)}.sc-t-eleve{font-weight:700;fill:var(--texte);paint-order:stroke;stroke:var(--surface);stroke-width:3px}',
    '.sc-apps{display:grid;grid-template-columns:repeat(auto-fill,minmax(260px,1fr));gap:12px}',
    '.sc-app{background:var(--surface);border:1px solid var(--bord);border-radius:12px;padding:12px 16px}.sc-app h2{margin:0 0 4px}',
    '.sc-app ul{padding-left:18px;margin:6px 0}.sc-app li{margin:6px 0}.sc-app code{font-size:.75rem;color:var(--doux);word-break:break-all}',
    '.sc-details{background:var(--surface);border:1px solid var(--bord);border-radius:10px;padding:8px 14px;margin:6px 0}.sc-details summary{cursor:pointer;font-weight:600}',
    'a{color:var(--accent)}',
    '.sc-pied{text-align:center;font-size:.75rem;color:var(--doux);padding:20px}',
    '@media print{.sc-tete,.sc-sous,.sc-choix-classes,.sc-ecran,.sc-pied,.sc-resume{display:none!important}body{background:#fff}.sc-main{padding:0;max-width:none}}',
  ].join('\n');

  /** Fabrique le fichier HTML complet. */
  function fabriquer(avecNoms) {
    etat('Lecture des données de la Centrale…');
    return Promise.all([
      fetch('./?p=secours_donnees', { credentials: 'same-origin', cache: 'no-store' }).then(function (r) {
        if (!r.ok) throw new Error(r.status === 401 || r.status === 403 ? 'session expirée : reconnectez-vous' : 'le serveur a répondu ' + r.status);
        if ((r.headers.get('Content-Type') || '').indexOf('json') < 0) throw new Error('session expirée : rechargez la page et reconnectez-vous');
        return r.json();
      }),
      fetch('minuteur.js', { cache: 'reload' }).then(function (r) { if (!r.ok) throw new Error('minuteur introuvable'); return r.text(); }),
    ]).then(function (res) {
      var donnees = res[0];
      if (!donnees || donnees.format !== 'centrale-secours') throw new Error('réponse inattendue du serveur');
      donnees.local = avecNoms ? { noms: lireLocal('centrale-noms'), besoins: lireLocal('centrale-besoins') } : {};
      donnees.local.vue = lireLocal('centrale-vue');   // présentation des plans choisie sur cet ordinateur (portrait, miroirs)
      var json = JSON.stringify(donnees).replace(/</g, '\\u003c').replace(/\u2028/g, '\\u2028').replace(/\u2029/g, '\\u2029');
      var html = '<!doctype html>\n<html lang="fr">\n<head>\n<meta charset="utf-8">\n<meta name="viewport" content="width=device-width, initial-scale=1">\n'
        + '<meta name="robots" content="noindex">\n<title>Centrale de secours · ' + donnees.genere_le.slice(0, 10) + '</title>\n'
        + '<style>\n' + CSS_VISIONNEUSE + '\n</style>\n</head>\n<body>\n'
        + '<noscript>Ce fichier a besoin de JavaScript pour s’afficher.</noscript>\n'
        + '<script>window.SECOURS = ' + json + ';</script>\n'
        + '<script>\n' + res[1].replace(/<\/script/gi, '<\\/script') + '\n</script>\n'
        + '<script>\n(' + visionneuse.toString() + ')();\n</script>\n</body>\n</html>\n';
      return { html: html, donnees: donnees };
    });
  }

  function bilan(d) {
    var eleves = d.classes.reduce(function (n, c) { return n + c.eleves.length; }, 0);
    var noms = Object.keys(d.local.noms || {}).reduce(function (n, c) { return n + Object.keys(d.local.noms[c] || {}).length; }, 0);
    return d.classes.length + ' classe(s), ' + eleves + ' élève(s)' + (d.local.noms ? ', ' + noms + ' nom(s)' : ', sans les noms')
      + ', ' + d.seances.filter(function (s) { return !s.vacances; }).length + ' séance(s) à venir';
  }

  function montrerDerniere() {
    var p = document.getElementById('secours-derniere'), d = localStorage.getItem(CLE_DERNIERE);
    if (p) p.textContent = d ? 'Dernière copie téléchargée sur cet ordinateur : le ' + d.split('-').reverse().join('/') + '.' : 'Aucune copie téléchargée sur cet ordinateur pour l’instant.';
  }

  function brancher() {
    var bT = document.getElementById('secours-telecharger'), bA = document.getElementById('secours-apercu'), caseNoms = document.getElementById('secours-noms');
    if (!bT) return;
    montrerDerniere();
    bT.addEventListener('click', function () {
      bT.disabled = true;
      fabriquer(caseNoms.checked).then(function (r) {
        var blob = new Blob([r.html], { type: 'text/html;charset=utf-8' }), url = URL.createObjectURL(blob);
        var a = document.createElement('a');
        a.href = url; a.download = 'centrale-secours_' + aujourdhui() + '.html';
        document.body.appendChild(a); a.click(); a.remove();
        setTimeout(function () { URL.revokeObjectURL(url); }, 10000);
        try { localStorage.setItem(CLE_DERNIERE, aujourdhui()); } catch (e) { /* rien */ }
        etat('Fichier téléchargé : ' + a.download + ' (' + Math.round(blob.size / 1024) + ' Ko) — ' + bilan(r.donnees) + '.');
        montrerDerniere();
      }).catch(function (e) { etat('Copie impossible : ' + e.message, true); }).then(function () { bT.disabled = false; });
    });
    bA.addEventListener('click', function () {
      var fenetre = window.open('', '_blank');   // ouverte tout de suite (sinon bloquée), remplie ensuite
      fabriquer(caseNoms.checked).then(function (r) {
        var url = URL.createObjectURL(new Blob([r.html], { type: 'text/html;charset=utf-8' }));
        if (fenetre) fenetre.location.href = url; else window.open(url, '_blank');
        etat('Aperçu ouvert — ' + bilan(r.donnees) + '.');
      }).catch(function (e) { if (fenetre) fenetre.close(); etat('Aperçu impossible : ' + e.message, true); });
    });
  }

  window.CentraleSecours = { fabriquer: fabriquer };   // pour essayer depuis la console
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', brancher); else brancher();
})();
