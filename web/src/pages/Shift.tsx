import { useLiveQuery } from 'dexie-react-hooks'
import { useMemo, useState } from 'react'
import { useLocation } from 'wouter'
import { db } from '../lib/db'
import { currentShift, METHODS } from '../lib/pos'
import { printReceipt, printSystem } from '../lib/printer'
import { shiftSlip } from '../lib/receipt'
import { can, deviceId, outletId, session, useSession } from '../lib/session'
import { enqueue } from '../lib/sync'
import type { Shift as S } from '../lib/types'
import { num, nowIso, rp, sumBy, uid, wkt } from '../lib/util'
import { Act, ask, Empty, F, Modal, Money, Page, Sel, Tbl, Text, toast } from '../ui/kit'

export function OpenShift() {
  const [v, set] = useState(0), s = useSession()
  return <div className="lockw" style={{ minHeight: '100%' }}><div className="lockc card"><h1>Buka shift</h1><p className="mut">Hitung uang di laci sebelum mulai berjualan.</p><F label="Uang di laci"><Money value={v} onChange={set} auto /></F>
    <Act className="btn pri lg" onClick={async () => { const x = { id: uid(), outlet_id: outletId(), opening_cash: v, opened_at: nowIso() }; await enqueue('shift.open', x, { label: 'Buka shift' }, async () => { await db.shifts.put({ ...x, device_id: deviceId(), user_id: s.staff!.id, closed_at: null, expected_cash: null, counted_cash: null, difference: null }) }) }}>Mulai</Act></div></div>
}
/** Dihitung dari data di perangkat, jadi tersedia juga saat offline. Angka resmi tetap dari server saat ditutup. */
export async function localSummary(sh: S) {
  const os = await db.orders.where('shift_id').equals(sh.id).toArray(), done = os.filter(o => o.status === 'selesai')
  const pays = (await db.orders.toArray()).flatMap(o => o.payments.filter(p => !p.reversed && p.shift_id === sh.id)), rf = (await db.refunds.toArray()).filter(r => r.shift_id === sh.id), mv = await db.cash_moves.where('shift_id').equals(sh.id).toArray()
  const m = new Map<string, number>(), refunds: Record<string, number> = {}
  for (const p of pays) m.set(p.method, (m.get(p.method) ?? 0) + p.amount)
  for (const r of rf) for (const p of r.payouts) refunds[p.method] = (refunds[p.method] ?? 0) + p.amount
  const cash_in = sumBy(mv.filter(x => x.type === 'masuk'), x => x.amount), cash_out = sumBy(mv.filter(x => x.type === 'keluar'), x => x.amount)
  return { orders: done.length, sales: sumBy(done, o => o.total), discount: sumBy(done, o => o.item_discount + o.order_discount), voids: os.filter(o => o.status === 'void').length, payments: [...m].map(([method, amount]) => ({ method, amount })), refunds, cash_in, cash_out, moves: mv, expected_cash: sh.opening_cash + (m.get('tunai') ?? 0) - (refunds.tunai ?? 0) + cash_in - cash_out }
}
const NOTES = [100000, 50000, 20000, 10000, 5000, 2000, 1000, 500, 200, 100]
export function ShiftPage() {
  const sh = useLiveQuery(currentShift, []), sum = useLiveQuery(async () => (sh ? localSummary(sh) : null), [sh?.id, sh]), s = useSession(), [, go] = useLocation()
  const past = useLiveQuery(async () => (await db.shifts.orderBy('opened_at').reverse().toArray()).filter(x => x.closed_at).slice(0, 30), []), names = useLiveQuery(async () => new Map((await db.users.toArray()).map(u => [u.id, u.name])), [])
  const hide = s.settings?.blind_close && !can('laporan')
  const ctx = { business: s.me!.business.name, outlet: s.me!.outlets[0], s: s.settings! }
  const print = async (x: any) => { const rows = shiftSlip(x, ctx, names?.get(x.user_id) ?? '-'); if (!(await printReceipt(rows))) await printSystem(rows) }
  const close = async () => { const r = await ask<any>(done => <CloseBox sh={sh!} expected={hide ? null : sum!.expected_cash} done={done} />); if (!r) return; const closed = { ...sh!, closed_at: nowIso(), counted_cash: r.counted, expected_cash: sum!.expected_cash, difference: r.counted - sum!.expected_cash, summary: { ...sum, moves: undefined }, note: r.note }; await enqueue('shift.close', { shift_id: sh!.id, counted_cash: r.counted, denominations: r.den, note: r.note, closed_at: closed.closed_at }, { label: 'Tutup shift' }, async () => { await db.shifts.put(closed) }); toast('Shift ditutup'); print(closed).catch(() => {}) }
  const move = async (type: string) => {
    const acc = type === 'keluar' && s.online ? await fetchAcc() : []
    const r = await ask<any>(done => <MoveBox type={type} acc={acc} done={done} />)
    if (r) { const x = { id: uid(), shift_id: sh!.id, type, amount: r.amount, reason: r.reason, account_id: r.account }; await enqueue('cash.move', x, { label: `Kas ${type}`, amount: r.amount }, async () => { await db.cash_moves.put({ ...x, user_id: s.staff!.id, created_at: nowIso() }) }) }
  }
  if (sh === undefined) return <Empty title="Memuat..." />
  return <Page title="Shift dan kas" actions={sh && sum && <><button className="btn" onClick={() => print({ ...sh, summary: hide ? { ...sum, expected_cash: undefined } : sum })}>Cetak ringkasan</button><Act className="btn pri" onClick={close}>Tutup shift</Act></>}>
    {!sh ? <div className="card"><Empty title="Belum ada shift terbuka"><button className="btn pri" onClick={() => go('/')}>Ke layar kasir</button></Empty></div> : sum && <>
      <p className="mut">Dibuka {names?.get(sh.user_id)} pada {wkt(sh.opened_at)}, modal awal {rp(sh.opening_cash)}.</p>
      <div className="stats"><div className="stat"><span>Penjualan</span><b>{rp(sum.sales)}</b><small className="mut">{sum.orders} transaksi, {sum.voids} void</small></div>{!hide && <div className="stat"><span>Kas seharusnya</span><b>{rp(sum.expected_cash)}</b><small className="mut">di laci sekarang</small></div>}<div className="stat"><span>Diskon</span><b>{rp(sum.discount)}</b></div></div>
      <div className="split"><div className="card col"><h2>Cara bayar</h2>{sum.payments.map(p => <div key={p.method} className="row sb"><span>{METHODS[p.method]}</span><b>{hide && p.method === 'tunai' ? '•••' : rp(p.amount)}</b></div>)}{!sum.payments.length && <p className="mut">Belum ada pembayaran.</p>}</div>
        <div className="card col"><div className="row sb"><h2>Kas masuk dan keluar</h2>{can('kasir.kas') && <div className="row"><Act className="btn sm" onClick={() => move('masuk')}>Masuk</Act><Act className="btn sm" onClick={() => move('keluar')}>Keluar</Act></div>}</div>{sum.moves.map(m => <div key={m.id} className="row sb"><span>{m.reason}<br /><small className="mut">{names?.get(m.user_id)}</small></span><b className={m.type === 'keluar' ? 'bad' : ''}>{m.type === 'keluar' ? '-' : ''}{rp(m.amount)}</b></div>)}{!sum.moves.length && <p className="mut">Belum ada.</p>}</div></div></>}
    <h2>Shift sebelumnya</h2><Tbl rows={past ?? []} cols={[{ h: 'Kasir', v: r => names?.get(r.user_id) }, { h: 'Buka', v: r => wkt(r.opened_at) }, { h: 'Tutup', v: r => wkt(r.closed_at) }, ...(hide ? [] : [{ h: 'Selisih', r: true, v: (r: S) => <b className={r.difference ? 'bad' : 'ok'}>{rp(r.difference)}</b> }]), { h: '', v: r => <button className="btn sm" onClick={() => print(r)}>Cetak</button> }]} />
  </Page>
}
async function fetchAcc(): Promise<any[]> { try { const { get } = await import('../lib/api'); return (await get('/r/accounts')).filter((a: any) => a.type === 'beban') } catch { return [] } }
function MoveBox({ type, acc, done }: { type: string; acc: any[]; done: (r: any) => void }) { const [a, sa] = useState(0), [w, sw] = useState(''), [k, sk] = useState(''); return <Modal title={type === 'masuk' ? 'Kas masuk' : 'Kas keluar'} onClose={() => done(null)} footer={<button className="btn pri" disabled={!a || !w.trim()} onClick={() => done({ amount: a, reason: w.trim(), account: k || undefined })}>Simpan</button>}><F label="Jumlah"><Money value={a} onChange={sa} auto /></F><F label="Alasan"><Text value={w} onChange={sw} /></F>{type === 'keluar' && acc.length > 0 && <F label="Jenis pengeluaran" hint="Kosongkan bila uangnya hanya dipindah ke brankas."><Sel value={k} onChange={sk} empty="Setor ke brankas" options={acc} /></F>}</Modal> }
function CloseBox({ sh, expected, done }: { sh: S; expected: number | null; done: (r: any) => void }) {
  const [den, set] = useState<Record<number, number>>({}), [man, setMan] = useState<number | null>(null), [note, sn] = useState(''), t = useMemo(() => sumBy(NOTES, n => n * (den[n] ?? 0)), [den]), c = man ?? t
  const open = useLiveQuery(() => db.orders.where('status').equals('buka').filter(o => o.device_id === sh.device_id && o.kind === 'jual').count(), [])
  return <Modal title="Tutup shift" onClose={() => done(null)} size={2} footer={<button className="btn pri" onClick={() => done({ counted: c, den, note })}>Tutup shift</button>}>
    {!!open && <p className="tag warn">Masih ada {open} pesanan yang belum dibayar.</p>}
    <p>Hitung uang di laci{expected === null ? ', lalu isi hasilnya' : ''}.</p><div className="grid3 k">{NOTES.map(n => <F key={n} label={num(n)}><Text inputMode="numeric" value={den[n] ? String(den[n]) : ''} placeholder="0" onChange={v => { set({ ...den, [n]: Number(v.replace(/\D/g, '')) }); setMan(null) }} aria-label={`Lembar ${n}`} /></F>)}</div>
    <F label="Total uang di laci"><Money value={c} onChange={setMan} /></F>{expected !== null && <div className="row sb"><span>Seharusnya {rp(expected)}</span><b className={c === expected ? 'ok' : 'bad'}>{c === expected ? 'Pas' : `Selisih ${rp(c - expected)}`}</b></div>}<F label="Catatan"><Text value={note} onChange={sn} /></F></Modal>
}
export { session }
