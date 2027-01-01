/* codeBoard – architecture diagrams from Git repositories */
'use strict';

const NS = 'http://www.w3.org/2000/svg';
const FONT = '"Inter", -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif';
const MIN_ZOOM = 0.05, MAX_ZOOM = 3;
const $ = (s, r = document) => r.querySelector(s);
const $$ = (s, r = document) => [...r.querySelectorAll(s)];

const svg = $('#canvas');
const world = $('#world');
const layerGroups = $('#layer-groups');
const layerEdges = $('#layer-edges');
const layerNodes = $('#layer-nodes');
const gridPat = $('#grid');
const bg = $('#bg');
const zoomLabel = $('#zoom-label');
const mm = $('#minimap canvas');
const tooltip = $('#tooltip');
const inspector = $('#inspector');
const treeEl = $('#tree');
const searchInput = $('#search');
const startDialog = $('#start-dialog');

const analysisId = (location.pathname.match(/^\/r\/([A-Za-z0-9]{12})/) || [])[1] || null;
/** "deps": modules and their imports; "calls": functions and which one calls which. */
let mode = new URLSearchParams(location.search).get('v') === 'calls' ? 'calls' : 'deps';
const CALLS = () => mode === 'calls';

/* ---------- Constants: languages, roles ---------- */
const LANGS = {
  typescript: ['TypeScript', '#3178c6'], javascript: ['JavaScript', '#e8c900'], vue: ['Vue', '#41b883'], svelte: ['Svelte', '#ff3e00'],
  astro: ['Astro', '#ff5a03'], python: ['Python', '#3572a5'], php: ['PHP', '#4f5d95'], java: ['Java', '#b07219'], kotlin: ['Kotlin', '#a97bff'],
  scala: ['Scala', '#c22d40'], groovy: ['Groovy', '#4298b8'], go: ['Go', '#00add8'], csharp: ['C#', '#178600'], ruby: ['Ruby', '#701516'],
  rust: ['Rust', '#dea584'], c: ['C', '#555555'], cpp: ['C++', '#f34b7d'], objc: ['Objective-C', '#438eff'], swift: ['Swift', '#f05138'],
  dart: ['Dart', '#00b4ab'], elixir: ['Elixir', '#6e4a7e'], lua: ['Lua', '#000080'], shell: ['Shell', '#89e051'], sql: ['SQL', '#e38c00'],
};
const langName = l => (LANGS[l] || [l])[0];
const langColor = l => (LANGS[l] || [0, '#a1a1aa'])[1];

const ROLES = {
  entry:  { name: 'Vstupní bod', color: '#dc2626' },
  ui:     { name: 'Prezentace / UI', color: '#8b5cf6' },
  api:    { name: 'API / rozhraní', color: '#0d99ff' },
  domain: { name: 'Logika / služby', color: '#16a34a' },
  data:   { name: 'Data / persistence', color: '#d97706' },
  infra:  { name: 'Infrastruktura', color: '#475569' },
  util:   { name: 'Sdílené / utility', color: '#0891b2' },
  test:   { name: 'Testy', color: '#db2777' },
  ext:    { name: 'Externí knihovna', color: '#a1a1aa' },
  none:   { name: 'Ostatní', color: '#cbd5e1' },
};
const ROLE_WORDS = {
  ui: 'components component views view pages page screens screen ui widgets widget templates template layouts layout frontend client web www static assets styles presentation presenters presenter themes theme gui renderer render frontend-app',
  api: 'api apis routes route router routers controllers controller handlers handler endpoints endpoint resolvers graphql rest http server grpc rpc middleware middlewares cmd cli commands command webhooks',
  domain: 'services service domain domains usecases use_cases usecase core business application app logic features feature modules module internal engine workflows jobs workers tasks',
  data: 'models model entities entity db database repositories repository repos dao schema schemas migrations migration store stores persistence orm data storage prisma sql state reducers slices queries dto dtos',
  infra: 'infra infrastructure adapters adapter clients client integrations integration config configs configuration settings deploy deployment docker scripts build ci k8s bin providers provider platform devops',
  util: 'utils util utilities helpers helper lib libs common shared pkg support hooks types typings constants i18n locales locale tools toolkit extensions',
};
const ROLE_OF_WORD = new Map();
for (const [r, words] of Object.entries(ROLE_WORDS)) for (const w of words.split(' ')) if (!ROLE_OF_WORD.has(w)) ROLE_OF_WORD.set(w, r);
const ENTRY_FILES = /^(main|index|app|server|program|startup|bootstrap|manage|wsgi|asgi|cli|__main__|lib|mod)\.[a-z]+$/i;

const TECH_COLORS = { language: '#3178c6', framework: '#8b5cf6', ui: '#ec4899', api: '#0d99ff', data: '#d97706', ai: '#7c3aed', infra: '#475569', build: '#a1a1aa', testing: '#db2777' };

/* ---------- State ---------- */
let A = null;                 // analysis from the server
let nodes = new Map();        // id → node
let root = null;
let leafEdges = [];           // [{ a: nodeId, b: nodeId, n }] at the finest level
let layoutEdges = [];         // the same for placing boxes: one graph for both views, so boxes keep their place when switching
let fileExt = new Map();      // file node id → [{ name, eco }]
let expanded = new Set();
/** Positions moved by hand: node id → { dx, dy } relative to the automatic layout, inside the parent. */
let offsets = new Map();
/** Boxes the user moved by hand (the rest of `offsets` only holds boxes in place across expanding and collapsing). */
let manual = new Set();
let selected = null;          // node id or 'e:<a>|<b>'
let hovered = null;
let vis = { edges: [], rep: new Map() };   // what is currently drawn
let view = { x: 340, y: 90, k: 1 };
const prefs = Object.assign({ tests: false, ext: false, isolated: true, isolatedCalls: false, grid: true, docs: true, edges: true }, JSON.parse(localStorage.getItem('cb-prefs') || '{}'));
const showIsolated = () => CALLS() ? prefs.isolatedCalls : prefs.isolated;
const savePrefs = () => localStorage.setItem('cb-prefs', JSON.stringify(prefs));

/* ---------- Helpers ---------- */
function el(tag, attrs = {}, parent) {
  const e = document.createElementNS(NS, tag);
  for (const k in attrs) if (attrs[k] !== undefined && attrs[k] !== null) e.setAttribute(k, attrs[k]);
  if (parent) parent.appendChild(e);
  return e;
}
function h(tag, attrs = {}, ...kids) {
  const e = document.createElement(tag);
  for (const k in attrs) {
    if (k === 'class') e.className = attrs[k];
    else if (k.startsWith('on')) e.addEventListener(k.slice(2), attrs[k]);
    else if (k === 'style' && typeof attrs[k] === 'object') Object.assign(e.style, attrs[k]);
    else if (attrs[k] !== undefined && attrs[k] !== null && attrs[k] !== false) e.setAttribute(k, attrs[k]);
  }
  for (const c of kids.flat()) if (c !== null && c !== undefined && c !== false) e.append(c.nodeType ? c : String(c));
  return e;
}
const clamp = (v, a, b) => Math.max(a, Math.min(b, v));
const fmt = n => (n ?? 0).toLocaleString('cs-CZ');
const plural = (n, one, few, many) => `${fmt(n)} ${n === 1 ? one : n >= 2 && n <= 4 ? few : many}`;
const filesLabel = n => plural(n, 'soubor', 'soubory', 'souborů');
const linesLabel = n => plural(n, 'řádek', 'řádky', 'řádků');
const importsLabel = n => plural(n, 'import', 'importy', 'importů');
const callsLabel = n => plural(n, 'volání', 'volání', 'volání');
const edgeLabel = n => CALLS() ? callsLabel(n) : importsLabel(n);
const fnsLabel = n => plural(n, 'funkce', 'funkce', 'funkcí');
const measureCtx = document.createElement('canvas').getContext('2d');
function textW(text, font) { measureCtx.font = font; return measureCtx.measureText(text).width; }
function fitText(text, maxW, font) {
  if (textW(text, font) <= maxW) return text;
  let lo = 0, hi = text.length;
  while (lo < hi) { const mid = (lo + hi + 1) >> 1; if (textW(text.slice(0, mid) + '…', font) <= maxW) lo = mid; else hi = mid - 1; }
  return text.slice(0, lo) + '…';
}
function timeAgo(iso) {
  if (!iso) return '';
  const s = (Date.now() - new Date(iso).getTime()) / 1000;
  if (s < 60) return 'právě teď';
  if (s < 3600) return `před ${Math.floor(s / 60)} min`;
  if (s < 86400) return `před ${Math.floor(s / 3600)} h`;
  if (s < 86400 * 30) { const d = Math.floor(s / 86400); return d === 1 ? 'včera' : `před ${d} dny`; }
  return new Date(iso).toLocaleDateString('cs-CZ');
}
let toastTimer = 0;
function toast(msg) {
  const t = $('#toast');
  t.textContent = msg; t.classList.add('show');
  clearTimeout(toastTimer); toastTimer = setTimeout(() => t.classList.remove('show'), 2400);
}
async function api(action, { body, params = {} } = {}) {
  const q = new URLSearchParams({ action, ...params });
  const r = await fetch('/api.php?' + q, body ? { method: 'POST', headers: { 'Content-Type': 'application/json', 'X-Codeboard': '1' }, body: JSON.stringify(body) } : {});
  let j = null;
  try { j = await r.json(); } catch { /* not JSON */ }
  if (!r.ok) throw new Error(j?.error || `Chyba serveru (${r.status})`);
  return j;
}

/* ---------- Model: tree of directories, files and external packages ---------- */
function buildModel() {
  nodes = new Map();
  const mk = (id, kind, name, parent, extra = {}) => {
    const n = { id, kind, name, label: name, parent: parent?.id ?? null, children: [], files: 0, lines: 0, langs: {}, ...extra };
    nodes.set(id, n);
    if (parent) parent.children.push(n);
    return n;
  };
  const dirDocs = A.dirDocs || {};
  root = mk('d:', 'dir', A.repo?.name || 'repo', null, { path: '', doc: dirDocs[''] || null });

  const fileId = [];
  A.files.forEach((f, i) => {
    if (f.test && !prefs.tests) return;
    const parts = f.path.split('/');
    let cur = root;
    for (let k = 0; k < parts.length - 1; k++) {
      const p = parts.slice(0, k + 1).join('/');
      cur = nodes.get('d:' + p) || mk('d:' + p, 'dir', parts[k], cur, { path: p, doc: dirDocs[p] || null });
    }
    const fn = mk('f:' + i, 'file', parts[parts.length - 1], cur, { path: f.path, lang: f.lang, test: !!f.test, fileIndex: i, doc: f.doc || null });
    fn.files = 1; fn.lines = f.lines; fn.langs[f.lang] = f.lines;
    fileId[i] = fn.id;
  });

  const agg = new Map();
  if (CALLS()) {
    // Functions inside files (and classes); edges are calls between them.
    const clsDoc = new Map((A.classes || []).map(([fi, c, d]) => [`${fi}:${c}`, d]));
    (A.functions || []).forEach(([fi, name, cls, line, lines, doc], k) => {
      const file = nodes.get(fileId[fi]);
      if (!file) return;
      let parent = file;
      if (cls) {
        const cid = `c:${fi}:${cls}`;
        parent = nodes.get(cid) || mk(cid, 'cls', cls, file, { path: file.path, lang: file.lang, test: file.test, doc: clsDoc.get(`${fi}:${cls}`) || null });
      }
      const label = name === '‹modul›' ? '‹modul›' : name + '()';
      mk('m:' + k, 'fn', label, parent, { path: file.path, line, fnLines: lines, cls, fname: name, lang: file.lang, test: file.test, doc: doc || null });
    });
    for (const [a, b, n] of A.calls || []) {
      if (!nodes.has('m:' + a) || !nodes.has('m:' + b)) continue;
      agg.set('m:' + a + '|m:' + b, n);
    }
  }
  // Edges between files (and Go-style edges to package directories).
  for (const [from, to, n] of CALLS() ? [] : A.edges) {
    const a = fileId[from];
    const b = typeof to === 'number' ? fileId[to] : (nodes.has('d:' + to) ? 'd:' + to : null);
    if (!a || !b || a === b) continue;
    const k = a + '|' + b;
    agg.set(k, (agg.get(k) || 0) + n);
  }

  // External packages: the most used ones get their own node, the rest share one.
  fileExt = new Map();
  if (A.externals?.length && !CALLS()) {
    const xr = mk('x:', 'extroot', 'Externí knihovny', root, { path: '' });
    const TOP = 60;
    let other = null;
    A.externals.forEach((x, idx) => {
      const users = x.files.map(i => fileId[i]).filter(Boolean);
      if (!users.length) return;
      let xn;
      if (idx < TOP) xn = mk(`x:${x.eco}:${x.name}`, 'ext', x.name, xr, { eco: x.eco, path: '' });
      else xn = other ||= mk('x:…', 'ext', 'Další knihovny', xr, { eco: '', path: '', count: 0 });
      if (xn === other) other.count++;
      for (const u of users) {
        agg.set(u + '|' + xn.id, (agg.get(u + '|' + xn.id) || 0) + 1);
        if (!fileExt.has(u)) fileExt.set(u, []);
        fileExt.get(u).push(x);
      }
    });
    if (other) other.label = `Další knihovny (${other.count})`;
    if (!xr.children.length) { nodes.delete('x:'); root.children = root.children.filter(c => c !== xr); }
  }
  leafEdges = [...agg].map(([k, n]) => { const [a, b] = k.split('|'); return { a, b, n }; });

  // Placement uses imports and calls together, between files, whatever the view; inside a file
  // (calls view only) the calls between its functions order them.
  const lay = new Map();
  const addLay = (a, b, n) => { if (a && b && a !== b) lay.set(a + '|' + b, (lay.get(a + '|' + b) || 0) + n); };
  for (const [from, to, n] of A.edges || []) addLay(fileId[from], typeof to === 'number' ? fileId[to] : (nodes.has('d:' + to) ? 'd:' + to : null), n);
  const fnFile = (A.functions || []).map(f => f[0]);
  for (const [a, b, n] of A.calls || []) {
    const fa = fnFile[a], fb = fnFile[b];
    if (fa === undefined || fb === undefined) continue;
    if (fa !== fb) addLay(fileId[fa], fileId[fb], n);
    else if (CALLS()) addLay(nodes.has('m:' + a) ? 'm:' + a : null, nodes.has('m:' + b) ? 'm:' + b : null, n);
  }
  layoutEdges = [...lay].map(([k, n]) => { const [a, b] = k.split('|'); return { a, b, n }; });

  // Totals bottom-up, then fold chains of single directories ("src/main/java/com/acme" → one node).
  (function total(n) {
    n.fns = 0;
    if (n.kind === 'ext') { n.files = 0; return; }
    if (n.kind === 'fn') { n.fns = 1; n.lines = n.fnLines; return; }
    if (n.kind === 'file' || n.kind === 'cls') {
      for (const c of n.children) { total(c); n.fns += c.fns; if (n.kind === 'cls') n.lines += c.lines; }
      return;
    }
    for (const c of n.children) {
      total(c);
      n.files += c.files; n.lines += c.lines; n.fns += c.fns;
      for (const l in c.langs) n.langs[l] = (n.langs[l] || 0) + c.langs[l];
    }
  })(root);
  (function fold(n) {
    for (let i = 0; i < n.children.length; i++) {
      let c = n.children[i];
      while (c.kind === 'dir' && c.children.length === 1 && c.children[0].kind === 'dir') {
        const only = c.children[0];
        only.label = c.label + '/' + only.label;
        only.doc ||= c.doc;
        only.parent = n.id;
        nodes.delete(c.id);
        // keep "expanded" stable when a folded id disappears
        if (expanded.has(c.id)) expanded.add(only.id);
        c = only;
      }
      n.children[i] = c;
      fold(c);
    }
  })(root);
  // Root with a single directory: show its content directly.
  // (external libraries do not count: the calls view has none and must end up with the same root)
  for (;;) {
    const own = root.children.filter(c => c.kind !== 'extroot');
    if (own.length !== 1 || own[0].kind !== 'dir') break;
    const only = own[0];
    root.children = [...only.children, ...root.children.filter(c => c.kind === 'extroot')];
    for (const c of root.children) c.parent = root.id;
    root.label = only.label;
    root.doc ||= only.doc;
    root.path = only.path;
    nodes.delete(only.id);
    // edges to that directory now point to the root container
    for (const e of [...leafEdges, ...layoutEdges]) { if (e.b === only.id) e.b = root.id; if (e.a === only.id) e.a = root.id; }
  }

  for (const n of nodes.values()) {
    n.depth = n.parent ? nodes.get(n.parent).depth + 1 : 0;
    n.role = roleOf(n);
    n.children.sort((x, y) => kindRank(x) - kindRank(y) || x.label.localeCompare(y.label, 'cs'));
  }
  for (const n of [...nodes.values()].sort((a, b) => a.depth - b.depth)) n.depth = n.parent ? nodes.get(n.parent).depth + 1 : 0;
}
const kindRank = n => n.kind === 'extroot' ? 3 : n.kind === 'dir' ? 0 : n.kind === 'cls' ? 1 : 2;
/** Nodes that can be expanded to show their content. */
const isFolder = n => n.kind === 'dir' || n.kind === 'extroot' || ((n.kind === 'file' || n.kind === 'cls') && n.children.length > 0);

