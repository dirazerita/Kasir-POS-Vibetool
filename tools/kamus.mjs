// Mencari semua tulisan yang tampil di layar dan memeriksa apakah sudah ada di kamus bahasa Inggris.
// Pakai: node tools/kamus.mjs          -> daftar yang belum diterjemahkan (kode keluar 1 bila ada)
//        node tools/kamus.mjs --semua  -> seluruh tulisan
import { readdirSync, readFileSync } from 'node:fs'
import { createRequire } from 'node:module'
import { dirname, join, relative } from 'node:path'
import { fileURLToPath } from 'node:url'

const root = join(dirname(fileURLToPath(import.meta.url)), '..'), ts = createRequire(join(root, 'web/package.json'))('typescript5')
const walk = d => readdirSync(d, { withFileTypes: true }).flatMap(e => (e.isDirectory() ? walk(join(d, e.name)) : [join(d, e.name)]))
const found = new Map(), add = (s, w) => { const k = s.replace(/\s+/g, ' ').trim(); if (k.length > 1 && !found.has(k)) found.set(k, w) }

// ---------- layar
const SKIP_ATTR = new Set(['className', 'style', 'href', 'src', 'type', 'inputMode', 'autoComplete', 'role', 'rel', 'target', 'accept', 'id', 'key', 'path', 'name', 'color', 'list', 'viewBox', 'data-sambungan', 'textAnchor', 'fill'])
const SKIP_CALL = /^(get|post|put|del|call|api|useR|reloadR|saveR|delR|can|local|cx|enqueue|runOnline|querySelector|querySelectorAll|getItem|setItem|removeItem|addEventListener|removeEventListener|where|equals|table|orderBy|approval|import|createElement|matchMedia|dispatchEvent|test|match|replace|replaceAll|split|startsWith|endsWith|includes|postMessage|register|io|send|useLoad|downloadAuth|padStart|join|append|get[A-Z]\w*|set[A-Z]\w*Item|DateTimeFormat|NumberFormat|RegExp|transaction|stores|version|update|bridge|has|indexOf|warn|log|error|normalize)$/
const texty = s => /[A-Za-z]{2}/.test(s) && !/^[a-z0-9_.\-:/#+@*]+$/.test(s) && !/^(https?:|\/|#|\.|--|M\d|var\()/.test(s) && !/[{};<>]|=>|\bpx\b/.test(s.replace(/\{(nama|poin)?\}/g, '')) && !/^[A-Z0-9_\-/.]+$/.test(s)
const callee = n => (ts.isIdentifier(n) ? n.text : ts.isPropertyAccessExpression(n) ? n.name.text : '')
for (const f of walk(join(root, 'web/src')).filter(f => /\.tsx?$/.test(f) && !/\.test\.|i18n|\.d\.ts/.test(f))) {
  const sf = ts.createSourceFile(f, readFileSync(f, 'utf8'), ts.ScriptTarget.Latest, true, f.endsWith('x') ? ts.ScriptKind.TSX : ts.ScriptKind.TS), w = relative(root, f)
  // Kata pendek huruf kecil hanya dianggap tulisan bila langsung tampil: isi JSX atau nama jenis data.
  const tampil = n => {
    if (ts.isStringLiteralLike(n)) { if (/^[a-z][a-z ]{2,}$/.test(n.text)) add(n.text, w) } else if (ts.isConditionalExpression(n)) { tampil(n.whenTrue); tampil(n.whenFalse) } else if (ts.isBinaryExpression(n)) tampil(n.right)
    else if (ts.isParenthesizedExpression(n)) tampil(n.expression)
  }
  const visit = (n, skip) => {
    if (ts.isJsxExpression(n) && n.expression && (ts.isJsxElement(n.parent) || ts.isJsxFragment(n.parent))) tampil(n.expression)
    if (ts.isJsxAttribute(n) && n.name.getText() === 'one' && n.initializer) tampil(n.initializer)
    if (ts.isImportDeclaration(n) || ts.isTypeNode(n) || ts.isTypeAliasDeclaration(n) || ts.isInterfaceDeclaration(n) || ts.isCaseClause(n) && false) return
    if (ts.isJsxText(n)) { const t = n.text.split('\n').map((l, i, a) => (i ? l.trimStart() : l)).filter(l => l.trim()).join(' '); if (/[A-Za-z]{2}/.test(t)) add(t, w); return }
    if (ts.isJsxAttribute(n)) { const k = n.name.getText(); if (SKIP_ATTR.has(k)) { if (!(k === 'name' && false)) return } }
    if (ts.isPropertyAssignment(n)) { const k = n.name.getText().replace(/['"]/g, ''); if (['k', 'v', 'type', 'via', 't', 'method', 'action', 'status', 'kind', 'headers', 'Accept', 'style', 'mode', 'code', 'accept', 'background', 'gridTemplateColumns', 'border', 'borderTop', 'borderBottom', 'padding', 'gridTemplate', 'boxShadow', 'transform', ...(w.includes('Reports') ? [] : ['name'])].includes(k) && ts.isStringLiteralLike(n.initializer) && !(k === 'v' && w.includes('receipt'))) return }
    if (ts.isBinaryExpression(n) && [ts.SyntaxKind.EqualsEqualsEqualsToken, ts.SyntaxKind.ExclamationEqualsEqualsToken].includes(n.operatorToken.kind)) return
    if (ts.isElementAccessExpression(n)) { visit(n.expression, skip); return }
    if (ts.isCallExpression(n) || ts.isNewExpression(n)) { const c = callee(n.expression); n.arguments?.forEach(a => visit(a, SKIP_CALL.test(c) && (ts.isStringLiteralLike(a) || ts.isTemplateExpression(a) || ts.isArrayLiteralExpression(a)))); visit(n.expression, skip); return }
    if (!skip && ts.isStringLiteralLike(n) && texty(n.text)) { add(n.text, w); return }
    if (!skip && ts.isTemplateExpression(n)) { const s = n.head.text + n.templateSpans.map(x => '{}' + x.literal.text).join(''); if (texty(s) && /[A-Za-z]{3}/.test(s.replaceAll('{}', ''))) add(s, w); n.templateSpans.forEach(x => visit(x.expression, false)); return }
    ts.forEachChild(n, c => visit(c, skip))
  }
  visit(sf, false)
}
// ---------- pesan server yang sampai ke pemakai
for (const f of walk(join(root, 'server/app')).filter(f => f.endsWith('.php'))) {
  const s = readFileSync(f, 'utf8'), w = relative(root, f)
  for (const m of s.matchAll(/\['\d{4}', '([^']+)', '\w+'\]/g)) add(m[1], w)
  for (const m of s.matchAll(/(?:new Fail\(|=> new Fail\(|'title' => |'text' => |'label' => |'message' => )\s*("(?:[^"\\]|\\.)*"|'(?:[^'\\]|\\.)*')/g)) {
    const t = m[1].slice(1, -1).replace(/\\(['"$])/g, '$1').replace(/\{\$[^}]*\}|\$\w+(\[\w+\]|->\w+)?/g, '{}')
    if (/[a-z]{3}/.test(t.replaceAll('{}', ''))) add(t, w)
  }
}
const dict = new Set(readFileSync(join(root, 'web/src/i18n/en.txt'), 'utf8').split('\n').map(l => l.slice(0, l.indexOf('=', 1)))), re = [...dict].filter(k => k[0] === '^').map(k => new RegExp(k))
const abai = new Set(readFileSync(join(root, 'tools/kamus-abaikan.txt'), 'utf8').split('\n'))
const miss = [...found].filter(([k]) => !dict.has(k) && !abai.has(k) && !re.some(r => r.test(k.replaceAll('{}', '1')) || r.test(k.replaceAll('{}', 'Rp1'))))
if (process.argv.includes('--semua')) for (const [k] of found) console.log(k)
else { for (const [k, w] of miss) console.log(process.argv.includes('--polos') ? k : `${w}: ${k}`); console.error(`${found.size} tulisan, ${miss.length} belum diterjemahkan`) }
process.exit(miss.length && !process.argv.includes('--semua') ? 1 : 0)
