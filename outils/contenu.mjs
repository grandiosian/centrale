/* Contrôle du contenu d'un atelier avant sa publication : réponses, barème, compétences, corrigés, renvois aux ressources.
   Deux formats : atelier TechnoStudio (<id>.json) et fiche papier FicheStudio (.fstudio). Ne lit que l'atelier, n'écrit rien.
   Un constat : { gravite: erreur|attention|info, sujet: feuille, message } (mêmes règles que lib/controle.php). */

const texte = (v) => String(v ?? "").replace(/[*`]/g, "").replace(/\s+/g, " ").trim();
const court = (t, n = 60) => (t.length > n ? t.slice(0, n - 1).trimEnd() + "…" : t);
const nombre = (t) => Number(String(t).replace(",", "."));
const fr = (n) => String(Math.round(n * 100) / 100).replace(".", ",");
const ensemble = (l) => [...new Set(l)];
const BROUILLON = /\b(lorem ipsum|todo|xxx+|à compléter plus tard|texte à venir)\b/i;

/** « ressource 4 », « ressources 9 et 10 », « ressources 1 à 3 » : numéros cités. */
export function ressourcesCitees(t) {
  const res = [];
  for (const m of texte(t).matchAll(/ressources?\s+(?:n°\s*)?(\d+(?:\s*(?:,|et|ou|à|-|–)\s*\d+)*)(?![\d.,]*\s*(?:min|%))/gi)) {
    const p = m[1].split(/\s*(,|et|ou|à|-|–)\s*/);
    for (let i = 0; i < p.length; i += 2) {
      const n = Number(p[i]);
      if (i && /à|-|–/.test(p[i - 1])) for (let k = res.at(-1) + 1; k < n && k < 60; k++) res.push(k);
      res.push(n);
    }
  }
  return ensemble(res);
}

/* ---------- Atelier TechnoStudio ---------- */

const EXERCICES = new Set(["qcm", "vraifaux", "cloze", "numeric", "match", "order", "sort", "table", "boxes", "chain", "label", "bits", "graph", "draw", "barre",
  "mindmap", "procedure", "questions", "report", "circuit", "blocks", "mblock", "robot", "code"]);
const SANS_COMPETENCE = new Set(["procedure", "report"]);
const reponseVide = (a) => (Array.isArray(a) ? !a.some((x) => texte(x)) : !texte(a));
const caseReponse = (c) => c && typeof c === "object" && "a" in c;

/** Ce qui manque à un exercice pour être corrigé : [gravité, message]. */
function reponses(b) {
  const r = [], err = (m) => r.push(["erreur", m]), att = (m) => r.push(["attention", m]);
  const liste = (v) => (Array.isArray(v) ? v : []);
  switch (b.type) {
    case "qcm": {
      const justes = liste(b.options).filter((o) => o.correct).length;
      if (!justes) err("aucune bonne réponse n'est cochée");
      else if (justes > 1 && !b.multiple) err(`${justes} bonnes réponses, mais l'élève ne peut en cocher qu'une`);
      else if (justes === liste(b.options).length) att("toutes les réponses sont justes");
      if (ensemble(liste(b.options).map((o) => texte(o.text))).length < liste(b.options).length) att("deux réponses identiques");
      break;
    }
    case "vraifaux": if (liste(b.items).some((i) => typeof i.v !== "boolean")) err("vrai ou faux non indiqué"); break;
    case "cloze": {
      const trous = [...String(b.text ?? "").matchAll(/\[\[([\s\S]*?)\]\]/g)];
      if (!trous.length) err("aucun trou [[…]] dans le texte");
      if (trous.some((t) => !texte(t[1].replace(/^!/, "").split("|")[0]))) err("un trou n'a pas de réponse");
      break;
    }
    case "numeric": if (typeof b.answer !== "number" || Number.isNaN(b.answer)) err("pas de réponse"); break;
    case "questions": {
      const sans = liste(b.items).filter((i) => typeof i === "string" || !texte(i.corr)).length;
      if (sans) att(liste(b.items).length === 1 ? "pas de corrigé" : `${sans} question${sans > 1 ? "s" : ""} sur ${liste(b.items).length} sans corrigé`);
      break;
    }
    case "table": case "boxes": {
      const cases = (b.type === "table" ? liste(b.rows).flat() : liste(b.items).flatMap((i) => [i.top, i.bottom])).filter(caseReponse);
      const coches = b.type === "table" ? liste(b.rows).map((l) => liste(l).filter((c) => c && typeof c === "object" && "check" in c)).filter((l) => l.length) : [];
      if (!cases.length && !coches.length) att("aucune case à compléter");
      const sans = coches.filter((l) => !l.some((c) => c.check)).length;
      if (sans) r.push(["info", `${sans} ligne${sans > 1 ? "s" : ""} sans case juste à cocher`]);
      if (cases.some((c) => reponseVide(c.a))) att("une case à compléter n'a pas de réponse");
      const hors = cases.find((c) => Array.isArray(c.choices) && !reponseVide(c.a) && !c.choices.some((x) => [c.a].flat().flatMap((a) => [a, ...String(a).split("|")]).map(texte).includes(texte(x))));
      if (hors) err(`la réponse « ${court(texte(hors.a), 40)} » n'est pas dans la liste de choix`);
      break;
    }
    case "label": if (!liste(b.points).length) err("aucun point à légender"); else if (b.points.some((p) => reponseVide(p.answer))) err("un point n'a pas de réponse"); break;
    case "match": if (liste(b.pairs).some((p) => p.some((x) => !texte(x)))) err("une paire est incomplète"); break;
    case "sort": if (liste(b.categories).some((c) => !liste(c.items).length)) att("une catégorie est vide"); break;
    case "barre": {
      const somme = liste(b.couleurs).reduce((n, c) => n + (c.valeur || 0), 0);
      if (b.total && Math.abs(somme - b.total) > 1e-6) err(`les parties font ${fr(somme)} au lieu de ${fr(b.total)}`);
      break;
    }
    case "draw": if (!texte(b.corr)) r.push(["info", "dessin sans corrigé écrit"]); break;
    case "mblock": case "blocks": if (!liste(b.tests).length && !b.demo) att("aucun test : le programme de l'élève n'est pas vérifié"); break;
    case "robot": case "code": if (!liste(b.expect).length && !b.demo) att("rien n'est attendu dans le programme : il n'est pas vérifié"); break;
  }
  return r;
}

