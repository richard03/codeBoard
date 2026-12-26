'use strict';
/*
 * Source viewer: the code of one file with syntax highlighting, line numbers, the functions of the file,
 * and the selected function's lines marked. Uses globals of app.js (A, nodes, api, h, esc, goTo, …).
 */

const KW = {
  js: 'break case catch class const continue debugger default delete do else export extends finally for from function if import in instanceof let new of return static super switch this throw try typeof var void while with yield async await interface type enum implements private public protected readonly abstract declare namespace as satisfies keyof null undefined true false get set',
  python: 'and as assert async await break class continue def del elif else except False finally for from global if import in is lambda None nonlocal not or pass raise return True try while with yield self cls match case',
  php: 'abstract and array as break callable case catch class clone const continue declare default do echo else elseif empty enddeclare endfor endforeach endif endswitch endwhile enum extends final finally fn for foreach function global goto if implements include include_once instanceof insteadof interface isset list match namespace new or print private protected public readonly require require_once return static switch throw trait try unset use var while yield null true false self parent int string bool float void mixed never',
  jvm: 'abstract assert boolean break byte case catch char class const continue default do double else enum extends final finally float for goto if implements import instanceof int interface long native new package private protected public return short static strictfp super switch synchronized this throw throws transient try void volatile while var val fun object when is in out override open data sealed internal lateinit companion suspend inline reified typealias by init record permits yield null true false def trait implicit lazy match case extension required late factory dynamic',
  csharp: 'abstract as async await base bool break byte case catch char checked class const continue decimal default delegate do double else enum event explicit extern false finally fixed float for foreach get goto if implicit in init int interface internal is lock long namespace new null object operator out override params partial private protected public readonly record ref required return sealed set short sizeof stackalloc static string struct switch this throw true try typeof uint ulong unchecked unsafe ushort using var virtual void volatile when where while with yield',
  go: 'break case chan const continue default defer else fallthrough for func go goto if import interface map package range return select struct switch type var nil true false iota any error string int int64 int32 uint byte rune bool float64',
  rust: 'as async await break const continue crate dyn else enum extern false fn for if impl in let loop match mod move mut pub ref return self Self static struct super trait true type unsafe use where while Some None Ok Err Box Vec Option Result String usize isize u8 u16 u32 u64 i32 i64 f64 bool str',
  c: 'auto break case char const continue default do double else enum extern float for goto if inline int long register restrict return short signed sizeof static struct switch typedef union unsigned void volatile while class namespace template typename public private protected virtual override final new delete this nullptr true false bool using constexpr noexcept explicit friend operator mutable static_cast dynamic_cast reinterpret_cast const_cast auto decltype NULL include define ifdef ifndef endif pragma',
  swift: 'associatedtype class deinit enum extension fileprivate func import init inout internal let open operator private protocol public rethrows static struct subscript typealias var break case continue default defer do else fallthrough for guard if in repeat return switch where while as catch false is nil super self Self throw throws true try async await actor some any',
  ruby: 'alias and begin break case class def defined? do else elsif end ensure false for if in module next nil not or redo rescue retry return self super then true undef unless until when while yield require require_relative attr_accessor attr_reader attr_writer private protected public include extend raise lambda proc',
  shell: 'if then else elif fi for while until do done case esac function in return export local readonly declare unset shift exit echo source set',
  sql: 'select from where insert update delete into values create table alter drop join left right inner outer full cross on group by order having limit offset as and or not null is in exists between like primary key foreign references index unique default constraint view begin commit rollback case when then else end distinct union all with returning',
  lua: 'and break do else elseif end false for function goto if in local nil not or repeat return then true until while',
  elixir: 'def defp defmodule defstruct defmacro do end fn if else unless case cond with when and or not in nil true false import alias require use quote unquote receive after try catch rescue raise',
};
const KW_OF = {
  javascript: 'js', typescript: 'js', vue: 'js', svelte: 'js', astro: 'js', python: 'python', php: 'php',
  java: 'jvm', kotlin: 'jvm', scala: 'jvm', groovy: 'jvm', dart: 'jvm', csharp: 'csharp', go: 'go', rust: 'rust',
  c: 'c', cpp: 'c', objc: 'c', swift: 'swift', ruby: 'ruby', shell: 'shell', sql: 'sql', lua: 'lua', elixir: 'elixir',
};
const kwSets = {};
const keywords = lang => {
  const k = KW_OF[lang] || 'js';
  return kwSets[k] ||= new Set(k === 'sql' ? KW.sql.split(' ').flatMap(w => [w, w.toUpperCase()]) : KW[k].split(' '));
};