function roleOf(n) {
  if (n.kind === 'ext' || n.kind === 'extroot') return 'ext';
  if (n.kind === 'fn' || n.kind === 'cls') {
    if (n.fname === '‹modul›') return 'entry';
    return nodes.get(n.parent)?.role || 'none';
  }
  if (n.kind === 'file') {
    if (n.test) return 'test';
    const base = n.name.replace(/\.[^.]+$/, '').toLowerCase();
    if (n.depth <= 3 && ENTRY_FILES.test(n.name)) return 'entry';
    const m = base.match(/(controller|handler|route|router|endpoint|resolver|api)s?$|(service|usecase|manager|interactor)s?$|(model|entity|repository|repo|dao|schema|migration|store|query|dto)s?$|(component|view|page|screen|widget|layout|presenter|template)s?$|(config|settings|client|adapter|provider)s?$|(util|utils|helper|helpers|constants|types)$/);
    if (m) return m[1] ? 'api' : m[2] ? 'domain' : m[3] ? 'data' : m[4] ? 'ui' : m[5] ? 'infra' : 'util';
    const p = nodes.get(n.parent);
    return p && p !== root ? p.role : 'none';
  }
  if (n.path && /(^|\/)(tests?|__tests__|spec|specs|e2e|testing|fixtures)(\/|$)/i.test(n.path)) return 'test';
  const segs = n.label.toLowerCase().split('/').reverse();
  for (const s of segs) { const r = ROLE_OF_WORD.get(s.replace(/^[@_.]/, '')); if (r) return r; }
  return 'none';
}

const isContainer = n => isFolder(n) && (n === root || expanded.has(n.id));
const isAncestor = (anc, id) => { for (let n = nodes.get(id); n; n = n.parent ? nodes.get(n.parent) : null) if (n.id === anc) return true; return false; };

/** Default expansion: open the biggest directories while about 30 boxes stay visible. */
function autoExpand() {
  expanded = new Set();
  let count = root.children.length;
  const LIMIT = 30;
  for (;;) {
    const cands = [];
    (function walk(n) { for (const c of n.children) { if (!isFolder(c) || c.kind === 'extroot') continue; if (expanded.has(c.id)) walk(c); else cands.push(c); } })(root);
    const weight = c => CALLS() ? c.fns : c.files;
    cands.sort((a, b) => weight(b) - weight(a));
    const pick = cands.find(c => c.children.length === 1) || cands.find(c => count - 1 + c.children.length <= LIMIT && weight(c) > 1);
    if (!pick) break;
    expanded.add(pick.id);
    count += pick.children.length - 1;
  }
}

/* ---------- Visible graph ---------- */
function computeVisible() {
  // rep: for every node the box that stands for it (itself, or the nearest collapsed ancestor).
  const rep = new Map();
  (function walk(n, r) {
    rep.set(n.id, r || n.id);
    const open = isContainer(n);
    for (const c of n.children) walk(c, r || (open ? null : n.id));
  })(root, null);

  const agg = new Map();
  for (const e of leafEdges) {
    const a = rep.get(e.a), b = rep.get(e.b);
    if (!a || !b || a === b) continue;
    if (isAncestor(b, a) || isAncestor(a, b)) continue;      // a file importing its own (expanded) package
    const k = a + '|' + b;
    const cur = agg.get(k);
    if (cur) { cur.n += e.n; cur.leaf.push(e); } else agg.set(k, { a, b, n: e.n, leaf: [e] });
  }
  let edges = [...agg.values()];
  if (!prefs.ext) edges = edges.filter(e => !e.b.startsWith('x:'));
  vis = { edges, rep };
}

/* ---------- Layout ---------- */
const P = { pad: 22, head: 44, gapX: 28, gapY: 70, isoGap: 56 };
const F_TITLE = `600 13px ${FONT}`, F_SUB = `400 11px ${FONT}`, F_FILE = `500 12.5px ${FONT}`;

const F_DOC = `400 11px ${FONT}`, DOC_LH = 14, DOC_LINES = 2, DOC_W = 280;
/** Description of a node from the code's comments, when they are shown. */
const docOf = n => prefs.docs && n.doc ? n.doc : null;
/** Word-wrapped description lines that fit into width w (the last one ends with … when cut). */
function docLines(n, w) {
  const d = docOf(n);
  if (!d) return [];
  const key = d + '|' + w;
  if (n._docKey === key) return n._docLines;
  const words = d.split(/\s+/), out = [];
  let cur = '';
  for (let i = 0; i < words.length; i++) {
    const t = cur ? cur + ' ' + words[i] : words[i];
    if (textW(t, F_DOC) <= w || !cur) { cur = t; continue; }
    out.push(cur); cur = words[i];
    if (out.length === DOC_LINES) { cur = null; break; }
  }
  if (cur) out.push(cur);
  if (cur === null || out.length > DOC_LINES) {
    out.length = DOC_LINES;
    out[DOC_LINES - 1] = fitText(out[DOC_LINES - 1] + ' …………', w, F_DOC).replace(/\s*…+$/, '…');
  }
  out.forEach((l, i) => { if (textW(l, F_DOC) > w) out[i] = fitText(l, w, F_DOC); });
  n._docKey = key; n._docLines = out;
  return out;
}
/** Text inset of the description in a leaf of width w. */
const docInset = n => n.kind === 'fn' ? 28 : n.kind === 'file' ? 30 : 16;
function leafSize(n) {
  const hasDoc = !!docOf(n) && n.kind !== 'ext';
  const extra = w => docLines(n, w - docInset(n) - 12).length * DOC_LH;
  let w;
  if (n.kind === 'fn') { w = clamp(textW(n.label, F_FILE) + 70, hasDoc ? DOC_W : 120, 300); return { w, h: hasDoc ? 30 + extra(w) + 6 : 36 }; }
  // a file is the same card in both views (in the calls view with a button that opens its functions)
  if (n.kind === 'file') { w = clamp(textW(n.label, F_FILE) + 100, hasDoc ? DOC_W : 170, 300); return { w, h: hasDoc ? 34 + extra(w) + 6 : 42 }; }
  if (n.kind === 'ext') return { w: clamp(textW(n.label, F_FILE) + 34, 110, 240), h: 34 };
  w = clamp(Math.max(textW(n.label, F_TITLE) + 64, subW(n) + 34), hasDoc ? DOC_W + 20 : 170, 300);
  return { w, h: 64 + (hasDoc ? extra(w) + 2 : 0) };
}
/** Width of the subtitle, the same in both views (a folder shows lines in one and functions in the other). */
function subW(n) {
  if (n.kind !== 'dir') return textW(subLabel(n), F_SUB);
  return Math.max(textW(`${filesLabel(n.files)} · ${linesLabel(n.lines)}`, F_SUB), textW(`${filesLabel(n.files)} · ${fnsLabel(n.fns)}`, F_SUB));
}
function subLabel(n) {
  if (n.kind === 'extroot') return plural(n.children.length, 'balíček', 'balíčky', 'balíčků');
  if (n.kind === 'cls') return plural(n.fns, 'metoda', 'metody', 'metod');
  if (n.kind === 'file') return `${fnsLabel(n.fns)} · ${linesLabel(n.lines)}`;
  if (CALLS()) return `${filesLabel(n.files)} · ${fnsLabel(n.fns)}`;
  return `${filesLabel(n.files)} · ${linesLabel(n.lines)}`;
}

function shownChildren(n) {
  return n.children.filter(c => {
    if (c.kind === 'extroot' && !prefs.ext) return false;
    // functions and classes count their drawn calls; files and folders count imports and calls
    // together, so both views hide the same boxes
    if (c.kind === 'fn' || c.kind === 'cls') return prefs.isolatedCalls || c.__connected;
    if (c.kind === 'ext' || c.kind === 'extroot') return prefs.isolated || c.__connected;
    return prefs.isolated || c.__linked;
  });
}

function layoutAll() {
  // which boxes take part in some drawn edge (inside a container: whether any descendant does)
  const layAgg = new Map();
  for (const e of layoutEdges) {
    const a = vis.rep.get(e.a), b = vis.rep.get(e.b);
    if (!a || !b || a === b || isAncestor(a, b) || isAncestor(b, a)) continue;
    layAgg.set(a + '|' + b, (layAgg.get(a + '|' + b) || 0) + e.n);
  }
  for (const n of nodes.values()) { n.__connected = false; n.__linked = false; }
  const mark = (id, flag) => { for (let n = nodes.get(id); n && !n[flag]; n = n.parent ? nodes.get(n.parent) : null) n[flag] = true; };
  for (const e of vis.edges) { mark(e.a, '__connected'); mark(e.b, '__connected'); }
  for (const key of layAgg.keys()) for (const id of key.split('|')) mark(id, '__linked');

  // edges between siblings of each container (lowest common ancestor)
  const sib = new Map();
  for (const [key, n] of layAgg) {
    const [ea, eb] = key.split('|'), e = { a: ea, b: eb, n };
    const pa = chain(e.a), pb = chain(e.b);
    let i = 0;
    while (i < pa.length && i < pb.length && pa[i] === pb[i]) i++;
    if (i === 0 || i >= pa.length || i >= pb.length) continue;
    const lca = pa[i - 1], ca = pa[i], cb = pb[i];
    if (!sib.has(lca)) sib.set(lca, new Map());
    const m = sib.get(lca), k = ca + '|' + cb;
    m.set(k, (m.get(k) || 0) + e.n);
  }

  (function lay(n) {
    const all = shownChildren(n);
    for (const c of all) {
      if (isContainer(c)) lay(c);
      else Object.assign(c, leafSize(c));
    }
    // external libraries exist only in the dependency view: they go below the rest, which is laid out as in the calls view
    const xr = all.find(c => c.kind === 'extroot');
    const kids = xr ? all.filter(c => c !== xr) : all;
    const sizes = placeLayered(kids, sib.get(n.id) || new Map());
    if (xr) { xr.rx = 0; xr.ry = sizes.h ? sizes.h + P.isoGap : 0; sizes.w = Math.max(sizes.w, xr.w); sizes.h = xr.ry + xr.h; }
    for (const c of all) { c.bx = c.rx; c.by = c.ry; }
    fitContainer(n);
  })(root);
  placeAbsolute();
}
/** Size of a container from its children's automatic positions plus the hand-made offsets: just wide and tall enough for them. */
function fitContainer(n) {
  let W = 0, H = 0;
  for (const c of shownChildren(n)) {
    const o = offsets.get(c.id);
    c.rx = Math.max(0, c.bx + (o?.dx || 0)); c.ry = Math.max(0, c.by + (o?.dy || 0));
    W = Math.max(W, c.rx + c.w); H = Math.max(H, c.ry + c.h);
  }
  if (n === root) { n.w = W; n.h = H; n.ox = 0; n.oy = 0; return; }
  const headW = textW(n.label, F_TITLE) + subW(n) + 90;
  n.w = Math.max(W + P.pad * 2, headW, 200);
  n.h = Math.max(H, 20) + P.head + P.pad;
  n.ox = (n.w - W) / 2; n.oy = P.head;
}
/** Cheap relayout while dragging: sizes bottom-up from the stored placement, then absolute positions. */
function refitAll() {
  (function fit(n) { for (const c of shownChildren(n)) if (isContainer(c)) fit(c); fitContainer(n); })(root);
  placeAbsolute();
}
function placeAbsolute() {
  (function abs(n, x, y) {
    n.x = x; n.y = y;
    if (!isContainer(n)) return;
    for (const c of shownChildren(n)) abs(c, x + n.ox + c.rx, y + n.oy + c.ry);
  })(root, 0, 0);
}
function chain(id) {
  const out = [];
  for (let n = nodes.get(id); n; n = n.parent ? nodes.get(n.parent) : null) out.push(n.id);
  return out.reverse();
}

