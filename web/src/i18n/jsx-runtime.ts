import { Fragment, jsx as j, jsxs as js } from 'react/jsx-runtime'
import raw from './en.txt?raw'

/**
 * Bahasa kedua tanpa mengubah tiap halaman: teks tetap di JSX dicocokkan persis dengan kamus sebelum digambar.
 * Nama produk dan data usaha tidak ada di kamus, jadi tampil apa adanya. Bahasa dipilih per perangkat.
 */
export const lang = () => (typeof localStorage !== 'undefined' ? localStorage.getItem('bahasa') : null) ?? 'id'
const on = lang() === 'en', dict = new Map<string, string>(), pola: [RegExp, string][] = []
if (on) for (const l of raw.split('\n')) { const i = l.indexOf('=', 1); if (i < 0) continue; const k = l.slice(0, i), v = l.slice(i + 1); if (k[0] === '^') pola.push([new RegExp(k), v]); else dict.set(k, v) }
export function tr(s: string): string {
  const k = s.trim()
  if (k.length < 2) return s
  let v = dict.get(k)
  if (v === undefined) for (const [re, x] of pola) if (re.test(k)) { v = k.replace(re, x); break }
  return v === undefined ? s : s.replace(k, () => v)
}
const teks = (x: any): any => (typeof x === 'string' ? tr(x) : Array.isArray(x) && !Object.isFrozen(x) ? x.map(y => (typeof y === 'string' ? tr(y) : y)) : x)
const PROPS = ['placeholder', 'label', 'title', 'hint', 'aria-label', 'empty', 'name']
const pasangan = (a: any) => (Array.isArray(a) ? a.map(o => (Array.isArray(o) && typeof o[1] === 'string' ? [o[0], tr(o[1]), ...o.slice(2)] : o)) : a)
function prep(type: any, p: any) {
  const n = { ...p }
  if ('children' in n) n.children = teks(n.children)
  for (const k of PROPS) if (typeof n[k] === 'string' && !(k === 'name' && typeof type !== 'function')) n[k] = tr(n[k])
  if (n.options) n.options = pasangan(n.options)
  if (n.items && typeof type === 'function') n.items = pasangan(n.items)
  return n
}
export const jsx: typeof j = on ? (t: any, p: any, k?: any) => j(t, prep(t, p), k) : j
export const jsxs: typeof js = on ? (t: any, p: any, k?: any) => js(t, prep(t, p), k) : js
export { Fragment }
