#!/usr/bin/env node
/* Lire et contrôler la Centrale depuis un terminal, et modifier le Calendrier des ateliers. Jamais de données d'élèves.
   Aide : node outils/centrale.mjs aide       (Node 18 ou plus, aucune installation)

   Données : api/lecture.php (lib/controle.php). Clé de lecture, dans cet ordre : variable CENTRALE_CLE, puis fichier
   ~/.config/centrale/cle ; sans clé, la demande part telle quelle (un environnement Claude peut l'ajouter lui-même).
   Modifications : api/calendrier.php (lib/modifier_calendrier.php), avec une autre clé : CENTRALE_CLE_CALENDRIER ou
   ~/.config/centrale/cle-calendrier. Sans --confirmer, rien n'est enregistré. */
import { existsSync, readFileSync } from "node:fs";
import { homedir } from "node:os";
import { join } from "node:path";
import { spawnSync } from "node:child_process";
import { controlerAtelier, controlerFiche } from "./contenu.mjs";

const AIDE = `Centrale : lire, contrôler, et modifier le calendrier.

Lire et contrôler (ne modifie rien)

  classes [niveau]            atelier en cours de chaque classe            classes 5
  calendrier <classe>         ateliers d'une classe, dates et avancement   calendrier 5SIM
  comparer <niveau|classe>    ateliers en cours et calendriers côte à côte comparer 5SIM
  correction [niveau|classe]  où en est la correction sur papier (repères)  correction 5
  ateliers [mots]             catalogue, filtré par mots                   ateliers netsim
  atelier <mots>              détail d'un atelier et classes où il sert    atelier radar
  documents [mots]            fiches papier rangées sur la Centrale
  controler [quoi]            ce qui cloche : calendrier, ateliers, images (tout par défaut)
  version                     version en ligne et copies des applications
  relire [atelier|fiche|fichier]  contenu avant publication : réponses, barème, compétences, corrigés, ressources citées
                              relire radar · relire mon-atelier.json · relire AT_Test.fstudio · sans rien : tout

Modifier le calendrier (montre un aperçu ; rien n'est enregistré sans --confirmer)
  ajouter <atelier[:séances]>…   à la suite du calendrier           ajouter radar-recul-robot-mbot:6 --classes 4
  retirer <atelier>              enlève l'atelier du calendrier     retirer radar-recul-robot-mbot --classes 4A
  modifier <atelier>             change la date ou les séances      modifier radar-recul-robot-mbot --classes 4A --date 2027-03-01
  annuler                        remet le calendrier d'avant la dernière modification
  --classes 5A,5B ou 5 (vraies classes du niveau) · --debut AAAA-MM-JJ (pas avant) · --date · --seances N
  --confirmer <code>             enregistre l'aperçu qui porte ce code

Options : --json (données brutes) · --tout (montre aussi les remarques « info », les classes fictives et les ateliers retirés)
Adresse : CENTRALE_URL (https://technoversailles.alwaysdata.net par défaut)
Clé     : CENTRALE_CLE, ou le fichier ~/.config/centrale/cle (à créer dans Réglages → Clé de lecture)
          CENTRALE_CLE_CALENDRIER, ou ~/.config/centrale/cle-calendrier, pour modifier (Réglages → Clé du calendrier)
« controler » finit avec le code 1 s'il y a au moins une erreur, 2 si la lecture a échoué.`;

// Derrière un proxy, fetch ne le suit que si Node est lancé avec cette variable
if ((process.env.HTTPS_PROXY || process.env.https_proxy) && !process.env.NODE_USE_ENV_PROXY) {
  const r = spawnSync(process.execPath, [...(parseInt(process.versions.node) >= 22 ? ["--disable-warning=UNDICI-EHPA"] : []), ...process.argv.slice(1)], { stdio: "inherit", env: { ...process.env, NODE_USE_ENV_PROXY: "1" } });
  process.exit(r.status ?? 2);
}