/** Tokenizer regex per language: comments, strings, numbers, annotations, identifiers. */
const reCache = {};
function tokenRe(lang) {
  if (reCache[lang]) return reCache[lang];
  const hash = ['python', 'ruby', 'shell', 'elixir'].includes(lang);
  const com = [];
  if (!hash && lang !== 'sql' && lang !== 'lua') com.push(String.raw`\/\/[^\n]*`, String.raw`\/\*[\s\S]*?(?:\*\/|$)`);
  if (hash || lang === 'php') com.push(String.raw`#(?!\[)[^\n]*`);
  if (lang === 'sql' || lang === 'lua') com.push(String.raw`--[^\n]*`);
  if (lang === 'lua') com.unshift(String.raw`--\[\[[\s\S]*?(?:\]\]|$)`);
  const str = [];
  if (lang === 'python' || lang === 'elixir') str.push(String.raw`[rRbBuUfF]{0,2}"""[\s\S]*?(?:"""|$)`, String.raw`[rRbBuUfF]{0,2}'''[\s\S]*?(?:'''|$)`);
  if (lang === 'csharp') str.push(String.raw`@"(?:""|[^"])*"`);
  if (lang === 'rust') str.push(String.raw`r#*"[\s\S]*?"#*`, String.raw`'(?:\\.|[^'\\\n])'`);
  str.push(String.raw`"(?:\\[\s\S]|[^"\\\n])*"`);
  if (lang !== 'rust') str.push(String.raw`'(?:\\[\s\S]|[^'\\\n])*'`);
  if (['javascript', 'typescript', 'vue', 'svelte', 'astro', 'go', 'shell'].includes(lang)) str.push(String.raw`\x60(?:\\[\s\S]|[^\x60\\])*\x60`);
  const parts = [
    `(?<c>${com.join('|') || '(?!)'})`,
    `(?<s>${str.join('|')})`,
    String.raw`(?<n>\b(?:0[xX][\da-fA-F_]+|0[bB][01_]+|\d[\d_]*(?:\.\d[\d_]*)?(?:[eE][+-]?\d+)?)[a-zA-Z]*\b)`,
    String.raw`(?<a>@[A-Za-z_][\w.]*|#\[[^\]\n]*\])`,
    String.raw`(?<v>\$[A-Za-z_]\w*)`,
    String.raw`(?<i>[A-Za-z_][\w$]*[?!]?)`,
  ];
  return reCache[lang] = new RegExp(parts.join('|'), 'g');
}