/**
 * Layered placement of sibling boxes: modules that depend on others sit above them, so shared code
 * ends up at the bottom. Cycles are broken by DFS; rows are ordered by barycenters and wrapped when wide.
 */
/** Architectural tier: presentation (and entry points, tests) on top, data and persistence at the bottom. */
const TIER = { entry: 0, test: 0, ui: 0, api: 1, data: 3, ext: 4 };
const tierOf = n => TIER[n.role] ?? 2;
function placeLayered(kids, edgeMap) {
  const idx = new Map(kids.map((k, i) => [k.id, i]));
  const n = kids.length;
  const out = Array.from({ length: n }, () => []), inn = Array.from({ length: n }, () => []);
  for (const [k, w] of edgeMap) {
    const [a, b] = k.split('|');
    const i = idx.get(a), j = idx.get(b);
    if (i === undefined || j === undefined || i === j) continue;
    out[i].push({ j, w }); inn[j].push({ j: i, w });
  }
  const linked = [], iso = [];
  kids.forEach((k, i) => (out[i].length || inn[i].length ? linked : iso).push(i));

  // break cycles: DFS from nodes with few incoming edges first; back edges are ignored for layering
  const state = new Uint8Array(n), dag = Array.from({ length: n }, () => []);
  const order = [...linked].sort((x, y) => inn[x].length - inn[y].length || out[y].length - out[x].length);
  for (const s of order) {
    if (state[s]) continue;
    const stack = [[s, 0]];
    state[s] = 1;
    while (stack.length) {
      const top = stack[stack.length - 1];
      const [v, ei] = top;
      if (ei < out[v].length) {
        top[1]++;
        const t = out[v][ei].j;
        if (state[t] === 0) { state[t] = 1; dag[v].push(t); stack.push([t, 0]); }
        else if (state[t] === 2) dag[v].push(t);
        // state 1 → back edge, skipped
      } else { state[v] = 2; stack.pop(); }
    }
  }
  // Bands by tier: layering by dependencies happens inside a band; edges that go from a lower band
  // back up (e.g. data → UI) are drawn as upward edges.
  const tier = kids.map(tierOf);
  for (let v = 0; v < n; v++) dag[v] = dag[v].filter(t => tier[t] === tier[v]);
  // height above the sinks
  const hgt = new Int32Array(n).fill(-1);
  const height = v => {
    const st = [v];
    while (st.length) {
      const x = st[st.length - 1];
      if (hgt[x] >= 0) { st.pop(); continue; }
      const pending = dag[x].filter(t => hgt[t] < 0);
      if (pending.length) { st.push(...pending); continue; }
      hgt[x] = dag[x].reduce((m, t) => Math.max(m, hgt[t] + 1), 0);
      st.pop();
    }
    return hgt[v];
  };
  const layers = [], layerTier = [];
  for (const t of [...new Set(linked.map(v => tier[v]))].sort((a, b) => a - b)) {
    const band = linked.filter(v => tier[v] === t);
    let maxH = 0;
    for (const v of band) maxH = Math.max(maxH, height(v));
    const L = Array.from({ length: maxH + 1 }, () => []);
    for (const v of band) L[maxH - hgt[v]].push(v);
    for (const x of L) if (x.length) { layers.push(x); layerTier.push(t); }
  }

  // ordering: barycenter sweeps
  const pos = new Float64Array(n);
  layers.forEach(L => { L.sort((x, y) => kids[x].label.localeCompare(kids[y].label)); L.forEach((v, i) => { pos[v] = i; }); });
  const bary = (v, nb) => { let s = 0, c = 0; for (const { j, w } of nb[v]) { s += pos[j] * w; c += w; } return c ? s / c : pos[v]; };
  for (let it = 0; it < 8; it++) {
    const down = it % 2 === 0;
    const seq = down ? layers.keys() : [...layers.keys()].reverse();
    for (const li of seq) {
      const L = layers[li];
      const b = new Map(L.map(v => [v, bary(v, down ? inn : out)]));
      L.sort((x, y) => b.get(x) - b.get(y));
      L.forEach((v, i) => { pos[v] = i; });
    }
  }

  // Rows: consecutive layers share a row while it is not too wide, so short chains read left to right
  // instead of making the diagram tall; a tier always starts a new row and wide layers wrap.
  const area = kids.reduce((s, k) => s + (k.w + P.gapX) * (k.h + P.gapY), 0);
  const maxRow = Math.max(700, Math.sqrt(area * 3.2), ...kids.map(k => k.w));
  const rows = [];
  let cur = [], cw = 0, curTier = -1;
  const flush = () => { if (cur.length) rows.push(cur); cur = []; cw = 0; };
  layers.forEach((L, li) => {
    const lw = L.reduce((s, v) => s + kids[v].w, 0) + P.gapX * (L.length - 1);
    if (layerTier[li] !== curTier || (cur.length && cw + P.gapX + lw > maxRow)) flush();
    curTier = layerTier[li];
    for (const v of L) {
      const w = kids[v].w;
      if (cur.length && cw + P.gapX + w > maxRow) flush();
      cw += (cur.length ? P.gapX : 0) + w; cur.push(v);
    }
  });
  flush();
  const wrapInto = (list, target, gap) => {
    let cur = [], cw = 0;
    for (const v of list) {
      const w = kids[v].w;
      if (cur.length && cw + gap + w > maxRow) { target.push(cur); cur = []; cw = 0; }
      cw += (cur.length ? gap : 0) + w; cur.push(v);
    }
    if (cur.length) target.push(cur);
  };
  const isoRows = [];
  iso.sort((x, y) => tier[x] - tier[y] || kindRank(kids[x]) - kindRank(kids[y]) || kids[x].label.localeCompare(kids[y].label));
  wrapInto(iso, isoRows, 16);

  const rowW = (r, gap) => r.reduce((s, v) => s + kids[v].w, 0) + gap * (r.length - 1);
  const W = Math.max(0, ...rows.map(r => rowW(r, P.gapX)), ...isoRows.map(r => rowW(r, 16)));
  let y = 0;
  for (const r of rows) {
    let x = (W - rowW(r, P.gapX)) / 2;
    const rh = Math.max(...r.map(v => kids[v].h));
    for (const v of r) { kids[v].rx = x; kids[v].ry = y; x += kids[v].w + P.gapX; }
    y += rh + P.gapY;
  }
  if (rows.length && isoRows.length) y += P.isoGap - P.gapY + 10;
  else if (rows.length) y -= P.gapY;
  for (const r of isoRows) {
    let x = (W - rowW(r, 16)) / 2;
    const rh = Math.max(...r.map(v => kids[v].h));
    for (const v of r) { kids[v].rx = x; kids[v].ry = y; x += kids[v].w + 16; }
    y += rh + 16;
  }
  if (isoRows.length) y -= 16;
  return { w: W, h: Math.max(0, y) };
}

/* ---------- Keeping boxes in place ---------- */
/** Where every drawn box is inside its parent, and how big it is. */
function snapshot() {
  const out = new Map();
  if (root?.w === undefined) return out;
  (function walk(n) {
    for (const c of shownChildren(n)) {
      if (c.rx === undefined) continue;
      out.set(c.id, { rx: c.rx, ry: c.ry, w: c.w, h: c.h });
      if (isContainer(c)) walk(c);
    }
  })(root);
  return out;
}
/**
 * After a fresh layout, puts the boxes that were already drawn back where they were; a box that grew
 * pushes only the boxes in its way (those to its right in its row aside, those below it down).
 */
function holdPlaces(prev) {
  (function pin(n) {
    for (const c of shownChildren(n)) {
      const p = prev.get(c.id);
      if (p) {
        const o = { dx: p.rx - c.bx, dy: p.ry - c.by };
        if (Math.abs(o.dx) < 0.5 && Math.abs(o.dy) < 0.5 && !manual.has(c.id)) offsets.delete(c.id); else offsets.set(c.id, o);
      }
      if (isContainer(c)) pin(c);
    }
  })(root);
  (function fit(n) {
    const kids = shownChildren(n);
    for (const c of kids) if (isContainer(c)) fit(c);
    const held = kids.filter(c => prev.has(c.id));
    fitContainer(n);
    if (!held.length) return;
    makeRoom(n, kids, held, prev);
    fitContainer(n);
  })(root);
  placeAbsolute();
}
function makeRoom(n, kids, held, prev) {
  const moved = new Set();
  const shift = (s, dx, dy) => {
    const o = offsets.get(s.id) || { dx: 0, dy: 0 };
    offsets.set(s.id, { dx: o.dx + dx, dy: o.dy + dy });
    s.rx += dx; s.ry += dy; moved.add(s);
  };
  const grown = held.filter(c => { const p = prev.get(c.id); return c.w > p.w + 0.5 || c.h > p.h + 0.5; })
    .sort((a, b) => a.ry - b.ry || a.rx - b.rx);
  for (const c of grown) {
    const p = prev.get(c.id), dw = c.w - p.w, dh = c.h - p.h;
    moved.add(c);
    const others = held.filter(s => s !== c);
    if (dw > 0.5) for (const s of others) if (s.rx >= c.rx + p.w - 1 && s.ry < c.ry + p.h && s.ry + s.h > c.ry) shift(s, dw, 0);
    if (dh > 0.5) for (const s of others) if (s.ry >= c.ry + p.h - 1 && s.rx < c.rx + c.w && s.rx + s.w > c.rx) shift(s, 0, dh);
  }
  // boxes that were not drawn before go below the ones kept in place
  const fresh = kids.filter(c => !prev.has(c.id));
  if (fresh.length) {
    const y0 = Math.max(0, ...held.map(c => c.ry + c.h)) + P.gapY, by0 = Math.min(...fresh.map(c => c.by)), bx0 = Math.min(...fresh.map(c => c.bx));
    for (const c of fresh) { offsets.set(c.id, { dx: -bx0, dy: y0 - by0 }); c.rx = c.bx - bx0; c.ry = c.by + y0 - by0; moved.add(c); }
  }
  if (!moved.size) return;
  // what still overlaps after that: the lower box moves down, a box that grew stays
  const hit = (a, b) => a.rx < b.rx + b.w && b.rx < a.rx + a.w && a.ry < b.ry + b.h && b.ry < a.ry + a.h;
  for (let it = 0; it < 300; it++) {
    let pair = null;
    for (const m of moved) { for (const s of kids) if (s !== m && hit(m, s)) { pair = [m, s]; break; } if (pair) break; }
    if (!pair) return;
    let [a, b] = pair;
    const ga = grown.includes(a), gb = grown.includes(b);
    if (ga === gb ? b.ry < a.ry || (b.ry === a.ry && b.rx < a.rx) : gb) [a, b] = [b, a];
    shift(b, 0, a.ry + a.h + P.gapY / 2 - b.ry);
  }
}

/** Arranges the boxes inside an opened box in a column, a row or a grid, in their current reading order. */
function arrange(id, how) {
  const n = nodes.get(id);
  if (!n || !isContainer(n)) return;
  const kids = shownChildren(n).filter(c => c.rx !== undefined).sort((a, b) => a.ry - b.ry || a.rx - b.rx);
  if (!kids.length) return;
  const GX = P.gapX, GY = 40;
  const cols = how === 'column' ? 1 : how === 'row' ? kids.length : Math.ceil(Math.sqrt(kids.length));
  const colW = [], rowH = [];
  kids.forEach((c, i) => { const col = i % cols, row = Math.floor(i / cols); colW[col] = Math.max(colW[col] || 0, c.w); rowH[row] = Math.max(rowH[row] || 0, c.h); });
  const colX = [0], rowY = [0];
  for (let i = 1; i < colW.length; i++) colX[i] = colX[i - 1] + colW[i - 1] + GX;
  for (let i = 1; i < rowH.length; i++) rowY[i] = rowY[i - 1] + rowH[i - 1] + GY;
  const prev = snapshot();
  for (const [i, c] of kids.entries()) {
    const rx = colX[i % cols], ry = rowY[Math.floor(i / cols)];
    offsets.set(c.id, { dx: rx - c.bx, dy: ry - c.by }); manual.add(c.id);
    const p = prev.get(c.id); if (p) { p.rx = rx; p.ry = ry; }
  }
  render({ keep: id, stable: prev });   // the box keeps its place; its neighbours make room if it grew
}

/* ---------- Rendering ---------- */
function render({ keep, fast, stable } = {}) {
  if (!A) return;
  let anchor = null;
  if (keep && nodes.get(keep)?.x !== undefined) { const n = nodes.get(keep); anchor = { id: keep, x: n.x, y: n.y }; }
  const prev = stable ? (stable instanceof Map ? stable : snapshot()) : null;
  if (fast) refitAll();
  else { computeVisible(); layoutAll(); if (prev) holdPlaces(prev); }
  if (anchor && nodes.get(anchor.id)?.x !== undefined) {
    const n = nodes.get(anchor.id);
    view.x += (anchor.x - n.x) * view.k; view.y += (anchor.y - n.y) * view.k;
  }
  layerGroups.replaceChildren(); layerEdges.replaceChildren(); layerNodes.replaceChildren();
  (function draw(n) {
    if (n !== root) (isContainer(n) ? drawGroup : drawLeaf)(n);
    if (isContainer(n)) for (const c of shownChildren(n)) draw(c);
  })(root);
  drawEdges();
  applyFocus();
  applyView();
  if (fast) return;
  renderTree();
  renderInspector();
  saveUiLater();
}

