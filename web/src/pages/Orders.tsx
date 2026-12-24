import { useLiveQuery } from 'dexie-react-hooks'
import { useMemo, useState } from 'react'
import { useLocation } from 'wouter'
import { db } from '../lib/db'
import { CHANNELS, deposits, live, METHODS, saveOpen, toDraft } from '../lib/pos'
import { cart } from '../lib/posstore'
import { printKitchen, printOrder } from '../lib/output'
import { cetakDokumen } from '../lib/dokumen'
import { can, useSession } from '../lib/session'
import { enqueue } from '../lib/sync'
import type { Order, Pay } from '../lib/types'
import { cx, nowIso, qty, rp, uid, waLink, wkt } from '../lib/util'
import { approval } from '../ui/approve'
import { Act, ask, Empty, F, Modal, Money, Page, Sel, Tabs, Tag, Text, toast } from '../ui/kit'
import { Shipping } from '../ui/ship'
import { ShareOrder } from './Done'
import { PayBox } from './PayBox'

export const STAGES: Record<string, [string, string][]> = {
  servis: [['diterima', 'Diterima'], ['dikerjakan', 'Dikerjakan'], ['menunggu_bahan', 'Tunggu bahan'], ['siap', 'Siap diambil'], ['diambil', 'Sudah diambil']],
  preorder: [['menunggu', 'Menunggu'], ['disiapkan', 'Disiapkan'], ['siap', 'Siap diambil']],
  sewa: [['dipinjam', 'Dipinjam'], ['kembali', 'Sudah kembali']],
  jual: [['baru', 'Baru'], ['disiapkan', 'Disiapkan'], ['siap', 'Siap'], ['diantar', 'Diantar'], ['diterima', 'Diterima']],
  penawaran: [['dikirim', 'Dikirim'], ['disetujui', 'Disetujui'], ['ditolak', 'Ditolak']],
}
export const stageName = (o: Pick<Order, 'kind' | 'stage'>) => STAGES[o.kind]?.find(x => x[0] === o.stage)?.[1] ?? o.stage
export async function setStage(o: Order, stage: string) { await enqueue('order.status', { order_id: o.id, stage }, { order_id: o.id, label: `${o.no}: ${stage}` }, async () => { await db.orders.update(o.id, { stage } as any) }) }