export function controlerAtelier(w) {
  const res = [], dire = (gravite, sujet, message) => res.push({ gravite, sujet, message });
  const FICHE = "Fiche pédagogique", feuilles = Array.isArray(w.steps) ? w.steps : [];
  if (!feuilles.length) dire("erreur", FICHE, "Aucune feuille.");
  for (const [k, nom] of [["title", "titre"], ["niveau", "niveau"], ["duration", "durée"], ["problematique", "problématique"]]) if (!w[k]) dire(k === "title" ? "erreur" : "attention", FICHE, `Pas de ${nom}.`);

  const fiche = new Map();   // pastille => { relie, servie }
  for (const c of w.competences ?? []) {
    if (typeof c === "string") continue;
    for (const s of c.sub?.length ? c.sub : [c]) if (s.code) fiche.set(s.code, { relie: [s.ref ?? c.ref ?? []].flat().length > 0, servie: false });
  }
  for (const [code, s] of fiche) if (!s.relie) dire("attention", FICHE, `La compétence ${code} n'est pas reliée au référentiel : la Centrale ne la recevra pas.`);

  const ids = new Set(), ressources = new Set(), baremes = new Map();
  for (const s of feuilles) for (const b of s.blocks ?? []) if (b.type === "ressource") for (const n of String(b.num ?? "").match(/\d+/g) ?? []) ressources.add(Number(n));
  for (const s of feuilles) {
    const nom = texte(s.title) || "Feuille sans titre", blocs = s.blocks ?? [], exos = blocs.filter((b) => EXERCICES.has(b.type));
    if (!blocs.length) dire("attention", nom, "Feuille vide.");
    const sansComp = [], sansAlt = blocs.filter((b) => b.type === "image" && !texte(b.alt) && !texte(b.caption)).length;
    for (const b of blocs) {
      const ou = b.num ? `Question ${b.num}` : `« ${court(texte(b.question ?? b.title ?? b.type), 45)} »`;
      if (b.id) { if (ids.has(b.id)) dire("erreur", nom, `${ou} : l'identifiant « ${b.id} » est déjà pris par un autre bloc.`); ids.add(b.id); }
      if (EXERCICES.has(b.type)) {
        for (const [g, m] of reponses(b)) dire(g, nom, `${ou} : ${m}.`);
        for (const c of [b.comp ?? []].flat()) { if (fiche.has(c)) fiche.get(c).servie = true; else dire("erreur", nom, `${ou} : la compétence ${c} n'est pas dans la fiche.`); }
        if (fiche.size && ![b.comp ?? []].flat().length && !SANS_COMPETENCE.has(b.type) && !b.demo) sansComp.push(b.num || b.id);
      }
      const dit = JSON.stringify(b, (k, v) => (["src", "bg", "svg", "start", "solution", "program", "pages"].includes(k) ? undefined : v));
      if (BROUILLON.test(dit)) dire("attention", nom, `${ou} : un texte provisoire est resté.`);
      const absentes = ressources.size ? ressourcesCitees(dit).filter((n) => !ressources.has(n)) : [];
      if (absentes.length) dire("attention", nom, `${ou} : renvoie à la ressource ${absentes.join(", ")}, qui n'existe pas.`);
    }
    if (sansComp.length && s.kind !== "synthese") dire("info", nom, `Sans compétence : ${sansComp.join(", ")}.`);
    if (sansAlt) dire("info", nom, `${sansAlt} image${sansAlt > 1 ? "s" : ""} sans description (élèves qui utilisent un lecteur d'écran).`);
    if (s.kind === "evaluation") {
      const g = s.segpa ? "Évaluation SEGPA" : "Évaluation", t = baremes.get(g) ?? { total: 0, bonus: 0, sans: [] };
      for (const b of exos) {
        if (typeof b.bareme !== "number") { if (!/bonus/i.test(`${b.title} ${b.question}`)) t.sans.push(b.num || b.id); }
        else if (b.bonus) t.bonus += b.bareme; else t.total += b.bareme;
      }
      baremes.set(g, t);
    }
  }
  for (const [code, s] of fiche) if (!s.servie) dire("info", FICHE, `La compétence ${code} n'est travaillée par aucune question.`);
  const annonce = nombre(/\/\s?(\d+(?:,\d+)?)/.exec(texte(w.evaluation))?.[1] ?? NaN);
  for (const [g, t] of baremes) {
    if (!t.total) { dire("attention", g, "Pas de barème."); continue; }
    if (t.sans.length) dire("attention", g, `Sans points : question ${t.sans.join(", ")}.`);
    if (!Number.isNaN(annonce) && Math.abs(annonce - t.total) > 1e-6) dire("erreur", g, `Le barème fait ${fr(t.total)} points, la fiche annonce /${fr(annonce)}.`);
    else dire("info", g, `Barème : ${fr(t.total)} points${t.bonus ? ` et ${fr(t.bonus)} de bonus` : ""}.`);
  }
  for (const [k, nom] of [["synthese", "feuille de synthèse"], ["evaluation", "feuille d'évaluation"]]) if (feuilles.length && !feuilles.some((s) => s.kind === k)) dire("info", FICHE, `Pas de ${nom}.`);
  return res;
}