const args = process.argv.slice(2), valeurs = {};
for (const nom of ["classes", "debut", "date", "seances", "confirmer"]) {   // --nom valeur ou --nom=valeur
  const i = args.findIndex((a) => a === "--" + nom || a.startsWith(`--${nom}=`));
  if (i < 0) continue;
  const [a] = args.splice(i, 1);
  valeurs[nom] = a.includes("=") ? a.slice(a.indexOf("=") + 1) : args[i]?.startsWith("--") ? "" : (args.splice(i, 1)[0] ?? "");
  if (!valeurs[nom]) { console.error(`--${nom} attend une valeur.`); process.exit(2); }
}
const options = new Set(args.filter((a) => a.startsWith("--")));
for (const o of options) if (!["--tout", "--json", "--help"].includes(o)) { console.error(`Option inconnue : ${o}`); process.exit(2); }
const [commande = "aide", ...mots] = args.filter((a) => !a.startsWith("--"));
const TOUT = options.has("--tout"), JSON_BRUT = options.has("--json");
const BASE = (process.env.CENTRALE_URL || "https://technoversailles.alwaysdata.net").replace(/\/+$/, "");

class Arret extends Error {}
const arreter = (m) => { throw new Arret(m); };

function cle(variable, fichier) {
  if (process.env[variable]) return process.env[variable].trim();
  try { return readFileSync(join(homedir(), ".config", "centrale", fichier), "utf8").trim(); } catch { return ""; }
}
const lire = (demande) => appeler("lecture.php?" + demande, "X-Cle-Lecture", cle("CENTRALE_CLE", "cle"));
const ecrire = (corps) => appeler("calendrier.php", "X-Cle-Calendrier", cle("CENTRALE_CLE_CALENDRIER", "cle-calendrier"), corps);
async function appeler(chemin, entete, k, corps) {
  const u = new URL(BASE + "/api/" + chemin);
  if (k && u.protocol !== "https:" && !["localhost", "127.0.0.1"].includes(u.hostname)) arreter("La clé ne part qu'en https.");
  let r;
  try { r = await fetch(u, { headers: { ...(k && { [entete]: k }), ...(corps && { "Content-Type": "application/json" }) }, redirect: "error", ...(corps && { method: "POST", body: JSON.stringify(corps) }) }); }
  catch (e) { arreter(`${BASE} ne répond pas (${e.cause?.message ?? e.message}).`); }
  const j = await r.json().catch(() => null);
  if (!j?.ok) arreter(j?.erreur ?? `Réponse inattendue de ${BASE} (${r.status}).`);
  return j;
}

/* ---------- Affichage ---------- */
const couleur = process.stdout.isTTY && !process.env.NO_COLOR;
const c = (n, t) => (couleur ? `\x1b[${n}m${t}\x1b[0m` : t);
const gras = (t) => c(1, t), gris = (t) => c(90, t);
const dire = (...l) => console.log(...l);
const jour = (d) => (d ? d.split("-").reverse().join("/") : "sans date");
const pluriel = (n, m) => `${n} ${m}${n > 1 ? "s" : ""}`;
const plat = (t) => String(t).normalize("NFD").replace(/\p{M}/gu, "").toLowerCase();
const contient = (texte, liste) => liste.every((m) => plat(texte).includes(plat(m)));
const SOURCES = { calendrier: "", niveau: "comme son niveau", parcours: "d'après son parcours", plateforme: "d'après le travail des élèves" };
const suivi = (s) => (s ? `${s.commences}/${s.eleves} commencé, ${s.finis} fini, ${s.taux} %` : "");
const largeur = (t) => [...t].length;
function tableau(lignes) {
  const max = [];
  for (const l of lignes) l.forEach((x, i) => { max[i] = Math.max(max[i] ?? 0, largeur(x)); });
  lignes.forEach((l, n) => {
    const t = l.map((x, i) => (i === l.length - 1 ? x : x + " ".repeat(max[i] - largeur(x)))).join("  ").trimEnd();
    dire("  " + (n ? t : gris(t)));
  });
}
const fiche = (f) => (!f ? "" : f.doc + (f.present ? "" : " (ABSENTE)") + (f.devine ? " (devinée)" : ""));
const etatDate = (r, courant, date) => (r.cle === courant ? "en cours" : !r.ouvre_le ? "pas daté" : r.ouvre_le > date ? "à venir" : "passé");