function roleColor(n) { return ROLES[n.role]?.color || ROLES.none.color; }
/** Colour marker of a role: external libraries get a dashed outline like their boxes, so they do not look like "Ostatní". */
const EXT_SWATCH = { background: '#fff', border: '1.5px dashed #71717a', boxSizing: 'border-box' };
const swatch = (role, color) => role === 'ext' ? EXT_SWATCH : { background: color || ROLES[role]?.color || ROLES.none.color };

function drawGroup(n) {
  const g = el('g', { class: `group depth-${n.depth % 2 ? 'odd' : 'even'}${n.kind === 'extroot' ? ' ext' : ''}${selected === n.id ? ' selected' : ''}`, 'data-id': n.id, transform: `translate(${n.x},${n.y})` }, layerGroups);
  el('rect', { class: 'box', width: n.w, height: n.h, rx: 14 }, g);
  const head = el('g', { class: 'head', 'data-id': n.id }, g);
  el('rect', { class: 'head-bg', width: n.w, height: 36, rx: 14 }, head);
  el('rect', n.role === 'ext' ? { x: 14.75, y: 14.75, width: 8.5, height: 8.5, rx: 2.5, fill: '#fff', stroke: '#71717a', 'stroke-width': 1.5, 'stroke-dasharray': '2.5 1.5' } : { x: 14, y: 14, width: 10, height: 10, rx: 3, fill: roleColor(n) }, head);
  const title = el('text', { class: 'title', x: 32, y: 23.5 }, head);
  title.textContent = fitText(n.label, n.w - 150, F_TITLE);
  const t = el('text', { class: 'sub', x: 32 + textW(title.textContent, F_TITLE) + 10, y: 23.5 }, head);
  t.textContent = subLabel(n);
  const d = docOf(n);
  if (d) {
    const x = 32 + textW(title.textContent, F_TITLE) + 10 + textW(t.textContent, F_SUB) + 14, room = n.w - x - 40;
    if (room > 60) { const dt = el('text', { class: 'doc', x, y: 23.5 }, head); dt.textContent = fitText(d, room, F_DOC); }
  }
  toggleBtn(head, n.w - 22, 19, true, n.id);
}

function drawLeaf(n) {
  const cls = ['node', n.kind];
  if (n.test) cls.push('test');
  if (selected === n.id) cls.push('selected');
  const g = el('g', { class: cls.join(' '), 'data-id': n.id, transform: `translate(${n.x},${n.y})` }, layerNodes);
  if (n.kind === 'fn') {
    el('rect', { class: 'card', width: n.w, height: n.h, rx: 8 }, g);
    el('rect', { class: 'stripe', x: 0, y: 0, width: 4, height: n.h, rx: 2, fill: roleColor(n) }, g);
    const glyph = el('text', { class: 'fn-glyph', x: 13, y: n.h / 2 + 4.5, fill: langColor(n.lang) }, g);
    glyph.textContent = n.fname === '‹modul›' ? '▸' : 'ƒ';
    const dl = docLines(n, n.w - docInset(n) - 12), ty = dl.length ? 20 : n.h / 2 + 4.5;
    glyph.setAttribute('y', ty);
    const lines = el('text', { class: 'file-lines', x: n.w - 10, y: ty - 0.5, 'text-anchor': 'end' }, g);
    lines.textContent = 'ř. ' + n.line;
    const t = el('text', { class: 'file-name', x: 28, y: ty }, g);
    t.textContent = fitText(n.label, n.w - 44 - textW(lines.textContent, `400 11px ${FONT}`), F_FILE);
    drawDoc(g, dl, 28, ty + 16);
  } else if (n.kind === 'file') {
    const opens = isFolder(n);
    el('rect', { class: 'card', width: n.w, height: n.h, rx: 8 }, g);
    el('rect', { class: 'stripe', x: 0, y: 0, width: 4, height: n.h, rx: 2, fill: roleColor(n) }, g);
    const dl = docLines(n, n.w - docInset(n) - 12), ty = dl.length ? 22 : n.h / 2 + 4.5;
    el('circle', { cx: 18, cy: ty - 4.5, r: 4, fill: langColor(n.lang) }, g);
    const lines = el('text', { class: 'file-lines', x: n.w - (opens ? 34 : 10), y: ty - 0.5, 'text-anchor': 'end' }, g);
    lines.textContent = CALLS() && n.fns ? fmt(n.fns) + ' ƒ' : fmt(n.lines);
    if (opens) toggleBtn(g, n.w - 17, ty - 4.5, false, n.id);
    const t = el('text', { class: 'file-name', x: 30, y: ty }, g);
    t.textContent = fitText(n.label, n.w - 46 - (opens ? 24 : 0) - textW(lines.textContent, `400 11px ${FONT}`), F_FILE);
    drawDoc(g, dl, 30, ty + 17);
  } else if (n.kind === 'ext') {
    el('rect', { class: 'card', width: n.w, height: n.h, rx: n.h / 2 }, g);
    const t = el('text', { class: 'file-name', x: n.w / 2, y: n.h / 2 + 4.5, 'text-anchor': 'middle' }, g);
    t.textContent = fitText(n.label, n.w - 24, F_FILE);
  } else {
    // collapsed directory: a little stack of cards
    el('rect', { class: 'stack', x: 5, y: 5, width: n.w, height: n.h, rx: 10 }, g);
    el('rect', { class: 'card', width: n.w, height: n.h, rx: 10 }, g);
    if (n.role !== 'ext') el('rect', { class: 'stripe', x: 0, y: 10, width: 4, height: n.h - 20, rx: 2, fill: roleColor(n) }, g);
    const t = el('text', { class: 'title', x: 16, y: 25 }, g);
    t.textContent = fitText(n.label, n.w - 54, F_TITLE);
    const s = el('text', { class: 'sub', x: 16, y: 42 }, g);
    s.textContent = fitText(subLabel(n), n.w - 26, F_SUB);
    const dl = docLines(n, n.w - docInset(n) - 12);
    drawDoc(g, dl, 16, 59);
    const barY = 51 + (dl.length ? dl.length * DOC_LH + 2 : 0);
    // language bar
    if (n.kind === 'dir' || n.kind === 'file') {
      const total = n.lines || 1;
      let x = 16;
      const bw = n.w - 32;
      for (const [l, c] of Object.entries(n.langs).sort((a, b) => b[1] - a[1])) {
        const w = Math.max(1.5, (c / total) * bw);
        if (x + w > 16 + bw + 0.5) break;
        el('rect', { x, y: barY, width: w, height: 4, fill: langColor(l) }, g);
        x += w;
      }
    }
    toggleBtn(g, n.w - 18, 18, false, n.id);
  }
}

function drawDoc(g, lines, x, y) {
  if (!lines.length) return;
  const t = el('text', { class: 'doc', x, y }, g);
  lines.forEach((l, i) => { const s = el('tspan', { x, dy: i ? DOC_LH : 0 }, t); s.textContent = l; });
}
function toggleBtn(parent, cx, cy, open, id) {
  const b = el('g', { class: 'toggle-btn', 'data-toggle': id, transform: `translate(${cx},${cy})` }, parent);
  el('circle', { r: 9 }, b);
  el('path', { d: open ? 'M-4,0 H4' : 'M-4,0 H4 M0,-4 V4' }, b);
  const t = el('title', {}, b); t.textContent = open ? 'Sbalit' : 'Rozbalit';
}

function edgeGeometry() {
  // ports: spread edge ends along the box sides, ordered by where the other end is
  const outs = new Map(), ins = new Map();
  for (const e of vis.edges) {
    const a = nodes.get(e.a), b = nodes.get(e.b);
    if (a?.x === undefined || b?.x === undefined) { e.hidden = true; continue; }
    e.hidden = false;
    const ac = a.y + a.h / 2, bc = b.y + b.h / 2;
    e.dir = b.y >= a.y + a.h - 2 ? 'down' : b.y + b.h <= a.y + 2 ? 'up' : 'side';
    if (e.dir === 'side') continue;
    (outs.get(e.a) || outs.set(e.a, []).get(e.a)).push(e);
    (ins.get(e.b) || ins.set(e.b, []).get(e.b)).push(e);
    e._ac = ac; e._bc = bc;
  }
  const spread = (list, n, key, other) => {
    list.sort((x, y) => key(x) - key(y));
    const span = Math.min(n.w * 0.7, list.length * 14);
    list.forEach((e, i) => { e[other] = n.x + n.w / 2 + (list.length === 1 ? 0 : -span / 2 + (span * i) / (list.length - 1)); });
  };
  for (const [id, list] of outs) { const n = nodes.get(id); spread(list, n, e => { const b = nodes.get(e.b); return b.x + b.w / 2; }, 'sx'); }
  for (const [id, list] of ins) { const n = nodes.get(id); spread(list, n, e => { const a = nodes.get(e.a); return a.x + a.w / 2; }, 'tx'); }
}

function edgePath(e) {
  const a = nodes.get(e.a), b = nodes.get(e.b);
  if (e.dir === 'down') {
    const sy = a.y + a.h, ty = b.y - 7;
    const d = Math.max(24, (ty - sy) * 0.5);
    return { d: `M${e.sx},${sy} C${e.sx},${sy + d} ${e.tx},${ty - d} ${e.tx},${ty}`, end: [e.tx, ty, Math.PI / 2] };
  }
  if (e.dir === 'up') {
    const sy = a.y, ty = b.y + b.h + 7;
    const d = Math.max(30, (sy - ty) * 0.5);
    return { d: `M${e.sx},${sy} C${e.sx},${sy - d} ${e.tx},${ty + d} ${e.tx},${ty}`, end: [e.tx, ty, -Math.PI / 2] };
  }
  // side by side: neighbours get a short horizontal curve, boxes further apart an arc above the row
  const right = b.x > a.x;
  const gap = right ? b.x - (a.x + a.w) : a.x - (b.x + b.w);
  if (gap > P.gapX * 1.6) {
    const sx = right ? a.x + a.w * 0.75 : a.x + a.w * 0.25, tx = right ? b.x + b.w * 0.25 : b.x + b.w * 0.75;
    const top = Math.min(a.y, b.y), lift = Math.min(P.gapY * 0.75, 22 + gap * 0.06);
    const ty = b.y - 7;
    return { d: `M${sx},${a.y} C${sx},${top - lift} ${tx},${top - lift} ${tx},${ty}`, end: [tx, ty, Math.PI / 2] };
  }
  const sx = right ? a.x + a.w : a.x, tx = right ? b.x - 7 : b.x + b.w + 7;
  const sy = a.y + a.h / 2, ty = b.y + Math.min(b.h / 2, 22);
  const d = Math.max(30, Math.abs(tx - sx) * 0.4) * (right ? 1 : -1);
  return { d: `M${sx},${sy} C${sx + d},${sy} ${tx - d},${ty} ${tx},${ty}`, end: [tx, ty, right ? 0 : Math.PI] };
}

function drawEdges() {
  edgeGeometry();
  const maxN = Math.max(1, ...vis.edges.map(e => e.n));
  for (const e of vis.edges) {
    if (e.hidden) continue;
    const id = 'e:' + e.a + '|' + e.b;
    const cls = ['edge'];
    if (e.dir === 'up' || (e.dir === 'side' && nodes.get(e.b).x < nodes.get(e.a).x)) cls.push('up');
    if (e.b.startsWith('x:')) cls.push('ext');
    if (selected === id) cls.push('selected');
    const g = el('g', { class: cls.join(' '), 'data-edge': id }, layerEdges);
    const { d, end } = edgePath(e);
    const w = 1.1 + 2.6 * Math.log1p(e.n) / Math.log1p(maxN);
    el('path', { class: 'hit', d }, g);
    el('path', { class: 'line', d, 'stroke-width': w.toFixed(2) }, g);
    const [x, y, ang] = end, s = 5 + w;
    const tipX = x + Math.cos(ang) * 7, tipY = y + Math.sin(ang) * 7;
    const l = [tipX - Math.cos(ang - 0.42) * (s + 2), tipY - Math.sin(ang - 0.42) * (s + 2)];
    const r = [tipX - Math.cos(ang + 0.42) * (s + 2), tipY - Math.sin(ang + 0.42) * (s + 2)];
    el('path', { class: 'arrow', d: `M${tipX},${tipY} L${l[0]},${l[1]} L${r[0]},${r[1]} z` }, g);
  }
}

/* ---------- Focus highlighting ---------- */
function applyFocus() {
  const focus = hovered || (selected && !selected.startsWith('e:') ? selected : null);
  svg.classList.toggle('focus', !!focus && nodes.has(focus));
  $$('.hl, .hl-in, .hl-out', svg).forEach(x => x.classList.remove('hl', 'hl-in', 'hl-out'));
  if (!focus || !nodes.has(focus)) return;
  const inside = id => id === focus || isAncestor(focus, id);
  const mark = (id, cls) => { const x = layerNodes.querySelector(`[data-id="${CSS.escape(id)}"]`); if (x) x.classList.add('hl', cls); };
  for (const id of [focus]) { const x = layerNodes.querySelector(`[data-id="${CSS.escape(id)}"]`); if (x) x.classList.add('hl'); }
  // descendants of an expanded container stay visible
  if (isContainer(nodes.get(focus))) $$('#layer-nodes .node', svg).forEach(x => { if (inside(x.dataset.id)) x.classList.add('hl'); });
  for (const e of vis.edges) {
    const ia = inside(e.a), ib = inside(e.b);
    if (ia === ib) continue;
    const ge = layerEdges.querySelector(`[data-edge="${CSS.escape('e:' + e.a + '|' + e.b)}"]`);
    if (ge) ge.classList.add('hl', ia ? 'hl-out' : 'hl-in');
    if (ia) mark(e.b, 'hl-out'); else mark(e.a, 'hl-in');
  }
}

