import { ApiError, call, tokens } from './api'
import { db, kv, SYNCED } from './db'
import { boot as lanBoot, lanInfo, publish } from './lan'
import { opMessage, sign } from './pin'
import { applyMe, session } from './session'
import type { Order, QueueRow } from './types'
import { nowIso, uid } from './util'

let busy: Promise<void> | null = null, again = false, timer: ReturnType<typeof setTimeout> | undefined, fails = 0
export let pollMs = 15000
export const setPoll = (ms: number) => { pollMs = ms; schedule() }
const waiting = new Map<string, (r: { ok: boolean; result?: any; error?: string; pending?: boolean }) => void>(), mine = new Map<string, QueueRow>()

function make(type: string, payload: any, extra: Partial<QueueRow>): QueueRow {
  const st = session.get().staff
  if (!st) throw new ApiError('Buka kunci dengan PIN dulu.', 401)
  const id = uid(), body = JSON.stringify(payload)
  return { id, type, payload: body, user_id: st.id, proof: sign(st.key, opMessage(id, type, body)), status: 'antre', at: nowIso(), ...extra }
}
/** Simpan ke antrean bersama perubahan lokalnya dalam satu transaksi perangkat, lalu kirim di belakang layar. */
export async function enqueue(type: string, payload: any, extra: Partial<QueueRow> = {}, local?: () => Promise<void>) {
  const row = make(type, payload, extra)
  await db.transaction('rw', db.tables, async () => { if (row.order_id && ((await db.orders.get(row.order_id)) as any)?.lan_at) row.lan = true; await db.queue.add(row); if (local) await local() })
  publish(type, extra, payload).catch(() => {})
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
  mine.set(row.id, row)
  await db.queue.add(row)
  syncNow()
  return p.finally(() => mine.delete(row.id))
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
  lanBoot()
  document.addEventListener('visibilitychange', () => { if (document.visibilityState === 'visible') syncNow() })
  syncNow()
}
async function cycle() {
  if (!tokens.device) return
  try {
    // Catatan yang gagal di server tidak boleh menghentikan data baru masuk.
    let gagal: unknown = null
    try { await push(); await lost() } catch (e) { if (e instanceof ApiError && e.offline) throw e; gagal = e }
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
  await db.queue.where('status').equals('tunggu').modify({ status: 'antre' })
  for (;;) {
    const rows = await db.queue.where('status').equals('antre').limit(20).sortBy('seq')
    if (!rows.length) return
    const { results } = await call('POST', '/sync/push', { ops: rows.map(r => ({ id: r.id, type: r.type, user_id: r.user_id, payload: r.payload, proof: r.proof, ...(r.lan && Date.now() - Date.parse(r.at) < 2592e5 ? { lan: 1 } : {}) })) }, 'device', 40000)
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
      } else if (r.status === 'tunggu') await db.queue.update(row.seq!, { status: 'tunggu' })
      else retry = true
    }
    if (retry) throw new ApiError('Server sedang bermasalah.', 500)
  }
}
/** Jendela lain (layar pelanggan, pengeras suara) memakai antrean yang sama dan bisa lebih dulu mengirimnya. Server memberi jawaban yang sama bila ditanya lagi. */
async function lost() {
  for (const [id, f] of [...waiting]) {
    const row = mine.get(id)
    if (!row || (await db.queue.where('id').equals(id).count())) continue
    const { results: [r] } = await call('POST', '/sync/push', { ops: [{ id, type: row.type, user_id: row.user_id, payload: row.payload, proof: row.proof }] }, 'device', 40000)
    if (r.status === 'coba_lagi') continue
    if (r.status === 'ok' && r.result) await applyResult(row, r.result)
    waiting.delete(id)
    f(r.status === 'ok' ? { ok: true, result: r.result } : { ok: false, error: r.error })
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
    const epoch = await kv.get('epoch', 0), r = await call('POST', '/sync/pull', { cursors, epoch }, 'device', 40000)
    if ((r.epoch ?? 0) !== epoch) {
      // Pemilik memulihkan cadangan: buang salinan lama dan ambil semuanya lagi. Antrean yang belum terkirim tetap ada.
      const fresh = !Object.keys(cursors).length
      if (!fresh) await db.transaction('rw', db.tables, async () => { for (const t of SYNCED) await db.table(t).clear(); await db.kv.delete('kursor') })
      await kv.set('epoch', r.epoch ?? 0)
      const m = session.get().me
      if (m && r.outlets) applyMe({ ...m, business: { ...m.business, ...r.business }, device: r.device, outlets: r.outlets })
      if (!fresh) continue
    }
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
    if (!r.more) lanInfo(r.lan)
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