const niveauDe = (m) => /^([3-6])\s*(e|è|eme|ème)?$/i.exec(m ?? "")?.[1];
function classeDe(etat, m) {
  if (!m) arreter("Précisez une classe : " + etat.classes.map((x) => x.nom).join(", "));
  const exacte = etat.classes.filter((x) => plat(x.nom) === plat(m));
  const l = exacte.length ? exacte : etat.classes.filter((x) => plat(x.nom).startsWith(plat(m)));
  if (l.length !== 1) arreter(`${l.length ? "Plusieurs classes" : "Aucune classe"} pour « ${m} » : ${(l.length ? l : etat.classes).map((x) => x.nom).join(", ")}`);
  return l[0];
}

/* ---------- Modifier le calendrier ---------- */
function classesChoisies(etat) {
  const l = (valeurs.classes ?? arreter("Précisez les classes : --classes 5A,5B ou --classes 5")).split(",").map((x) => x.trim()).filter(Boolean).flatMap((m) => {
    const n = niveauDe(m);
    return n ? etat.classes.filter((x) => x.niveau === n && !x.fictive) : [classeDe(etat, m)];
  });
  return l.length ? [...new Set(l.map((x) => x.nom))] : arreter("Aucune classe ne correspond.");
}
function atelierChoisi(etat, mot) {
  const cles = new Map([...etat.classes.flatMap((x) => x.calendrier), ...etat.ateliers.filter((a) => a.etat === "actif")].map((a) => [a.cle, a.titre]));
  if (mot.includes("|")) return mot;
  const exact = [...cles].filter(([k]) => k.split("|")[1] === mot);
  const l = exact.length ? exact : [...cles].filter(([k, t]) => contient(`${k} ${t}`, mot.split(/\s+/)));
  return l.length === 1 ? l[0][0] : arreter(l.length ? `« ${mot} » : ${l.length} ateliers possibles\n` + l.map(([k, t]) => `  ${k}  ${t}`).join("\n") : `Aucun atelier pour « ${mot} ».`);
}
const entier = (t) => (/^\d+$/.test(t) ? Number(t) : arreter(`Nombre de séances attendu : ${t}`));
async function modifierCalendrier(action) {
  const demande = { action };
  if (action !== "annuler") {
    if (!mots.length) arreter("Précisez un atelier.");
    const e = await lire("etat");
    demande.classes = classesChoisies(e);
    if (action === "ajouter") {
      demande.ateliers = mots.map((m) => { const [, a, n] = /^(.*?)(?::(\d+))?$/.exec(m); return { cle: atelierChoisi(e, a), ...(n && { seances: entier(n) }) }; });
      if (valeurs.debut) demande.debut = valeurs.debut;
    } else {
      demande.atelier = atelierChoisi(e, mots.join(" "));
      if (action === "modifier") {
        if (valeurs.date) demande.ouvre_le = valeurs.date;
        if (valeurs.seances) demande.seances = entier(valeurs.seances);
      }
    }
  }
  const r = await ecrire({ demande, ...(valeurs.confirmer && { confirmer: valeurs.confirmer }) });
  return [r, () => {
    dire(gras(r.enregistre ? "Enregistré" : "Aperçu : rien n'est enregistré"));
    for (const x of r.classes) {
      dire("\n" + gras(x.nom));
      const avant = new Map(x.avant.map((l) => [l.cle, l])), apres = new Map(x.apres.map((l) => [l.cle, l]));
      const quand = (l) => `${jour(l.ouvre_le)}, ${pluriel(l.seances, "séance")}`;
      const lignes = [...x.apres.map((l) => {
        const v = avant.get(l.cle), change = v && quand(v) !== quand(l);
        return [!v ? "+" : change ? "~" : " ", jour(l.ouvre_le), String(l.seances), l.titre + (change ? gris(`  (avant : ${quand(v)})`) : "")];
      }), ...x.avant.filter((l) => !apres.has(l.cle)).map((l) => ["-", jour(l.ouvre_le), String(l.seances), l.titre])];
      if (lignes.length) tableau([["", "ouvre le", "séances", "atelier"], ...lignes]); else dire("  Calendrier vide.");
      x.remarques.forEach((m) => dire(c(33, "  ! " + m)));
    }
    dire(gris(r.enregistre ? (action === "annuler" ? "" : "\nPour revenir en arrière : annuler") : `\nPour enregistrer : la même commande avec --confirmer ${r.empreinte}`));
  }];
}

