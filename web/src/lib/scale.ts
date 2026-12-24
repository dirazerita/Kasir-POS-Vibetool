import { useEffect, useState } from 'react'
import { b64d, b64e, ioClose, ioOpen, ioWrite } from './io'

/**
 * Timbangan. Kebanyakan mengirim teks pendek terus-menerus lewat kabel serial, Bluetooth, atau jaringan.
 * Pembaca ini mengenali bentuk yang umum di Indonesia: ST,GS / CAS / Yaohua / format "=" terbalik / teks "0.500 kg".
 */
export interface Reading { g: number; stable: boolean; over?: boolean }
export interface ScaleCfg { via: 'serial' | 'bridge' | 'simulasi'; address: string; name: string; baud: number; bits: 7 | 8; parity: 'none' | 'even' | 'odd'; ask: '' | 'W' | 'ENQ' }

const G: Record<string, number> = { kg: 1000, g: 1, lb: 453.59237, oz: 28.349523 }
const xor = (s: string) => [...s].reduce((a, c) => a ^ c.charCodeAt(0), 0)
/** Satu kiriman timbangan. null berarti bukan bacaan; stable null berarti alatnya tidak memberi tahu. */
export function parseFrame(f: string): { g: number; stable: boolean | null; over?: boolean } | null {
  let m: RegExpExecArray | null
  // Yaohua tF=0: STX, tanda, 6 angka, letak koma, dua huruf pemeriksa
  if ((m = /\x02([+-])(\d{6})(\d)([0-9A-F]{2})$/.exec(f))) return parseInt(m[4], 16) === xor(m[1] + m[2] + m[3]) ? { g: (Number(m[2]) / 10 ** Number(m[3])) * 1000 * (m[1] === '-' ? -1 : 1), stable: null } : null
  // CAS tipe jawaban ENQ: SOH STX S|U tanda 6 karakter satuan
  if ((m = /\x01\x02([SU])([ \-F])([\d. ]{6})\s*(kg|g|lb)/i.exec(f))) return m[2] === 'F' ? { g: 0, stable: false, over: true } : { g: Number(m[3].replace(/ /g, '')) * G[m[4].toLowerCase()] * (m[2] === '-' ? -1 : 1), stable: m[1] === 'S' }
  const t = f.replace(/[\x00-\x1f]/g, ' ').trim()
  if (/^S?\s*\?/.test(t) || /^(OL|---+|ERR)/i.test(t)) return { g: 0, stable: false, over: /^(OL|---)/i.test(t) }
  if ((m = /^(ST|US|OL|QT|S|U|SD)?\s*,?\s*(GS|NT|TR|G|N|S|D|W[GN])?\s*,?\s*([+-]?)\s*(\d+(?:[.,]\d+)?)\s*,?\s*(kg|g|lb|oz)?\b/i.exec(t))) {
    const st = m[1]?.toUpperCase(), v = Number(m[4].replace(',', '.'))
    if (!m[5] && !/[.,]/.test(m[4])) return null // angka polos tanpa satuan bisa berarti apa saja
    return { g: v * G[(m[5] ?? 'kg').toLowerCase()] * (m[3] === '-' ? -1 : 1), stable: st === 'OL' ? false : st === 'ST' || st === 'S' ? true : st ? false : null, over: st === 'OL' || undefined }
  }
  return null
}
/** Menyusun potongan data menjadi bacaan. Alat yang tidak memberi tanda stabil dianggap stabil setelah empat bacaan yang sama. */
export class ScaleReader {
  private buf = ''; private last = NaN; private same = 0
  feed(b: Uint8Array): Reading[] {
    for (const c of b) this.buf += String.fromCharCode(c & 0x7f)
    if (this.buf.length > 4096) this.buf = this.buf.slice(-512)
    const out: Reading[] = []
    // Format "=" mengirim angka terbalik tanpa pemisah lain: "=51.07000" adalah 70,15
    if (/=[\d.\- ]{5,9}(?==)/.test(this.buf)) {
      for (let m; (m = /=([\d.\- ]{5,9})(?==)/.exec(this.buf)); this.buf = this.buf.slice(m.index + m[0].length)) {
        const s = [...m[1]].reverse().join('').replace(/ /g, ''), v = Number(s)
        if (!Number.isNaN(v)) out.push(this.settle(v * 1000, null))
      }
      return out
    }
    for (let i; (i = this.buf.search(/[\r\n\x03\x04]/)) >= 0; this.buf = this.buf.slice(i + 1)) {
      const r = i > 0 && parseFrame(this.buf.slice(0, i))
      if (r) out.push(r.over ? { g: 0, stable: false, over: true } : this.settle(r.g, r.stable))
    }
    return out
  }
  private settle(g: number, st: boolean | null): Reading {
    g = Math.round(g * 1000) / 1000
    this.same = g === this.last ? this.same + 1 : 1
    this.last = g
    return { g, stable: st ?? this.same >= 4 }
  }
}
/** Berat menjadi jumlah barang (per seribu) menurut satuan jualnya. */
export function toQty(g: number, unit: string): number | null {
  const u = unit.trim().toLowerCase()
  if (['kg', 'kilo', 'kilogram'].includes(u)) return Math.round(g)
  if (['g', 'gr', 'gram'].includes(u)) return Math.round(g * 1000)
  if (['ons', 'hg'].includes(u)) return Math.round(g * 10)
  return null
}

