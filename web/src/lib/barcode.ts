/** Barcode EAN-13 dan Code 128 sebagai pola garis: '1' hitam, '0' putih. */
const L = ['0001101', '0011001', '0010011', '0111101', '0100011', '0110001', '0101111', '0111011', '0110111', '0001011']
const P = ['LLLLLL', 'LLGLGG', 'LLGGLG', 'LLGGGL', 'LGLLGG', 'LGGLLG', 'LGGGLL', 'LGLGLG', 'LGLGGL', 'LGGLGL']
export const eanCheck = (s: string) => String((10 - [...s.slice(0, 12)].reduce((a, c, i) => a + Number(c) * (i % 2 ? 3 : 1), 0) % 10) % 10)
const inv = (s: string) => [...s].map(c => (c === '1' ? '0' : '1')).join('')
export function ean13(s: string): string {
  const p = P[Number(s[0])]
  let o = '101'
  for (let i = 1; i <= 6; i++) { const c = L[Number(s[i])]; o += p[i - 1] === 'L' ? c : [...inv(c)].reverse().join('') }
  o += '01010'
  for (let i = 7; i <= 12; i++) o += inv(L[Number(s[i])])
  return o + '101'
}
const W = '212222222122222221121223121322131222122213122312132212221213221312231212112232122132122231113222123122123221223211221132221231213212223112312131311222321122321221312212322112322211212123212321232121111323131123131321112313132113132311211313231113231311112133112331132131113123113321133121313121211331231131213113213311213131311123311321331121312113312311332111314111221411431111111224111422121124121421141122141221112214112412122114122411142112142211241211221114413111241112134111111242121142121241114212124112124211411212421112421211212141214121412121111143111341131141114113114311411113411311113141114131311141411131211412211214211232'
const code = (i: number) => { const w = i === 106 ? '2331112' : W.slice(i * 6, i * 6 + 6); return [...w].map((c, j) => (j % 2 ? '0' : '1').repeat(Number(c))).join('') }
export function code128(s: string): string {
  const v = [104, ...[...s].map(c => c.charCodeAt(0) - 32)]
  const ck = v.reduce((a, x, i) => a + x * Math.max(1, i), 0) % 103
  return [...v, ck, 106].map(code).join('')
}
export const bars = (s: string) => (/^\d{13}$/.test(s) && eanCheck(s) === s[12] ? ean13(s) : /^[\x20-\x7e]{1,48}$/.test(s) ? code128(s) : null)
export function barsSvg(s: string, h = 34): string {
  const b = bars(s)
  if (!b) return ''
  let r = ''
  for (let i = 0; i < b.length; i++) if (b[i] === '1') { let n = 1; while (b[i + n] === '1') n++; r += `<rect x="${i + 10}" y="0" width="${n}" height="${h}"/>`; i += n - 1 }
  return `<svg viewBox="0 0 ${b.length + 20} ${h}" preserveAspectRatio="none" style="width:100%;height:9mm;display:block" shape-rendering="crispEdges">${r}</svg>`
}
