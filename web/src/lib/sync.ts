import { ApiError, call, tokens } from './api'
import { db, kv, SYNCED } from './db'
import { opMessage, sign } from './pin'
import { applyMe, session } from './session'
import type { Order, QueueRow } from './types'
import { nowIso, uid } from './util'

let busy: Promise<void> | null = null, again = false, timer: ReturnType<typeof setTimeout> | undefined, fails = 0
export let pollMs = 15000
export const setPoll = (ms: number) => { pollMs = ms; schedule() }
const waiting = new Map<string, (r: { ok: boolean; result?: any; error?: string; pending?: boolean }) => void>()

function make(type: string, payload: any, extra: Partial<QueueRow>): QueueRow {
  const st = session.get().staff
  if (!st) throw new ApiError('Buka kunci dengan PIN dulu.', 401)
  const id = uid(), body = JSON.stringify(payload)
  return { id, type, payload: body, user_id: st.id, proof: sign(st.key, opMessage(id, type, body)), status: 'antre', at: nowIso(), ...extra }
}
/** Simpan ke antrean bersama perubahan lokalnya dalam satu transaksi perangkat, lalu kirim di belakang layar. */
export async function enqueue(type: string, payload: any, extra: Partial<QueueRow> = {}, local?: () => Promise<void>) {
  const row = make(type, payload, extra)
  await db.transaction('rw', db.tables, async () => { await db.queue.add(row); if (local) await local() })
  syncNow()
  return row.id
}
/**
 * Untuk operasi yang harus dijawab server (voucher, saldo, kartu hadiah, QRIS dinamis). Bila ditolak, tidak ada yang tersimpan.
 * Bila koneksi putus di tengah jalan, operasi tetap antre dan akan dipastikan; nomornya unik jadi tidak akan dobel.
 */
export async function runOnline(type: string, payload: any, extra: Partial<QueueRow> = {}): Promise<any> {
  if (!session.get().online) throw new ApiError('Perlu internet untuk cara bayar ini.', 0)
  const row = make(type, payload, extra)
  const p = new Promise<any>((res, rej) => waiting.set(row.id, r => (r.ok ? res(r.result) : rej(new ApiError(r.error ?? 'Gagal.', r.pending ? 0 : 422, { pending: r.pending })))))
  await db.queue.add(row)
  syncNow()
  return p
}
export function syncNow(): Promise<void> {
  if (busy) { again = true; return busy }
  busy = cycle().finally(() => { busy = null; if (again) { again = false; syncNow() } else schedule() })
  return busy
}
function schedule() {
  clearTimeout(timer)
  if (!tokens.device) return
  timer = setTimeout(syncNow, document.visibilityState === 'hidden' ? 60000 : fails ? Math.min(60000, 5000 * 2 ** Math.min(4, fails)) : pollMs)
}
export function startSync() {
  addEventListener('online', () => { fails = 0; syncNow() })
  document.addEventListener('visibilitychange', () => { if (document.visibilityState === 'visible') syncNow() })
  syncNow()
}
async function cycle() {
  if (!tokens.device) return
  try {
    // Catatan yang gagal di server tidak boleh menghentikan data baru masuk.
    let gagal: unknown = null
    try { await push() } catch (e) { if (e instanceof ApiError && e.offline) throw e; gagal = e }
    await pull()
    if (gagal) throw gagal
    fails = 0
    if (!session.get().online) session.set({ online: true })
    await kv.set('sinkron_terakhir', nowIso())
  } catch (e) {
    fails++
    if (e instanceof ApiError && e.offline) session.set({ online: false })
    for (const [id, f] of waiting) { waiting.delete(id); f({ ok: false, pending: true, error: 'Koneksi putus saat mengirim. Transaksi ini masih antre dan akan dipastikan begitu tersambung.' }) }
  }
}
async function push() {
  for (;;) {
    const rows = await db.queue.where('status').equals('antre').limit(20).sortBy('seq')
    if (!rows.length) return
    const { results } = await call('POST', '/sync/push', { ops: rows.map(r => ({ id: r.id, type: r.type, user_id: r.user_id, payload: r.payload, proof: r.proof })) }, 'device', 40000)
    let retry = false
    for (const r of results) {
      const row = rows.find(x => x.id === r.id)
      if (!row) continue
      const w = waiting.get(row.id)
      if (r.status === 'ok') {
        await db.queue.delete(row.seq!)
        if (r.result) await applyResult(row, r.result)
        w?.({ ok: true, result: r.result })
        waiting.delete(row.id)
      } else if (r.status === 'ditolak') {
        if (w) { await db.queue.delete(row.seq!); w({ ok: false, error: r.error }); waiting.delete(row.id) }
        else await db.queue.update(row.seq!, { status: 'ditolak', error: r.error })
      } else retry = true
    }
    if (retry) throw new ApiError('Server sedang bermasalah.', 500)
  }
}
async function applyResult(row: QueueRow, res: any) {
  if (row.type.startsWith('order.') || (row.type.startsWith('sale.') && row.type !== 'sale.refund')) {
    // Bila masih ada perubahan lain untuk pesanan yang sama di antrean, tampilan lokal lebih baru.
    if (!(await db.queue.where('order_id').equals(res.id).count())) await db.orders.put(res as Order)
  } else if (row.type === 'sale.refund') await db.refunds.put(res)
  else if (row.type.startsWith('shift.')) await db.shifts.put(res)
  else if (row.type === 'cash.move') await db.cash_moves.put(res)
  else if (row.type === 'customer.save') await db.customers.put(res)
}
async function pull() {
  for (let i = 0; i < 200; i++) {
    const cursors = await kv.get('kursor', {})
    const r = await call('POST', '/sync/pull', { cursors }, 'device', 40000)
    await db.transaction('rw', db.tables, async () => {
      const held = new Set((await db.queue.toArray()).map(q => q.order_id).filter(Boolean))
      for (const t of SYNCED) {
        const rows: any[] = r.data[t] ?? []
        if (!rows.length) continue
        const gone = rows.filter(x => x._del).map(x => x.id)
        const keep = rows.filter(x => !x._del && !(t === 'orders' && held.has(x.id)))
        if (gone.length) await db.table(t).bulkDelete(gone)
        if (keep.length) await db.table(t).bulkPut(keep)
      }
      await kv.set('kursor', r.cursors)
    })
    const me = session.get().me
    if (me) {
      const n = { ...me, business: { ...me.business, ...r.business }, device: r.device, outlets: me.outlets.map(o => (o.id === r.device.outlet_id ? { ...o, effective: r.settings } : o)) }
      if (JSON.stringify(n) !== JSON.stringify(me)) applyMe(n)
    }
    if (!r.more) return
  }
}
/** Kirim ulang operasi yang ditolak (setelah penyebabnya dibereskan) dengan tanda tangan baru. */
export async function retryOp(q: QueueRow) {
  const st = session.get().staff!
  const id = uid()
  await db.queue.update(q.seq!, { id, status: 'antre', error: undefined, user_id: st.id, proof: sign(st.key, opMessage(id, q.type, q.payload)) })
  return syncNow()
}