/* ---------- Commandes ---------- */
const montrerClasses = (l) => tableau([["classe", "établissement", "élèves", "atelier en cours", "", "avancement"], ...l.map((x) => [
  x.nom, x.etablissement || "-", String(x.eleves), x.en_cours?.titre ?? "aucun", SOURCES[x.en_cours?.source] ?? "", suivi(x.en_cours?.suivi)])]);

const COMMANDES = {
  ajouter: () => modifierCalendrier("ajouter"),
  retirer: () => modifierCalendrier("retirer"),
  modifier: () => modifierCalendrier("modifier"),
  annuler: () => modifierCalendrier("annuler"),
  async classes() {
    const e = await lire("etat"), n = niveauDe(mots[0]);
    const l = e.classes.filter((x) => (!mots.length || (n ? x.niveau === n : plat(x.nom).startsWith(plat(mots[0])))) && (TOUT || mots.length || !x.fictive));
    return [l, () => { dire(gras(`Classes au ${jour(e.date)}`)); montrerClasses(l); }];
  },
  async calendrier() {
    const e = await lire("etat"), x = classeDe(e, mots[0]);
    const k = e.constats.filter((z) => z.domaine === "calendrier" && z.sujet === x.nom);
    return [{ ...x, constats: k }, () => {
      dire(gras(`${x.nom} · ${x.etablissement || "sans établissement"} · ${pluriel(x.eleves, "élève")} · ${x.cours ? `${x.cours} cours à l'emploi du temps` : "sans emploi du temps"}`));
      dire(`En cours : ${x.en_cours ? `${x.en_cours.titre}${SOURCES[x.en_cours.source] ? ` (${SOURCES[x.en_cours.source]})` : ""}` : "aucun atelier"}`);
      if (x.calendrier.length) tableau([["ouvre le", "jusqu'au", "séances", "état", "atelier", "avancement", "fiche papier"], ...x.calendrier.map((r) => [
        jour(r.ouvre_le) + (r.date_fixe ? " *" : ""), r.jusqu_au ? jour(r.jusqu_au) : "-", String(r.seances), etatDate(r, x.en_cours?.cle, e.date) + (r.revision ? ", révision" : ""), r.titre, suivi(r.suivi), fiche(r.fiche)])]);
      else dire("  Pas de calendrier.");
      if (x.calendrier.some((r) => r.date_fixe)) dire(gris("  * date fixée à la main"));
      montrerConstats(k, true);
    }];
  },
  async comparer() {
    const e = await lire("etat"), n = niveauDe(mots[0]) ?? (classeDe(e, mots[0]).niveau || arreter("Cette classe n'a pas de niveau dans son nom."));
    const l = e.classes.filter((x) => x.niveau === n && !x.acces_libre);
    const k = e.constats.filter((z) => z.domaine === "calendrier" && l.some((x) => x.nom === z.sujet));
    return [{ niveau: n, classes: l, constats: k }, () => {
      dire(gras(`Classes de ${n}e au ${jour(e.date)}`));
      montrerClasses(l);
      const titres = new Map(l.flatMap((x) => x.calendrier.map((r) => [r.cle, r.titre])));
      if (titres.size) {
        dire(gras("\nDates d'ouverture"));
        tableau([["atelier", ...l.map((x) => x.nom), ""], ...[...titres].map(([cle, t]) => [t, ...l.map((x) => {
          const r = x.calendrier.find((y) => y.cle === cle);
          return r ? jour(r.ouvre_le) + (x.en_cours?.cle === cle ? " ←" : "") : "-";
        }), ""])]);
        dire(gris("  ← atelier en cours"));
      }
      montrerConstats(k, true);
    }];
  },
  async correction() {
    const e = await lire("etat"), n = niveauDe(mots[0]);
    const voulues = new Set((mots.length && !n ? [classeDe(e, mots[0])] : e.classes.filter((x) => (!n || x.niveau === n) && (TOUT || !x.fictive))).map((x) => x.nom));
    const l = (await lire("correction")).correction.filter((x) => voulues.has(x.classe)), ordre = new Map();
    for (const d of new Set(l.filter((x) => x.present).map((x) => x.doc))) ordre.set(d, (await lire("document=" + encodeURIComponent(d))).feuilles ?? []);
    const quand = (t) => new Date(t * 1000).toLocaleDateString("fr-FR", { timeZone: "Europe/Paris" });
    const place = (x, p) => { const o = ordre.get(x.doc) ?? [], i = o.indexOf(p.feuille); return `${p.feuille}${i >= 0 ? ` (feuille ${i + 1}/${o.length})` : ""}, étape ${p.etape}/${p.total}`; };
    return [l.map((x) => ({ ...x, ordre: ordre.get(x.doc) ?? null })), () => {
      dire(gras(`Correction au ${jour(e.date)}`));
      for (const x of l) {
        dire("\n" + gras(x.classe + (x.groupe ? " · " + x.groupe : "")) + `  ${x.doc}${x.present ? "" : " (document absent)"}`);
        const faites = Object.entries(x.feuilles).filter(([, p]) => p.etape >= p.total), debut = Object.entries(x.feuilles).filter(([, p]) => p.etape > 0 && p.etape < p.total);
        dire(`  Corrigées : ${faites.map(([k]) => k).join(", ") || "aucune"}`);
        if (debut.length) dire(`  Commencées : ${debut.map(([k, p]) => `${k} (${p.etape}/${p.total})`).join(", ")}`);
        x.reperes.forEach((p) => dire(`  Repère du ${quand(p.le)} : ${place(x, p)}${p.texte ? gras(` : « ${p.texte.replace(/\s+/g, " ")} »`) : ""}`));
      }
      if (!l.length) dire("  Aucune correction enregistrée.");
    }];
  },
  async ateliers() {
    const e = await lire("etat");
    const l = e.ateliers.filter((a) => (TOUT || a.etat === "actif") && contient(`${a.cle} ${a.titre} ${a.niveau}`, mots));
    return [l, () => {
      dire(gras(pluriel(l.length, "atelier")));
      tableau([["application", "identifiant", "niveau", "version", "activités", "titre", "fiche papier"], ...l.map((a) => [
        a.app, a.atelier, a.niveau || "-", a.version || "-", String(a.activites.length), a.titre + (a.etat === "actif" ? "" : ` (${a.etat})`), fiche(a.fiche)])]);
    }];
  },
  async atelier() {
    if (!mots.length) arreter("Précisez un atelier, par exemple : atelier radar");
    const e = await lire("etat");
    const exact = e.ateliers.filter((a) => a.atelier === mots[0] || a.cle === mots[0]);
    const l = exact.length ? exact : e.ateliers.filter((a) => contient(`${a.cle} ${a.titre}`, mots));
    if (l.length !== 1) arreter(l.length ? `${l.length} ateliers possibles :\n` + l.map((a) => `  ${a.cle}  ${a.titre}`).join("\n") : "Aucun atelier trouvé.");
    const a = l[0], sujet = `${a.app} · ${a.titre}`;
    const classes = e.classes.flatMap((x) => x.calendrier.filter((r) => r.cle === a.cle).map((r) => ({ classe: x.nom, ...r, en_cours: x.en_cours?.cle === a.cle })));
    const k = e.constats.filter((z) => z.sujet === sujet);
    return [{ ...a, classes, constats: k }, () => {
      dire(gras(a.titre) + gris(`  ${a.cle}`));
      dire(`Niveau ${a.niveau || "non précisé"} · version ${a.version || "?"} · ${a.etat} · source ${a.source}${a.duree ? " · " + a.duree : ""}`);
      if (a.resume) dire(a.resume);
      dire(`Compétences : ${a.competences.join(", ") || "aucune"}`);
      dire(`Fiche papier : ${fiche(a.fiche) || "aucune"}`);
      dire(gras(`\n${pluriel(a.activites.length, "activité")}`));
      a.activites.forEach((x) => dire(`  ${x.id}  ${x.titre}`));
      if (classes.length) { dire(gras("\nAu calendrier")); tableau([["classe", "ouvre le", "avancement"], ...classes.map((x) => [x.classe + (x.en_cours ? " ←" : ""), jour(x.ouvre_le), suivi(x.suivi)])]); }
      montrerConstats(k, true);
    }];
  },
  async documents() {
    const e = await lire("etat"), l = e.documents.filter((d) => contient(d.nom, mots));
    return [l, () => {
      dire(gras(pluriel(l.length, "fiche")));
      tableau([["nom", "taille", "modifiée le"], ...l.map((d) => [d.nom, (d.octets / 1048576).toFixed(1) + " Mo", new Date(d.maj * 1000).toLocaleString("fr-FR", { timeZone: "Europe/Paris" })])]);
    }];
  },
  async controler() {
    const quoi = mots[0] ? plat(mots[0]).replace(/s$/, "") : "";
    const domaine = { "": "", calendrier: "calendrier", atelier: "ateliers", image: "images" }[quoi] ?? arreter("À contrôler : calendrier, ateliers ou images.");
    const e = await lire("etat"), k = [...e.constats];
    if (domaine !== "calendrier") for (const d of e.documents) {   // l'un après l'autre : un document peut peser 60 Mo
      if (process.stderr.isTTY) process.stderr.write(`\r\x1b[K${d.nom}`);
      try { k.push(...(await lire("document=" + encodeURIComponent(d.nom))).constats); }
      catch (x) { k.push({ gravite: "erreur", domaine: "images", sujet: d.nom, message: "Contrôle impossible : " + x.message }); }
    }
    if (process.stderr.isTTY) process.stderr.write("\r\x1b[K");
    const l = k.filter((z) => !domaine || z.domaine === domaine);
    if (l.some((z) => z.gravite === "erreur")) process.exitCode = 1;
    return [l, () => {
      dire(gras(`Contrôle du ${jour(e.date)}`) + gris(` · ${pluriel(e.classes.length, "classe")}, ${pluriel(e.ateliers.length, "atelier")}, ${pluriel(e.documents.length, "fiche")}`));
      montrerConstats(l, TOUT);
    }];
  },
  async relire() {
    const lus = [], l = [], json = (f) => { try { return JSON.parse(readFileSync(f, "utf8")); } catch (x) { return arreter(`${f} est illisible (${x.message}).`); } };
    const ajouter = (nom, d) => { lus.push(nom); l.push(...(Array.isArray(d.pages) ? controlerFiche(d) : controlerAtelier(d)).map((z) => ({ ...z, domaine: "contenu", atelier: nom }))); };
    if (mots.length && mots.every((f) => existsSync(f))) for (const f of mots) { const d = json(f); for (const w of Array.isArray(d) ? d : d.workshops ?? [d]) ajouter(w.title ?? f, w); }
    else {
      const e = await lire("etat"), exact = [...e.ateliers.map((a) => a.atelier), ...e.documents.map((d) => d.nom)].includes(mots.join(" "));
      const garde = (id, t) => (exact ? id === mots.join(" ") : contient(`${id} ${t}`, mots));
      const ateliers = e.ateliers.filter((a) => a.app === "technostudio" && a.etat === "actif" && a.source === "centrale" && garde(a.atelier, a.titre));
      const fiches = e.documents.filter((d) => garde(d.nom, ""));
      if (!ateliers.length && !fiches.length) arreter("Rien à relire à ce nom (les ateliers écrits dans le code des applications ne sont pas relus ici).");
      for (const a of ateliers) {
        const r = await fetch(`${BASE}/api/atelier-fichier.php?app=technostudio&id=${encodeURIComponent(a.atelier)}`);
        if (r.ok) ajouter(`${a.titre} (ordinateur)`, await r.json()); else l.push({ gravite: "erreur", domaine: "contenu", atelier: a.titre, sujet: a.titre, message: `Fichier illisible (${r.status}).` });
      }
      for (const d of fiches) ajouter(`${d.nom} (papier)`, (await lire("contenu=" + encodeURIComponent(d.nom))).contenu);
    }
    if (l.some((z) => z.gravite === "erreur")) process.exitCode = 1;
    return [l, () => {
      for (const nom of lus) { dire("\n" + gras("━━ " + nom)); montrerConstats(l.filter((z) => z.atelier === nom), TOUT || lus.length === 1); }
    }];
  },
  async version() {
    const e = await lire("etat"), v = { version: e.version, copies: e.copies };
    return [v, () => {
      dire(gras(`Centrale ${v.version.commit || "?"}`) + `  ${v.version.message}` + (v.version.deploye ? gris(`  mise en ligne ${v.version.deploye}`) : ""));
      Object.entries(v.copies).forEach(([n, x]) => dire(`  ${n}  ${x.commit}  ${gris(x.date)}`));
    }];
  },
};

function montrerConstats(liste, avecInfos) {
  const NOMS = [["erreur", "À corriger", 31], ["attention", "À vérifier", 33], ["info", "Pour information", 90]];
  const nb = (g) => liste.filter((z) => z.gravite === g).length;
  for (const [g, titre, n] of NOMS) {
    const l = liste.filter((z) => z.gravite === g);
    if (!l.length || (g === "info" && !avecInfos)) continue;
    dire("\n" + c(n, `${titre} (${l.length})`));
    let avant = "";
    for (const z of l) { if (z.sujet !== avant) dire("  " + gras(z.sujet)); avant = z.sujet; dire("    " + z.message); }
  }
  if (!liste.length) dire("\nRien à signaler.");
  else if (!avecInfos) {
    if (!nb("erreur") && !nb("attention")) dire("\nRien à corriger.");
    if (nb("info")) dire(gris(`\n${pluriel(nb("info"), "remarque")} « info » en plus : --tout pour les voir.`));
  }
}

try {
  if (["aide", "help"].includes(commande) || options.has("--help")) dire(AIDE);
  else {
    const f = Object.hasOwn(COMMANDES, commande) ? COMMANDES[commande] : arreter(`Commande inconnue : ${commande}\n\n${AIDE}`);
    const [donnees, afficher] = await f();
    if (JSON_BRUT) dire(JSON.stringify(donnees, null, 2)); else afficher();
  }
} catch (e) {
  if (!(e instanceof Arret)) throw e;
  console.error(e.message);
  process.exitCode = 2;
}
