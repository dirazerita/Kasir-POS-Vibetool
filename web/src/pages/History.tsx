import { useLiveQuery } from 'dexie-react-hooks'
import { useMemo, useState } from 'react'
import { useLocation } from 'wouter'
import { get } from '../lib/api'
import { refundPart } from '../lib/cart'
import { db } from '../lib/db'
import { addLine, CHANNELS, currentShift, lineFrom, METHODS, nextNo } from '../lib/pos'
import { cart } from '../lib/posstore'
import { cetakDokumen } from '../lib/dokumen'
import { printOrder } from '../lib/output'
import { can, outletId, useSession } from '../lib/session'
import { enqueue, retryOp } from '../lib/sync'
import type { Order, QueueRow } from '../lib/types'
import { addDays, local, now, nowIso, qty, rp, uid, wkt } from '../lib/util'
import { approval } from '../ui/approve'
import { Act, ask, confirmBox, Empty, F, fail, Modal, Money, Page, Qty, Sel, Tabs, Tag, Tbl, Text, Tgl, toast } from '../ui/kit'
import { PpobStatus } from '../ui/ppob'
import { Shipping } from '../ui/ship'
import { ShareOrder } from './Done'

export function History() {
  const s = useSession(), today = local(new Date(now()), s.settings?.day_start_hour).biz
  const [day, setDay] = useState(today), [q, setQ] = useState(''), [sel, setSel] = useState<Order | null>(null), [found, setFound] = useState<Order[] | null>(null)
  const list = useLiveQuery(async () => (await db.orders.where('business_date').equals(day).toArray()).filter(o => ['selesai', 'void'].includes(o.status)).sort((a, b) => (b.sold_at ?? '').localeCompare(a.sold_at ?? '')), [day])
  const names = useLiveQuery(async () => ({ u: new Map((await db.users.toArray()).map(x => [x.id, x.name])), c: new Map((await db.customers.toArray()).map(x => [x.id, x.name])) }), [])
  const bad = useLiveQuery(() => db.queue.where('status').equals('ditolak').toArray(), [])
  const rows = useMemo(() => (found ?? list ?? []).filter(o => !q || found || `${o.no} ${names?.c.get(o.customer_id ?? '') ?? o.guest_name ?? ''} ${o.total}`.toLowerCase().includes(q.toLowerCase())), [list, found, q, names])
  const cur = sel && (list?.find(o => o.id === sel.id) ?? sel)
  return <Page title="Riwayat penjualan">
    {!!bad?.length && <div className="card col" style={{ borderColor: 'var(--bad)' }}><h2>Perlu ditinjau ({bad.length})</h2><p className="mut sm">Server menolak catatan ini. Datanya masih aman di perangkat. Bereskan penyebabnya lalu kirim lagi.</p>{bad.map(b => <Rejected key={b.id} q={b} />)}</div>}
    <div className="row wrap"><Text type="date" value={day} max={today} onChange={v => { setDay(v || today); setFound(null) }} style={{ width: 170 }} aria-label="Tanggal" /><button className="btn" onClick={() => setDay(addDays(day, -1))}>Hari sebelumnya</button><div className="grow"><Text placeholder="Nomor struk, nama, atau nilai" value={q} onChange={v => { setQ(v); setFound(null) }} /></div>{s.online && q.length > 2 && <Act onClick={async () => { const r = await get<Order[]>('/orders', { q }); setFound(r); if (!r.length) toast('Tidak ketemu di server') }}>Cari di semua tanggal</Act>}</div>
    <Tbl rows={rows} onRow={setSel} empty="Belum ada penjualan di tanggal ini" cols={[{ h: 'Struk', v: o => <><b>{o.no}</b><br /><small className="mut">{wkt(o.sold_at)}</small></> }, { h: 'Pelanggan', v: o => names?.c.get(o.customer_id ?? '') ?? o.guest_name ?? '-', hide: true }, { h: 'Barang', v: o => <span className="el" style={{ display: 'block', maxWidth: 260 }}>{o.items.filter(l => !l.voided).map(l => l.name).join(', ')}</span>, hide: true }, { h: 'Bayar', v: o => <>{o.payments.filter(p => !p.reversed).map(p => METHODS[p.method]).join(', ')} {o._local && <Tag k="warn">antre</Tag>}</> }, { h: 'Total', r: true, v: o => <><b className={o.status === 'void' ? 'bad' : ''}>{rp(o.total)}</b>{o.status === 'void' ? <><br /><Tag k="bad">void</Tag></> : o.refunded ? <><br /><Tag k="warn">retur {rp(o.refunded)}</Tag></> : null}</> }]} />
    {cur && <Detail o={cur} names={names} onClose={() => setSel(null)} />}
  </Page>
}
function Rejected({ q }: { q: QueueRow }) {
  return <div className="row sb wrap" style={{ borderTop: '1px solid var(--line)', paddingTop: 10 }}><span><b>{q.label ?? q.type}</b>{q.amount ? ` ${rp(q.amount)}` : ''}<br /><small className="bad">{q.error}</small></span><div className="row"><Act className="btn sm pri" onClick={() => retryOp(q)}>Kirim lagi</Act>{can('kasir.void') && <Act className="btn sm dng" onClick={async () => { if (!(await confirmBox('Buang catatan ini?', `${q.label ?? q.type} tidak akan pernah masuk ke laporan. Lakukan hanya bila memang salah.`, 'Buang', true))) return; await db.transaction('rw', db.tables, async () => { await db.queue.delete(q.seq!); if (q.order_id) await db.orders.delete(q.order_id); const k = (await db.kv.get('kursor'))?.v ?? {}; delete k.orders; await db.kv.put({ k: 'kursor', v: k }) }) }}>Buang</Act>}</div></div>
}
function Detail({ o, names, onClose }: { o: Order; names: any; onClose: () => void }) {
  const [, go] = useLocation(), rf = useLiveQuery(() => db.refunds.where('order_id').equals(o.id).toArray(), [o.id]), done = o.status === 'selesai', left = o.items.some(l => !l.voided && (l.refunded_m ?? 0) < l.qty_m)
  const voidIt = async () => {
    const w = await ask<string>(z => <Reason title={`Void ${o.no}`} text={`Seluruh transaksi ${rp(o.total)} dibatalkan, stok kembali, dan uangnya harus dikembalikan ke pelanggan.`} quick={['Salah input', 'Pelanggan batal', 'Salah cara bayar']} done={z} />)
    if (!w) return
    const a = await approval('kasir.void', 'void', o.id, '', `Void ${o.no} senilai ${rp(o.total)}: ${w}`)
    if (!a) return
    await enqueue('sale.void', { order_id: o.id, reason: w, approvals: a, voided_at: nowIso() }, { order_id: o.id, label: `Void ${o.no}`, amount: o.total }, async () => { await db.orders.update(o.id, { status: 'void', void_reason: w, payments: o.payments.map(p => ({ ...p, reversed: true })) } as any) })
    toast('Transaksi di-void'); onClose()
  }
  const again = () => { cart.reset(); const d = cart.get()!; for (const l of o.items.filter(x => !x.voided && x.product_id)) addLine(d, { ...lineFrom({ id: l.product_id, name: l.name, unit: l.unit, price: l.price } as any), factor_m: l.factor_m, qty_m: l.qty_m, modifiers: l.modifiers ?? [] }); d.customer_id = o.customer_id; cart.set(d); go('/') }
  return <Modal title={o.no} onClose={onClose} size={2} footer={<>{done && can('kasir.jual') && !o.refunded && !o.items.some(l => (l.refunded_m ?? 0) > 0) && <Act className="btn dng" onClick={voidIt}>Void</Act>}{done && left && <Act className="btn" onClick={async () => { const r = await ask<any>(z => <RefundBox o={o} done={z} />); if (r) { await doRefund(o, r, go); onClose() } }}>Retur / tukar</Act>}<span className="grow" />{done && <><Act onClick={() => cetakDokumen(o)}>Faktur A4</Act><Act onClick={() => cetakDokumen(o, true)}>Surat jalan</Act></>}<Act className="btn pri" onClick={async () => { if (!(await printOrder(o, true))) await ask<void>(z => <ShareOrder o={o} onClose={() => z(null)} />) }}>Cetak ulang</Act></>}>
    {o.status === 'void' && <p className="tag bad">Dibatalkan: {o.void_reason}</p>}{o.flags?.map((f, i) => <p key={i} className="tag warn">{f.text}</p>)}
    <p className="sm mut">{wkt(o.sold_at)}, kasir {names?.u.get(o.cashier_id ?? '') ?? '-'}, {CHANNELS[o.channel]}{o.customer_id ? `, ${names?.c.get(o.customer_id)}` : ''}</p>
    <div>{o.items.filter(l => !l.voided).map(l => <div key={l.id} className="row sb" style={{ padding: '6px 0' }}><span>{qty(l.qty_m)} {l.name}{(l.refunded_m ?? 0) > 0 && <Tag k="warn">retur {qty(l.refunded_m!)}</Tag>}{l.modifiers?.length ? <small className="mut"> {l.modifiers.map(m => m.name).join(', ')}</small> : null}</span><span>{rp((l.gross ?? 0) - (l.item_discount ?? 0))}</span></div>)}</div>
    <div>{([['Potongan', -o.order_discount], ['Service', o.service], [o.cfg?.tax_name ?? 'Pajak', o.tax], ['Ongkir', o.delivery_fee], ['Tip', o.tip], ['Pembulatan', o.rounding]] as [string, number][]).filter(x => x[1]).map(([k, v]) => <div key={k} className="row sb sm mut"><span>{k}</span><span>{rp(v)}</span></div>)}<div className="row sb"><b>Total</b><b>{rp(o.total)}</b></div>{o.payments.map(p => <div key={p.id} className="row sb sm"><span>{METHODS[p.method]}{p.ref && p.method !== 'tukar' ? ` ${p.ref}` : ''} {p.method !== 'tunai' && !p.verified && <Tag>dicatat kasir</Tag>}</span><span>{rp(p.amount)}</span></div>)}</div>
    <PpobStatus o={o} /><Shipping o={o} />
    {!!rf?.length && <div><h3>Retur</h3>{rf.map(r => <p key={r.id} className="sm">{wkt(r.refunded_at)}: {r.items.map((i: any) => `${qty(i.qty_m)} ${i.name}`).join(', ')}, {rp(r.amount)} lewat {r.payouts.map((p: any) => METHODS[p.method]).join(', ')}. {r.reason}</p>)}</div>}
    <button className="btn sm" onClick={again}>Jual lagi barang yang sama</button>
  </Modal>
}
function Reason({ title, text, quick, done }: { title: string; text: string; quick: string[]; done: (s: string | null) => void }) { const [w, s] = useState(''); return <Modal title={title} onClose={() => done(null)} footer={<button className="btn dng pri" disabled={!w.trim()} onClick={() => done(w.trim())}>Lanjut</button>}><p>{text}</p><div className="row wrap">{quick.map(k => <button key={k} className="chip" onClick={() => s(k)}>{k}</button>)}</div><F label="Alasan (wajib)"><Text value={w} onChange={s} autoFocus /></F></Modal> }
function RefundBox({ o, done }: { o: Order; done: (r: any) => void }) {
  const ls = o.items.filter(l => !l.voided && (l.refunded_m ?? 0) < l.qty_m), [sel, set] = useState<Record<string, number>>({}), [mode, setMode] = useState('uang'), [m, setM] = useState(o.payments.some(p => p.method === 'tempo') ? 'piutang' : 'tunai'), [w, setW] = useState(''), [stock, setStock] = useState(true)
  const parts = ls.filter(l => sel[l.id] > 0).map(l => ({ l, q: sel[l.id], amt: refundPart(l.total ?? 0, l.qty_m, l.refunded_m ?? 0, sel[l.id]) })), full = o.items.filter(l => !l.voided).every(l => (l.refunded_m ?? 0) + (sel[l.id] ?? 0) === l.qty_m), sum = parts.reduce((a, p) => a + p.amt, 0) + (full ? o.rounding : 0)
  return <Modal title="Retur atau tukar barang" onClose={() => done(null)} size={2} footer={<button className="btn pri" disabled={!parts.length || !w.trim()} onClick={() => done({ parts, sum, mode, m, w, stock })}>{mode === 'tukar' ? `Pilih barang pengganti (${rp(sum)})` : `Kembalikan ${rp(sum)}`}</button>}>
    {ls.map(l => { const max = l.qty_m - (l.refunded_m ?? 0); return <div key={l.id} className="row sb"><label className="tgl grow"><input type="checkbox" checked={!!sel[l.id]} onChange={e => set({ ...sel, [l.id]: e.target.checked ? max : 0 })} /><span>{l.name}<small>{rp((l.total ?? 0) / (l.qty_m / 1000))} per {l.unit}, bisa diretur {qty(max)}</small></span></label>{!!sel[l.id] && <div style={{ width: 110 }}><Qty value={sel[l.id]} onChange={n => set({ ...sel, [l.id]: Math.min(max, n) })} /></div>}</div> })}
    <Tabs value={mode} onChange={setMode} items={[['uang', 'Kembalikan uang'], ['tukar', 'Tukar barang lain']]} />
    {mode === 'uang' && <F label="Dikembalikan lewat"><Sel value={m} onChange={setM} options={[['tunai', 'Tunai dari laci'], ['transfer', 'Transfer'], ['qris', 'Lewat QRIS / e-wallet'], ['kartu', 'Kartu'], ...(o.customer_id ? [['saldo', 'Saldo toko pelanggan'], ['piutang', 'Potong piutang']] as [string, string][] : [])]} /></F>}
    <F label="Alasan (wajib)"><Text value={w} onChange={setW} placeholder="Contoh: ukuran tidak pas" /></F><Tgl value={stock} onChange={setStock} label="Barang kembali ke stok" hint="Matikan bila barangnya rusak atau sudah dimakan." />
  </Modal>
}
async function doRefund(o: Order, r: any, go: (p: string) => void) {
  const id = uid(), a = await approval('kasir.refund', 'refund', id, '', `Retur ${o.no} senilai ${rp(r.sum)}: ${r.w}`)
  if (!a) return
  const sh = await currentShift(), no = await nextNo('RT'), method = r.mode === 'tukar' ? 'tukar' : r.m
  const p = { id, no, order_id: o.id, outlet_id: outletId(), shift_id: sh?.id ?? null, reason: r.w, refunded_at: nowIso(), approvals: a, lines: r.parts.map((x: any) => ({ line_id: x.l.id, qty_m: x.q, restock: r.stock, serials: x.q === x.l.qty_m ? x.l.meta?.serials : undefined })), payouts: r.sum > 0 ? [{ method, amount: r.sum }] : [] }
  await enqueue('sale.refund', p, { order_id: o.id, label: `Retur ${o.no}`, amount: r.sum }, async () => {
    await db.refunds.put({ ...p, items: r.parts.map((x: any) => ({ line_id: x.l.id, name: x.l.name, qty_m: x.q, amount: x.amt, restock: r.stock })), amount: r.sum, business_date: local().biz })
    if (await db.orders.get(o.id)) await db.orders.update(o.id, { refunded: o.refunded + r.sum, items: o.items.map(l => { const x = r.parts.find((y: any) => y.l.id === l.id); return x ? { ...l, refunded_m: (l.refunded_m ?? 0) + x.q, refunded_amount: (l.refunded_amount ?? 0) + x.amt } : l }) } as any)
  })
  if (r.mode === 'tukar') { cart.reset(); const d = cart.get()!; d.meta = { tukar: { id, amount: r.sum, no: o.no } }; d.customer_id = o.customer_id; cart.set(d); toast('Pilih barang pengganti, lalu bayar selisihnya'); go('/') } else toast(`Retur dicatat, kembalikan ${rp(r.sum)}`)
}