/** Highlighted HTML lines of the source text. */
function highlightLines(text, lang) {
  const out = [];
  let line = '';
  const push = (cls, s) => {
    const parts = s.split('\n');
    parts.forEach((p, i) => {
      if (i) { out.push(line); line = ''; }
      if (p) line += cls ? `<span class="t-${cls}">${esc(p)}</span>` : esc(p);
    });
  };
  if (text.length > 400000) { push('', text); out.push(line); return out; }
  const re = tokenRe(lang), kw = keywords(lang);
  re.lastIndex = 0;
  let last = 0, m;
  while ((m = re.exec(text))) {
    if (m.index > last) push('', text.slice(last, m.index));
    const g = m.groups, t = m[0];
    let cls = '';
    if (g.c) cls = 'com';
    else if (g.s) cls = 'str';
    else if (g.n) cls = 'num';
    else if (g.a) cls = 'ann';
    else if (g.v) cls = 'var';
    else if (kw.has(t)) cls = 'kw';
    else if (/^\s*\(/.test(text.slice(re.lastIndex, re.lastIndex + 20))) cls = 'fn';
    else if (/^[A-Z][a-z0-9]\w*$/.test(t) || /^[A-Z]$/.test(t)) cls = 'type';
    push(cls, t);
    last = re.lastIndex;
    if (!t) re.lastIndex++;
  }
  if (last < text.length) push('', text.slice(last));
  out.push(line);
  return out;
}

/* ---------- Panel ---------- */
const codeView = $('#code-view');
let codeState = null;      // { fileIndex, text, lines }
const codeCache = new Map();

/** Opens the source of a node: a file, a class or a function (then its lines are marked). */
async function openCode(n) {
  if (!n || !A) return;
  const fi = n.fileIndex ?? (n.path != null ? A.files.findIndex(f => f.path === n.path) : -1);
  if (fi < 0 || !A.files[fi]) return;
  const f = A.files[fi];
  const range = n.kind === 'fn' && n.fname !== '‹modul›' ? [n.line, n.line + n.fnLines - 1]
    : n.kind === 'cls' ? clsRange(n) : null;
  codeView.hidden = false;
  document.body.classList.add('code-open');
  if (codeState?.fileIndex !== fi) {
    codeState = { fileIndex: fi, range };
    renderCodeHead(f, fi, range);
    $('#cv-body').replaceChildren(h('div', { class: 'cv-loading' }, 'Načítám…'));
    let text = codeCache.get(fi);
    if (text === undefined) {
      try { text = (await api('source', { params: { id: analysisId, f: fi } })).text; }
      catch (e) {
        if (codeState?.fileIndex !== fi) return;
        const link = sourceLink(nodes.get('f:' + fi) || { kind: 'file', path: f.path });
        $('#cv-body').replaceChildren(h('div', { class: 'cv-empty' }, e.message, link ? h('div', {}, h('a', { href: link, target: '_blank', rel: 'noopener' }, 'Otevřít soubor v repozitáři ↗')) : null));
        return;
      }
      codeCache.set(fi, text);
      if (codeCache.size > 30) codeCache.delete(codeCache.keys().next().value);
    }
    if (codeState?.fileIndex !== fi) return;
    codeState.text = text;
    renderCodeBody(text, f.lang);
    markRange(codeState.range);
    return;
  }
  renderCodeHead(f, fi, range);
  markRange(range);
}
function clsRange(n) {
  let a = Infinity, b = 0;
  for (const c of n.children) if (c.kind === 'fn') { a = Math.min(a, c.line); b = Math.max(b, c.line + c.fnLines - 1); }
  return b ? [a, b] : null;
}
function closeCode() {
  codeView.hidden = true;
  document.body.classList.remove('code-open');
  codeState = null;
}

function renderCodeHead(f, fi, range) {
  const fns = (A.functions || []).map((x, k) => ({ k, fi: x[0], name: x[1], cls: x[2], line: x[3], lines: x[4] }))
    .filter(x => x.fi === fi && x.name !== '‹modul›').sort((a, b) => a.line - b.line);
  const link = sourceLink(nodes.get('f:' + fi) || { kind: 'file', path: f.path });
  const sel = h('select', { class: 'cv-fns', title: 'Přejít na funkci', onchange: ev => {
    const x = fns[+ev.target.value]; if (!x) return;
    markRange([x.line, x.line + x.lines - 1]);
    if (nodes.has('m:' + x.k)) goTo('m:' + x.k);
  } }, h('option', { value: '' }, fns.length ? `Funkce v souboru (${fns.length})` : 'Žádné funkce'),
    fns.map((x, i) => h('option', { value: i, selected: range && x.line === range[0] ? true : null }, `${x.cls ? x.cls + '.' : ''}${x.name}()  · ř. ${x.line}`)));
  $('#cv-head').replaceChildren(
    h('span', { class: 'cv-dot', style: { background: langColor(f.lang) } }),
    h('div', { class: 'cv-title' }, h('b', {}, f.path.split('/').pop()), h('span', { class: 'cv-path' }, f.path)),
    h('span', { class: 'cv-meta' }, `${langName(f.lang)} · ${linesLabel(f.lines)}`),
    fns.length ? sel : null,
    h('button', { class: 'doc-btn', title: 'Zkopírovat kód', onclick: async () => { if (codeState?.text == null) return; try { await navigator.clipboard.writeText(codeState.text); toast('Kód zkopírován'); } catch { toast('Kopírování se nepovedlo'); } } }, 'Kopírovat'),
    link ? h('a', { class: 'doc-btn', href: link, target: '_blank', rel: 'noopener' }, 'V repozitáři ↗') : null,
    h('button', { class: 'in-close', title: 'Zavřít (Esc)', onclick: closeCode }, '×'));
  if (f.doc) $('#cv-head').append(h('div', { class: 'cv-doc' }, f.doc));
}

function renderCodeBody(text, lang) {
  const lines = highlightLines(text.replace(/\r\n?/g, '\n'), lang);
  if (lines.length > 1 && lines[lines.length - 1] === '') lines.pop();
  const w = String(lines.length).length;
  const html = lines.map((l, i) => `<div class="cl" data-l="${i + 1}"><span class="ln" style="width:${w + 1}ch">${i + 1}</span><span class="lc">${l || ' '}</span></div>`).join('');
  const pre = document.createElement('pre');
  pre.className = 'cv-code';
  pre.innerHTML = html;
  $('#cv-body').replaceChildren(pre);
  codeState.lines = pre.children;
}

function markRange(range) {
  if (!codeState) return;
  codeState.range = range;
  if (!codeState.lines) return;          // still loading: marked when the text arrives
  for (const el of codeView.querySelectorAll('.cl.mark')) el.classList.remove('mark', 'mark-first', 'mark-last');
  const body = $('#cv-body');
  if (!range) { body.scrollTop = 0; return; }
  const [a, b] = range;
  for (let i = a; i <= Math.min(b, codeState.lines.length); i++) codeState.lines[i - 1]?.classList.add('mark');
  codeState.lines[a - 1]?.classList.add('mark-first');
  codeState.lines[Math.min(b, codeState.lines.length) - 1]?.classList.add('mark-last');
  const first = codeState.lines[a - 1];
  if (first) body.scrollTop = Math.max(0, first.offsetTop - 60);
}

/* Height of the panel: dragged at its top edge, kept in prefs. */
function setCodeHeight(px) {
  const hgt = Math.round(clamp(px, 160, innerHeight - 140));
  document.body.style.setProperty('--code-h', hgt + 'px');
  return hgt;
}
setCodeHeight(prefs.codeH || Math.round(innerHeight * 0.45));
$('#cv-resize').addEventListener('pointerdown', ev => {
  ev.preventDefault();
  const el = ev.currentTarget, y0 = ev.clientY, h0 = codeView.getBoundingClientRect().height;
  el.setPointerCapture(ev.pointerId);
  const move = e => { prefs.codeH = setCodeHeight(h0 + (y0 - e.clientY)); };
  const up = () => { el.removeEventListener('pointermove', move); el.removeEventListener('pointerup', up); savePrefs(); };
  el.addEventListener('pointermove', move);
  el.addEventListener('pointerup', up);
});

document.addEventListener('keydown', ev => {
  if (ev.key === 'Escape' && !codeView.hidden && !ev.target.closest('input, textarea, select')) { ev.stopImmediatePropagation(); closeCode(); }
}, true);
