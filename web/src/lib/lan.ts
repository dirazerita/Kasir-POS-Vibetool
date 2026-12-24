import { hmac } from '@noble/hashes/hmac.js'
import { sha256 } from '@noble/hashes/sha2.js'
import { hexToBytes, utf8ToBytes } from '@noble/hashes/utils.js'
import { useSyncExternalStore } from 'react'
import { call } from './api'
import { db, kv } from './db'
import { b64d, b64e, hasIo, ioClose, ioOpen, ioServe, ioUnserve, ioWrite } from './io'
import { deviceId } from './session'
import type { Order } from './types'
import { now, uid } from './util'

/**
 * Pesanan antarperangkat lewat Wi-Fi toko saat internet mati. Satu perangkat (aplikasi Android atau Windows) menjadi penghubung,
 * yang lain menyambung kepadanya. Pesan disandikan dengan kunci outlet dari server, jadi orang lain di Wi-Fi yang sama tidak bisa
 * membaca atau memalsukannya. Yang dikirim hanya salinan untuk ditampilkan; catatan resminya tetap dikirim perangkat asal ke server.
 */
export const PORT = 8765
const enc = new TextDecoder()
const keys = (k: string) => { const b = hexToBytes(k); return [hmac(sha256, b, utf8ToBytes('isi')), hmac(sha256, b, utf8ToBytes('cap'))] }
function stream(k: Uint8Array, nonce: Uint8Array, d: Uint8Array): Uint8Array {
  const o = new Uint8Array(d.length), h = new Uint8Array(20)
  h.set(nonce)
  for (let i = 0, n = 0; i < d.length; i += 32, n++) { new DataView(h.buffer).setUint32(16, n); const p = hmac(sha256, k, h); for (let j = 0; j < 32 && i + j < d.length; j++) o[i + j] = d[i + j] ^ p[j] }
  return o
}
/** nonce 16 + isi + cap 16, disandikan dulu baru dicap. */
export function seal(key: string, msg: any): string {
  const [a, b] = keys(key), nonce = crypto.getRandomValues(new Uint8Array(16)), c = stream(a, nonce, utf8ToBytes(JSON.stringify(msg))), m = new Uint8Array(16 + c.length)
  m.set(nonce); m.set(c, 16)
  const out = new Uint8Array(m.length + 16)
  out.set(m); out.set(hmac(sha256, b, m).subarray(0, 16), m.length)
  return b64e(out)
}
export function unseal(key: string, s: string): any | null {
  try {
    const u = b64d(s), [a, b] = keys(key), m = u.subarray(0, u.length - 16), t = u.subarray(u.length - 16), w = hmac(sha256, b, m)
    if (u.length < 33) return null
    let bad = 0
    for (let i = 0; i < 16; i++) bad |= t[i] ^ w[i]
    return bad ? null : JSON.parse(enc.decode(stream(a, m.subarray(0, 16), m.subarray(16))))
  } catch { return null }
}

export interface LanState { on: 'tidak' | 'mencari' | 'tersambung'; hub: boolean; addr: string; seen: Record<string, number> }
let st: LanState = { on: 'tidak', hub: false, addr: '', seen: {} }
const subs = new Set<() => void>(), set = (p: Partial<LanState>) => { st = { ...st, ...p }; subs.forEach(f => f()) }
export const useLan = () => useSyncExternalStore(f => { subs.add(f); return () => subs.delete(f) }, () => st)
let key = '', id: string | null = null, buf = '', timer: ReturnType<typeof setTimeout> | undefined, target = '', gen = 0
export const isHub = () => localStorage.getItem('penghubung') === '1'