export function Orders() {
  const list = useLiveQuery(async () => (await db.orders.where('status').equals('buka').toArray()).sort((a, b) => b.opened_at.localeCompare(a.opened_at)), []), [tab, setTab] = useState('semua'), [q, setQ] = useState(''), [sel, setSel] = useState<string | null>(null), s = useSession(), [, go] = useLocation()
  const info = useLiveQuery(async () => ({ t: new Map((await db.dining_tables.toArray()).map(x => [x.id, x.name])), c: new Map((await db.customers.toArray()).map(x => [x.id, x])) }), [])
  const f = useMemo(() => (list ?? []).filter(o => (tab === 'semua' || (tab === 'online' ? o.channel === 'online' || o.channel === 'kiosk' : o.kind === tab && o.channel !== 'online')) && (!q || `${o.no} ${o.guest_name ?? ''} ${o.guest_phone ?? ''} ${o.meta?.unit ?? ''} ${info?.c.get(o.customer_id ?? '')?.name ?? ''}`.toLowerCase().includes(q.toLowerCase()))), [list, tab, q, info])
  const n = (k: string) => (list ?? []).filter(o => (k === 'online' ? ['online', 'kiosk'].includes(o.channel) : o.kind === k && o.channel !== 'online')).length
  const cur = list?.find(o => o.id === sel)
  return <Page title="Pesanan berjalan" actions={<Text placeholder="Cari nomor, nama, barang" value={q} onChange={setQ} style={{ maxWidth: 260 }} />}>
    <Tabs value={tab} onChange={setTab} items={([['semua', 'Semua'], ['jual', 'Belum dibayar'], ['online', 'Online'], ['servis', 'Servis'], ['preorder', 'Pre-order'], ['sewa', 'Sewa'], ['penawaran', 'Penawaran']] as [string, string][]).map(([k, l]) => [k, k === 'semua' ? l : `${l}${n(k) ? ` (${n(k)})` : ''}`])} />
    <div className="kds">{f.map(o => { const late = o.meta?.janji_selesai && o.meta.janji_selesai < nowIso() && o.stage !== 'siap'; return <button key={o.id} className="card col" style={{ gap: 6, textAlign: 'left', cursor: 'pointer' }} onClick={() => setSel(o.id)}>
      <div className="row sb"><b>{o.table_id ? `Meja ${info?.t.get(o.table_id) ?? ''}` : info?.c.get(o.customer_id ?? '')?.name ?? o.guest_name ?? o.no}</b><b>{rp(o.total)}</b></div>
      <p className="sm mut">{o.no}, {CHANNELS[o.channel] ?? o.channel}, {wkt(o.opened_at)}</p>{o.meta?.unit && <p className="sm b">{o.meta.unit}{o.meta.rak ? `, rak ${o.meta.rak}` : ''}</p>}<p className="sm el">{live(o).map(l => `${qty(l.qty_m)} ${l.name}`).join(', ')}</p>
      <div className="row wrap gap4">{o.stage && <Tag k={o.stage === 'siap' ? 'ok' : o.stage === 'baru' ? 'warn' : 'info'}>{stageName(o)}</Tag>}{late && <Tag k="bad">Lewat janji {wkt(o.meta!.janji_selesai)}</Tag>}{!late && o.meta?.janji_selesai && <Tag>Janji {wkt(o.meta.janji_selesai)}</Tag>}{deposits(o) > 0 && <Tag k="ok">Masuk {rp(deposits(o))}</Tag>}{o._local && <Tag k="warn">belum terkirim</Tag>}</div></button> })}</div>
    {list && !f.length && <div className="card"><Empty title="Tidak ada pesanan di sini" /></div>}
    {cur && <OrderBox o={cur} phone={info?.c.get(cur.customer_id ?? '')?.phone ?? cur.guest_phone} onClose={() => setSel(null)} open={() => { cart.open(cur); go('/') }} />}
    {s.me && null}
  </Page>
}
export function OrderBox({ o, phone, onClose, open }: { o: Order; phone?: string | null; onClose: () => void; open: () => void }) {
  const [dep, setDep] = useState(false), st = STAGES[o.kind === 'jual' && !['online', 'delivery', 'kiosk'].includes(o.channel) && !o.stage ? '' : o.kind], paid = deposits(o)
  const msg = `Halo${o.guest_name ? ' ' + o.guest_name : ''}, pesanan ${o.no}${o.meta?.unit ? ` (${o.meta.unit})` : ''} ${o.stage === 'siap' ? 'sudah siap' : 'sekarang: ' + (stageName(o) ?? 'diproses')}. Sisa pembayaran ${rp(o.total - paid)}.${o.token ? `\n${location.origin}/s/${o.token}` : ''}`
  const cancel = async () => {
    const r = await ask<{ why: string; back: number; m: string }>(z => <CancelBox o={o} paid={paid} done={z} />)
    if (!r) return
    const a = paid || live(o).some(l => l.sent_at) ? await approval('kasir.void', 'void', o.id, '', 'Membatalkan pesanan yang sudah diproses atau sudah ada uang masuk.') : []
    if (!a) return
    const sh = await (await import('../lib/pos')).currentShift()
    await enqueue('order.cancel', { order_id: o.id, reason: r.why, refund_amount: r.back, refund_method: r.m, shift_id: sh?.id, approvals: a }, { order_id: o.id, label: `Batal ${o.no}` }, async () => { await db.orders.update(o.id, { status: 'batal', void_reason: r.why } as any) })
    if (cart.get()?.id === o.id) cart.reset()
    toast('Pesanan dibatalkan'); onClose()
  }
  return <Modal title={o.no} onClose={onClose} size={2} footer={<><Act className="btn dng" onClick={cancel}>Batalkan</Act><span className="grow" />{can('kasir.jual') && o.kind !== 'penawaran' && o.total > paid && <button className="btn" onClick={() => setDep(true)}>Uang muka</button>}<button className="btn pri" onClick={open}>{can('kasir.jual') ? 'Buka dan bayar' : 'Buka'}</button></>}>
    {st && <div className="row wrap" role="group" aria-label="Tahap">{st.map(([k, l]) => <Act key={k} className={cx('chip', o.stage === k && 'on')} onClick={() => setStage(o, k)}>{l}</Act>)}</div>}
    {(o.meta?.unit || o.meta?.keluhan || o.meta?.alamat || o.note) && <div className="sm">{o.meta?.unit && <p><b>{o.meta.unit}</b></p>}{o.meta?.keluhan && <p>Permintaan: {o.meta.keluhan}</p>}{o.meta?.alamat && <p>Antar ke: {o.meta.alamat}{o.meta.kurir ? `, kurir ${o.meta.kurir_nama ?? o.meta.kurir}` : ''}</p>}{o.meta?.jaminan && <p>Jaminan: {o.meta.jaminan}</p>}{o.note && <p>Catatan: {o.note}</p>}</div>}
    <div>{live(o).map(l => <div key={l.id} className="row sb" style={{ padding: '6px 0' }}><span>{qty(l.qty_m)} {l.name}{l.modifiers?.length ? <small className="mut"> {l.modifiers.map(m => m.name).join(', ')}</small> : null}{l.note && <small className="mut"> "{l.note}"</small>}</span><span>{rp(l.gross ?? l.price * l.qty_m / 1000)}</span></div>)}</div>
    <div className="row sb"><span>Total</span><b>{rp(o.total)}</b></div>{paid > 0 && <><div className="row sb"><span>Sudah masuk ({o.payments.filter(p => !p.reversed).map(p => METHODS[p.method]).join(', ')})</span><b className="ok">{rp(paid)}</b></div><div className="row sb"><span>Sisa</span><b>{rp(o.total - paid)}</b></div></>}
    <Shipping o={o} phone={phone} />
    <div className="row wrap"><Act onClick={async () => { if (!(await printOrder(o))) await ask<void>(z => <ShareOrder o={o} onClose={() => z(null)} />) }}>Cetak nota</Act><Act onClick={() => cetakDokumen(o)}>{o.kind === 'penawaran' ? 'Penawaran A4' : 'Faktur A4'}</Act>{o.kind !== 'penawaran' && <Act onClick={() => cetakDokumen(o, true)}>Surat jalan</Act>}{phone && <a className="btn" href={waLink(phone, msg)} target="_blank" rel="noreferrer">Kabari lewat WhatsApp</a>}
      {live(o).some(l => !l.sent_at) && o.channel !== 'toko' && o.kind === 'jual' && <Act onClick={async () => { const d = toDraft(o); if (d.stage === 'baru') d.stage = 'disiapkan'; const { order, sent } = await saveOpen(d, true); await printKitchen(order, sent); toast('Dikirim ke dapur') }}>Terima, kirim ke dapur</Act>}</div>
    {dep && <PayBox d={toDraft(o)} kitchen={false} onClose={() => setDep(false)} onDone={() => {}} deposit={async (p: Pay) => { const sh = await (await import('../lib/pos')).currentShift(); await enqueue('order.deposit', { order_id: o.id, payment: { ...p, paid_at: nowIso() }, shift_id: sh?.id }, { order_id: o.id, label: `Uang muka ${o.no}`, amount: p.amount }, async () => { await db.orders.update(o.id, { payments: [...o.payments, { ...p, is_deposit: true, shift_id: sh?.id }], paid: o.paid + p.amount } as any) }); setDep(false); toast('Uang muka dicatat') }} />}
  </Modal>
}
function CancelBox({ o, paid, done }: { o: Order; paid: number; done: (r: any) => void }) { const [w, s] = useState(''), [b, sb] = useState(paid), [m, sm] = useState('tunai'); return <Modal title={`Batalkan ${o.no}`} onClose={() => done(null)} footer={<button className="btn dng pri" disabled={!w.trim()} onClick={() => done({ why: w, back: Math.min(b, paid), m })}>Batalkan pesanan</button>}><F label="Alasan"><Text value={w} onChange={s} autoFocus /></F>{paid > 0 && <><F label={`Uang muka yang dikembalikan (dari ${rp(paid)})`} hint="Sisanya dianggap hangus dan dicatat sebagai pendapatan lain."><Money value={b} onChange={sb} /></F><F label="Dikembalikan lewat"><Sel value={m} onChange={sm} options={[['tunai', 'Tunai'], ['transfer', 'Transfer']]} /></F></>}</Modal> }
export { uid }
