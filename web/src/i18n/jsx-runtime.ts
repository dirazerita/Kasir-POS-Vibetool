import { Fragment, jsx as j, jsxs as js } from 'react/jsx-runtime'
import { kamus } from './kamus'

/**
 * Bahasa kedua tanpa mengubah tiap halaman: teks tetap di JSX dicocokkan persis dengan kamus sebelum digambar.
 * Nama produk dan data usaha tidak ada di kamus, jadi tampil apa adanya. Bahasa dipilih per perangkat.
 */
export const lang = () => (typeof localStorage !== 'undefined' ? localStorage.getItem('bahasa') : null) ?? 'id'
const on = lang() === 'en'
// Kamus hanya diunduh bila dipakai.
const k = on ? kamus((await import('./en.txt?raw')).default) : null
export const tr = (s: string): string => (k ? k.tr(s) : s)
/** Daftarkan nama dari data usaha, supaya barang bernama "Dapur Sehat" tidak ikut diterjemahkan. */
export const dataAsli = (x: unknown) => { k?.asli(x) }

const teks = (x: any): any => (typeof x === 'string' ? tr(x) : Array.isArray(x) && !Object.isFrozen(x) ? x.map(y => (typeof y === 'string' ? tr(y) : y)) : x)
const PROPS = ['placeholder', 'label', 'title', 'hint', 'aria-label', 'empty', 'name']
const pasangan = (a: any) => (Array.isArray(a) ? a.map(o => (Array.isArray(o) && typeof o[1] === 'string' ? [o[0], tr(o[1]), ...o.slice(2)] : o)) : a)
function prep(type: any, p: any) {
  const n = { ...p }
  if ('children' in n) n.children = teks(n.children)
  for (const x of PROPS) if (typeof n[x] === 'string' && !(x === 'name' && typeof type !== 'function')) n[x] = tr(n[x])
  if (n.options) n.options = pasangan(n.options)
  if (n.items && typeof type === 'function') n.items = pasangan(n.items)
  return n
}
export const jsx: typeof j = on ? (t: any, p: any, key?: any) => j(t, prep(t, p), key) : j
export const jsxs: typeof js = on ? (t: any, p: any, key?: any) => js(t, prep(t, p), key) : js
export { Fragment }