const KEY = 'timbangan'
export const scaleCfg = (): ScaleCfg | null => JSON.parse(localStorage.getItem(KEY) ?? 'null')
export const saveScale = (c: ScaleCfg | null) => { stop?.(); stop = null; c ? localStorage.setItem(KEY, JSON.stringify(c)) : localStorage.removeItem(KEY) }

let subs = new Set<(r: Reading | null, err?: string) => void>(), stop: (() => void) | null = null, last: Reading | null = null
export const simulate = (g: number) => { last = { g, stable: true }; subs.forEach(f => f(last)) }
const tell = (r: Reading | null, e?: string) => { last = r; subs.forEach(f => f(r, e)) }
const ASK: Record<string, number[]> = { W: [0x57, 0x0d], ENQ: [0x05] }

async function start(c: ScaleCfg): Promise<() => void> {
  if (c.via === 'simulasi') { tell({ g: last?.g ?? 0, stable: true }); return () => {} }
  const rd = new ScaleReader(), got = (b: Uint8Array) => { for (const r of rd.feed(b)) tell(r) }
  if (c.via === 'bridge') {
    const id = await ioOpen(c.address, { baud: c.baud, bits: c.bits, parity: c.parity }, d => (d ? got(b64d(d)) : tell(null, 'Timbangan terputus.')))
    const t = c.ask && setInterval(() => ioWrite(id, b64e(new Uint8Array(ASK[c.ask]))).catch(() => {}), 400)
    return () => { if (t) clearInterval(t); ioClose(id) }
  }
  const nav = navigator as any, port = (await nav.serial.getPorts()).find((x: any) => JSON.stringify(x.getInfo()) === c.address)
  if (!port) throw new Error('Timbangan tidak tersambung. Sambungkan lagi di Pengaturan, Printer dan alat.')
  await port.open({ baudRate: c.baud, dataBits: c.bits, parity: c.parity })
  const rdr = port.readable.getReader(); let live = true
  ;(async () => { try { while (live) { const { value, done } = await rdr.read(); if (done) break; got(value) } } catch { if (live) tell(null, 'Timbangan terputus.') } finally { rdr.releaseLock(); await port.close().catch(() => {}) } })()
  const w = c.ask ? port.writable.getWriter() : null, t = w && setInterval(() => w.write(new Uint8Array(ASK[c.ask])).catch(() => {}), 400)
  return () => { live = false; if (t) clearInterval(t); w?.releaseLock(); rdr.cancel().catch(() => {}) }
}
/** Bacaan terakhir timbangan selama layar timbang terbuka. */
export function useScale(on: boolean): { r: Reading | null; err: string } {
  const [v, s] = useState<{ r: Reading | null; err: string }>({ r: null, err: '' })
  useEffect(() => {
    const c = scaleCfg()
    if (!on || !c) return
    let dead = false
    const f = (r: Reading | null, e = '') => s({ r, err: e })
    subs.add(f); stop?.(); stop = null
    start(c).then(x => { if (dead) x(); else stop = x }, e => f(null, e instanceof Error ? e.message : String(e)))
    return () => { dead = true; subs.delete(f); stop?.(); stop = null }
  }, [on])
  return v
}