/* ---------- View: zoom & pan ---------- */
function applyView() {
  const tr = `translate(${view.x},${view.y}) scale(${view.k})`;
  world.setAttribute('transform', tr);
  gridPat.setAttribute('patternTransform', tr);
  bg.setAttribute('fill', !prefs.grid || view.k < 0.3 ? 'transparent' : 'url(#grid)');
  zoomLabel.textContent = Math.round(view.k * 100) + ' %';
  scheduleMinimap();
  saveUiLater();
}
function zoomAt(sx, sy, k) {
  k = clamp(k, MIN_ZOOM, MAX_ZOOM);
  const r = svg.getBoundingClientRect();
  const px = sx - r.left, py = sy - r.top;
  const wx = (px - view.x) / view.k, wy = (py - view.y) / view.k;
  view.k = k; view.x = px - wx * k; view.y = py - wy * k;
  applyView();
}
function zoomCenter(k) { const r = svg.getBoundingClientRect(); zoomAt(r.left + r.width / 2, r.top + r.height / 2, k); }
/** Screen area not covered by the side panels. */
function freeArea() {
  const r = svg.getBoundingClientRect();
  const left = $('#sidebar').offsetParent ? 312 : 0;
  const right = inspector.hidden ? 0 : 354;
  const code = document.body.classList.contains('code-open') ? $('#code-view').offsetHeight + 12 : 0;
  return { x: left, y: 64, w: r.width - left - right, h: Math.max(120, r.height - 64 - 80 - code) };
}
function centerOn(wx, wy) {
  const f = freeArea();
  view.x = f.x + f.w / 2 - wx * view.k;
  view.y = f.y + f.h / 2 - wy * view.k;
  applyView();
}
function zoomToFit() {
  if (!root?.w) return;
  const f = freeArea();
  const k = clamp(Math.min((f.w - 60) / root.w, (f.h - 40) / root.h, 1.2), MIN_ZOOM, MAX_ZOOM);
  view.k = k;
  view.x = f.x + (f.w - root.w * k) / 2;
  view.y = f.y + Math.max(10, (f.h - root.h * k) / 2);
  applyView();
}
function revealNode(id) {
  const n = nodes.get(id);
  if (n?.x === undefined) return;
  const r = svg.getBoundingClientRect(), f = freeArea();
  const sx = n.x * view.k + view.x, sy = n.y * view.k + view.y;
  const fits = sx >= f.x && sy >= f.y && sx + n.w * view.k <= f.x + f.w && sy + n.h * view.k <= f.y + f.h;
  if (fits) return;
  if (n.w * view.k > f.w || n.h * view.k > f.h) view.k = clamp(Math.min(f.w / n.w, f.h / n.h) * 0.85, MIN_ZOOM, 1.2);
  void r;
  centerOn(n.x + n.w / 2, n.y + n.h / 2);
}

let zoomTarget = null, zoomAnchor = null, zoomRaf = 0;
svg.addEventListener('wheel', ev => {
  ev.preventDefault();
  const scale = ev.deltaMode === 1 ? 16 : 1;
  if (!ev.ctrlKey && !ev.metaKey && Math.abs(ev.deltaY) < 40 && ev.deltaMode === 0) {
    // trackpad two-finger scroll pans
    view.x -= ev.deltaX; view.y -= ev.deltaY;
    applyView();
    return;
  }
  wheelZoom(ev.clientX, ev.clientY, ev.deltaY * (ev.deltaMode === 2 ? 400 : scale), ev.ctrlKey);
}, { passive: false });
function wheelZoom(cx, cy, dy, pinch) {
  if (pinch && Math.abs(dy) < 40) { zoomTarget = null; zoomAt(cx, cy, view.k * Math.exp(-dy * 0.012)); return; }
  dy = clamp(dy, -150, 150);
  const base = zoomTarget ?? view.k;
  zoomTarget = clamp(base * Math.exp(-dy * 0.0022), MIN_ZOOM, MAX_ZOOM);
  zoomAnchor = { x: cx, y: cy };
  if (!zoomRaf) zoomRaf = requestAnimationFrame(zoomStep);
}
function zoomStep() {
  zoomRaf = 0;
  if (zoomTarget === null) return;
  const lk = Math.log(view.k), lt = Math.log(zoomTarget);
  if (Math.abs(lt - lk) < 0.002) { zoomAt(zoomAnchor.x, zoomAnchor.y, zoomTarget); zoomTarget = null; return; }
  zoomAt(zoomAnchor.x, zoomAnchor.y, Math.exp(lk + (lt - lk) * 0.28));
  zoomRaf = requestAnimationFrame(zoomStep);
}

/* ---------- Pointer interaction ---------- */
let drag = null;
svg.addEventListener('pointerdown', ev => {
  if (ev.button !== 0 && ev.button !== 1) return;
  hideTooltip();
  drag = { x: ev.clientX, y: ev.clientY, vx: view.x, vy: view.y, moved: false, target: ev.target };
  // a box (or the header of an opened module) is moved with the left button; elsewhere the canvas pans
  const nodeEl = ev.button === 0 && !ev.target.closest?.('[data-toggle]') && ev.target.closest?.('.node, .group .head');
  const n = nodeEl && nodes.get(nodeEl.dataset.id);
  if (n && n !== root && n.parent) {
    const o = offsets.get(n.id) || { dx: 0, dy: 0 };
    drag.node = n.id; drag.dx0 = o.dx; drag.dy0 = o.dy;
  }
  svg.setPointerCapture(ev.pointerId);
});
let dragRaf = 0;
svg.addEventListener('pointermove', ev => {
  if (drag) {
    const dx = ev.clientX - drag.x, dy = ev.clientY - drag.y;
    if (!drag.moved && Math.hypot(dx, dy) > 3) { drag.moved = true; svg.classList.add(drag.node ? 'moving' : 'panning'); hideTooltip(); }
    if (!drag.moved) return;
    if (!drag.node) { view.x = drag.vx + dx; view.y = drag.vy + dy; applyView(); return; }
    const n = nodes.get(drag.node);
    // stays inside its parent: not above or left of the parent's content; the parent grows to the right and down
    const o = { dx: Math.max(-n.bx, drag.dx0 + dx / view.k), dy: Math.max(-n.by, drag.dy0 + dy / view.k) };
    offsets.set(n.id, o);
    if (!dragRaf) dragRaf = requestAnimationFrame(() => { dragRaf = 0; render({ fast: true }); });
    return;
  }
  const t = ev.target;
  const edgeEl = t.closest?.('[data-edge]');
  const nodeEl = t.closest?.('.node, .group .head');
  const id = nodeEl?.dataset.id || null;
  if (id !== hovered) { hovered = id; applyFocus(); }
  if (edgeEl) showEdgeTooltip(edgeEl.dataset.edge, ev);
  else if (nodeEl && nodes.get(id)) showNodeTooltip(nodes.get(id), ev);
  else hideTooltip();
});
svg.addEventListener('pointerleave', () => { if (hovered) { hovered = null; applyFocus(); } hideTooltip(); });
svg.addEventListener('pointerup', ev => {
  if (!drag) return;
  const d = drag; drag = null;
  svg.classList.remove('panning', 'moving');
  if (d.moved) {
    if (d.node) {
      cancelAnimationFrame(dragRaf); dragRaf = 0;
      const o = offsets.get(d.node);
      if (o && Math.abs(o.dx) < 1 && Math.abs(o.dy) < 1) { offsets.delete(d.node); manual.delete(d.node); }
      else manual.add(d.node);
      render({ keep: d.node });   // siblings make room for a module that grew; the moved box stays under the cursor
    }
    return;
  }
  const t = d.target;
  const tog = t.closest?.('[data-toggle]');
  if (tog) { toggle(tog.dataset.toggle); return; }
  const edgeEl = t.closest?.('[data-edge]');
  if (edgeEl) { select(edgeEl.dataset.edge); return; }
  const nodeEl = t.closest?.('.node, .group .head, .group');
  if (nodeEl) { select(nodeEl.dataset.id); return; }
  select(null);
});
svg.addEventListener('dblclick', ev => {
  const nodeEl = ev.target.closest?.('.node, .group .head');
  if (!nodeEl || ev.target.closest('[data-toggle]')) return;
  const n = nodes.get(nodeEl.dataset.id);
  if (n && isFolder(n)) toggle(n.id);
  else if (n && (n.kind === 'file' || n.kind === 'fn')) openCode(n);
});

function showNodeTooltip(n, ev) {
  let html = `<b>${esc(n.kind === 'ext' ? n.label : (n.path || n.label))}</b>`;
  if (n.kind === 'ext') html += `<br><small>${esc(n.eco || 'externí')} · používá ${filesLabel(countUsers(n))}</small>`;
  else if (n.kind === 'fn') html = `<b>${esc((n.cls ? n.cls + '.' : '') + n.label)}</b><br><small>${esc(n.path)}:${n.line} · ${linesLabel(n.lines)}</small>`;
  else if (n.kind === 'cls') html += `<br><small>třída ${esc(n.label)} · ${subLabel(n)}${isContainer(n) ? '' : ' · dvojklik rozbalí'}</small>`;
  else if (n.kind === 'file' && isFolder(n)) html += `<br><small>${subLabel(n)}${isContainer(n) ? '' : ' · dvojklik rozbalí'}</small>`;
  else if (n.kind === 'file') html += `<br><small>${langName(n.lang)} · ${linesLabel(n.lines)} · ${ROLES[n.role].name}</small>`;
  else if (n.kind === 'dir') html += `<br><small>${subLabel(n)} · ${ROLES[n.role].name}${isContainer(n) ? '' : ' · dvojklik rozbalí'}</small>`;
  if (n.doc) html += `<div class="tt-doc">${esc(n.doc)}</div>`;
  showTooltip(html, ev);
}
function showEdgeTooltip(eid, ev) {
  const e = findEdge(eid);
  if (!e) return hideTooltip();
  const a = nodes.get(e.a), b = nodes.get(e.b);
  showTooltip(`${esc(a.label)} → ${esc(b.label)}<br><small>${edgeLabel(e.n)}${e.dir === 'up' ? (CALLS() ? ' · volání zpět nahoru (rekurze, cyklus, nebo z nižší vrstvy do vyšší)' : ' · vede proti směru vrstev (cyklus, nebo nižší vrstva závisí na vyšší)') : ''}</small>`, ev);
}
function showTooltip(html, ev) {
  tooltip.innerHTML = html; tooltip.hidden = false;
  const r = tooltip.getBoundingClientRect();
  tooltip.style.left = Math.min(ev.clientX + 14, innerWidth - r.width - 8) + 'px';
  tooltip.style.top = Math.min(ev.clientY + 16, innerHeight - r.height - 8) + 'px';
}
function hideTooltip() { tooltip.hidden = true; }
const esc = s => String(s).replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[c]);
const findEdge = eid => vis.edges.find(e => 'e:' + e.a + '|' + e.b === eid);
const countUsers = n => leafEdges.filter(e => e.b === n.id).length;

/* ---------- Commands ---------- */
function toggle(id, open) {
  const n = nodes.get(id);
  if (!n || n === root) return;
  const isOpen = expanded.has(id);
  if (open === undefined) open = !isOpen;
  if (open === isOpen) return;
  if (open) expanded.add(id); else {
    expanded.delete(id);
    // a class id only exists in the calls view: judge it by its file
    for (const x of [...expanded]) if (isAncestor(id, nodes.has(x) ? x : x.replace(/^c:(\d+):.*$/, 'f:$1'))) expanded.delete(x);
    if (selected && selected !== id && nodes.has(selected) && isAncestor(id, selected)) selected = id;
  }
  if (n.kind === 'extroot' && open && !prefs.ext) prefs.ext = true;
  render({ keep: id, stable: true });
}
/** While the source panel is open it follows the selection. */
function syncCode(id) {
  const n = id && nodes.get(id);
  if (n && (n.kind === 'file' || n.kind === 'fn' || n.kind === 'cls') && !$('#code-view').hidden) openCode(n);
}
function select(id) {
  selected = id;
  syncCode(id);
  $$('.selected', svg).forEach(x => x.classList.remove('selected'));
  if (id?.startsWith('e:')) layerEdges.querySelector(`[data-edge="${CSS.escape(id)}"]`)?.classList.add('selected');
  else if (id) svg.querySelector(`.node[data-id="${CSS.escape(id)}"], .group[data-id="${CSS.escape(id)}"]`)?.classList.add('selected');
  applyFocus();
  renderInspector();
  renderTree();
}
/** Expands the ancestors of a node so it is drawn, selects it and scrolls it into view. */
function goTo(id) {
  const n = nodes.get(id);
  if (!n) return;
  if (n.kind === 'ext' || n.kind === 'extroot') { if (!prefs.ext) { prefs.ext = true; savePrefs(); syncChecks(); } }
  for (let p = n.parent ? nodes.get(n.parent) : null; p && p !== root; p = p.parent ? nodes.get(p.parent) : null) expanded.add(p.id);
  selected = id;
  render();
  revealNode(id);
  syncCode(id);
}
function expandLevel() {
  const cands = [];
  (function walk(n) { for (const c of shownChildren(n)) { if (!isFolder(c) || c.kind === 'extroot') continue; if (expanded.has(c.id)) walk(c); else cands.push(c); } })(root);
  if (!cands.length) return toast('Vše je rozbalené');
  cands.forEach(c => expanded.add(c.id));
  render();
  zoomToFit();
}
/** Expands level by level down to the leaves; stops early when the drawing would get too big to stay usable. */
function expandAll() {
  const MAX_BOXES = 1500;
  let boxes = 0, levels = 0, stopped = false;
  (function count(n) { for (const c of shownChildren(n)) { boxes++; if (isContainer(c)) count(c); } })(root);
  for (;;) {
    const cands = [];
    (function walk(n) { for (const c of shownChildren(n)) { if (!isFolder(c) || c.kind === 'extroot') continue; if (expanded.has(c.id)) walk(c); else cands.push(c); } })(root);
    if (!cands.length) break;
    const more = cands.reduce((s, c) => s + shownChildren(c).length, 0);
    if (levels && boxes + more > MAX_BOXES) { stopped = true; break; }
    cands.forEach(c => expanded.add(c.id));
    boxes += more; levels++;
  }
  if (!levels) return toast('Vše je rozbalené');
  render();
  zoomToFit();
  if (stopped) toast(`Rozbaleno jen do hloubky, kterou jde ještě rozumně vykreslit (${boxes} prvků); dál rozbalte jednotlivé bloky`);
}
function applyEdges() { svg.classList.toggle('no-edges', !prefs.edges); }

