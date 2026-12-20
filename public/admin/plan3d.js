/**
 * Centrale élèves — rendu 3D de la salle (vue 3/4), sans perspective : caméra orthographique.
 * Dépend de three.js (r128). PlanSalle3D.rendre(conteneur, plan, opts) : plan = { L, H, sol, angle, objets:[{ obj, rect, label, visage }], rectFrac(obj, fx, fy, fw, fh) }.
 * opts.surClic(id) : clic sur une place. opts.quand() : appelé quand une photo est chargée (redessiner).
 */
window.PlanSalle3D = (function () {
  'use strict';

  var COULEURS = { table: '#c98f56', paillasse: '#b08a5c', bureau: '#a8683a', tableau: '#f5f7f9', armoire: '#a4adb7', porte: '#8a5a32', fenetre: '#a9dcf0', place: '#3f9b6a', poste: '#2b2f36', mur: '#f78f4a', chapeau: '#b9c8d6', socle: '#d8cfc2' };
  var VOLUMES = { table: [0, 0.75], paillasse: [0, 0.9], bureau: [0, 0.8], place: [0, 0.45], poste: [0.75, 1.05], tableau: [0.9, 2], armoire: [0, 2.2], porte: [0, 2.1], fenetre: [0.9, 2] };
  var ECRAN = { 0: [0.15, 0.08, 0.7, 0.12], 90: [0.8, 0.15, 0.12, 0.7], 180: [0.15, 0.8, 0.7, 0.12], 270: [0.08, 0.15, 0.12, 0.7] };
  var CLAVIER = { 0: [0.2, 0.55, 0.6, 0.25], 90: [0.2, 0.2, 0.25, 0.6], 180: [0.15, 0.2, 0.7, 0.25], 270: [0.55, 0.2, 0.25, 0.6] };
  // MURS : hauteur des murs, assez hauts pour porter en haut le bandeau de la classe, au-dessus des meubles (armoire : 2,2)
  var MURS = 3.8, SOCLE = 0.35;
  /** Palettes : murs, chapeau, chaises, tableau. La classe choisit la sienne (classe_id modulo le nombre de palettes). */
  var PALETTES = [
    { mur: '#f78f4a', chapeau: '#b9c8d6', chaise: '#3f9b6a', tableau: '#2c4a3e' },   // orange et vert
    { mur: '#6fb6d9', chapeau: '#f2c14e', chaise: '#c2456b', tableau: '#2b3f5c' },   // bleu et framboise
    { mur: '#b9d98a', chapeau: '#6b4f8a', chaise: '#e0873a', tableau: '#3d4a33' },   // vert anis et violet
    { mur: '#e8c9a0', chapeau: '#4d6b5c', chaise: '#3b6ea5', tableau: '#2c4a3e' }    // sable et bleu
  ];
  var pal = PALETTES[0];
  var images = {};

  function chargerImage(url, quand) {
    if (images[url]) return images[url];
    var im = new Image();
    im.onload = function () { if (quand) quand(); };
    im.src = url;
    images[url] = im;
    return im;
  }

  /**
   * Logos des applications (mêmes dessins que LOGOS_APPS de lib/commun.php, couleurs de la charte en clair) : atelier en cours
   * d'un îlot ou d'un élève sur le plan de l'accueil. Autre application : pas de logo.
   */
  var LOGOS_3D = {
    netsim: '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 28 28"><path d="M7 20L14 7l7 13z" fill="none" stroke="#4a5b82" stroke-width="2"/>'
      + '<circle cx="14" cy="7" r="4" fill="#1c3268"/><circle cx="7" cy="20" r="4" fill="#178a4c"/><circle cx="21" cy="20" r="4" fill="#d98a00"/></svg>',
    etabli3d: '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 32 32" fill="none" stroke="#1d7656" stroke-width="2.4" stroke-linejoin="round">'
      + '<path d="M16 3 28 9.5v13L16 29 4 22.5v-13z"/><path d="M4 9.5 16 16l12-6.5M16 16v13"/></svg>',
    technostudio: '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 512 512"><rect width="512" height="512" rx="112" fill="#2F57A1"/>'
      + '<path d="M120 176h272M256 176v208" stroke="#fff" stroke-width="28" stroke-linecap="round"/><circle cx="120" cy="176" r="30" fill="#F5C400"/>'
      + '<circle cx="392" cy="176" r="30" fill="#fff"/><circle cx="256" cy="384" r="34" fill="#fff"/></svg>',
  };
  /** Rond vert bordé de blanc : élève connecté en ce moment (plan de l'accueil). */
  function pastilleConnecte(g, x, y, r) {
    g.save();
    g.beginPath(); g.arc(x, y, r, 0, Math.PI * 2);
    g.fillStyle = '#2fb344'; g.fill();
    g.lineWidth = Math.max(2, r * 0.35); g.strokeStyle = '#ffffff'; g.stroke();
    g.restore();
  }
  /** Dessine le logo de l'application dans un carré blanc arrondi (x, y : coin, t : côté). Rien si l'image n'est pas encore chargée. */
  function dessinerLogo(g, app, x, y, t, quand) {
    if (!LOGOS_3D[app]) return;
    g.save();   // le texte dessiné ensuite garde sa couleur
    g.fillStyle = '#ffffff'; rectArrondi(g, x, y, t, t, t * 0.22); g.fill();
    var im = chargerImage('data:image/svg+xml;charset=utf-8,' + encodeURIComponent(LOGOS_3D[app]), quand);
    if (im.complete && im.naturalWidth) g.drawImage(im, x + t * 0.12, y + t * 0.12, t * 0.76, t * 0.76);
    g.restore();
  }

  /** « NOM Prénom » (nom de famille en capitales) : le prénom passe en premier. */
  function decouper(texte) {
    var mots = String(texte).trim().split(/\s+/), i = 0;
    while (i < mots.length - 1 && /[A-ZÀ-Ý]/.test(mots[i]) && mots[i] === mots[i].toUpperCase()) i++;
    var nom = mots.slice(0, i).join(' '), prenom = mots.slice(i).join(' ');
    return prenom ? { prenom: prenom, nom: nom } : { prenom: nom, nom: '' };
  }

  var ECHELLE = 0.0085;   // unités 3D par pixel de la carte d'étiquette

  /**
   * Carte d'un élève : petite photo ronde (recadrée sur le visage) et prénom dans une bande.
   * grand : au survol, photo et prénom un peu plus gros, et le nom de famille s'ajoute en petit.
   * Renvoie la texture et la taille de la carte en unités 3D.
   */
  function carteEtiquette(visage, texte, quand, grand, logo, connecte) {
    var mots = decouper(texte);
    var avecNom = !!mots.nom && (grand || !visage);   // le nom de famille est dessous, plus petit que le prénom
    // au repos : petite photo, prénom ; au survol : grande photo, prénom plus grand, nom en dessous
    var R = visage ? (grand ? 78 : 26) : 0;
    var fPrenom = grand ? 62 : 34, fNom = grand ? 36 : 22;
    var mesure = document.createElement('canvas').getContext('2d');
    mesure.font = '700 ' + fPrenom + 'px system-ui, sans-serif';
    var lp = mesure.measureText(mots.prenom).width, ln = 0;
    if (avecNom) { mesure.font = '600 ' + fNom + 'px system-ui, sans-serif'; ln = mesure.measureText(mots.nom).width; }
    var tl = logo && LOGOS_3D[logo] ? Math.round(fPrenom * 1.05) : 0;   // logo de l'atelier de l'élève, à gauche du prénom
    var W = Math.ceil(Math.max(lp + (tl ? tl + 8 : 0), ln, visage ? 2 * R : 0) + 36);
    var haut = visage ? 2 * R + 12 : 4;
    var barre = avecNom ? Math.round(fPrenom * 1.2 + fNom * 1.3 + 10) : Math.round(fPrenom * 1.3);
    var H = haut + barre + 4;
    var cv = document.createElement('canvas'), g = cv.getContext('2d');
    cv.width = W; cv.height = H;
    if (visage) {
      var cx = W / 2, cy = R + 4;
      g.fillStyle = '#dde4ea'; g.beginPath(); g.arc(cx, cy, R, 0, Math.PI * 2); g.fill();
      var im = chargerImage(visage.image, quand);
      if (im.complete && im.naturalWidth) {
        var dw = 2 * R, dh = dw * visage.h / visage.l, dx = cx - R, dy = cy - visage.fy * dh;
        g.save(); g.beginPath(); g.arc(cx, cy, R, 0, Math.PI * 2); g.clip();
        g.drawImage(im, visage.x, visage.y, visage.l, visage.h, dx, dy, dw, dh);
        g.restore();
      }
      g.strokeStyle = '#ffffff'; g.lineWidth = grand ? 6 : 3; g.beginPath(); g.arc(cx, cy, R, 0, Math.PI * 2); g.stroke();
    }
    var rayon = Math.min(22, barre / 2);
    g.fillStyle = 'rgba(255,255,255,0.94)'; rectArrondi(g, 2, haut, W - 4, barre, rayon); g.fill();
    g.strokeStyle = '#1f5f8b'; g.lineWidth = 4; rectArrondi(g, 2, haut, W - 4, barre, rayon); g.stroke();
    g.textAlign = 'center'; g.textBaseline = 'middle';
    g.fillStyle = '#14284b'; g.font = '700 ' + fPrenom + 'px system-ui, sans-serif';
    var yPrenom = avecNom ? haut + fPrenom * 0.6 + 6 : haut + barre / 2;
    if (tl) dessinerLogo(g, logo, (W - lp - tl - 8) / 2, yPrenom - tl / 2, tl, quand);
    g.fillText(mots.prenom, W / 2 + (tl ? (tl + 8) / 2 : 0), yPrenom);
    if (connecte) pastilleConnecte(g, W - 4 - (grand ? 16 : 10), haut + (grand ? 16 : 10), grand ? 15 : 10);   // élève connecté : rond vert en haut à droite
    if (avecNom) { g.fillStyle = '#1f3a63'; g.font = '600 ' + fNom + 'px system-ui, sans-serif'; g.fillText(mots.nom, W / 2, haut + barre - fNom * 0.6 - 6); }
    return { tex: texture(cv, 1, 1), w: W * ECHELLE, h: H * ECHELLE };
  }

  /** Rectangle à coins arrondis (chemin de canvas, à remplir ou à contourner). */
  function rectArrondi(g, x, y, w, h, r) {
    g.beginPath();
    g.moveTo(x + r, y);
    g.arcTo(x + w, y, x + w, y + h, r); g.arcTo(x + w, y + h, x, y + h, r);
    g.arcTo(x, y + h, x, y, r); g.arcTo(x, y, x + w, y, r);
    g.closePath();
  }

  /** Générateur pseudo-aléatoire déterministe : même motif à chaque affichage. */
  function generateur(graine) {
    return function () { graine = (graine * 16807) % 2147483647; return graine / 2147483647; };
  }

  /** Sol : carrelage beige (uni), lames de bois chaud, ou parquet en blocs, avec un léger grain. */
  function texSol(type) {
    var cv = document.createElement('canvas'); cv.width = cv.height = 512;
    var g = cv.getContext('2d'), alea = generateur(7);
    function veines(y0, hauteur, nb) {
      for (var v = 0; v < nb; v++) {
        g.fillStyle = 'rgba(110,64,30,' + (0.06 + alea() * 0.12).toFixed(2) + ')';
        g.fillRect(alea() * 512, y0 + alea() * hauteur, 40 + alea() * 130, 1.5);
      }
    }
    if (type === 'bois') {
      for (var r = 0; r < 4; r++) {
        var y = r * 128, off = (r % 2) * 128;
        g.fillStyle = ['#c98d56', '#c28250', '#cf9760', '#c48753'][r];
        g.fillRect(0, y, 512, 128);
        for (var c = -1; c < 3; c++) { g.fillStyle = 'rgba(80,45,20,0.6)'; g.fillRect(off + c * 256, y, 3, 128); }
        veines(y, 128, 24);
      }
    } else if (type === 'parquet') {
      for (var a = 0; a < 8; a++) for (var b = 0; b < 8; b++) {
        g.fillStyle = (a + b) % 2 ? '#c4915c' : '#b98350';
        g.fillRect(a * 64, b * 64, 64, 64);
        g.strokeStyle = 'rgba(90,50,25,0.45)'; g.lineWidth = 2; g.strokeRect(a * 64 + 1, b * 64 + 1, 62, 62);
        veines(b * 64, 64, 2);
      }
    } else {
      // carrelage : dalles beige clair sur joints gris chaud
      g.fillStyle = '#b3a590'; g.fillRect(0, 0, 512, 512);
      var teintes = ['#dcd0bd', '#d5c8b3', '#e2d7c5'];
      for (var i = 0; i < 8; i++) for (var j = 0; j < 8; j++) {
        g.fillStyle = teintes[(i * 3 + j * 5) % 3];
        g.fillRect(i * 64 + 2, j * 64 + 2, 60, 60);
      }
    }
    return cv;
  }

  /** Murs : peinture unie, grain très léger (la teinte vient du matériau). */
  function texMur() {
    var cv = document.createElement('canvas'); cv.width = cv.height = 256;
    var g = cv.getContext('2d'), alea = generateur(3);
    g.fillStyle = '#ffffff'; g.fillRect(0, 0, 256, 256);
    for (var i = 0; i < 160; i++) {
      g.fillStyle = 'rgba(90,60,30,' + (alea() * 0.035).toFixed(3) + ')';
      g.fillRect(alea() * 256, alea() * 256, 4 + alea() * 16, 2);
    }
    return cv;
  }

  /** Livres de l'armoire : tranches colorées sur des étagères (motif fixe, sans hasard). */
  function texLivres() {
    var cv = document.createElement('canvas'); cv.width = 128; cv.height = 256;
    var g = cv.getContext('2d');
    var couleurs = ['#c0392b', '#2e86c1', '#27ae60', '#f1c40f', '#8e44ad', '#e67e22', '#ecf0f1'];
    g.fillStyle = '#4a5666'; g.fillRect(0, 0, 128, 256);
    for (var r = 0; r < 4; r++) {
      var y = r * 64, x = 4, k = 0;
      while (x < 120) {
        var lg = 5 + ((k * 7 + r * 3) % 4);
        g.fillStyle = couleurs[(k * 3 + r) % couleurs.length];
        g.fillRect(x, y + 6, lg, 50);
        x += lg + 1; k++;
      }
      g.fillStyle = '#2d3642'; g.fillRect(0, y + 58, 128, 6);
    }
    return cv;
  }

  function texture(cv, rx, ry) {
    var t = new THREE.CanvasTexture(cv);
    t.anisotropy = 8;
    t.wrapS = t.wrapT = THREE.RepeatWrapping;
    t.repeat.set(rx, ry);
    return t;
  }

  function boite(scene, x, y, z, w, h, d, couleur) {
    var m = new THREE.Mesh(new THREE.BoxGeometry(w, h, d), new THREE.MeshLambertMaterial({ color: couleur }));
    m.position.set(x, y, z);
    m.castShadow = true; m.receiveShadow = true;
    scene.add(m);
    return m;
  }

  /** Murs extérieurs : peints en orange chaud, avec un chapeau clair sur les deux murs du fond. */
  function murs(scene, L, H) {
    var mat = new THREE.MeshLambertMaterial({ color: pal.mur, map: texture(texMur(), 2, MURS / 2.6), side: THREE.FrontSide });   // le motif garde sa taille
    function mur(w, x, z, ry) {
      var m = new THREE.Mesh(new THREE.PlaneGeometry(w, MURS), mat);
      m.position.set(x, MURS / 2, z);
      m.rotation.y = ry;
      m.receiveShadow = true;
      scene.add(m);
    }
    mur(L, L / 2, 0, 0);
    mur(H, 0, H / 2, Math.PI / 2);
    mur(L, L / 2, H, Math.PI);
    mur(H, L, H / 2, -Math.PI / 2);
    boite(scene, L / 2, MURS, 0.06, L, 0.12, 0.12, pal.chapeau);
    boite(scene, 0.06, MURS, H / 2, 0.12, 0.12, H, pal.chapeau);
  }

  var BANDEAU = { haut: 1.55, marge: 0.08 };   // hauteur du bandeau et marge au bord du mur (unités 3D)
  /** Le texte du bandeau (deux lignes centrées, fond transparent), à la largeur de son contenu : { tex, w, h } en unités 3D. */
  function carteTitre(pastille, largeurMax) {
    var PH = 200, u = BANDEAU.haut / PH, PAD = 24, BLEU = '#1565c0', bord = pastille.bord ? 7 : 0;
    var Wmax = Math.min(4096, Math.round(largeurMax / u));
    var mesure = document.createElement('canvas').getContext('2d');
    function ajuster(texte, taille, poids, largeur) {   // taille de police (≤ taille) pour que le texte tienne dans la largeur
      var t = taille;
      mesure.font = poids + ' ' + t + 'px system-ui, sans-serif';
      while (t > 14 && mesure.measureText(texte).width > largeur) { t -= 2; mesure.font = poids + ' ' + t + 'px system-ui, sans-serif'; }
      return { t: t, w: mesure.measureText(texte).width };
    }
    var H1 = 104, y1 = 12, police = '800 70px system-ui, sans-serif', ecart = 26;
    mesure.font = police;
    var pillW = Math.ceil(mesure.measureText(pastille.texte).width) + 60 + 2 * bord;
    var infos = pastille.infos || '', fi = infos ? ajuster(infos, 62, '700', Wmax - 2 * PAD - pillW - ecart) : { t: 0, w: 0 };
    var l1 = pillW + (infos ? ecart + fi.w : 0);
    var morceaux = [];
    if (pastille.atelier) morceaux.push('Atelier : ' + pastille.atelier);
    if (pastille.eleves !== undefined) morceaux.push(pastille.eleves + ' élève' + (pastille.eleves > 1 ? 's' : ''));
    if (pastille.observations !== undefined) morceaux.push(pastille.observations + ' observation' + (pastille.observations > 1 ? 's' : ''));
    var ligne2 = morceaux.join('   ·   '), f2 = ligne2 ? ajuster(ligne2, 54, '600', Wmax - 2 * PAD) : { t: 0, w: 0 };
    var W = Math.min(Wmax, Math.ceil(Math.max(l1, f2.w)) + 2 * PAD);
    var cv = document.createElement('canvas'), g = cv.getContext('2d');
    cv.width = W; cv.height = PH;
    function pilule(x, y, w, h, r) {
      g.beginPath(); g.moveTo(x + r, y); g.lineTo(x + w - r, y);
      g.arc(x + w - r, y + r, r, -Math.PI / 2, Math.PI / 2);
      g.lineTo(x + r, y + h); g.arc(x + r, y + r, r, Math.PI / 2, 3 * Math.PI / 2); g.closePath();
    }
    // ligne 1 : pastille de la classe (fond = niveau, bord = établissement), puis salle · collège
    var x0 = (W - l1) / 2;
    if (bord) { g.fillStyle = pastille.bord; pilule(x0, y1, pillW, H1, H1 / 2); g.fill(); }
    g.fillStyle = pastille.fond; pilule(x0 + bord, y1 + bord, pillW - 2 * bord, H1 - 2 * bord, H1 / 2 - bord); g.fill();
    g.fillStyle = '#1d1f24'; g.font = police; g.textAlign = 'center'; g.textBaseline = 'middle';
    g.fillText(pastille.texte, x0 + pillW / 2, y1 + H1 / 2 + 3);
    if (infos) {
      g.font = '700 ' + fi.t + 'px system-ui, sans-serif'; g.fillStyle = BLEU; g.textAlign = 'left';
      g.fillText(infos, x0 + pillW + ecart, y1 + H1 / 2 + 3);
    }
    // ligne 2 : atelier · élèves · observations
    if (ligne2) {
      g.font = '600 ' + f2.t + 'px system-ui, sans-serif'; g.fillStyle = BLEU; g.textAlign = 'center';
      g.fillText(ligne2, W / 2, y1 + H1 + (PH - y1 - H1 - 12) / 2 + 2);
    }
    return { tex: texture(cv, 1, 1), w: W * u, h: BANDEAU.haut };
  }
  /**
   * Étiquette de la classe : un bandeau blanc en haut de chaque mur, sur toute sa largeur, avec deux lignes —
   *   1. la pastille de la classe, puis « Salle · Collège » ;  2. « Atelier : … · 28 élèves · 10 observations ».
   * Seul le bandeau du mur face à la caméra est montré, et son texte glisse le long du mur là où les widgets ne le cachent pas
   * (panneauFace).
   */
  function panneauxClasse(scene, st, L, H, pastille) {
    // murs : centre, rotation, longueur
    st.murs = [{ x: L / 2, z: 0, ry: 0, w: L }, { x: 0, z: H / 2, ry: Math.PI / 2, w: H }, { x: L / 2, z: H, ry: Math.PI, w: L }, { x: L, z: H / 2, ry: -Math.PI / 2, w: H }];
    var anciens = st.panneaux || [], cartes = {};   // on garde l'état du fondu quand la scène est reconstruite ; une carte par longueur de mur
    st.panneaux = st.murs.map(function (c, i) {
      var lx = c.w - 2 * BANDEAU.marge, ly = BANDEAU.haut;
      var carte = cartes[lx] = cartes[lx] || carteTitre(pastille, lx);
      // depthTest false : le bandeau passe devant ce qui dépasse du mur (armoire) ; les élèves et les liens restent devant lui
      var m = new THREE.Mesh(new THREE.PlaneGeometry(lx, ly),
        new THREE.MeshBasicMaterial({ color: 0xffffff, transparent: true, toneMapped: false, depthTest: false, depthWrite: false }));
      var texte = new THREE.Mesh(new THREE.PlaneGeometry(carte.w, ly),
        new THREE.MeshBasicMaterial({ map: carte.tex, transparent: true, toneMapped: false, depthTest: false, depthWrite: false }));
      texte.position.z = 0.005;
      texte.userData = { lx: carte.w, ly: ly };
      m.add(texte);
      m.renderOrder = 0.4; texte.renderOrder = 0.45;
      var p = anciens[i] ? anciens[i].userData.p : 0;
      m.userData = { p: p, cible: anciens[i] ? anciens[i].userData.cible : 0, mur: i, lx: lx, ly: ly, texte: texte, glisse: anciens[i] ? anciens[i].userData.glisse : 0 };
      texte.position.x = m.userData.glisse * (lx - carte.w) / 2;
      opacitePanneau(m, p);
      m.position.set(c.x + Math.sin(c.ry) * 0.02, MURS - BANDEAU.marge - ly / 2, c.z + Math.cos(c.ry) * 0.02);   // en haut du mur, centré
      m.rotation.y = c.ry;
      m.visible = p > 0;
      scene.add(m);
      return m;
    });
  }
  function opacitePanneau(m, p) { m.material.opacity = 0.94 * p; m.userData.texte.material.opacity = p; }

  /** Part (0 à 1) du titre posé en m qui serait caché à l'écran : hors du cadre, ou sous un widget de l'accueil (opts.eviter). */
  function partCachee(st, m, caches) {
    var cv = st.renderer.domElement.getBoundingClientRect(), u = m.userData, x0 = Infinity, y0 = Infinity, x1 = -Infinity, y1 = -Infinity;
    if (!cv.width || !cv.height) return 0;
    m.updateMatrixWorld(true);
    [[-1, -1], [1, -1], [1, 1], [-1, 1]].forEach(function (q) {
      var v = m.localToWorld(new THREE.Vector3(q[0] * u.lx / 2, q[1] * u.ly / 2, 0)).project(st.camera);
      var x = cv.left + (v.x + 1) / 2 * cv.width, y = cv.top + (1 - v.y) / 2 * cv.height;
      x0 = Math.min(x0, x); x1 = Math.max(x1, x); y0 = Math.min(y0, y); y1 = Math.max(y1, y);
    });
    var aire = Math.max(1, (x1 - x0) * (y1 - y0));
    function inter(r) { return Math.max(0, Math.min(x1, r.right) - Math.max(x0, r.left)) * Math.max(0, Math.min(y1, r.bottom) - Math.max(y0, r.top)); }
    var cache = aire - inter(cv);   // ce qui sort du cadre
    caches.forEach(function (r) { cache += inter(r); });   // les widgets ne se chevauchent pas : on additionne
    return Math.min(1, cache / aire);
  }

  /**
   * Montre le bandeau d'un mur qui fait face à la caméra ; son texte glisse le long du mur (9 positions) là où il est le moins
   * caché (widgets de l'accueil, bord du cadre) — au milieu du mur le plus en face, à égalité. On garde le choix affiché s'il
   * n'y a pas nettement mieux, pour que le titre ne saute pas pendant qu'on tourne la vue.
   */
  function panneauFace(st) {
    if (!st.panneaux) return;
    var cam = st.camera.position, caches = st.opts && st.opts.eviter ? st.opts.eviter() : [];
    var faces = st.murs.map(function (c) { return Math.sin(c.ry) * (cam.x - c.x) + Math.cos(c.ry) * (cam.z - c.z); });
    var maxi = Math.max.apply(null, faces), meilleur = null, score = Infinity;
    st.panneaux.forEach(function (m, i) {
      var f = faces[m.userData.mur], u = m.userData, tx = u.texte, ancienX = tx.position.x;
      if (f <= 0 || f < maxi * 0.35) return;   // mur vu de dos, ou trop de biais
      for (var k = -4; k <= 4; k++) {
        var t = k / 4;
        tx.position.x = t * (u.lx - tx.userData.lx) / 2;
        m.updateMatrixWorld(true);
        var sc = partCachee(st, tx, caches) * 10 - f / maxi * 0.5 + Math.abs(t) * 0.05
          - (u.cible && Math.abs(t - u.glisse) < 0.13 ? 0.3 : 0);
        if (sc < score) { score = sc; meilleur = { i: i, t: t }; }
      }
      tx.position.x = ancienX;
    });
    st.panneaux.forEach(function (m, i) {
      var u = m.userData, choisi = meilleur && meilleur.i === i;
      if (choisi) { u.glisse = meilleur.t; u.texte.position.x = meilleur.t * (u.lx - u.texte.userData.lx) / 2; }
      u.cible = choisi ? 1 : 0;
    });
    animer(st);   // le fondu se joue dans la boucle d'animation
  }

  /** Plateau sur pieds fins : table élève, bureau du professeur. */
  function table(scene, r, hauteur, plateau, pieds) {
    var e = 0.06, p = 0.07, m = 0.12;
    boite(scene, r.x + r.w / 2, hauteur - e / 2, r.y + r.h / 2, r.w, e, r.h, plateau);
    [[r.x + m, r.y + m], [r.x + r.w - m, r.y + m], [r.x + r.w - m, r.y + r.h - m], [r.x + m, r.y + r.h - m]].forEach(function (c) {
      boite(scene, c[0], (hauteur - e) / 2, c[1], p, hauteur - e, p, pieds);
    });
    return null;
  }

  /** Paillasse : plan de travail clair posé sur un caisson. */
  function paillasse(scene, r, hauteur) {
    var e = 0.06, cx = r.x + r.w / 2, cz = r.y + r.h / 2;
    boite(scene, cx, (hauteur - e) / 2, cz, r.w - 0.1, hauteur - e, r.h - 0.1, COULEURS.paillasse);
    boite(scene, cx, hauteur - e / 2, cz, r.w, e, r.h, '#d5dbe2');
    return null;
  }

  /** Armoire à livres : tranches colorées sur les faces latérales. */
  function armoire(scene, r, hauteur) {
    var cote = new THREE.MeshLambertMaterial({ map: texture(texLivres(), 1, 1) });
    var dessus = new THREE.MeshLambertMaterial({ color: COULEURS.armoire });
    var m = new THREE.Mesh(new THREE.BoxGeometry(r.w, hauteur, r.h), [cote, cote, dessus, dessus, cote, cote]);
    m.position.set(r.x + r.w / 2, hauteur / 2, r.y + r.h / 2);
    m.castShadow = true; m.receiveShadow = true;
    scene.add(m);
    return null;
  }

  /** Tableau : cadre clair et surface verte, un peu en saillie. */
  function tableau(scene, r, bas, haut) {
    var cx = r.x + r.w / 2, cz = r.y + r.h / 2, hauteur = haut - bas, y = (bas + haut) / 2;
    boite(scene, cx, y, cz, r.w, hauteur, r.h, '#a86b3a');
    boite(scene, cx, y, cz, r.w - 0.14, hauteur - 0.14, r.h + 0.04, pal.tableau);
    return null;
  }

  /** Pièce posée le long du mur : dl = décalage le long du mur, longueur le long du mur, épaisseur à travers. */
  function piece(scene, r, dl, y, hauteur, longueur, epaisseur, couleur, materiau) {
    var horiz = r.w >= r.h, cx = r.x + r.w / 2, cz = r.y + r.h / 2;
    var w = horiz ? longueur : epaisseur, d = horiz ? epaisseur : longueur;
    var m = new THREE.Mesh(new THREE.BoxGeometry(w, hauteur, d), materiau || new THREE.MeshLambertMaterial({ color: couleur }));
    m.position.set(cx + (horiz ? dl : 0), y, cz + (horiz ? 0 : dl));
    m.castShadow = true; m.receiveShadow = true;
    scene.add(m);
    return m;
  }

  /** Porte : cadre et linteau en bois foncé, vantail clair avec panneau vitré, poignée et seuil. */
  function porte(scene, r, bas, haut) {
    var horiz = r.w >= r.h, L = horiz ? r.w : r.h, T = horiz ? r.h : r.w;
    var cadre = '#6b4423', bois = '#c9a174', vitre = new THREE.MeshLambertMaterial({ color: '#cfe9f5', transparent: true, opacity: 0.6 });
    var hauteur = haut - bas, milieu = (bas + haut) / 2;
    piece(scene, r, -L / 2 + 0.05, milieu, hauteur, 0.1, T * 1.1, cadre);
    piece(scene, r, L / 2 - 0.05, milieu, hauteur, 0.1, T * 1.1, cadre);
    piece(scene, r, 0, haut - 0.04, 0.08, L, T * 1.1, cadre);
    piece(scene, r, 0, bas + 0.02, 0.04, L + 0.06, T * 1.3, '#8a7a6a');
    piece(scene, r, 0, milieu, hauteur - 0.1, L - 0.14, T * 0.5, bois);
    piece(scene, r, 0, 1.45, 0.7, L - 0.45, T * 0.6, vitre);
    piece(scene, r, L / 2 - 0.3, 1.0, 0.14, 0.14, T * 0.5 + 0.06, '#c0c6cc');
    return null;
  }

  /** Fenêtre : cadre clair, appui, vitrage translucide et meneaux en croix. */
  function fenetre(scene, r, bas, haut) {
    var horiz = r.w >= r.h, L = horiz ? r.w : r.h, T = horiz ? r.h : r.w;
    var cadre = '#f2f4f6', verre = new THREE.MeshLambertMaterial({ color: '#bfe6f5', transparent: true, opacity: 0.45 });
    var hauteur = haut - bas, milieu = (bas + haut) / 2;
    piece(scene, r, 0, bas + 0.03, 0.06, L + 0.12, T * 1.4, cadre);
    piece(scene, r, 0, haut - 0.04, 0.08, L, T * 0.9, cadre);
    piece(scene, r, -L / 2 + 0.04, milieu, hauteur, 0.08, T * 0.9, cadre);
    piece(scene, r, L / 2 - 0.04, milieu, hauteur, 0.08, T * 0.9, cadre);
    piece(scene, r, 0, milieu, hauteur - 0.1, L - 0.1, T * 0.3, verre);
    piece(scene, r, 0, milieu, hauteur - 0.1, 0.05, T * 0.5, cadre);
    piece(scene, r, 0, milieu, 0.05, L - 0.1, T * 0.5, cadre);
    return null;
  }

  /** Un meuble (ou une place) à partir de sa description : boîte, tabouret, ordinateur. */
  function meuble(scene, item, st) {
    var o = item.obj, r = item.rect, v = VOLUMES[o.type] || [0, 0.6];
    var cx = r.x + r.w / 2, cz = r.y + r.h / 2;
    var couleur = COULEURS[o.type] || '#a4adb7';
    if (o.type === 'place') {
      // tabouret : assise ronde, quatre pieds
      var assise = new THREE.Mesh(new THREE.CylinderGeometry(0.27, 0.27, 0.06, 24), new THREE.MeshLambertMaterial({ color: pal.chaise }));
      assise.position.set(cx, 0.42, cz);
      assise.castShadow = true;
      assise.userData.placeId = o.id;
      scene.add(assise);
      st.pick.push(assise);
      [[-0.16, -0.16], [0.16, -0.16], [0.16, 0.16], [-0.16, 0.16]].forEach(function (d) {
        boite(scene, cx + d[0], 0.2, cz + d[1], 0.05, 0.4, 0.05, '#2e3138');
      });
      return null;
    }
    if (o.type === 'poste') {
      var kb = st.plan.rectFrac(o, CLAVIER[o.r || 0][0], CLAVIER[o.r || 0][1], CLAVIER[o.r || 0][2], CLAVIER[o.r || 0][3]);
      boite(scene, kb.x + kb.w / 2, v[0] + 0.025, kb.y + kb.h / 2, kb.w, 0.05, kb.h, '#3b4250');
      var ec = st.plan.rectFrac(o, ECRAN[o.r || 0][0], ECRAN[o.r || 0][1], ECRAN[o.r || 0][2], ECRAN[o.r || 0][3]);
      var ex = ec.x + ec.w / 2, ez = ec.y + ec.h / 2;
      boite(scene, ex, v[0] + 0.25, ez, ec.w, 0.5, ec.h, '#d9dee4');
      // écran : sur la face tournée vers l'élève (vers le centre de la place)
      var dx = cx - ex, dz = cz - ez;
      if (Math.abs(dx) >= Math.abs(dz)) {
        var sx = dx > 0 ? 1 : -1;
        boite(scene, ex + sx * (ec.w / 2 + 0.01), v[0] + 0.3, ez, 0.02, 0.34, ec.h * 0.8, '#173a5e');
      } else {
        var sz = dz > 0 ? 1 : -1;
        boite(scene, ex, v[0] + 0.3, ez + sz * (ec.h / 2 + 0.01), ec.w * 0.8, 0.34, 0.02, '#173a5e');
      }
      return null;
    }
    if (o.type === 'table') return table(scene, r, v[1], '#c98f56', '#3a3d46');
    if (o.type === 'bureau') return table(scene, r, v[1], '#a8683a', '#33261d');
    if (o.type === 'paillasse') return paillasse(scene, r, v[1]);
    if (o.type === 'armoire') return armoire(scene, r, v[1]);
    if (o.type === 'tableau') return tableau(scene, r, v[0], v[1]);
    if (o.type === 'porte') return porte(scene, r, v[0], v[1]);
    if (o.type === 'fenetre') return fenetre(scene, r, v[0], v[1]);
    boite(scene, cx, (v[0] + v[1]) / 2, cz, r.w, v[1] - v[0], r.h, couleur);
    return null;
  }

  var ECHELLE_CARTON = 0.009;    // unités 3D par pixel des petits cartons (et des pastilles d'appel et de repères)
  /**
   * Pastilles au-dessus d'un élève, en deux groupes séparés par un trait blanc (« | ») :
   *   observé en classe (ronds et cartons : appel de la séance, absences ou retards répétés, observations, récompenses),
   *   puis sur la plateforme (carrés arrondis : repères calculés par la Centrale).
   */
  /**
   * Pastilles au-dessus d'un élève, sur deux rangées : en haut, la plateforme (repères) ; en dessous, ce qui est noté
   * en classe pour le cours (appel, observations, cartons, hors de la classe). 8 pastilles au plus par rangée, puis « +n ».
   */
  function carteCartons(types) {
    var cv = document.createElement('canvas'), g = cv.getContext('2d');
    function dePlateforme(t) { return t.indexOf('rep-') === 0 || t === 'nuage'; }
    var plateforme = types.filter(dePlateforme);
    var enClasse = types.filter(function (t) { return t !== '|' && !dePlateforme(t); });
    var rangees = [plateforme, enClasse].filter(function (r) { return r.length; }).map(function (r) {
      var montres = r.slice(0, 8), reste = r.length - montres.length;
      return { montres: montres, reste: reste, largeur: montres.length * 30 + (reste ? 40 : 0) };
    });
    var largeur = rangees.reduce(function (l, r) { return Math.max(l, r.largeur); }, 0);
    cv.width = largeur + 12; cv.height = 40 * rangees.length + (rangees.length > 1 ? 4 : 0);
    rangees.forEach(function (rg, n) {
      g.save();
      g.translate(0, n * 44);
      var x = 6 + (largeur - rg.largeur) / 2;   // rangées centrées l'une sous l'autre
      rg.montres.forEach(function (t) { x = jeton(t, x); });
      if (rg.reste) {
        g.fillStyle = '#ffffff'; g.fillRect(x, 3, 34, 34);
        g.fillStyle = '#1d1f24'; g.font = '700 22px system-ui, sans-serif'; g.textAlign = 'center'; g.textBaseline = 'middle';
        g.fillText('+' + rg.reste, x + 17, 21);
      }
      g.restore();
    });
    /** Une pastille à l'abscisse x ; renvoie l'abscisse de la suivante. */
    function jeton(t, x) {
      if (t === 'nuage') {   // en tête de la rangée de la plateforme : un petit nuage
        g.fillStyle = '#2b6cb0';
        g.beginPath();
        if (g.roundRect) g.roundRect(x - 2, 4, 28, 32, 7); else g.rect(x - 2, 4, 28, 32);
        g.fill(); g.strokeStyle = '#ffffff'; g.lineWidth = 3; g.stroke();
        g.fillStyle = '#ffffff';
        g.beginPath(); g.arc(x + 7, 23, 5, 0, Math.PI * 2); g.arc(x + 13, 18, 7, 0, Math.PI * 2); g.arc(x + 19, 23, 5, 0, Math.PI * 2); g.fill();
        g.fillRect(x + 7, 22, 12, 6);
        return x + 30;
      }
      var rep = t.indexOf('rep-') === 0 && window.PlanSalle && PlanSalle.REPERES ? PlanSalle.REPERES[t.slice(4)] : null;
      var cl = t.indexOf('cl-') === 0 && window.PlanSalle && PlanSalle.CLASSE ? PlanSalle.CLASSE[t] : null;   // dont cl-dehors
      if (t.indexOf('ob:') === 0) {   // observation de la séance : « P+ », « P++ » en vert, « C− », « C−− » en rouge (foncé si fort)
        var morceaux = t.split(':'), niv = +morceaux[2], texteOb = morceaux[1] + (niv > 0 ? '+' : '−') + (Math.abs(niv) > 1 ? (niv > 0 ? '+' : '−') : '');
        // « − » : couleur de la gravité du critère (jaune, orange, rouge ; PlanSalle.GRAVITE), plus foncée si « −− »
        var grav = (window.PlanSalle && PlanSalle.GRAVITE && PlanSalle.GRAVITE[morceaux[3]]) || { couleur: '#e67e22', fort: '#a84f0c', texte: '#ffffff', texteFort: '#ffffff' };
        g.fillStyle = niv > 1 ? '#1e6b42' : niv > 0 ? '#2e8b57' : niv < -1 ? grav.fort : grav.couleur;
        g.beginPath();
        if (g.roundRect) g.roundRect(x - 2, 6, 28, 28, 14); else g.rect(x - 2, 6, 28, 28);
        g.fill(); g.strokeStyle = '#ffffff'; g.lineWidth = Math.abs(niv) > 1 ? 4 : 3; g.stroke();
        g.fillStyle = niv > 0 ? '#ffffff' : niv < -1 ? grav.texteFort : grav.texte; g.font = '800 ' + (texteOb.length > 3 ? 9 : texteOb.length > 2 ? 11 : 14) + 'px system-ui, sans-serif'; g.textAlign = 'center'; g.textBaseline = 'middle';
        g.fillText(texteOb, x + 12, 21);
      } else if (cl) {   // en classe, répété (absences, retards à l'appel) : rond avec un liseré
        g.beginPath(); g.arc(x + 12, 20, 15, 0, Math.PI * 2);
        g.fillStyle = cl.couleur; g.fill(); g.strokeStyle = '#ffffff'; g.lineWidth = 3; g.stroke();
        g.fillStyle = cl.texte || '#ffffff'; g.font = '800 14px system-ui, sans-serif'; g.textAlign = 'center'; g.textBaseline = 'middle';
        g.fillText(cl.glyphe, x + 12, 21);
      } else if (rep) {   // plateforme : pastille carrée arrondie, couleur et icône du repère
        g.fillStyle = rep.couleur;
        g.beginPath();
        if (g.roundRect) g.roundRect(x - 2, 4, 28, 32, 7); else g.rect(x - 2, 4, 28, 32);
        g.fill(); g.strokeStyle = '#ffffff'; g.lineWidth = 3; g.stroke();
        g.fillStyle = '#ffffff'; g.font = '800 19px system-ui, sans-serif'; g.textAlign = 'center'; g.textBaseline = 'middle';
        g.fillText(rep.glyphe, x + 12, 21);
      } else if (t === 'absent' || t === 'retard') {   // appel : pastille gris bleu « A » (absent) ou jaune « R » (en retard) — PlanSalle.CLASSE
        var defA = (window.PlanSalle && PlanSalle.CLASSE && PlanSalle.CLASSE[t]) || { couleur: t === 'absent' ? '#5b6b8c' : '#e0a800' };
        g.beginPath(); g.arc(x + 12, 20, 15, 0, Math.PI * 2);
        g.fillStyle = defA.couleur; g.fill(); g.strokeStyle = '#ffffff'; g.lineWidth = 3; g.stroke();
        g.fillStyle = defA.texte || '#ffffff'; g.font = '800 18px system-ui, sans-serif'; g.textAlign = 'center'; g.textBaseline = 'middle';
        g.fillText(t === 'absent' ? 'A' : 'R', x + 12, 21);
      } else if (t === 'recompense') {   // médaille verte : ruban rouge en dessous
        g.fillStyle = '#c0392b';
        g.fillRect(x + 4, 22, 7, 15); g.fillRect(x + 13, 22, 7, 15);
        g.beginPath(); g.arc(x + 12, 15, 11, 0, Math.PI * 2);
        g.fillStyle = '#2e8b57'; g.fill(); g.strokeStyle = '#ffffff'; g.lineWidth = 3; g.stroke();
      } else {   // carton jaune
        g.fillStyle = '#f2b705';
        g.fillRect(x, 3, 24, 34);
        g.strokeStyle = '#ffffff'; g.lineWidth = 3; g.strokeRect(x, 3, 24, 34);
      }
      return x + 30;
    }
    return { tex: texture(cv, 1, 1), w: cv.width * ECHELLE_CARTON, h: cv.height * ECHELLE_CARTON };
  }

  /** Étiquette d'une place : deux cartes superposées, une au repos (petite) et une au survol (grande), en fondu croisé. */
  function etiquettePlace(scene, st, item) {
    var o = item.obj, r = item.rect, visage = item.visage;
    if (!visage && !item.label) return;
    function sprite(carte, cible) {
      var s = new THREE.Sprite(new THREE.SpriteMaterial({ map: carte.tex, transparent: true, depthTest: false, toneMapped: false }));
      s.userData.placeId = o.id;
      scene.add(s);
      if (cible) st.pick.push(s);   // seule la petite étiquette est détectée par la souris
      return s;
    }
    var etiquette = {
      x: r.x + r.w / 2, z: r.y + r.h / 2, p: 0, cible: 0,
      repos: carteEtiquette(visage, item.label, st.opts.quand, false, item.logo, item.connecte),
      grand: carteEtiquette(visage, item.label, st.opts.quand, true, item.logo, item.connecte),
    };
    etiquette.depart = etiquette.repos.w / etiquette.grand.w;
    etiquette.sRepos = sprite(etiquette.repos, true);
    etiquette.sGrand = sprite(etiquette.grand, false);
    // pastilles : la plateforme (☁) au-dessus de la photo, ce qui est noté en classe sous le nom
    var plat = (item.cartons || []).filter(function (t) { return t.indexOf('rep-') === 0; });
    var enClasse = (item.cartons || []).filter(function (t) { return t !== '|' && t.indexOf('rep-') !== 0; });
    if (plat.length) {
      etiquette.plat = carteCartons(['nuage'].concat(plat));
      etiquette.sPlat = sprite(etiquette.plat, false);
      etiquette.sPlat.scale.set(etiquette.plat.w, etiquette.plat.h, 1);
    }
    if (enClasse.length) {
      etiquette.enClasse = carteCartons(enClasse);
      etiquette.sClasse = sprite(etiquette.enClasse, false);
      etiquette.sClasse.scale.set(etiquette.enClasse.w, etiquette.enClasse.h, 1);
    }
    st.labels[o.id] = etiquette;
    appliquer(etiquette);
  }

  /** Bas de l'étiquette posé sur le tabouret. p : 0 au repos, 1 au survol. */
  var BAS_ETIQUETTE = 0.5;
  function appliquer(l) {
    var echelle = l.depart + (1 - l.depart) * l.p;   // la carte survolée part de la taille du repos et grandit
    var g = l.grand, r = l.repos;
    l.sGrand.scale.set(g.w * echelle, g.h * echelle, 1);
    l.sGrand.position.set(l.x, BAS_ETIQUETTE + g.h * echelle / 2, l.z);
    l.sGrand.material.opacity = 1;
    l.sGrand.renderOrder = l.p > 0 ? 10 : 0;   // la carte survolée passe devant les autres
    l.sGrand.visible = l.p > 0.01;
    l.sRepos.scale.set(r.w, r.h, 1);
    l.sRepos.position.set(l.x, BAS_ETIQUETTE + r.h / 2, l.z);
    l.sRepos.renderOrder = 1;
    l.sRepos.visible = l.p < 0.01;   // l'étiquette de repos disparaît dès le survol
    var ordre = l.p > 0.01 ? 12 : 2;   // pastilles de l'élève survolé devant sa photo ; celles des autres derrière la carte survolée (10)
    if (l.sPlat) {   // plateforme : au-dessus de l'étiquette affichée (petite ou agrandie)
      var hauteur = l.p > 0.01 ? g.h * echelle : r.h;
      l.sPlat.position.set(l.x, BAS_ETIQUETTE + hauteur + l.plat.h / 2 + 0.03, l.z);
      l.sPlat.renderOrder = ordre;
    }
    if (l.sClasse) {   // en classe : sous le nom (l'étiquette ne bouge pas : les noms restent alignés d'un élève à l'autre)
      l.sClasse.position.set(l.x, BAS_ETIQUETTE - l.enClasse.h / 2 - 0.02, l.z);
      l.sClasse.renderOrder = ordre;
    }
  }

  /** Le survol fait grandir l'étiquette sous le pointeur, en douceur (une animation à la fois). */
  function mettreEnValeur(st) {
    Object.keys(st.labels).forEach(function (k) { st.labels[k].cible = k === st.survol ? 1 : 0; });
    (st.liens || []).forEach(function (l) {   // élève survolé : ses liens ressortent, les autres s'effacent
      var a = !st.survol || l.a === st.survol || l.b === st.survol;
      l.arc.material.opacity = a ? (st.survol ? 1 : 0.85) : 0.12;
      l.rond.material.opacity = a ? 1 : 0.15;
    });
    animer(st);
  }

  /* ---------- Îlots (travail en équipe) : un tapis de couleur au sol sous les tables de l'îlot, et une étiquette
     « Îlot n » (avec l'étape de son équipe) qui s'ouvre au clic (opts.surIlot). plan.ilots : [{ n, x1, y1, x2, y2, couleur,
     texte, sous, alerte }] dans le repère de la salle. ---------- */
  function carteIlot(il, quand) {
    var mesure = document.createElement('canvas').getContext('2d'), f1 = 30, f2 = 22;
    mesure.font = '700 ' + f1 + 'px system-ui, sans-serif';
    var l1 = mesure.measureText(il.texte).width, l2 = 0;
    if (il.sous) { mesure.font = '600 ' + f2 + 'px system-ui, sans-serif'; l2 = mesure.measureText(il.sous).width; }
    var H = il.sous ? 82 : 48, tl = il.logo && LOGOS_3D[il.logo] ? H - 20 : 0, dx = tl ? tl + 12 : 0;   // logo de l'atelier en cours, à gauche
    var nc = il.connectes || 0, lc = 0;   // élèves connectés sur l'îlot : rond vert et nombre, après « Îlot n »
    if (nc) { mesure.font = '700 ' + f2 + 'px system-ui, sans-serif'; lc = 26 + mesure.measureText(String(nc)).width + 8; }
    var W = Math.ceil(Math.max(l1 + lc, l2) + 34 + dx);
    var cv = document.createElement('canvas'), g = cv.getContext('2d');
    cv.width = W; cv.height = H;
    g.fillStyle = il.couleur; rectArrondi(g, 2, 2, W - 4, H - 4, 18); g.fill();
    g.strokeStyle = il.alerte ? '#ffd43b' : 'rgba(255,255,255,0.9)'; g.lineWidth = il.alerte ? 6 : 3; rectArrondi(g, 2, 2, W - 4, H - 4, 18); g.stroke();
    if (tl) dessinerLogo(g, il.logo, 14, 10, tl, quand);
    g.fillStyle = '#ffffff'; g.textAlign = 'center'; g.textBaseline = 'middle';
    g.font = '700 ' + f1 + 'px system-ui, sans-serif'; g.fillText(il.texte, (W + dx - lc) / 2, il.sous ? 26 : H / 2);
    if (nc) {
      var yc = il.sous ? 26 : H / 2, xc = (W + dx - lc) / 2 + l1 / 2 + 18;
      pastilleConnecte(g, xc, yc, 9);
      g.textAlign = 'left'; g.font = '700 ' + f2 + 'px system-ui, sans-serif'; g.fillText(String(nc), xc + 14, yc + 1); g.textAlign = 'center';
    }
    if (il.sous) { g.font = '600 ' + f2 + 'px system-ui, sans-serif'; g.fillText(il.sous, (W + dx) / 2, 58); }
    return { tex: texture(cv, 1, 1), w: W * ECHELLE * 2, h: H * ECHELLE * 2 };
  }
  /*
   * Les étiquettes d'îlot sont posées à plat au sol, HORS de la salle, à une place FIXE : devant le bord le plus proche de
   * leur îlot, écartées pour ne pas se chevaucher (calculé une fois, dans ilots3d). Quand on pivote, elles ne changent pas
   * de place : elles tournent seulement sur elles-mêmes, en douceur, pour rester lisibles (placerIlots). Elles restent
   * visibles derrière un mur du fond (pas de test de profondeur). Un trait de la couleur de l'îlot les relie à son tapis.
   */
  var ECART_ILOT = 0.3;   // du bord de la salle au bord de l'étiquette
  function ilots3d(scene, st, plan) {
    st.pickIlots = []; st.etiquettesIlots = []; st.boiteIlots = null;
    var L = plan.L, H = plan.H;
    var bords = [
      { nx: 0, nz: 1, long: L, pos: function (t) { return [t, H]; }, dist: function (b) { return H - b.y2; }, t: function (b) { return (b.x1 + b.x2) / 2; } },
      { nx: 0, nz: -1, long: L, pos: function (t) { return [t, 0]; }, dist: function (b) { return b.y1; }, t: function (b) { return (b.x1 + b.x2) / 2; } },
      { nx: 1, nz: 0, long: H, pos: function (t) { return [L, t]; }, dist: function (b) { return L - b.x2; }, t: function (b) { return (b.y1 + b.y2) / 2; } },
      { nx: -1, nz: 0, long: H, pos: function (t) { return [0, t]; }, dist: function (b) { return b.x1; }, t: function (b) { return (b.y1 + b.y2) / 2; } },
    ];
    bords.forEach(function (b) { b.items = []; });
    (plan.ilots || []).forEach(function (il) {
      var m = 0.22, w = il.x2 - il.x1 + 2 * m, d = il.y2 - il.y1 + 2 * m;
      var tapis = surface(scene, (il.x1 + il.x2) / 2, (il.y1 + il.y2) / 2, w, d,
        new THREE.MeshBasicMaterial({ color: il.couleur, transparent: true, opacity: 0.28, depthWrite: false, toneMapped: false }), 0.008);
      tapis.receiveShadow = false;
      var c = carteIlot(il, st.opts.quand), k = 0.95;
      var groupe = new THREE.Group();
      var plaque = new THREE.Mesh(new THREE.PlaneGeometry(c.w * k, c.h * k),
        new THREE.MeshBasicMaterial({ map: c.tex, transparent: true, depthWrite: false, depthTest: false, toneMapped: false }));
      plaque.rotation.x = -Math.PI / 2;
      plaque.renderOrder = 4;
      plaque.userData.ilot = il.n;
      groupe.add(plaque);
      groupe.position.y = 0.02;
      scene.add(groupe);
      var trait = new THREE.Line(new THREE.BufferGeometry(),
        new THREE.LineBasicMaterial({ color: il.couleur, transparent: true, opacity: 0.45, toneMapped: false }));
      trait.renderOrder = 3;
      scene.add(trait);
      st.pickIlots.push(plaque);
      // r : rayon de l'étiquette (demi-diagonale) : quelle que soit sa rotation, elle tient dans ce cercle
      var e = { il: il, groupe: groupe, plaque: plaque, trait: trait, tapis: tapis, r: Math.hypot(c.w * k, c.h * k) / 2 };
      st.etiquettesIlots.push(e);
      var bord = null;
      bords.forEach(function (b) { if (!bord || b.dist(il) < bord.dist(il)) bord = b; });
      bord.items.push({ e: e, t: bord.t(il) });
    });
    var bx1 = 0, bz1 = 0, bx2 = L, bz2 = H;
    bords.forEach(function (b) {
      var items = b.items.sort(function (x, y) { return x.t - y.t; }), gap = 0.12;
      for (var i = 1; i < items.length; i++) {   // écarter les voisines
        var min = items[i - 1].t + items[i - 1].e.r + items[i].e.r + gap;
        if (items[i].t < min) items[i].t = min;
      }
      if (items.length) {   // recentrer si le groupe dépasse le bord (un peu au-delà des coins, c'est permis)
        var debut = items[0].t - items[0].e.r, fin = items[items.length - 1].t + items[items.length - 1].e.r;
        var dep = fin > b.long + 0.8 ? fin - b.long - 0.8 : 0;
        dep = Math.min(dep, debut + 0.8);
        if (dep > 0) items.forEach(function (x) { x.t -= dep; });
      }
      items.forEach(function (x) {
        var e = x.e, p = b.pos(x.t), d = ECART_ILOT + e.r;
        e.nx = b.nx; e.nz = b.nz;   // bord de l'étiquette : estompée quand il passe derrière un mur
        e.groupe.position.x = p[0] + b.nx * d;
        e.groupe.position.z = p[1] + b.nz * d;
        bx1 = Math.min(bx1, e.groupe.position.x - e.r); bx2 = Math.max(bx2, e.groupe.position.x + e.r);
        bz1 = Math.min(bz1, e.groupe.position.z - e.r); bz2 = Math.max(bz2, e.groupe.position.z + e.r);
        var il = e.il, ax = p[0] + b.nx * ECART_ILOT, az = p[1] + b.nz * ECART_ILOT;
        var cx = Math.min(Math.max(ax, il.x1 - 0.22), il.x2 + 0.22), cz = Math.min(Math.max(az, il.y1 - 0.22), il.y2 + 0.22);
        e.trait.geometry.setFromPoints([new THREE.Vector3(ax, 0.015, az), new THREE.Vector3(cx, 0.015, cz)]);
      });
    });
    if (st.etiquettesIlots.length) st.boiteIlots = { x1: bx1, z1: bz1, x2: bx2, z2: bz2 };   // cadrage de la vue
  }

  /** Les étiquettes d'îlot tournent sur elles-mêmes avec la vue (le haut du texte à l'opposé de la caméra) : sans saut. */
  function placerIlots(st) {
    var liste = st.etiquettesIlots;
    if (!liste || !liste.length) return;
    var cam = st.camera.position, L = st.plan.L, H = st.plan.H, vx = cam.x - L / 2, vz = cam.z - H / 2, angle = Math.atan2(vx, vz);
    var n = Math.hypot(vx, vz) || 1;
    liste.forEach(function (e) {
      e.groupe.rotation.y = angle;
      // bord tourné vers la caméra : pleine ; derrière un mur du fond : estompée, en douceur pendant la rotation
      var face = (e.nx * vx + e.nz * vz) / n;
      e.plaque.material.opacity = 0.45 + 0.55 * Math.min(1, Math.max(0, (face + 0.25) / 0.5));
    });
  }

  /** Îlot survolé : son étiquette grandit un peu et son tapis se fonce. */
  function survolIlot(st, n) {
    if (st.ilotSurvole === n) return false;
    st.ilotSurvole = n;
    (st.etiquettesIlots || []).forEach(function (e) {
      var actif = e.il.n === n;
      e.groupe.scale.setScalar(actif ? 1.15 : 1);
      e.tapis.material.opacity = actif ? 0.5 : 0.28;
      e.trait.material.opacity = actif ? 1 : 0.45;   // discret, sauf l'îlot survolé
    });
    return true;
  }

  /** Îlot dont l'étiquette est sous le pointeur (null sinon). */
  function ilotSous(st, ev) {
    if (!st.pickIlots || !st.pickIlots.length || !st.opts.surIlot) return null;
    var r = st.renderer.domElement.getBoundingClientRect();
    var ndc = new THREE.Vector2(((ev.clientX - r.left) / r.width) * 2 - 1, -((ev.clientY - r.top) / r.height) * 2 + 1);
    st.ray.setFromCamera(ndc, st.camera);
    var t = st.ray.intersectObjects(st.pickIlots, false);
    return t.length ? t[0].object.userData.ilot : null;
  }

  /* ---------- Liens entre élèves : un arc d'un élève à l'autre, au-dessus des tables, et un rond au sommet ---------- */
  var COULEURS_LIENS = { altercation: '#c0392b', dissipation: '#e0a800', entente: '#2e8b57' };   // comme la vue à plat (plan.js)
  /** Le rond au sommet de l'arc : l'icône (💬 ⚔️ 🤝) et le nombre de fois. */
  function rondLien(l) {
    var cv = document.createElement('canvas'), T = 72, g;
    cv.width = cv.height = T;
    g = cv.getContext('2d');
    g.beginPath(); g.arc(T / 2, T / 2 + 4, 26, 0, Math.PI * 2);
    g.fillStyle = '#ffffff'; g.fill();
    g.lineWidth = 6; g.strokeStyle = COULEURS_LIENS[l.type]; g.stroke();
    g.font = '28px "Apple Color Emoji","Segoe UI Emoji","Noto Color Emoji",sans-serif';
    g.textAlign = 'center'; g.textBaseline = 'middle';
    g.fillText(l.icone || '•', T / 2, T / 2 + 6);
    if (l.nb > 1) {
      g.beginPath(); g.arc(T - 14, 14, 13, 0, Math.PI * 2);
      g.fillStyle = COULEURS_LIENS[l.type]; g.fill();
      g.font = '800 17px system-ui,sans-serif'; g.fillStyle = '#ffffff';
      g.fillText(String(l.nb), T - 14, 15);
    }
    return texture(cv, 1, 1);
  }
  function liensEleves(scene, st, plan) {
    st.liens = [];
    var centres = {};
    plan.objets.forEach(function (it) { if (it.obj.type === 'place') centres[it.obj.id] = { x: it.rect.x + it.rect.w / 2, z: it.rect.y + it.rect.h / 2 }; });
    (plan.liens || []).forEach(function (l, i) {
      var A = centres[l.a], B = centres[l.b];
      if (!A || !B) return;
      var dist = Math.hypot(B.x - A.x, B.z - A.z), y0 = 0.45, sommet = 1.75 + Math.min(dist, 8) * 0.12 + (i % 3) * 0.08;
      var courbe = new THREE.QuadraticBezierCurve3(new THREE.Vector3(A.x, y0, A.z),
        new THREE.Vector3((A.x + B.x) / 2, 2 * sommet - y0, (A.z + B.z) / 2), new THREE.Vector3(B.x, y0, B.z));
      var arc = new THREE.Mesh(new THREE.TubeGeometry(courbe, 40, 0.028 + 0.012 * Math.min(l.nb || 1, 4), 6, false),
        new THREE.MeshBasicMaterial({ color: COULEURS_LIENS[l.type] || '#888888', transparent: true, opacity: 0.85, depthWrite: false, toneMapped: false }));
      arc.renderOrder = 0.5;   // devant le bandeau du mur, derrière les élèves
      scene.add(arc);
      var rond = new THREE.Sprite(new THREE.SpriteMaterial({ map: rondLien(l), transparent: true, depthTest: false, toneMapped: false }));
      rond.scale.set(0.62, 0.62, 1);
      rond.position.set((A.x + B.x) / 2, sommet, (A.z + B.z) / 2);
      rond.renderOrder = 3;
      scene.add(rond);
      st.liens.push({ a: l.a, b: l.b, arc: arc, rond: rond });
    });
  }
  function animer(st) {
    if (st.animation) return;
    st.animation = requestAnimationFrame(function pas() {
      var encore = false;
      Object.keys(st.labels).forEach(function (k) {
        var l = st.labels[k];
        l.p += (l.cible - l.p) * 0.3;
        if (Math.abs(l.cible - l.p) < 0.01) l.p = l.cible; else encore = true;
        appliquer(l);
      });
      (st.panneaux || []).forEach(function (m) {
        var u = m.userData;
        u.p += (u.cible - u.p) * 0.15;
        if (Math.abs(u.cible - u.p) < 0.01) u.p = u.cible; else encore = true;
        opacitePanneau(m, u.p); m.visible = u.p > 0;
      });
      st.renderer.render(st.scene, st.camera);
      st.animation = encore ? requestAnimationFrame(pas) : null;
    });
  }

  /* ---------- Décor extérieur : posé sur le même plan que le sol de la salle (y = 0) ---------- */

  /** Ambiances de la vue : couleurs du sol, de la cour et du feuillage, selon la saison ou la météo. 'neutre' : pas de décor. */
  var AMBIANCES = {
    printemps: { sol: '#9ccf7e', clair: '#b5e096', cour: '#6d7278', feuillage: ['#8fd08a', '#b8e3a0'], nuage: '#ffffff', petales: ['#f4a6bd', '#f7c6d4', '#ffffff'], anim: ['oiseaux', 'petales', 'nuages'], vent: 0.03 },
    ete: { sol: '#6fb35a', clair: '#86c76c', cour: '#5d6168', feuillage: ['#3f8f3a', '#4f9f45'], nuage: '#ffffff', anim: ['oiseaux', 'nuages', 'soleil'], vent: 0.025 },
    automne: { sol: '#b38a45', clair: '#c99d55', cour: '#5d6168', feuillage: ['#d2682a', '#e0a23a', '#a8432a'], feuilles: ['#d2682a', '#e0a23a', '#a8432a', '#8c3b1f'], nuage: '#d9cdb8', anim: ['feuilles', 'nuages', 'traits'], vent: 0.05 },
    hiver: { sol: '#eef4f9', clair: '#ffffff', cour: '#d6dde5', feuillage: ['#f4f8fb', '#e6eef5'], toit: '#eef3f7', nuage: '#e6ecf2', anim: ['neige', 'nuages', 'traits'], vent: 0.03 },
    pluie: { sol: '#5f7a63', clair: '#6e8c70', cour: '#4b5157', feuillage: ['#3c6b45', '#44764c'], mur: '#b9b2a4', nuage: '#7d8798', flaques: true, lumiere: 0.8, anim: ['pluie', 'nuages'], vent: 0.02 },
    orage: { sol: '#4a5d52', clair: '#56705c', cour: '#3c4046', feuillage: ['#2f5139', '#365c40'], mur: '#7d8590', nuage: '#4b5466', flaques: true, lumiere: 0.6, anim: ['pluie', 'nuages', 'eclair'], vent: 0.06 },
    nuit: { sol: '#253047', clair: '#2e3b57', cour: '#2a2f3a', feuillage: ['#1d3a3a', '#24454a'], mur: '#3c4660', toit: '#2a2f3d', lumiere: 0.35, nuit: true, anim: ['etoiles', 'lune'], vent: 0.02 },
    classique: { sol: '#8fc77a', clair: '#a6d68f', cour: '#5d6168', feuillage: ['#4f9a4a', '#5fa85a'], anim: ['oiseaux'], vent: 0.025 }
  };
  var ambianceCourante = 'neutre';

  /** Ambiance à dessiner : 'auto' prend la saison du calendrier (la nuit si l'heure est tardive). null = pas de décor. */
  function ambianceDe(nom) {
    if (!nom || nom === 'neutre') return null;
    if (nom !== 'auto') return AMBIANCES[nom] || null;
    var date = new Date(), m = date.getMonth(), h = date.getHours();
    var saison = (m >= 2 && m <= 4) ? 'printemps' : (m >= 5 && m <= 7) ? 'ete' : (m >= 8 && m <= 10) ? 'automne' : 'hiver';
    var nuit = h >= 19 || h < 7;
    return Object.assign({}, AMBIANCES[saison], nuit ? { lumiere: 0.5, nuit: true } : {});
  }

  /** Sol en aplat avec un grain : herbe, asphalte ou neige. */
  function texTerrain(couleur, clair, repet) {
    var cv = document.createElement('canvas'); cv.width = cv.height = 256;
    var g = cv.getContext('2d'), alea = generateur(11);
    g.fillStyle = couleur; g.fillRect(0, 0, 256, 256);
    for (var i = 0; i < 1400; i++) {
      g.fillStyle = alea() < 0.5 ? clair : 'rgba(0, 0, 0, 0.07)';
      g.fillRect(alea() * 256, alea() * 256, 2, 2);
    }
    return texture(cv, repet, repet);
  }

  /** Surface plate posée sur le sol, à la hauteur y (0 = niveau du sol de la salle). */
  function surface(scene, x, z, w, d, materiau, y) {
    var m = new THREE.Mesh(new THREE.PlaneGeometry(w, d), materiau);
    m.rotation.x = -Math.PI / 2;
    m.position.set(x, y === undefined ? 0.004 : y, z);
    m.receiveShadow = true;
    scene.add(m);
    return m;
  }

  /** Façade : grille de fenêtres sur une tuile de 3 m ; la nuit, certaines fenêtres sont éclairées. */
  function texFacade(mur, vitre, nuit) {
    var cv = document.createElement('canvas'); cv.width = cv.height = 256;
    var g = cv.getContext('2d'), alea = generateur(3);
    g.fillStyle = mur; g.fillRect(0, 0, 256, 256);
    [[36, 40], [140, 40], [36, 150], [140, 150]].forEach(function (p) {
      g.fillStyle = nuit && alea() < 0.45 ? '#ffd97a' : vitre;
      g.fillRect(p[0], p[1], 80, 70);
      g.fillStyle = '#e9e4da';
      g.fillRect(p[0] + 38, p[1], 4, 70);
    });
    return cv;
  }

  /** Ajoute l'objet aux éléments qui s'estompent quand ils passent entre la caméra et la salle. */
  function ajouterOccluder(st, obj) {
    var mats = [];
    obj.traverse(function (o) {
      if (!o.material) return;
      (Array.isArray(o.material) ? o.material : [o.material]).forEach(function (m) { m.transparent = true; mats.push(m); });
    });
    st.occluders.push({ obj: obj, mats: mats });
  }

  /** Toit à deux pentes, faîtage selon z. */
  function toitPente(groupe, x0, x1, z0, z1, hBase, hauteur, couleur) {
    var a = (x1 - x0) / 2, ang = Math.atan2(hauteur, a), long = Math.hypot(a, hauteur) + 0.3, zc = (z0 + z1) / 2, d = z1 - z0 + 0.4;
    var mat = new THREE.MeshLambertMaterial({ color: couleur });
    [[1, -ang], [-1, ang]].forEach(function (s) {
      var pan = new THREE.Mesh(new THREE.BoxGeometry(long, 0.15, d), mat);
      pan.position.set((x0 + x1) / 2 + s[0] * a / 2, hBase + hauteur / 2, zc);
      pan.rotation.z = s[1];
      pan.castShadow = true; pan.receiveShadow = true;
      groupe.add(pan);
    });
  }

  /** Bâtiment à façades vitrées ; toit plat (avec unité technique) ou à deux pentes si pente > 0. */
  function batiment(st, scene, x0, x1, z0, z1, h, B, pente) {
    var w = x1 - x0, d = z1 - z0, groupe = new THREE.Group();
    var cv = texFacade(B.mur, B.vitre, B.nuit);
    var facadeX = new THREE.MeshLambertMaterial({ map: texture(cv, d / 3, h / 3) });
    var facadeZ = new THREE.MeshLambertMaterial({ map: texture(cv, w / 3, h / 3) });
    var toit = new THREE.MeshLambertMaterial({ color: B.toit });
    var corps = new THREE.Mesh(new THREE.BoxGeometry(w, h, d), [facadeX, facadeX, toit, toit, facadeZ, facadeZ]);
    corps.position.set((x0 + x1) / 2, h / 2, (z0 + z1) / 2);
    corps.castShadow = true; corps.receiveShadow = true;
    groupe.add(corps);
    if (pente) toitPente(groupe, x0, x1, z0, z1, h, pente, B.toit);
    else boite(groupe, x0 + w * 0.3, h + 0.5, (z0 + z1) / 2, w * 0.2, 1, d * 0.3, '#c9c2b5');
    scene.add(groupe);
    ajouterOccluder(st, groupe);
  }

  /** Arbre : tronc et feuillage à facettes ; le feuillage pivote au vent (phase décale les arbres entre eux). */
  function arbre(st, scene, x, z, h, couleur, phase) {
    var groupe = new THREE.Group();
    var tronc = new THREE.Mesh(new THREE.CylinderGeometry(0.12, 0.2, h * 0.45, 8), new THREE.MeshLambertMaterial({ color: '#7a5230' }));
    tronc.position.set(x, h * 0.225, z);
    tronc.castShadow = true;
    groupe.add(tronc);
    var feuillage = new THREE.Group();
    feuillage.position.set(x, h * 0.45, z);
    var mat = new THREE.MeshLambertMaterial({ color: couleur, flatShading: true });
    [[0, 0.62, 0, 0.36], [0.18, 0.5, 0.1, 0.27], [-0.16, 0.55, -0.12, 0.27]].forEach(function (b) {
      var m = new THREE.Mesh(new THREE.IcosahedronGeometry(b[3] * h, 0), mat);
      m.position.set(b[0] * h, (b[1] - 0.45) * h, b[2] * h);
      m.castShadow = true; m.receiveShadow = true;
      feuillage.add(m);
    });
    groupe.add(feuillage);
    scene.add(groupe);
    ajouterOccluder(st, groupe);
    st.anim.arbres.push({ g: feuillage, phase: phase });
  }

  /** Nuage : trois volumes à facettes, qui dérivent lentement. */
  function nuage3d(st, scene, x, y, z, couleur, s) {
    var groupe = new THREE.Group(), mat = new THREE.MeshLambertMaterial({ color: couleur, flatShading: true });
    [[0, 0, 0, 1.6], [1.5, -0.2, 0.3, 1.2], [-1.4, -0.1, -0.2, 1.1]].forEach(function (b) {
      var m = new THREE.Mesh(new THREE.IcosahedronGeometry(b[3] * s, 0), mat);
      m.position.set(b[0] * s, b[1] * s, b[2] * s);
      groupe.add(m);
    });
    groupe.position.set(x, y, z);
    scene.add(groupe);
    ajouterOccluder(st, groupe);
    return groupe;
  }

  /** Astre (lune, soleil) : disque sans éclairage, dans le ciel. */
  function astre3d(st, scene, x, y, z, r, couleur) {
    var m = new THREE.Mesh(new THREE.SphereGeometry(r, 20, 14), new THREE.MeshBasicMaterial({ color: couleur }));
    m.position.set(x, y, z);
    scene.add(m);
    ajouterOccluder(st, m);
  }

  /** Étoiles fixes sur une voûte autour de la salle. */
  function etoiles3d(scene, n, cx, cz) {
    var rnd = generateur(91), pos = new Float32Array(n * 3);
    for (var i = 0; i < n; i++) {
      var th = rnd() * Math.PI * 2;
      pos[i * 3] = cx + 70 * Math.cos(th); pos[i * 3 + 1] = 25 + rnd() * 20; pos[i * 3 + 2] = cz + 70 * Math.sin(th);
    }
    var geo = new THREE.BufferGeometry();
    geo.setAttribute('position', new THREE.BufferAttribute(pos, 3));
    scene.add(new THREE.Points(geo, new THREE.PointsMaterial({ color: '#ffffff', size: 2, sizeAttenuation: false })));
  }

  /** Oiseau : corps et deux ailes qui battent ; il tourne en cercle au-dessus de la salle. */
  function oiseau3d(st, scene, cx, cz, rayon, hauteur, vitesse, phase) {
    var groupe = new THREE.Group(), mat = new THREE.MeshLambertMaterial({ color: '#2b2f36' });
    groupe.add(new THREE.Mesh(new THREE.BoxGeometry(0.3, 0.08, 0.12), mat));
    var ailes = [-1, 1].map(function (s) {
      var pivot = new THREE.Group();
      var aile = new THREE.Mesh(new THREE.BoxGeometry(0.75, 0.02, 0.16), mat);
      aile.position.x = s * 0.37;
      pivot.add(aile);
      groupe.add(pivot);
      return { pivot: pivot, s: s };
    });
    scene.add(groupe);
    st.anim.oiseaux.push({ g: groupe, ailes: ailes, cx: cx, cz: cz, rayon: rayon, hauteur: hauteur, vitesse: vitesse, phase: phase });
  }

  /** Neige qui tombe et dérive avec le vent, dans le volume autour de la salle. */
  function neige3d(st, scene, n) {
    var v = st.anim.volume, rnd = generateur(21), pos = new Float32Array(n * 3), vit = new Float32Array(n);
    for (var i = 0; i < n; i++) {
      pos[i * 3] = v.x0 + rnd() * (v.x1 - v.x0); pos[i * 3 + 1] = v.y0 + rnd() * (v.y1 - v.y0); pos[i * 3 + 2] = v.z0 + rnd() * (v.z1 - v.z0);
      vit[i] = 0.6 + rnd() * 0.6;
    }
    var geo = new THREE.BufferGeometry();
    geo.setAttribute('position', new THREE.BufferAttribute(pos, 3));
    scene.add(new THREE.Points(geo, new THREE.PointsMaterial({ color: '#ffffff', size: 3, sizeAttenuation: false, transparent: true, opacity: 0.9, depthWrite: false })));
    st.anim.particules.push(function (dt, t) {
      for (var i = 0; i < n; i++) {
        pos[i * 3 + 1] -= vit[i] * dt;
        pos[i * 3] += (st.anim.vent * 25 + Math.sin(t + i) * 0.3) * dt;
        if (pos[i * 3 + 1] < v.y0) {
          pos[i * 3 + 1] = v.y1; pos[i * 3] = v.x0 + rnd() * (v.x1 - v.x0); pos[i * 3 + 2] = v.z0 + rnd() * (v.z1 - v.z0);
        }
      }
      geo.attributes.position.needsUpdate = true;
    });
  }

  /** Pluie : traits qui tombent vite, inclinés par le vent. */
  function pluie3d(st, scene, n) {
    var v = st.anim.volume, rnd = generateur(37), pos = new Float32Array(n * 6), vit = new Float32Array(n), LONG = 0.6;
    function placer(i, haut) {
      var x = v.x0 + rnd() * (v.x1 - v.x0), z = v.z0 + rnd() * (v.z1 - v.z0), y = haut ? v.y1 : v.y0 + rnd() * (v.y1 - v.y0);
      pos.set([x, y, z, x, y - LONG, z], i * 6);
    }
    for (var i = 0; i < n; i++) { placer(i, false); vit[i] = 14 + rnd() * 6; }
    var geo = new THREE.BufferGeometry();
    geo.setAttribute('position', new THREE.BufferAttribute(pos, 3));
    scene.add(new THREE.LineSegments(geo, new THREE.LineBasicMaterial({ color: '#c7dcf2', transparent: true, opacity: 0.5, depthWrite: false })));
    st.anim.particules.push(function (dt) {
      for (var i = 0; i < n; i++) {
        var y = pos[i * 6 + 1] - vit[i] * dt;
        if (y < v.y0) { placer(i, true); continue; }
        var x = pos[i * 6] + st.anim.vent * 20 * dt, z = pos[i * 6 + 2];
        pos.set([x, y, z, x, y - LONG, z], i * 6);
      }
      geo.attributes.position.needsUpdate = true;
    });
  }

  /** Traînées de vent : traits horizontaux qui filent à travers le décor. */
  function traits3d(st, scene, n) {
    var v = st.anim.volume, rnd = generateur(53), pos = new Float32Array(n * 6), LONG = 2.2;
    function placer(i, partout) {
      var x = partout ? v.x0 + rnd() * (v.x1 - v.x0) : v.x0;
      var y = v.y0 + 1 + rnd() * (v.y1 - v.y0 - 2), z = v.z0 + rnd() * (v.z1 - v.z0);
      pos.set([x, y, z, x + LONG, y, z], i * 6);
    }
    for (var i = 0; i < n; i++) placer(i, true);
    var geo = new THREE.BufferGeometry();
    geo.setAttribute('position', new THREE.BufferAttribute(pos, 3));
    scene.add(new THREE.LineSegments(geo, new THREE.LineBasicMaterial({ color: '#ffffff', transparent: true, opacity: 0.35, depthWrite: false })));
    st.anim.particules.push(function (dt) {
      var vitesse = st.anim.vent * 40 + 4;
      for (var i = 0; i < n; i++) {
        var x = pos[i * 6] + vitesse * dt;
        if (x > v.x1) placer(i, false);
        else pos.set([x, pos[i * 6 + 1], pos[i * 6 + 2], x + LONG, pos[i * 6 + 1], pos[i * 6 + 2]], i * 6);
      }
      geo.attributes.position.needsUpdate = true;
    });
  }

  /** Feuilles ou pétales qui tombent en tournoyant, dérivant avec le vent. */
  function feuilles3d(st, scene, n, couleurs) {
    var v = st.anim.volume, rnd = generateur(71), liste = [], geo = new THREE.PlaneGeometry(0.26, 0.18);
    for (var i = 0; i < n; i++) {
      var m = new THREE.Mesh(geo, new THREE.MeshLambertMaterial({ color: couleurs[i % couleurs.length], side: THREE.DoubleSide }));
      m.position.set(v.x0 + rnd() * (v.x1 - v.x0), v.y0 + rnd() * (v.y1 - v.y0), v.z0 + rnd() * (v.z1 - v.z0));
      scene.add(m);
      liste.push({ m: m, vy: 0.9 + rnd() * 0.8, rx: 1 + rnd() * 2, rz: 1 + rnd() * 2, ph: rnd() * 6.28 });
    }
    st.anim.particules.push(function (dt, t) {
      liste.forEach(function (f) {
        f.m.position.y -= f.vy * dt;
        f.m.position.x += (st.anim.vent * 30 + Math.sin(t * 1.3 + f.ph) * 0.8) * dt;
        f.m.position.z += Math.cos(t * 0.9 + f.ph) * 0.3 * dt;
        f.m.rotation.x += f.rx * dt; f.m.rotation.z += f.rz * dt;
        if (f.m.position.y < v.y0) {
          f.m.position.set(v.x0 + rnd() * (v.x1 - v.x0), v.y1, v.z0 + rnd() * (v.z1 - v.z0));
        }
      });
    });
  }

  /** Décor complet : terrain, cour d'école, trottoir et arrêt de bus, bâtiments du collège, arbres, puis les animations de l'ambiance. */
  function decor(st, scene, L, H, amb) {
    var a = st.anim, x0 = L + 3, x1 = L + 15, z0 = -3, z1 = H - 2, cx = (x0 + x1) / 2, cz = (z0 + z1) / 2;
    a.actif = !(window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches) && amb.anim.length > 0;
    a.vent = amb.vent || 0.03;
    a.volume = { x0: -18, x1: L + 24, y0: 0.3, y1: 14, z0: -24, z1: H + 20 };
    surface(scene, L / 2, H / 2, 160, 160, new THREE.MeshLambertMaterial({ map: texTerrain(amb.sol, amb.clair, 40) }), 0);
    surface(scene, cx, cz, x1 - x0, z1 - z0, new THREE.MeshLambertMaterial({ map: texTerrain(amb.cour, 'rgba(255, 255, 255, 0.12)', 6) }), 0.002);
    var blanc = new THREE.MeshLambertMaterial({ color: '#f5f7f9' });
    [[cx, z0 + 0.05, x1 - x0, 0.1], [cx, z1 - 0.05, x1 - x0, 0.1], [x0 + 0.05, cz, 0.1, z1 - z0], [x1 - 0.05, cz, 0.1, z1 - z0], [cx, cz, 0.1, z1 - z0]]
      .forEach(function (l) { surface(scene, l[0], l[1], l[2], l[3], blanc, 0.006); });
    but(scene, cx, z0 + 0.6);
    but(scene, cx, z1 - 0.6);
    surface(scene, L / 2, H + 3.2, L + 30, 2.2, new THREE.MeshLambertMaterial({ color: '#cfc8bd' }), 0.003);
    var bus = new THREE.Group();
    arretBus(bus, 2.2, H + 3.2);
    scene.add(bus);
    ajouterOccluder(st, bus);

    var B = { mur: amb.mur || '#e8dccb', toit: amb.toit || '#9a4a32', vitre: '#3e5a73', nuit: !!amb.nuit };
    batiment(st, scene, -8, L + 14, -18, -9, 9.5, B, 0);                  // bâtiment principal, 3 étages
    batiment(st, scene, L / 2 - 2.2, L / 2 + 2.2, -21, -18, 4.5, B, 2);   // entrée
    batiment(st, scene, -15, -7, -8, 2, 6, B, 2.5);                       // gymnase
    batiment(st, scene, L + 18, L + 26, H - 13, H - 3, 5, B, 0);          // annexe
    batiment(st, scene, -6, 8, H + 10, H + 15, 4, B, 0);                  // bâtiment sportif, côté avant
    batiment(st, scene, -25.5, -20.5, -17, -11, 3.2, B, 2.4);             // pavillons
    batiment(st, scene, -25.5, -20.5, -6, 0, 3.2, B, 2.4);
    // enseigne « COLLÈGE » sur la façade du bâtiment principal, tournée vers la salle
    var enseigne = document.createElement('canvas'); enseigne.width = 512; enseigne.height = 128;
    var ge = enseigne.getContext('2d');
    ge.fillStyle = '#1f5f8b'; ge.fillRect(0, 0, 512, 128);
    ge.fillStyle = '#ffffff'; ge.font = 'bold 84px system-ui, sans-serif'; ge.textAlign = 'center'; ge.textBaseline = 'middle';
    ge.fillText('COLLÈGE', 256, 66);
    var panneau = new THREE.Mesh(new THREE.PlaneGeometry(6, 1.5), new THREE.MeshLambertMaterial({ map: texture(enseigne, 1, 1) }));
    panneau.position.set(L / 2, 8, -8.95);
    scene.add(panneau);
    ajouterOccluder(st, panneau);

    // arbres : quelques-uns près des bâtiments, puis un anneau plus loin ; jamais dans une zone construite
    var zones = [[-8, L + 14, -21, -9], [-15, -7, -8, 2], [L + 18, L + 26, H - 13, H - 3], [-6, 8, H + 10, H + 15],
      [-25.5, -20.5, -17, -11], [-25.5, -20.5, -6, 0], [x0 - 1, x1 + 1, z0 - 1, z1 + 1], [-16, L + 16, H + 1.5, H + 5], [-1.5, L + 1.5, -1.5, H + 1.5]];
    var positions = [[-5, -4], [L * 0.3, -6], [L + 18, -3], [L + 19, H + 6], [-6, H * 0.4], [L * 0.7, H + 8], [-4, -8], [L + 7, -9], [-9, H + 7]];
    for (var k = 0; k < 16; k++) {
      var angle = k * Math.PI / 8 + 0.2, R = Math.max(L, H) / 2 + 14 + (k % 2) * 3;
      positions.push([L / 2 + R * Math.cos(angle), H / 2 + R * Math.sin(angle)]);
    }
    positions.filter(function (p) {
      return !zones.some(function (z) { return p[0] > z[0] && p[0] < z[1] && p[1] > z[2] && p[1] < z[3]; });
    }).forEach(function (p, i) {
      arbre(st, scene, p[0], p[1], 5.2 + (i % 3) * 0.9, amb.feuillage[i % amb.feuillage.length], i * 1.7);
    });

    if (amb.flaques) {
      var flaque = new THREE.MeshPhongMaterial({ color: '#2c3a4a', specular: '#9fb8d0', shininess: 140, transparent: true, opacity: 0.8 });
      [[L + 8, 2, 0.9], [L + 11, H - 4, 0.6], [-3, 1, 1.1], [L * 0.5, -6, 0.8]].forEach(function (f) {
        var disque = new THREE.Mesh(new THREE.CircleGeometry(f[2], 20), flaque);
        disque.rotation.x = -Math.PI / 2;
        disque.position.set(f[0], 0.005, f[1]);
        disque.receiveShadow = true;
        scene.add(disque);
        a.flaques.push(disque);
      });
    }

    // ciel et animations propres à l'ambiance
    var anim = amb.anim;
    if (anim.indexOf('nuages') >= 0) {
      for (var n = 0; n < 5; n++) {
        var th = n * 1.26 + 0.4, Rn = Math.max(L, H) / 2 + 26 + (n % 2) * 6;
        a.nuages.push({ g: nuage3d(st, scene, L / 2 + Rn * Math.cos(th), 15 + (n % 3) * 2, H / 2 + Rn * Math.sin(th), amb.nuage || '#ffffff', 2.2), v: 0.25 + n * 0.08, debut: -40, fin: L + 40 });
      }
    }
    if (anim.indexOf('oiseaux') >= 0) {
      for (var o = 0; o < 3; o++) oiseau3d(st, scene, L / 2, H / 2, 20 + o * 4, 9 + o * 1.5, 0.22 - o * 0.03, o * 2.1);
    }
    if (anim.indexOf('lune') >= 0) astre3d(st, scene, -22, 22, -28, 1.3, '#f5f2dc');
    if (anim.indexOf('soleil') >= 0) astre3d(st, scene, -24, 20, -30, 2.4, '#ffe27a');
    if (anim.indexOf('etoiles') >= 0) etoiles3d(scene, 140, L / 2, H / 2);
    if (anim.indexOf('neige') >= 0) neige3d(st, scene, 320);
    if (anim.indexOf('pluie') >= 0) pluie3d(st, scene, 260);
    if (anim.indexOf('traits') >= 0) traits3d(st, scene, 36);
    if (anim.indexOf('petales') >= 0) feuilles3d(st, scene, 26, amb.petales || ['#f4a6bd', '#f7c6d4']);
    if (anim.indexOf('feuilles') >= 0) feuilles3d(st, scene, 26, amb.feuilles || amb.feuillage);
    a.eclair = anim.indexOf('eclair') >= 0;
  }

  /** Rectangle écran (coordonnées normalisées) d'une boîte 3D vue par la caméra. */
  function ecranBoite(cadre, cam) {
    var r = { minX: Infinity, maxX: -Infinity, minY: Infinity, maxY: -Infinity };
    [cadre.min.x, cadre.max.x].forEach(function (x) {
      [cadre.min.y, cadre.max.y].forEach(function (y) {
        [cadre.min.z, cadre.max.z].forEach(function (z) {
          var p = new THREE.Vector3(x, y, z).project(cam);
          r.minX = Math.min(r.minX, p.x); r.maxX = Math.max(r.maxX, p.x);
          r.minY = Math.min(r.minY, p.y); r.maxY = Math.max(r.maxY, p.y);
        });
      });
    });
    return r;
  }

  /** Estompe les éléments du décor qui se trouvent entre la caméra et la salle : la salle reste entièrement visible. */
  function masquer(st) {
    if (!st.occluders || !st.occluders.length) return;
    var cam = st.camera, L = st.plan.L, H = st.plan.H;
    cam.updateMatrixWorld(true);
    var salle = ecranBoite(new THREE.Box3(new THREE.Vector3(0, 0, 0), new THREE.Vector3(L, MURS, H)), cam);
    var centre = new THREE.Vector3(L / 2, MURS / 2, H / 2);
    var dir = centre.clone().sub(cam.position).normalize();
    var profondeurSalle = centre.clone().sub(cam.position).dot(dir);
    st.occluders.forEach(function (o) {
      var cadre = new THREE.Box3().setFromObject(o.obj);
      if (cadre.isEmpty()) return;
      var devant = cadre.getCenter(new THREE.Vector3()).sub(cam.position).dot(dir) < profondeurSalle - 1;
      var ecran = ecranBoite(cadre, cam);
      var recouvre = ecran.minX < salle.maxX && ecran.maxX > salle.minX && ecran.minY < salle.maxY && ecran.maxY > salle.minY;
      var opacite = devant && recouvre ? 0.2 : 1;
      o.mats.forEach(function (m) { m.opacity = opacite; m.depthWrite = opacite === 1; });
    });
  }

  /** Animation du décor : arbres au vent, oiseaux, particules, flaques, éclairs. */
  function animerDecor(st, t, dt) {
    var a = st.anim;
    a.arbres.forEach(function (x) {
      x.g.rotation.z = Math.sin(t * 0.9 + x.phase) * a.vent;
      x.g.rotation.x = Math.cos(t * 0.7 + x.phase) * a.vent * 0.5;
    });
    a.particules.forEach(function (f) { f(dt, t); });
    a.oiseaux.forEach(function (o) {
      var th = o.phase + t * o.vitesse, px = o.cx + o.rayon * Math.cos(th), pz = o.cz + o.rayon * Math.sin(th);
      o.g.position.set(px, o.hauteur + Math.sin(t * 0.5 + o.phase) * 0.4, pz);
      o.g.lookAt(px - Math.sin(th), o.hauteur, pz + Math.cos(th));
      var battement = Math.sin(t * 9 + o.phase) * 0.5;
      o.ailes.forEach(function (aile) { aile.pivot.rotation.z = -aile.s * battement; });
    });
    a.nuages.forEach(function (n) {
      n.g.position.x += n.v * dt;
      if (n.g.position.x > n.fin) n.g.position.x = n.debut;
    });
    a.flaques.forEach(function (m, i) { var s = 1 + 0.08 * Math.sin(t * 2 + i); m.scale.set(s, s, 1); });
    if (a.eclair) {
      var c = t % 7.5, k = c < 0.08 ? 3 : c < 0.16 ? 1 : c < 0.22 ? 2.2 : 1;
      a.lumieres.forEach(function (l) { l.l.intensity = l.base * k; });
    }
  }

  /** Fait tourner la boucle d'animation du décor tant que l'ambiance le demande ; une seule boucle par vue. */
  function demarrerDecor(st) {
    if (!st.anim.actif || st.boucle) return;
    st.boucle = true;
    requestAnimationFrame(function pas() {
      // vue cachée (classe quittée sur l'accueil) : la boucle s'arrête ; elle repart quand la scène est reconstruite à l'affichage
      if (!st.anim.actif || !document.contains(st.renderer.domElement) || !st.renderer.domElement.getClientRects().length) { st.boucle = false; return; }
      var t = performance.now() / 1000;
      var dt = Math.min(0.05, t - (st.anim.t0 || t));
      st.anim.t0 = t;
      animerDecor(st, t, dt);
      masquer(st);
      st.renderer.render(st.scene, st.camera);
      requestAnimationFrame(pas);
    });
  }

  /** Arrêt de bus : abribus vitré, banc et poteau d'information, sur le trottoir. */
  function arretBus(scene, x, z) {
    var verre = new THREE.MeshLambertMaterial({ color: '#bfe6f5', transparent: true, opacity: 0.45 });
    boite(scene, x, 2.3, z, 2.6, 0.1, 1.4, '#3d6f9c');
    [[-1.25, -0.6], [1.25, -0.6], [-1.25, 0.6], [1.25, 0.6]].forEach(function (p) {
      boite(scene, x + p[0], 1.15, z + p[1], 0.07, 2.3, 0.07, '#4d5a66');
    });
    var fond = new THREE.Mesh(new THREE.BoxGeometry(2.4, 1.6, 0.03), verre);
    fond.position.set(x, 1.25, z - 0.6);
    scene.add(fond);
    var cote = new THREE.Mesh(new THREE.BoxGeometry(0.03, 1.6, 1.2), verre);
    cote.position.set(x - 1.2, 1.25, z);
    scene.add(cote);
    boite(scene, x, 0.45, z + 0.25, 1.8, 0.08, 0.45, '#8a5a32');
    boite(scene, x + 1.6, 1.3, z, 0.06, 2.6, 0.06, '#4d5a66');
    boite(scene, x + 1.6, 2.4, z, 0.5, 0.5, 0.06, '#f2c14e');
  }

  /** Cage de but : deux poteaux et une barre, sur le bord de la cour. */
  function but(scene, x, z) {
    boite(scene, x - 1.2, 0.7, z, 0.08, 1.4, 0.08, '#f5f7f9');
    boite(scene, x + 1.2, 0.7, z, 0.08, 1.4, 0.08, '#f5f7f9');
    boite(scene, x, 1.4, z, 2.4, 0.08, 0.08, '#f5f7f9');
  }

  function construire(st, plan) {
    var scene = new THREE.Scene(), L = plan.L, H = plan.H;
    var amb = ambianceDe(ambianceCourante), lum = amb && amb.lumiere ? amb.lumiere : 1;
    st.pick = []; st.labels = {}; st.survol = null; st.plan = plan; st.ilotSurvole = null;
    st.occluders = []; st.anim = { actif: false, arbres: [], particules: [], oiseaux: [], flaques: [], nuages: [], lumieres: [], eclair: false, vent: 0, volume: null, t0: 0 };
    pal = PALETTES[(plan.palette || 0) % PALETTES.length];
    var hemi = new THREE.HemisphereLight(amb && amb.nuit ? 0x9fb4ff : 0xfff3dc, 0x9c8068, 0.85 * lum);
    scene.add(hemi);
    st.anim.lumieres.push({ l: hemi, base: 0.85 * lum });
    var soleil = new THREE.DirectionalLight(0xffe4b8, 1.0 * lum);
    st.anim.lumieres.push({ l: soleil, base: 1.0 * lum });
    soleil.position.set(L / 2 - 9, 16, H / 2 + 7);
    soleil.target.position.set(L / 2, 0, H / 2);
    soleil.castShadow = true;
    soleil.shadow.mapSize.set(2048, 2048);
    soleil.shadow.bias = -0.0006;
    soleil.shadow.normalBias = 0.02;
    var ombre = soleil.shadow.camera, marge = Math.max(L, H) * 0.8;
    ombre.left = -marge; ombre.right = marge; ombre.top = marge; ombre.bottom = -marge; ombre.near = 1; ombre.far = 60;
    scene.add(soleil);
    scene.add(soleil.target);
    var remplissage = new THREE.DirectionalLight(0xcfe2ff, 0.3 * lum);
    st.anim.lumieres.push({ l: remplissage, base: 0.3 * lum });
    remplissage.position.set(L / 2 + 10, 8, H / 2 - 8);
    remplissage.target.position.set(L / 2, 0, H / 2);
    scene.add(remplissage);
    scene.add(remplissage.target);
    // dalle et sol
    boite(scene, L / 2, -SOCLE / 2, H / 2, L, SOCLE, H, COULEURS.socle);
    var sol = new THREE.Mesh(new THREE.PlaneGeometry(L, H), new THREE.MeshLambertMaterial({ map: texture(texSol(plan.sol), L / 4, H / 4) }));
    sol.rotation.x = -Math.PI / 2;
    sol.position.set(L / 2, 0.001, H / 2);
    sol.receiveShadow = true;
    scene.add(sol);
    st.decorActif = !!amb;
    if (amb) decor(st, scene, L, H, amb);
    murs(scene, L, H);
    if (plan.etiquette) panneauxClasse(scene, st, L, H, plan.etiquette);
    ilots3d(scene, st, plan);
    plan.objets.forEach(function (item) { meuble(scene, item, st); });
    plan.objets.forEach(function (item) { if (item.obj.type === 'place') etiquettePlace(scene, st, item); });
    liensEleves(scene, st, plan);
    mettreEnValeur(st);
    demarrerDecor(st);
    return scene;
  }

  /** Cadre la caméra : rotation (azimut), hauteur (élévation) et zoom de l'utilisateur, sans perspective. */
  function cadrer(st, plan, w, h) {
    var L = plan.L, H = plan.H, aspect = w / h;
    var az = st.azimut * Math.PI / 180 + Math.PI / 4, e = st.elev * Math.PI / 180, D = 80;
    st.camera.position.set(L / 2 + D * Math.cos(e) * Math.sin(az), D * Math.sin(e), H / 2 + D * Math.cos(e) * Math.cos(az));
    st.camera.lookAt(L / 2, 0, H / 2);
    // la salle, murs compris, est centrée dans la vue ; le cadre s'élargit s'il faut la voir en entier (écran étroit)
    st.camera.updateMatrixWorld(true);
    var min = { x: Infinity, y: Infinity }, max = { x: -Infinity, y: -Infinity };
    // la vue garde aussi les étiquettes d'îlot posées au sol autour de la salle (st.boiteIlots, calculée par ilots3d)
    var bi = st.boiteIlots, xs = bi ? [bi.x1, bi.x2] : [0, L], zs = bi ? [bi.z1, bi.z2] : [0, H];
    xs.forEach(function (x) { [0, MURS].forEach(function (y) { zs.forEach(function (z) {
      var p = new THREE.Vector3(x, y, z).applyMatrix4(st.camera.matrixWorldInverse);
      min.x = Math.min(min.x, p.x); max.x = Math.max(max.x, p.x);
      min.y = Math.min(min.y, p.y); max.y = Math.max(max.y, p.y);
    }); }); });
    var demi = Math.max(0.46 * Math.hypot(L, H), (max.x - min.x) / (2 * aspect) * 1.06, (max.y - min.y) / 2 * 1.06);
    if (st.decorActif) demi *= 2;   // le décor (bâtiments, arbres) reste visible autour de la salle
    var decalX = (min.x + max.x) / 2, decalY = (min.y + max.y) / 2;
    st.camera.left = -demi * aspect + decalX; st.camera.right = demi * aspect + decalX;
    st.camera.top = demi + decalY; st.camera.bottom = -demi + decalY;
    st.camera.zoom = st.zoom;
    st.camera.near = 0.1; st.camera.far = 400;
    st.camera.updateProjectionMatrix();
    panneauFace(st);
  }

  function pointeur(st, ev) {
    var r = st.renderer.domElement.getBoundingClientRect();
    var ndc = new THREE.Vector2(((ev.clientX - r.left) / r.width) * 2 - 1, -((ev.clientY - r.top) / r.height) * 2 + 1);
    st.ray.setFromCamera(ndc, st.camera);
    var touches = st.ray.intersectObjects(st.pick, false);
    if (touches.length) return touches[0].object.userData.placeId;
    var l = st.survol && st.labels[st.survol];
    if (l && st.ray.intersectObject(l.sGrand, false).length) return st.survol;   // la carte agrandie garde le survol
    return null;
  }

  /** Place sous le pointeur, même vide : étiquette touchée, sinon la place la plus proche du point visé au sol. */
  function placeSous(st, ev) {
    var id = pointeur(st, ev);
    if (id) return id;
    var plan = new THREE.Plane(new THREE.Vector3(0, 1, 0), -0.45), p = new THREE.Vector3();
    if (!st.ray.ray.intersectPlane(plan, p)) return null;
    var meilleur = null, dmin = 0.9;
    (st.plan && st.plan.objets || []).forEach(function (it) {
      if (it.obj.type !== 'place') return;
      var r = it.rect, d = Math.hypot(p.x - (r.x + r.w / 2), p.z - (r.y + r.h / 2));
      if (d < dmin) { dmin = d; meilleur = it.obj.id; }
    });
    return meilleur;
  }

  /** Élève glissé (page Plan de classe) : vignette qui suit le pointeur. */
  function vignetteGlisse(texte) {
    var v = document.createElement('div');
    v.className = 'glisse-eleve';
    v.textContent = texte;
    document.body.appendChild(v);
    return v;
  }

  /** Dessine la salle en 3D dans le conteneur. Glisser : tourner ; molette : zoom ; double-clic : vue d'ensemble.
   *  Avec opts.surGlisser (page Plan de classe) : glisser un élève le dépose sur une autre place (échange). */
  function rendre(conteneur, plan, opts) {
    var st = conteneur._trois;
    if (!st) {
      libererCachees();
      var renderer = new THREE.WebGLRenderer({ antialias: true, alpha: true });
      renderer.setPixelRatio(Math.min(window.devicePixelRatio || 1, 2));
      renderer.setClearColor(0x000000, 0);
      renderer.shadowMap.enabled = true;
      renderer.shadowMap.type = THREE.PCFSoftShadowMap;
      renderer.toneMapping = THREE.ACESFilmicToneMapping;
      renderer.toneMappingExposure = 1.1;
      var canvas = renderer.domElement;
      canvas.style.width = '100%';
      canvas.style.height = 'auto';
      canvas.style.display = 'block';
      canvas.style.touchAction = 'none';
      canvas.style.outline = 'none';
      canvas.tabIndex = 0;   // reçoit la touche F
      conteneur.appendChild(canvas);
      st = conteneur._trois = {
        renderer: renderer, camera: new THREE.OrthographicCamera(-1, 1, 1, -1, 0.1, 400), ray: new THREE.Raycaster(),
        azimut: 0, elev: 34, zoom: 1, angleBase: null, glisse: null, deplacement: 0,
      };
      if (conteneur._vueGardee) { Object.assign(st, conteneur._vueGardee); conteneur._vueGardee = null; }   // vue libérée puis rouverte
      canvas.addEventListener('pointerdown', function (ev) {
        st.deplacement = 0;
        canvas.setPointerCapture(ev.pointerId);
        canvas.focus({ preventScroll: true });
        var id = st.opts && st.opts.surGlisser ? pointeur(st, ev) : null;
        if (id && st.opts.peutGlisser && st.opts.peutGlisser(id)) {   // on attrape un élève, la vue ne tourne pas
          st.eleve = { de: id, x: ev.clientX, y: ev.clientY, vignette: null };
          return;
        }
        st.glisse = { x: ev.clientX, y: ev.clientY, az: st.azimut, el: st.elev };
      });
      canvas.addEventListener('pointermove', function (ev) {
        if (st.eleve) {
          var m = Math.abs(ev.clientX - st.eleve.x) + Math.abs(ev.clientY - st.eleve.y);
          st.deplacement = Math.max(st.deplacement, m);
          if (m > 5 && !st.eleve.vignette) st.eleve.vignette = vignetteGlisse(st.opts.libelle ? st.opts.libelle(st.eleve.de) : '');
          if (st.eleve.vignette) {
            st.eleve.vignette.style.left = ev.clientX + 'px';
            st.eleve.vignette.style.top = ev.clientY + 'px';
            var cible = placeSous(st, ev);
            if (cible !== st.survol) { st.survol = cible; mettreEnValeur(st); st.renderer.render(st.scene, st.camera); }
            canvas.style.cursor = 'grabbing';
          }
          return;
        }
        if (st.glisse) {
          var dx = ev.clientX - st.glisse.x, dy = ev.clientY - st.glisse.y;
          st.deplacement = Math.max(st.deplacement, Math.abs(dx) + Math.abs(dy));
          st.azimut = st.glisse.az - dx * 0.4;
          st.elev = Math.min(80, Math.max(12, st.glisse.el + dy * 0.3));
          rafraichir(conteneur);
          return;
        }
        var id = pointeur(st, ev), nIlot = id ? null : ilotSous(st, ev);
        canvas.style.cursor = id || nIlot ? 'pointer' : 'grab';
        if (survolIlot(st, nIlot) && id === st.survol) { st.renderer.render(st.scene, st.camera); return; }
        if (id === st.survol) return;
        st.survol = id;
        mettreEnValeur(st);
        st.renderer.render(st.scene, st.camera);
      });
      canvas.addEventListener('pointerup', function (ev) {
        st.glisse = null;
        if (!st.eleve) return;
        var e = st.eleve;
        st.eleve = null;
        if (e.vignette) {
          e.vignette.remove();
          var sous = document.elementFromPoint(ev.clientX, ev.clientY);
          if (sous && !canvas.contains(sous) && st.opts.surLacherAilleurs) { st.opts.surLacherAilleurs(e.de, sous); return; }   // hors de la salle
          var cible = placeSous(st, ev);
          if (cible && cible !== e.de) st.opts.surGlisser(e.de, cible);
        }
      });
      canvas.addEventListener('pointerleave', function () {
        survolIlot(st, null);
        st.survol = null;
        mettreEnValeur(st);
        st.renderer.render(st.scene, st.camera);
      });
      canvas.addEventListener('wheel', function (ev) {
        ev.preventDefault();
        st.zoom = Math.min(8, Math.max(0.6, st.zoom * Math.exp(-ev.deltaY * 0.0015)));
        rafraichir(conteneur);
      }, { passive: false });
      canvas.addEventListener('dblclick', function () {
        clearTimeout(st.tClic);
        if (st.opts && st.opts.immediat && st.opts.immediat()) return;   // appel, observation : chaque clic compte
        recentrer(conteneur);
      });
      canvas.addEventListener('click', function (ev) {
        clearTimeout(st.tClic);
        if (st.deplacement > 5) return;   // un glissement n'est pas un clic
        var n = ilotSous(st, ev);
        if (n) { st.opts.surIlot(n); return; }
        var id = st.opts && st.opts.surGlisser ? placeSous(st, ev) : pointeur(st, ev);   // plan de classe : les places vides aussi
        if (id && st.opts && st.opts.surClic && st.opts.immediat && st.opts.immediat()) { st.opts.surClic(id); return; }   // appel, observation : tout de suite
        // le clic attend la fin d'un éventuel double-clic, qui recentre la vue au lieu d'ouvrir la fiche
        if (id && st.opts && st.opts.surClic) st.tClic = setTimeout(function () { st.opts.surClic(id); }, 250);
      });
      canvas.addEventListener('keydown', function (ev) {
        if (ev.key === 'f' || ev.key === 'F') { ev.preventDefault(); recentrer(conteneur); }
      });
    }
    st.opts = opts || {};
    st.plan = plan;
    // un nouveau réglage d'angle (curseur) remet la vue sur cet angle
    if (st.angleBase !== plan.angle) { st.angleBase = plan.angle; st.azimut = plan.angle || 0; }
    viderScene(st.scene);   // l'ancienne scène libère sa mémoire graphique
    st.scene = construire(st, plan);
    rafraichir(conteneur);
  }

  /** Libère la mémoire graphique d'une scène (géométries, matériaux, textures) avant d'en construire une autre. */
  function viderScene(scene) {
    if (!scene) return;
    scene.traverse(function (o) {
      if (o.geometry) o.geometry.dispose();
      (o.material ? [].concat(o.material) : []).forEach(function (m) {
        Object.keys(m).forEach(function (k) { if (m[k] && m[k].isTexture) m[k].dispose(); });
        m.dispose();
      });
    });
  }

  /** Le navigateur n'ouvre qu'une quinzaine de vues 3D à la fois : au-delà de VUES_MAX, les vues cachées vues il y a le plus
   *  longtemps sont fermées (leur angle et leur zoom sont gardés, elles se rouvrent quand on les montre). */
  var VUES_MAX = 6;
  function libererCachees() {
    var vues = Array.prototype.filter.call(document.querySelectorAll('.plan-trois'), function (c) { return c._trois; });
    var cachees = vues.filter(function (c) { return !c.getClientRects().length; })
      .sort(function (a, b) { return (a._trois.vu || 0) - (b._trois.vu || 0); });
    for (var n = vues.length; n >= VUES_MAX && cachees.length; n--) liberer(cachees.shift());
  }
  function liberer(conteneur) {
    var st = conteneur._trois;
    if (!st) return;
    if (st.animation) cancelAnimationFrame(st.animation);
    st.anim && (st.anim.actif = false);
    viderScene(st.scene);
    st.renderer.dispose();
    st.renderer.forceContextLoss();
    st.renderer.domElement.remove();
    conteneur._vueGardee = { azimut: st.azimut, elev: st.elev, zoom: st.zoom, angleBase: st.angleBase };
    conteneur._trois = null;
  }

  /** Recentre la salle : vue d'origine (zoom, angle, hauteur), cadrée au centre. Touche F ou double-clic. */
  function recentrer(conteneur) {
    var st = conteneur._trois;
    st.zoom = 1; st.azimut = st.angleBase; st.elev = 34;
    rafraichir(conteneur);
  }

  /** Redessine avec la taille actuelle du conteneur et la caméra courante. */
  function rafraichir(conteneur) {
    var st = conteneur._trois;
    var w = Math.max(320, conteneur.clientWidth || 640);
    // tableau de bord (plan-pleine) : la vue remplit le cadre ; ailleurs, un format fixe
    var pleine = conteneur.classList.contains('plan-pleine') && conteneur.clientHeight > 0;
    var h = pleine ? Math.max(240, conteneur.clientHeight) : Math.round(w * 0.62);
    st.renderer.setSize(w, h, false);
    var canvas = st.renderer.domElement;
    canvas.style.width = pleine ? w + 'px' : '100%';
    canvas.style.height = pleine ? h + 'px' : 'auto';
    canvas.style.position = pleine ? 'absolute' : '';
    cadrer(st, st.plan, w, h);
    placerIlots(st);
    masquer(st);
    st.renderer.render(st.scene, st.camera);
    st.vu = performance.now();
  }

  // la salle suit la taille de la fenêtre
  window.addEventListener('resize', function () {
    document.querySelectorAll('.plan-trois').forEach(function (c) { if (c._trois) rafraichir(c); });
  });

  /** Change l'ambiance de toutes les vues 3D ouvertes (saison, météo) et les redessine. 'neutre' retire le décor. */
  function ambiance(nom) {
    ambianceCourante = nom || 'neutre';
    document.querySelectorAll('.plan-trois').forEach(function (c) {
      var st = c._trois;
      if (!st || !st.plan) return;
      viderScene(st.scene);
      st.scene = construire(st, st.plan);
      rafraichir(c);
    });
  }

  return { rendre: rendre, ambiance: ambiance };
})();
