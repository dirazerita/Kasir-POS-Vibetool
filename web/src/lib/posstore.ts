import { useSyncExternalStore } from 'react'
import { db } from './db'
import { blank, toDraft, type Draft } from './pos'
import type { Order } from './types'

/** Keranjang yang sedang dikerjakan. Disimpan ke perangkat setiap berubah, jadi tidak hilang saat halaman dimuat ulang. */
let d: Draft | null = null
const subs = new Set<() => void>()
const chan = 'BroadcastChannel' in globalThis ? new BroadcastChannel('layar-pelanggan') : null
export const cart = {
  get: () => d,
  set(n: Draft) { d = { ...n }; db.drafts.put({ ...JSON.parse(JSON.stringify(d)), id: 'aktif', oid: d.id }).catch(() => {}); subs.forEach(f => f()) },
  reset(channel?: string) { this.set(blank(channel)) },
  open(o: Order) { this.set(toDraft(o)) },
  async restore() { if (d) return; const s = await db.drafts.get('aktif'); if (s) { const { oid, ...x } = s; this.set({ ...x, id: oid }) } else this.reset() },
  clearMemory() { d = null },
  show(msg: any) { chan?.postMessage(JSON.parse(JSON.stringify(msg))) },
}
export const useCart = () => useSyncExternalStore(f => { subs.add(f); return () => subs.delete(f) }, () => d)