/* ---------- Fiche papier FicheStudio ---------- */

const estCorrige = (n) => n.type === "group" && /(_|\s|^)corr(ig[ée])?(_|\s|$)/i.test(n.name ?? "");   // isCorrection (FicheStudio, model.ts)
const estComp = (n) => n.type === "group" && /_comp$/i.test(n.name ?? "");
const ecrit = (n) => (n.paragraphs ?? []).map((p) => (p.runs ?? []).map((r) => r.text ?? "").join("")).join("\n");

/** Textes de la feuille (visibles), corrigés et pastilles à part. */
function lireFeuille(page) {
  const f = { eleve: [], corrige: 0, corrigeVisible: false, aCorrige: false, comp: [] };
  const voir = (noeuds, ou, visible) => {
    for (const n of noeuds ?? []) {
      const corr = ou !== "corr" && estCorrige(n), v = visible && n.visible !== false;
      if (corr) { f.aCorrige = true; f.corrigeVisible ||= v; f.corrige += (n.children ?? []).length; continue; }
      if (ou === "eleve" && estComp(n)) { voir(n.children, "comp", true); continue; }
      if (ou === "eleve" && n.step) { f.aCorrige = true; f.corrige++; continue; }   // objet marqué « étape »
      if (n.type === "text" && v) (ou === "comp" ? f.comp : f.eleve).push(ecrit(n));
      if (n.type === "group") voir(n.children, ou, v);
    }
  };
  voir(page.layers, "eleve", true);
  return f;
}

