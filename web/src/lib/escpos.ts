import { lr, wrap, type Row } from './receipt'

/** Printer kasir murah hanya mengenal huruf dasar. */
export const ascii = (s: string) => s.normalize('NFKD').replace(/[\u0300-\u036f]/g, '').replace(/[–—]/g, '-').replace(/[‘’]/g, "'").replace(/[“”]/g, '"').replace(/•/g, '*').replace(/×/g, 'x').replace(/[^\x20-\x7e\n]/g, '?')
const enc = (s: string) => [...ascii(s)].map(c => c.charCodeAt(0))
const ESC = 0x1b, GS = 0x1d

export interface Opt { width: number; cut?: boolean; drawer?: boolean; images?: Map<string, { w: number; h: number; bits: Uint8Array }> }
export function encode(rows: Row[], o: Opt): Uint8Array {
  const b: number[] = [ESC, 0x40]
  const W = o.width
  for (const r of rows) {
    if (r.t === 'text') {
      const big = r.big
      b.push(ESC, 0x61, r.a === 'c' ? 1 : r.a === 'r' ? 2 : 0, ESC, 0x45, r.b ? 1 : 0, GS, 0x21, big ? 0x11 : 0)
      for (const l of wrap(ascii(r.v), big ? Math.floor(W / 2) : W)) b.push(...enc(l), 10)
      b.push(GS, 0x21, 0, ESC, 0x45, 0, ESC, 0x61, 0)
    } else if (r.t === 'lr') {
      // Tinggi ganda saja, lebar tetap, supaya angka besar tidak terpotong.
      b.push(ESC, 0x45, r.b ? 1 : 0, GS, 0x21, r.big ? 0x01 : 0)
      for (const l of lr(ascii(r.l), ascii(r.r), W)) b.push(...enc(l), 10)
      b.push(GS, 0x21, 0, ESC, 0x45, 0)
    } else if (r.t === 'hr') b.push(...enc('-'.repeat(W)), 10)
    else if (r.t === 'feed') b.push(ESC, 0x64, r.n ?? 1)
    else if (r.t === 'qr') {
      const d = [...new TextEncoder().encode(r.v)], n = d.length + 3
      b.push(ESC, 0x61, 1, GS, 0x28, 0x6b, 4, 0, 0x31, 0x41, 0x32, 0, GS, 0x28, 0x6b, 3, 0, 0x31, 0x43, W < 40 ? 5 : 6, GS, 0x28, 0x6b, 3, 0, 0x31, 0x45, 0x31, GS, 0x28, 0x6b, n & 255, n >> 8, 0x31, 0x50, 0x30, ...d, GS, 0x28, 0x6b, 3, 0, 0x31, 0x51, 0x30, 10, ESC, 0x61, 0)
    } else if (r.t === 'logo') {
      const im = o.images?.get(r.v)
      if (im) { const x = Math.ceil(im.w / 8); b.push(ESC, 0x61, 1, GS, 0x76, 0x30, 0, x & 255, x >> 8, im.h & 255, im.h >> 8); for (const v of im.bits) b.push(v); b.push(10, ESC, 0x61, 0) }
    }
  }
  b.push(ESC, 0x64, 4)
  if (o.cut) b.push(GS, 0x56, 66, 0)
  if (o.drawer) b.push(...DRAWER)
  return new Uint8Array(b)
}
/** Buka laci lewat printer, pin 2 lalu pin 5. */
export const DRAWER = [ESC, 0x70, 0, 60, 120, ESC, 0x70, 1, 60, 120]
/** Gambar jadi titik hitam putih (Floyd-Steinberg). */
export async function raster(url: string, max: number) {
  const im = new Image()
  im.crossOrigin = 'anonymous'; im.src = url
  await im.decode()
  const w = Math.min(max, Math.floor((im.width * Math.min(1, max / im.width)) / 8) * 8 || 8), h = Math.min(400, Math.round((im.height * w) / im.width))
  const c = Object.assign(document.createElement('canvas'), { width: w, height: h }), x = c.getContext('2d')!
  x.fillStyle = '#fff'; x.fillRect(0, 0, w, h); x.drawImage(im, 0, 0, w, h)
  return dither(x.getImageData(0, 0, w, h).data, w, h)
}
export function dither(px: ArrayLike<number>, w: number, h: number) {
  const g = new Float32Array(w * h), bits = new Uint8Array(Math.ceil(w / 8) * h)
  for (let i = 0; i < w * h; i++) g[i] = px[i * 4] * 0.299 + px[i * 4 + 1] * 0.587 + px[i * 4 + 2] * 0.114
  for (let y = 0; y < h; y++) for (let x = 0; x < w; x++) {
    const i = y * w + x, v = g[i] < 128 ? 0 : 255, e = g[i] - v
    if (!v) bits[y * Math.ceil(w / 8) + (x >> 3)] |= 0x80 >> (x & 7)
    if (x + 1 < w) g[i + 1] += (e * 7) / 16
    if (y + 1 < h) { if (x) g[i + w - 1] += (e * 3) / 16; g[i + w] += (e * 5) / 16; if (x + 1 < w) g[i + w + 1] += e / 16 }
  }
  return { w, h, bits }
}