const COMMANDS = {
  new: () => openStart(),
  reanalyze: () => reanalyze(),
  'export-svg': () => exportSvg(),
  'export-png': () => exportPng(),
  'export-mermaid': () => exportMermaid(),
  'export-json': () => download(`${fileBase()}.codeboard.json`, new Blob([JSON.stringify(A, null, 1)], { type: 'application/json' })),
  'toggle-tests': () => { prefs.tests = !prefs.tests; savePrefs(); rebuild(); toast(prefs.tests ? 'Testy zobrazeny' : 'Testy skryty'); },
  'toggle-ext': () => { prefs.ext = !prefs.ext; savePrefs(); render(); toast(prefs.ext ? 'Externí knihovny zobrazeny' : 'Externí knihovny skryty'); },
  'toggle-isolated': () => { if (CALLS()) prefs.isolatedCalls = !prefs.isolatedCalls; else prefs.isolated = !prefs.isolated; savePrefs(); render(); },
  'mode-deps': () => setMode('deps'),
  'mode-calls': () => setMode('calls'),
  'toggle-grid': () => { prefs.grid = !prefs.grid; savePrefs(); applyView(); },
  'toggle-docs': () => { prefs.docs = !prefs.docs; savePrefs(); render(); toast(prefs.docs ? 'Popisy z komentářů zobrazeny' : 'Popisy z komentářů skryty'); },
  'expand-level': () => expandLevel(),
  'expand-all': () => expandAll(),
  'toggle-edges': () => { prefs.edges = !prefs.edges; savePrefs(); applyEdges(); toast(prefs.edges ? 'Spojnice zobrazeny' : 'Spojnice skryty: u vybraného nebo najetého prvku zůstávají vidět'); },
  'collapse-all': () => { expanded = new Set(); render(); zoomToFit(); },
  'auto-expand': () => { autoExpand(); render(); zoomToFit(); },
  'reset-layout': () => { const had = manual.size; offsets = new Map(); manual = new Set(); render(); toast(had ? 'Ruční posuny zrušeny' : 'Nic nebylo ručně posunuto'); },
  'zoom-fit': () => zoomToFit(),
  'zoom-100': () => zoomCenter(1),
};
function run(cmd) { closeMenus(); COMMANDS[cmd]?.(); syncChecks(); }
function syncChecks() {
  const on = { 'toggle-tests': prefs.tests, 'toggle-ext': prefs.ext, 'toggle-isolated': showIsolated(), 'toggle-grid': prefs.grid, 'toggle-docs': prefs.docs, 'toggle-edges': prefs.edges, 'mode-deps': !CALLS(), 'mode-calls': CALLS() };
  document.body.classList.toggle('mode-calls', CALLS());
  applyEdges();
  for (const [cmd, v] of Object.entries(on)) $$(`[data-cmd="${cmd}"]`).forEach(b => b.classList.toggle('on', v));
}
function setMode(m) {
  if (m === mode || !A) return;
  if (m === 'calls' && !A.functions) { toast('Analýza je ze starší verze bez volání: použijte File › Znovu analyzovat'); return; }
  saveUiNow();
  mode = m;
  const u = new URL(location.href);
  if (m === 'calls') u.searchParams.set('v', 'calls'); else u.searchParams.delete('v');
  history.replaceState(null, '', u);
  hovered = null;
  searchInput.value = '';
  // Expansion, hand-made moves and the viewport are shared by both views, so boxes stay in place.
  buildModel();
  if (selected && (selected.startsWith('e:') || !nodes.has(selected))) selected = null;
  renderRepoCard();
  renderLegend();
  render();
  syncChecks();
}
function rebuild() {
  buildModel();
  if (selected && !selected.startsWith('e:') && !nodes.has(selected)) selected = null;
  render();
}

/* ---------- Menus ---------- */
function closeMenus() { $$('.menu.open').forEach(m => m.classList.remove('open')); }
$$('.menu-btn').forEach(b => b.addEventListener('click', ev => {
  ev.stopPropagation();
  const m = b.parentElement, was = m.classList.contains('open');
  closeMenus();
  if (!was) { m.classList.add('open'); if (m.dataset.menu === 'file') loadRecent(); }
}));
$$('.menu-btn').forEach(b => b.addEventListener('mouseenter', () => {
  if ($('.menu.open') && !b.parentElement.classList.contains('open')) { closeMenus(); b.parentElement.classList.add('open'); if (b.parentElement.dataset.menu === 'file') loadRecent(); }
}));
document.addEventListener('click', ev => {
  const c = ev.target.closest('[data-cmd]');
  if (c) { ev.preventDefault(); run(c.dataset.cmd); return; }
  if (!ev.target.closest('.menu')) closeMenus();
});
$$('[data-zoom]').forEach(b => b.addEventListener('click', () => {
  const z = b.dataset.zoom;
  if (z === 'in') zoomCenter(view.k * 1.25);
  else if (z === 'out') zoomCenter(view.k / 1.25);
  else if (z === 'reset') zoomCenter(1);
  else zoomToFit();
}));
$('#copy-link').addEventListener('click', async () => {
  try { await navigator.clipboard.writeText(location.href); toast('Odkaz zkopírován'); }
  catch { toast(location.href); }
});

document.addEventListener('keydown', ev => {
  if (ev.target.closest('input, textarea, select') || startDialog.open) {
    if (ev.key === 'Escape' && ev.target === searchInput) { searchInput.value = ''; renderTree(); searchInput.blur(); }
    return;
  }
  const mod = ev.metaKey || ev.ctrlKey;
  if (mod && ev.key === '0') { ev.preventDefault(); zoomCenter(1); return; }
  if (mod && (ev.key === '=' || ev.key === '+')) { ev.preventDefault(); zoomCenter(view.k * 1.25); return; }
  if (mod && ev.key === '-') { ev.preventDefault(); zoomCenter(view.k / 1.25); return; }
  if (mod) return;
  if (ev.key === '!' || (ev.shiftKey && ev.code === 'Digit1')) { ev.preventDefault(); zoomToFit(); return; }
  if (ev.key === 'Escape') { closeMenus(); select(null); return; }
  if (ev.key === 'n' || ev.key === 'N') { ev.preventDefault(); openStart(); return; }
  if (!A) return;
  if (ev.key === '/') { ev.preventDefault(); searchInput.focus(); return; }
  if (ev.key === '1') run('mode-deps');
  else if (ev.key === '2') run('mode-calls');
  else if (ev.key === 't' || ev.key === 'T') run('toggle-tests');
  else if (ev.key === 'd' || ev.key === 'D') run('toggle-docs');
  else if ((ev.key === 'c' || ev.key === 'C') && selected && nodes.has(selected)) openCode(nodes.get(selected));
  else if ((ev.key === 'e' || ev.key === 'E') && !CALLS()) run('toggle-ext');
  else if (ev.key === 'l' || ev.key === 'L') run('toggle-edges');
  else if (ev.key === '}') run('expand-all');
  else if (ev.key === ']') run('expand-level');
  else if (ev.key === '[') run('collapse-all');
  else if (ev.key === 'r' || ev.key === 'R') run('auto-expand');
  else if ((ev.key === 'Enter' || ev.key === ' ') && selected && nodes.has(selected)) { ev.preventDefault(); toggle(selected); }
  else if (ev.key === 'Backspace' && selected && nodes.has(selected)) {
    const p = nodes.get(selected).parent;
    if (p && p !== root.id) { toggle(p, false); select(p); }
  }
});
window.addEventListener('resize', () => scheduleMinimap());

/* ---------- Sidebar: repository card, tree, legend ---------- */
function renderRepoCard() {
  const r = A.repo || {}, s = A.stats || {};
  const langs = Object.entries(s.languages || {}).filter(([, v]) => v.lines > 0);
  const totalLines = langs.reduce((t, [, v]) => t + v.lines, 0) || 1;
  const card = $('#repo-card');
  card.replaceChildren(
    h('div', { class: 'rc-meta' },
      r.commit ? h('span', {}, 'commit ', h('code', {}, r.commit.slice(0, 7)), r.commitDate ? ` · ${new Date(r.commitDate).toLocaleDateString('cs-CZ')}` : '') : null,
      h('br'), `analyzováno ${timeAgo(r.analyzedAt)} · ${String(s.seconds ?? '').replace('.', ',')} s`),
    h('div', { class: 'rc-stats' },
      h('div', { class: 'rc-stat' }, h('b', {}, fmt(s.sourceFiles)), h('span', {}, 'zdrojových souborů')),
      h('div', { class: 'rc-stat' }, h('b', {}, fmt(s.lines)), h('span', {}, 'řádků kódu')),
      CALLS() ? h('div', { class: 'rc-stat' }, h('b', {}, fmt(A.functions?.length || 0)), h('span', {}, 'funkcí a metod'))
        : h('div', { class: 'rc-stat' }, h('b', {}, fmt(A.externals?.length || 0)), h('span', {}, 'knihoven'))),
    h('div', { class: 'langbar' }, langs.map(([l, v]) => h('span', { style: { width: (v.lines / totalLines * 100) + '%', background: langColor(l) }, title: `${langName(l)} ${Math.round(v.lines / totalLines * 100)} %` }))),
    h('div', { class: 'langs-legend' }, langs.slice(0, 6).map(([l, v]) => h('span', {}, h('i', { style: { background: langColor(l) } }), `${langName(l)} ${(v.lines / totalLines * 100).toFixed(v.lines / totalLines < 0.1 ? 1 : 0).replace('.', ',')} %`))),
    A.tech?.length ? h('div', { class: 'tech' }, A.tech.map(t => h('span', { class: 'chip', title: t.cat }, h('i', { style: { background: TECH_COLORS[t.cat] || '#a1a1aa' } }), t.name))) : null,
    ...(A.warnings || []).map(w => h('div', { class: 'warn' }, '⚠ ' + w)),
  );
}

function renderTree() {
  if (!A) return;
  const q = searchInput.value.trim().toLowerCase();
  const items = [];
  if (q) {
    const hits = [];
    for (const n of nodes.values()) {
      if (n === root || n.kind === 'extroot') continue;
      const hay = (n.kind === 'fn' ? n.path + ' ' + (n.cls ? n.cls + '.' : '') + n.label : n.path || n.label).toLowerCase();
      if (hay.includes(q)) hits.push(n);
      else if (n.doc && n.doc.toLowerCase().includes(q)) { n._docHit = true; hits.push(n); }
    }
    hits.sort((a, b) => (a._docHit ? 1 : 0) - (b._docHit ? 1 : 0) || (a.label.toLowerCase().startsWith(q) ? 0 : 1) - (b.label.toLowerCase().startsWith(q) ? 0 : 1) || a.depth - b.depth || a.label.localeCompare(b.label));
    for (const n of hits.slice(0, 150)) {
      const where = n.kind === 'fn' ? `${n.path}:${n.line}` : n.path;
      items.push(h('div', { class: 'ti search-hit' + (selected === n.id ? ' selected' : ''), style: { paddingLeft: '8px' }, onclick: () => goTo(n.id) },
        h('span', { class: 'dot' + (n.kind === 'file' || n.kind === 'fn' ? ' file' : ''), style: n.kind === 'file' || n.kind === 'fn' ? { background: langColor(n.lang) } : swatch(n.role) }),
        h('span', { class: 'nm' }, (n.cls ? n.cls + '.' : '') + n.label, n._docHit ? h('span', { class: 'path doc-hit' }, n.doc) : where && where !== n.label ? h('span', { class: 'path' }, where) : null)));
    }
    for (const n of hits) delete n._docHit;
    if (!hits.length) items.push(h('div', { class: 'tree-empty' }, 'Nic nenalezeno'));
    else if (hits.length > 150) items.push(h('div', { class: 'tree-empty' }, `… a dalších ${fmt(hits.length - 150)}`));
  } else {
    (function walk(n, depth) {
      for (const c of n.children) {
        if (c.kind === 'extroot' && !prefs.ext) continue;
        const folder = isFolder(c);
        const open = folder && expanded.has(c.id);
        items.push(h('div', { class: 'ti' + (open ? ' open' : '') + (selected === c.id ? ' selected' : ''), style: { paddingLeft: (4 + depth * 14) + 'px' }, onclick: ev => { if (ev.target.closest('.chev-btn')) return; goTo(c.id); } },
          folder ? h('span', { class: 'chev-btn', onclick: () => toggle(c.id) }, '›') : h('span', { class: 'chev-btn', style: { visibility: 'hidden' } }),
          h('span', { class: 'dot' + (c.kind === 'file' ? ' file' : ''), style: c.kind === 'file' ? { background: langColor(c.lang) } : swatch(c.role) }),
          h('span', { class: 'nm', title: c.path || c.label }, c.label),
          h('span', { class: 'ct' }, c.kind === 'fn' ? '' : c.kind === 'cls' || (CALLS() && c.kind === 'file') ? fmt(c.fns) : c.kind === 'file' ? fmt(c.lines) : c.kind === 'extroot' ? c.children.length : c.kind === 'ext' ? '' : fmt(CALLS() ? c.fns : c.files))));
        if (open) walk(c, depth + 1);
      }
    })(root, 0);
  }
  const st = treeEl.scrollTop;
  treeEl.replaceChildren(...items);
  treeEl.scrollTop = st;
}
let searchTimer = 0;
searchInput.addEventListener('input', () => { clearTimeout(searchTimer); searchTimer = setTimeout(renderTree, 80); });
searchInput.addEventListener('keydown', ev => {
  if (ev.key === 'Enter') { const first = treeEl.querySelector('.ti'); first?.click(); }
});