export function controlerFiche(doc) {
  const res = [], dire = (gravite, sujet, message) => res.push({ gravite, sujet, message });
  const pages = (doc.pages ?? []).map((p, i) => ({ nom: p.name || `Feuille ${i + 1}`, ...lireFeuille(p) }));
  const code = (p) => /(?:^|_)(SEGPA_)?(P|R|S|E|EVAL)(\d*)$/i.exec(p.nom);
  const genre = (p) => { const m = code(p); return m ? (m[2].toUpperCase()[0] + (m[1] ? "s" : "")) : ""; };
  // Un titre « Ressource 4 » ou « Ressources 1 à 3 » dans une feuille R (ou annexe) déclare la ressource
  const ressources = new Set(pages.filter((p) => genre(p)[0] === "R").flatMap((p) => [...p.eleve.flatMap(ressourcesCitees), ...(code(p)[3] ? [Number(code(p)[3])] : [])]));
  const noms = new Set();
  const evaluations = [];
  for (const p of pages) {
    const g = genre(p), tout = p.eleve.join("\n");
    if (noms.has(p.nom)) dire("erreur", p.nom, "Deux feuilles portent ce nom : l'avancement de la correction les confondra.");
    noms.add(p.nom);
    if (!tout.trim()) { dire("info", p.nom, "Feuille sans texte."); continue; }
    if (/^[PSE]/.test(g)) {
      if (!p.aCorrige) dire("attention", p.nom, "Pas de corrigé.");
      else if (!p.corrige) dire("attention", p.nom, "Le calque de corrigé est vide.");
      if (p.corrigeVisible) dire("info", p.nom, "Le corrigé est affiché : masquez-le avant d'imprimer « tel qu'affiché ».");
    }
    if (/^[PE]/.test(g) && !p.comp.some((t) => /T\d/.test(t)) && !/\bT\dC\d/.test(tout)) dire("info", p.nom, "Pas de pastille de compétence.");
    if (BROUILLON.test(tout)) dire("attention", p.nom, "Un texte provisoire est resté.");
    const absentes = ressources.size ? ressourcesCitees(tout).filter((n) => !ressources.has(n)) : [];
    if (absentes.length) dire("attention", p.nom, `Renvoie à la ressource ${absentes.join(", ")}, introuvable dans l'atelier.`);
    if (g[0] === "E") {   // « /2 » seul : une question ; « …… / 20 » : la note, qui ouvre une nouvelle évaluation ; « Partie A /7 » : un sous-total
      const lignes = p.eleve.flatMap((t) => t.split("\n")).map((t) => t.trim());
      const points = lignes.flatMap((t) => /^\/\s?(\d+(?:[.,]\d+)?)$/.exec(t)?.[1] ?? []).map(nombre);
      const notes = lignes.flatMap((t) => /(?:…|\.{2,}|_{2,})\s*\/\s?(\d+)(?!\d)/.exec(t)?.[1] ?? []).map(nombre);
      let t = evaluations.at(-1);
      if (!t || t.g !== g || notes.length) evaluations.push(t = { g, feuilles: [], points: [], notes });
      t.points.push(...points); t.feuilles.push(p.nom);
    }
  }
  for (const t of evaluations) {
    const haut = Math.max(0, ...t.points), autres = t.points.reduce((x, y) => x + y, 0) - haut;
    if (!t.notes.length && haut >= 10 && Math.abs(autres - haut) < 1e-6) { t.notes = [haut]; t.points.splice(t.points.indexOf(haut), 1); }   // note écrite « /20 » sans pointillés
    const sujet = t.feuilles.join(" + "), somme = t.points.reduce((a, b) => a + b, 0), egal = (n) => Math.abs(n - somme) < 1e-6;
    if (!t.points.length) dire("attention", sujet, "Pas de points trouvés à côté des questions (« /2 »).");
    else if (!t.notes.length) dire("info", sujet, `Barème : ${fr(somme)} points, sans note écrite en haut (« …… / 20 »).`);
    else if (!egal(Math.max(...t.notes)) && !egal(t.notes.reduce((a, b) => a + b, 0))) dire("attention", sujet, `Les points des questions font ${fr(somme)}, la note est sur ${t.notes.map(fr).join(" + ")}.`);
    else dire("info", sujet, `Barème : ${fr(somme)} points.`);
  }
  return res;
}