/** Dipanggil setiap tarikan data: kunci dan alamat penghubung terbaru dari server, disimpan untuk saat internet mati. */
export async function lanInfo(i: { key: string; hub: string | null } | undefined) { if (i) { await kv.set('lan', i); boot() } }
export async function boot() {
  if (!hasIo()) return
  const i = await kv.get<{ key: string; hub: string | null } | null>('lan', null)
  if (!i) return
  key = i.key
  const a = isHub() ? `127.0.0.1:${PORT}` : i.hub ?? ''
  if (a === target && (id || timer)) return
  target = a
  if (id) { ioClose(id); id = null }
  clearTimeout(timer); timer = undefined; gen++
  if (a) dial(gen); else set({ on: 'tidak', hub: false, addr: '' })
}
async function dial(g: number) {
  set({ on: 'mencari', hub: isHub(), addr: target })
  try {
    if (isHub()) await ioServe(PORT)
    buf = ''
    const x = await ioOpen('tcp:' + target, {}, d => { if (g !== gen) return; if (d === null) { id = null; retry(g) } else feed(enc.decode(b64d(d))) })
    if (g !== gen) return ioClose(x)
    id = x
    set({ on: 'tersambung' })
    send({ t: 'halo' })
    // Pesanan terbuka dikirim sekali saat menyambung supaya yang baru menyala ikut melihatnya.
    for (const o of await db.orders.where('status').equals('buka').toArray()) if ((await db.queue.where('order_id').equals(o.id).count()) > 0) send({ t: 'pesanan', o, w: (o as any).lan_at ?? now() })
  } catch { retry(g) }
}
function retry(g: number) { if (g !== gen) return; set({ on: 'mencari' }); clearTimeout(timer); timer = setTimeout(() => { timer = undefined; dial(g) }, 5000) }
function send(m: any) { if (id && key) ioWrite(id, b64e(utf8ToBytes(seal(key, { i: uid(), d: deviceId(), at: now(), ...m }) + '\n'))).catch(() => {}) }
function feed(s: string) {
  buf += s
  for (let i; (i = buf.indexOf('\n')) >= 0; buf = buf.slice(i + 1)) { const m = unseal(key, buf.slice(0, i)); if (m) apply(m).catch(console.error) }
  if (buf.length > 4_000_000) buf = ''
}
export async function apply(m: any) {
  if (!m.d || m.d === deviceId() || !(Math.abs(now() - m.at) < 864e5)) return
  set({ seen: { ...st.seen, [m.d]: Math.max(m.at, st.seen[m.d] ?? 0) } })
  if (m.t === 'pesanan' && m.o?.id) {
    const o = m.o as Order & { lan_at?: number }
    await db.transaction('rw', db.orders, db.queue, async () => {
      const old: any = await db.orders.get(o.id)
      // Perubahan sendiri yang belum terkirim tidak ditimpa; selain itu yang terbaru menang, dan jawaban server selalu menang.
      if (await db.queue.where('order_id').equals(o.id).count()) return
      if (old && Number(m.w) <= Math.max(old.lan_at ?? 0, Date.parse(old.updated_at ?? '') || 0)) return
      await db.orders.put({ ...o, lan_at: Number(m.w) } as any)
    })
  } else if (m.t === 'habis' && m.p) await db.products.update(m.p, { off_outlets: m.v })
}
/** Kabarkan perubahan yang baru disimpan di perangkat ini. */
export async function publish(type: string, extra: { order_id?: string | null }, payload: any) {
  if (!id) return
  if (extra.order_id) { const o = await db.orders.get(extra.order_id); if (o) send({ t: 'pesanan', o, w: now() }) }
  else if (type === 'product.off') send({ t: 'habis', p: payload.product_id, v: (await db.products.get(payload.product_id))?.off_outlets ?? null })
}
export async function setHub(on: boolean) {
  if (on) {
    const ips = await ioServe(PORT), ip = ips.find(x => /^(192\.168|10|172\.(1[6-9]|2\d|3[01]))\./.test(x))
    if (!ip) throw new Error('Perangkat ini belum tersambung ke Wi-Fi atau kabel jaringan toko.')
    await call('POST', '/device/lan', { addr: `${ip}:${PORT}` }, 'device')
    localStorage.setItem('penghubung', '1')
  } else { localStorage.removeItem('penghubung'); await ioUnserve(); await call('POST', '/device/lan', { addr: null }, 'device') }
  target = ''
  await boot()
}