function renderLegend() {
  const used = new Set([...nodes.values()].map(n => n.role));
  const lg = Object.entries(ROLES).filter(([k]) => used.has(k)).map(([k, r]) => h('span', { class: 'lg' }, h('i', { style: swatch(k) }), r.name));
  const line = (stroke, dash, text) => {
    const s = document.createElementNS(NS, 'svg'); s.setAttribute('viewBox', '0 0 26 10');
    el('path', { d: 'M1,5 H19', stroke, 'stroke-width': 1.6, 'stroke-dasharray': dash || null, fill: 'none' }, s);
    el('path', { d: 'M25,5 L18,1.5 L18,8.5 z', fill: stroke }, s);
    return h('span', { class: 'lg full' }, s, text);
  };
  $('#legend-body').replaceChildren(...lg, ...(CALLS() ? [
    line('#94a3b8', '', 'volání, volající je nahoře'),
    line('#f87171', '4 3', 'volání zpět nahoru – rekurze, cyklus, nižší vrstva volá vyšší'),
    line('#0d99ff', '', 'vybraná funkce volá'),
    line('#f59e0b', '', 'vybranou funkci volá'),
    h('span', { class: 'lg full hint-small' }, 'ƒ funkce · ▸ kód mimo funkce (‹modul›). Volání se odvozují ze jmen bez spuštění kódu, u dynamických volání nemusí být úplná.'),
  ] : [
    line('#94a3b8', '', 'závislost (import), shora dolů'),
    line('#f87171', '4 3', 'závislost proti směru vrstev – cyklus, nebo např. data závisí na UI'),
    line('#0d99ff', '', 'vybraný modul na něčem závisí'),
    line('#f59e0b', '', 'vybraný modul něco používá'),
  ]), h('span', { class: 'lg full hint-small' }, 'Prezentace a vstupní body jsou nahoře, data a persistence dole. Bloky jde přesouvat myší v rámci jejich modulu.'));
}

/* ---------- Inspector ---------- */
function renderInspector() {
  if (!selected || !A) { inspector.hidden = true; return; }
  if (selected.startsWith('e:')) return renderEdgeInspector(findEdge(selected));
  const n = nodes.get(selected);
  if (!n) { inspector.hidden = true; return; }
  inspector.hidden = false;
  const kind = n.kind === 'fn' ? (n.fname === '‹modul›' ? 'Kód mimo funkce' : n.cls ? `Metoda třídy ${n.cls}` : 'Funkce') : n.kind === 'cls' ? 'Třída' : n.kind === 'file' ? 'Soubor' : n.kind === 'ext' ? `Externí knihovna${n.eco ? ' · ' + n.eco : ''}` : n.kind === 'extroot' ? 'Externí knihovny' : n === root ? 'Repozitář' : 'Složka';
  const link = sourceLink(n);
  const actions = [];
  if (isFolder(n) && n !== root) actions.push(h('button', { class: 'doc-btn', onclick: () => toggle(n.id) }, isContainer(n) ? 'Sbalit' : 'Rozbalit'));
  if (n.parent && n.parent !== root.id) actions.push(h('button', { class: 'doc-btn', onclick: () => { toggle(n.parent, false); select(n.parent); } }, 'Sbalit nadřazenou'));
  if (isContainer(n) && n !== root && shownChildren(n).length > 1) actions.push(
    h('button', { class: 'doc-btn', title: 'Seřadí obsah do sloupce', onclick: () => arrange(n.id, 'column') }, 'Pod sebe'),
    h('button', { class: 'doc-btn', title: 'Seřadí obsah do řádku', onclick: () => arrange(n.id, 'row') }, 'Vedle sebe'),
    h('button', { class: 'doc-btn', title: 'Seřadí obsah do mřížky', onclick: () => arrange(n.id, 'grid') }, 'Do mřížky'));
  if (n.kind === 'fn' || n.kind === 'cls' || n.kind === 'file') actions.push(h('button', { class: 'doc-btn', title: 'Zdrojový kód (C)', onclick: () => openCode(n) }, 'Zdrojový kód'));
  if (manual.has(n.id)) actions.push(h('button', { class: 'doc-btn', onclick: () => { offsets.delete(n.id); manual.delete(n.id); render(); } }, 'Vrátit na místo'));
  if (link) actions.push(h('a', { class: 'doc-btn', href: link, target: '_blank', rel: 'noopener' }, 'Otevřít zdroj ↗'));

  const secs = [];
  if (n.doc) secs.push(h('div', { class: 'in-sec in-doc', title: 'Popis z komentáře v kódu' }, n.doc));
  if (n.kind === 'fn' || n.kind === 'cls') {
    secs.push(h('div', { class: 'in-sec' }, h('div', { class: 'in-stats' },
      n.kind === 'fn' ? h('span', {}, 'řádek ', h('b', {}, fmt(n.line))) : h('span', {}, h('b', {}, fmt(n.fns)), ' metod'),
      h('span', {}, h('b', {}, fmt(n.lines)), ' řádků'),
      h('span', {}, langName(n.lang)))));
  } else if (n.kind !== 'ext' && n.kind !== 'extroot') {
    secs.push(h('div', { class: 'in-sec' }, h('div', { class: 'in-stats' },
      CALLS() && n.kind !== 'dir' ? h('span', {}, h('b', {}, fmt(n.fns)), ' funkcí') : n.kind !== 'file' ? h('span', {}, h('b', {}, fmt(n.files)), ' souborů') : h('span', {}, langName(n.lang)),
      h('span', {}, h('b', {}, fmt(n.lines)), ' řádků'),
      h('span', {}, ROLES[n.role].name))));
    if (n.kind === 'dir') {
      const langs = Object.entries(n.langs).sort((a, b) => b[1] - a[1]);
      secs.push(h('div', { class: 'in-sec' }, h('div', { class: 'langbar' }, langs.map(([l, c]) => h('span', { style: { width: (c / (n.lines || 1) * 100) + '%', background: langColor(l) }, title: langName(l) })))));
    }
  }
  // dependencies at the level that is drawn now
  const inside = id => id === n.id || isAncestor(n.id, id);
  const outs = new Map(), ins = new Map();
  for (const e of vis.edges) {
    const ia = inside(e.a), ib = inside(e.b);
    if (ia && !ib) outs.set(e.b, (outs.get(e.b) || 0) + e.n);
    if (ib && !ia) ins.set(e.a, (ins.get(e.a) || 0) + e.n);
  }
  if (CALLS()) {
    secs.push(depSection('Volá', '#0d99ff', outs, 'Nevolá nic dalšího z repozitáře'));
    secs.push(depSection('Je volána z', '#f59e0b', ins, 'Nikdo ji v repozitáři nevolá – vstupní bod, callback, nebo mrtvý kód?'));
  } else {
    if (n.kind !== 'ext') secs.push(depSection('Závisí na', '#0d99ff', outs, 'Nic dalšího v repozitáři nepoužívá'));
    secs.push(depSection(n.kind === 'ext' ? 'Používají ji' : 'Používají ho', '#f59e0b', ins, 'Nikdo ho nepoužívá' + (n.kind === 'file' || n.kind === 'dir' ? ' – vstupní bod, nebo mrtvý kód?' : '')));
  }
  if (n.kind === 'fn') {
    const fl = (pred, other) => leafEdges.filter(pred).map(e => ({ t: nodes.get(other(e)), n: e.n })).sort((a, b) => b.n - a.n);
    const callees = fl(e => e.a === n.id, e => e.b), callers = fl(e => e.b === n.id, e => e.a);
    const list = (title, color, arr) => arr.length ? h('div', { class: 'in-sec' }, h('h4', {}, h('span', { class: 'sw', style: { background: color } }), title, h('span', { class: 'n' }, arr.length)),
      h('div', { class: 'in-list' }, arr.slice(0, 50).map(({ t, n: c }) => h('div', { class: 'in-item', onclick: () => goTo(t.id), title: `${t.path}:${t.line}` },
        h('span', { class: 'dot', style: { background: langColor(t.lang) } }), h('span', { class: 'nm mono' }, (t.cls ? t.cls + '.' : '') + t.label, h('small', {}, t.path.split('/').pop())), h('span', { class: 'ct' }, c > 1 ? c + '×' : ''))))) : null;
    secs.push(list('Přímo volané funkce', '#0d99ff', callees), list('Přímí volající', '#f59e0b', callers));
  }
  if (n.kind === 'file' && !CALLS()) {
    const imp = leafEdges.filter(e => e.a === n.id && !e.b.startsWith('x:'));
    if (imp.length) secs.push(h('div', { class: 'in-sec' }, h('h4', {}, 'Importuje soubory', h('span', { class: 'n' }, imp.length)),
      h('div', { class: 'in-list' }, imp.slice(0, 40).map(e => { const t = nodes.get(e.b); return h('div', { class: 'in-item', onclick: () => goTo(t.id) }, h('span', { class: 'dot', style: t.kind === 'file' ? { background: langColor(t.lang) } : swatch(t.role) }), h('span', { class: 'nm mono', title: t.path }, t.path || t.label)); }))));
  }
  if (n.kind !== 'ext' && n.kind !== 'extroot' && !CALLS()) {
    const ext = new Map();
    (function walk(x) { if (x.kind === 'file') for (const p of fileExt.get(x.id) || []) { const k = p.eco + ':' + p.name; ext.set(k, { p, c: (ext.get(k)?.c || 0) + 1 }); } for (const c of x.children) if (c.kind !== 'extroot') walk(c); })(n);
    const list = [...ext.values()].sort((a, b) => b.c - a.c);
    if (list.length) secs.push(h('div', { class: 'in-sec' }, h('h4', {}, 'Používá externí knihovny', h('span', { class: 'n' }, list.length)),
      h('div', { class: 'in-list' }, list.slice(0, 25).map(({ p, c }) => h('div', { class: 'in-item', onclick: () => { const id = `x:${p.eco}:${p.name}`; if (nodes.has(id)) goTo(id); } },
        h('span', { class: 'dot', style: EXT_SWATCH }), h('span', { class: 'nm' }, p.name, h('small', {}, p.eco)), h('span', { class: 'ct' }, n.kind === 'file' ? '' : c)))),
      list.length > 25 ? h('div', { class: 'in-more' }, `… a dalších ${list.length - 25}`) : null));
  }
  inspector.replaceChildren(
    h('div', { class: 'in-head' },
      h('button', { class: 'in-close', title: 'Zavřít (Esc)', onclick: () => select(null) }, '×'),
      h('div', { class: 'in-kind' }, h('i', { style: swatch(n.role) }), kind),
      h('div', { class: 'in-title' }, n.label),
      n.path && n.path !== n.label ? h('div', { class: 'in-path' }, n.kind === 'fn' ? `${n.path}:${n.line}` : n.path) : null,
      actions.length ? h('div', { class: 'in-actions' }, actions) : null),
    h('div', { class: 'in-body' }, secs));
}
function depSection(title, color, map, empty) {
  const list = [...map].sort((a, b) => b[1] - a[1]);
  return h('div', { class: 'in-sec' },
    h('h4', {}, h('span', { class: 'sw', style: { background: color } }), title, h('span', { class: 'n' }, list.length || '')),
    list.length ? h('div', { class: 'in-list' }, list.slice(0, 40).map(([id, c]) => {
      const t = nodes.get(id);
      return h('div', { class: 'in-item', onclick: () => goTo(id), onmouseenter: () => { hovered = id; applyFocus(); }, onmouseleave: () => { hovered = null; applyFocus(); } },
        h('span', { class: 'dot', style: t.kind === 'file' ? { background: langColor(t.lang) } : swatch(t.role) }),
        h('span', { class: 'nm', title: t.path || t.label }, t.label), h('span', { class: 'ct' }, c));
    })) : h('div', { class: 'in-empty' }, empty),
    list.length > 40 ? h('div', { class: 'in-more' }, `… a dalších ${list.length - 40}`) : null);
}
function renderEdgeInspector(e) {
  if (!e) { inspector.hidden = true; return; }
  inspector.hidden = false;
  const a = nodes.get(e.a), b = nodes.get(e.b);
  const pairs = e.leaf.map(l => ({ from: nodes.get(l.a), to: nodes.get(l.b), n: l.n })).sort((x, y) => y.n - x.n);
  inspector.replaceChildren(
    h('div', { class: 'in-head' },
      h('button', { class: 'in-close', title: 'Zavřít (Esc)', onclick: () => select(null) }, '×'),
      h('div', { class: 'in-kind' }, (CALLS() ? 'Volání' : 'Závislost') + (e.dir === 'up' ? ' · proti směru vrstev' : '')),
      h('div', { class: 'in-title' }, `${a.label} → ${b.label}`),
      h('div', { class: 'in-path' }, CALLS() ? `${callsLabel(e.n)} z ${fnsLabel(new Set(e.leaf.map(l => l.a)).size)}` : `${importsLabel(e.n)} z ${filesLabel(new Set(e.leaf.map(l => l.a)).size)}`)),
    h('div', { class: 'in-body' }, h('div', { class: 'in-sec' }, h('h4', {}, CALLS() ? 'Volání mezi funkcemi' : 'Importy mezi soubory', h('span', { class: 'n' }, pairs.length)),
      h('div', { class: 'in-list' }, pairs.slice(0, 80).map(p => h('div', { class: 'in-item', onclick: () => goTo(p.from.id), title: `${p.from.path} → ${p.to.path || p.to.label}` },
        h('span', { class: 'nm mono' }, shortPath(p.from), h('small', {}, '→ ' + shortPath(p.to)))))),
      pairs.length > 80 ? h('div', { class: 'in-more' }, `… a dalších ${pairs.length - 80}`) : null)));
}
const shortPath = n => n.kind === 'fn' ? `${n.path.split('/').pop()}:${n.cls ? n.cls + '.' : ''}${n.label}` : n.kind === 'file' ? n.path.split('/').slice(-2).join('/') : n.path || n.label;

function sourceLink(n) {
  const r = A.repo || {};
  if (!r.url || n.kind === 'ext' || n.kind === 'extroot') return null;
  let u; try { u = new URL(r.url); } catch { return null; }
  const ref = r.commit || r.branch || 'HEAD';
  const p = (n.path || '').split('/').map(encodeURIComponent).join('/');
  const isFile = n.kind === 'file' || n.kind === 'fn' || n.kind === 'cls';
  const type = isFile ? 'blob' : 'tree';
  const anchor = n.kind === 'fn' && n.fname !== '‹modul›' ? `#L${n.line}-L${n.line + n.fnLines - 1}` : '';
  if (u.hostname === 'github.com') return p ? `${r.url}/${type}/${ref}/${p}${anchor}` : r.url;
  if (u.hostname.includes('gitlab')) return p ? `${r.url}/-/${type}/${ref}/${p}${anchor}` : r.url;
  if (u.hostname === 'bitbucket.org') return `${r.url}/src/${ref}/${p}`;
  return null;
}

/* ---------- Minimap ---------- */
const MW = 220, MH = 140;
const mmCtx = mm.getContext('2d');
let mmT = null, mmFrozen = null, mmQueued = false;
(function setupMinimap() { const dpr = window.devicePixelRatio || 1; mm.width = MW * dpr; mm.height = MH * dpr; mmCtx.scale(dpr, dpr); })();
function scheduleMinimap() {
  if (mmQueued) return;
  mmQueued = true;
  requestAnimationFrame(() => { mmQueued = false; drawMinimap(); });
}
function drawMinimap() {
  if (!root?.w) return;
  const r = svg.getBoundingClientRect(), k = view.k;
  const vp = { x: -view.x / k, y: -view.y / k, w: r.width / k, h: r.height / k };
  let T = mmFrozen;
  if (!T) {
    const PAD = 40, bw = root.w + PAD * 2, bh = root.h + PAD * 2;
    const s = Math.min(MW / bw, MH / bh);
    T = { s, ox: (MW - bw * s) / 2 + PAD * s, oy: (MH - bh * s) / 2 + PAD * s };
  }
  mmT = T;
  const X = x => T.ox + x * T.s, Y = y => T.oy + y * T.s;
  mmCtx.clearRect(0, 0, MW, MH);
  (function draw(n) {
    if (n !== root) {
      mmCtx.beginPath();
      mmCtx.rect(X(n.x), Y(n.y), Math.max(1, n.w * T.s), Math.max(1, n.h * T.s));
      if (isContainer(n)) { mmCtx.strokeStyle = '#cbd5e1'; mmCtx.lineWidth = 1; mmCtx.stroke(); }
      else { mmCtx.fillStyle = n.kind === 'ext' ? '#e4e4e7' : roleColor(n) + '99'; mmCtx.fill(); }
    }
    if (isContainer(n)) for (const c of shownChildren(n)) draw(c);
  })(root);
  mmCtx.fillStyle = 'rgba(13,153,255,.08)'; mmCtx.strokeStyle = '#0d99ff'; mmCtx.lineWidth = 1.5;
  mmCtx.beginPath(); mmCtx.rect(X(vp.x), Y(vp.y), vp.w * T.s, vp.h * T.s); mmCtx.fill(); mmCtx.stroke();
}
function mmNavigate(ev) {
  const T = mmFrozen || mmT, r = mm.getBoundingClientRect();
  const wx = (ev.clientX - r.left - T.ox) / T.s, wy = (ev.clientY - r.top - T.oy) / T.s;
  const sr = svg.getBoundingClientRect();
  view.x = sr.width / 2 - wx * view.k; view.y = sr.height / 2 - wy * view.k;
  applyView();
}
let mmDragging = false;
mm.addEventListener('pointerdown', ev => { mm.setPointerCapture(ev.pointerId); mmDragging = true; mmFrozen = { ...mmT }; mmNavigate(ev); });
mm.addEventListener('pointermove', ev => { if (mmDragging) mmNavigate(ev); });
const mmEnd = () => { mmDragging = false; mmFrozen = null; scheduleMinimap(); };
mm.addEventListener('pointerup', mmEnd);
mm.addEventListener('pointercancel', mmEnd);

/* ---------- Saved UI state per analysis ---------- */
let uiTimer = 0;
const uiKey = () => 'cb-ui-' + analysisId;   // one state for both views
function saveUiNow() {
  if (!analysisId || !A) return;
  clearTimeout(uiTimer);
  try { localStorage.setItem(uiKey(), JSON.stringify({ expanded: [...expanded], view, offsets: Object.fromEntries(offsets), manual: [...manual], at: A.repo?.analyzedAt })); } catch { /* quota */ }
}
function saveUiLater() {
  if (!analysisId || !A) return;
  clearTimeout(uiTimer);
  uiTimer = setTimeout(saveUiNow, 400);
}
function loadUi() {
  try {
    const s = JSON.parse(localStorage.getItem(uiKey()) || 'null');
    if (!s || s.at !== A.repo?.analyzedAt) return false;
    // ids that only exist in the other view (classes, files without functions) are kept for it
    expanded = new Set(s.expanded);
    offsets = new Map(Object.entries(s.offsets || {}));
    manual = new Set(s.manual || offsets.keys());   // older saves only had hand-made offsets
    view = s.view;
    return true;
  } catch { return false; }
}

/* ---------- Export ---------- */
const fileBase = () => (A.repo?.name || 'architektura').replace(/[^\w.-]+/g, '-');
function download(name, blob) {
  const a = document.createElement('a');
  a.href = URL.createObjectURL(blob); a.download = name;
  document.body.appendChild(a); a.click(); a.remove();
  setTimeout(() => URL.revokeObjectURL(a.href), 2000);
}
function standaloneSvg() {
  const PAD = 30;
  const out = document.createElementNS(NS, 'svg');
  out.setAttribute('xmlns', NS);
  out.setAttribute('width', Math.ceil(root.w + PAD * 2));
  out.setAttribute('height', Math.ceil(root.h + PAD * 2));
  out.setAttribute('viewBox', `${-PAD} ${-PAD} ${root.w + PAD * 2} ${root.h + PAD * 2}`);
  const css = [];
  for (const sheet of document.styleSheets) {
    let rules; try { rules = sheet.cssRules; } catch { continue; }
    for (const r of rules) if (r.selectorText && /^(\.node|\.group|\.edge)/.test(r.selectorText) && !/:hover/.test(r.selectorText)) css.push(r.cssText);
  }
  css.push(`text { font-family: ${FONT}; } .toggle-btn { display: none; }`);
  el('style', {}, out).textContent = css.join('\n').replaceAll('var(--accent)', '#0d99ff').replaceAll('var(--font)', FONT);
  el('rect', { x: -PAD, y: -PAD, width: root.w + PAD * 2, height: root.h + PAD * 2, fill: '#ffffff' }, out);
  for (const layer of prefs.edges ? [layerGroups, layerEdges, layerNodes] : [layerGroups, layerNodes]) {
    const c = layer.cloneNode(true);
    c.querySelectorAll('.hl, .hl-in, .hl-out, .selected').forEach(x => x.classList.remove('hl', 'hl-in', 'hl-out', 'selected'));
    c.querySelectorAll('.hit').forEach(x => x.remove());
    out.appendChild(c);
  }
  return out;
}
function exportSvg() {
  const s = new XMLSerializer().serializeToString(standaloneSvg());
  download(`${fileBase()}-architektura.svg`, new Blob(['<?xml version="1.0" encoding="UTF-8"?>\n' + s], { type: 'image/svg+xml' }));
}
function exportPng() {
  const s = standaloneSvg();
  const w = +s.getAttribute('width'), hh = +s.getAttribute('height');
  const scale = Math.min(2, 16000 / Math.max(w, hh));
  const img = new Image();
  img.onload = () => {
    const c = document.createElement('canvas');
    c.width = Math.round(w * scale); c.height = Math.round(hh * scale);
    const ctx = c.getContext('2d');
    ctx.scale(scale, scale);
    ctx.drawImage(img, 0, 0);
    c.toBlob(b => b ? download(`${fileBase()}-architektura.png`, b) : toast('Diagram je na PNG příliš velký'), 'image/png');
  };
  img.onerror = () => toast('Export PNG se nepodařil');
  img.src = 'data:image/svg+xml;charset=utf-8,' + encodeURIComponent(new XMLSerializer().serializeToString(s));
}
function exportMermaid() {
  const ids = new Map();
  const mid = n => { if (!ids.has(n.id)) ids.set(n.id, 'n' + ids.size); return ids.get(n.id); };
  const q = s => '"' + String(s).replace(/"/g, '#quot;') + '"';
  const lines = ['flowchart TD'];
  (function walk(n, ind) {
    for (const c of shownChildren(n)) {
      if (isContainer(c)) { lines.push(`${ind}subgraph ${mid(c)}[${q(c.label)}]`); walk(c, ind + '  '); lines.push(`${ind}end`); }
      else lines.push(`${ind}${mid(c)}${c.kind === 'ext' ? '([' + q(c.label) + '])' : '[' + q(c.label) + ']'}`);
    }
  })(root, '  ');
  for (const e of vis.edges) {
    if (e.hidden) continue;
    lines.push(`  ${mid(nodes.get(e.a))} ${e.dir === 'up' ? '-.->' : '-->'}${e.n > 1 ? '|' + e.n + '|' : ''} ${mid(nodes.get(e.b))}`);
  }
  const text = lines.join('\n') + '\n';
  download(`${fileBase()}-architektura.mmd`, new Blob([text], { type: 'text/plain' }));
  navigator.clipboard?.writeText(text).then(() => toast('Mermaid stažen a zkopírován do schránky'), () => {});
}

/* ---------- Start dialog, analysis lifecycle ---------- */
let recentCache = null;
async function loadRecent(force) {
  if (!recentCache || force) {
    try { recentCache = (await api('list')).analyses; } catch { recentCache = []; }
  }
  const menu = $('#recent-list');
  menu.replaceChildren(...(recentCache.length ? recentCache.slice(0, 10).map(r => h('a', { class: 'mi recent' + (r.id === analysisId ? ' current' : ''), href: '/r/' + r.id },
    h('span', { class: 'name' }, r.name + (r.branch && !['main', 'master'].includes(r.branch) ? ` (${r.branch})` : '')), h('span', { class: 'when' }, timeAgo(r.analyzedAt)))) : [h('div', { class: 'mi-empty' }, 'Zatím žádné analýzy')]));
  const list = recentCache.filter(r => r.id !== analysisId);
  $('#sd-recent-wrap').hidden = !list.length;
  $('#sd-recent').replaceChildren(...list.slice(0, 20).map(r => h('a', { class: 'sd-r', href: '/r/' + r.id },
    h('span', { class: 'nm' }, r.name), h('span', { class: 'url' }, r.url.replace(/^https:\/\//, '') + (r.branch ? ' · ' + r.branch : '')), h('span', { class: 'when' }, timeAgo(r.analyzedAt)))));
}

function openStart() {
  closeMenus();
  $('#sd-error').hidden = true;
  $('#sd-cancel').hidden = !A;
  if (!startDialog.open) startDialog.showModal();
  loadRecent(true);
  setTimeout(() => $('#sd-url').focus(), 30);
}
startDialog.addEventListener('cancel', ev => { if (!A || busy) ev.preventDefault(); });
$('#sd-cancel').addEventListener('click', () => { if (!busy) startDialog.close(); });

let busy = false;
async function analyze(url, branch, force) {
  busy = true;
  const submit = $('#sd-submit'), prog = $('#sd-progress'), err = $('#sd-error');
  submit.disabled = true; err.hidden = true; prog.hidden = false;
  const t0 = Date.now();
  const steps = [[0, 'Stahuji repozitář…'], [4, 'Procházím zdrojové soubory…'], [10, 'Hledám závislosti mezi moduly…'], [25, 'Velký repozitář, ještě chvíli…']];
  const tick = setInterval(() => {
    const s = (Date.now() - t0) / 1000;
    const step = steps.filter(([t]) => s >= t).pop();
    $('#sd-progress-text').textContent = `${step[1]} ${Math.floor(s)} s`;
  }, 250);
  try {
    const r = await api('analyze', { body: { url, branch, force } });
    location.assign('/r/' + r.id);
  } catch (e) {
    err.textContent = e.message; err.hidden = false;
    if (!startDialog.open) startDialog.showModal();
  } finally {
    clearInterval(tick);
    busy = false; submit.disabled = false; prog.hidden = true;
  }
}
$('#start-form').addEventListener('submit', ev => {
  ev.preventDefault();
  const url = $('#sd-url').value.trim();
  if (url) analyze(url, $('#sd-branch').value.trim(), false);
});
function reanalyze() {
  if (!A?.repo?.url) return;
  $('#sd-url').value = A.repo.url;
  $('#sd-branch').value = A.repo.requestedBranch || '';
  openStart();
  analyze(A.repo.url, A.repo.requestedBranch || '', true);
}

async function init() {
  syncChecks();
  if (!analysisId) {
    $('#empty-state').hidden = false;
    openStart();
    return;
  }
  try {
    A = await api('get', { params: { id: analysisId } });
  } catch (e) {
    $('#empty-state').hidden = false;
    openStart();
    $('#sd-error').textContent = e.message; $('#sd-error').hidden = false;
    return;
  }
  document.body.classList.add('has-data');
  document.title = `${A.repo?.name} · codeBoard`;
  const nameEl = $('#repo-name');
  nameEl.textContent = A.repo?.url?.replace(/^https:\/\/(github\.com\/)?/, '') || A.repo?.name;
  nameEl.href = A.repo?.url || '#';
  $('#repo-branch').textContent = A.repo?.branch || '';
  $('#repo-branch').title = 'větev';
  if (CALLS() && !A.functions) { mode = 'deps'; toast('Analýza je ze starší verze bez volání: použijte File › Znovu analyzovat'); }
  else if ((A.version || 1) < 3) toast('Analýza je ze starší verze bez popisů z komentářů: použijte File › Znovu analyzovat');
  syncChecks();
  buildModel();
  const restored = loadUi();
  if (!restored) autoExpand();
  renderRepoCard();
  renderLegend();
  render();
  if (!restored) zoomToFit();
  if (!A.files.length) toast('V repozitáři jsem nenašel žádné podporované zdrojové soubory');
}
init();
