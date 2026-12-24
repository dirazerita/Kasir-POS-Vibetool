import { useLiveQuery } from 'dexie-react-hooks'
import { useEffect, useRef, useState } from 'react'
import { db } from '../lib/db'
import { CHANNELS, live } from '../lib/pos'
import { setPoll, enqueue } from '../lib/sync'
import type { Line, Order } from '../lib/types'
import { cx, now, qty, uid } from '../lib/util'
import { Empty, fail, Page, Sel, Tabs } from '../ui/kit'
import { can, outletId } from '../lib/session'

const next: Record<string, string> = { antre: 'masak', masak: 'siap', siap: 'antre' }
export async function setKitchen(o: Order, ids: string[], status: string) { await enqueue('order.status', { order_id: o.id, line_ids: ids, status, at: new Date(now()).toISOString() }, { order_id: o.id, label: `Dapur ${o.no}` }, async () => { await db.orders.update(o.id, { items: o.items.map(l => (ids.includes(l.id) ? { ...l, kitchen: status } : l)) } as any) }) }
export function beep(n = 1) { try { const a = new AudioContext(); for (let i = 0; i < n; i++) { const o = a.createOscillator(), g = a.createGain(); o.frequency.value = 880; o.connect(g).connect(a.destination); g.gain.setValueAtTime(0.15, a.currentTime + i * 0.25); g.gain.exponentialRampToValueAtTime(0.001, a.currentTime + i * 0.25 + 0.2); o.start(a.currentTime + i * 0.25); o.stop(a.currentTime + i * 0.25 + 0.2) } } catch { /* tanpa suara */ } }
export function Kds() {
  const [st, setSt] = useState(localStorage.getItem('stasiun') ?? ''), [tab, setTab] = useState('tiket'), [, tick] = useState(0)
  const stations = useLiveQuery(() => db.stations.toArray(), []), tables = useLiveQuery(async () => new Map((await db.dining_tables.toArray()).map(t => [t.id, t.name])), [])
  const orders = useLiveQuery(async () => (await db.orders.where('status').anyOf(['buka', 'selesai']).toArray()).filter(o => live(o).some(l => l.sent_at && ['antre', 'masak', 'siap'].includes(l.kitchen ?? '') && now() - Date.parse(l.sent_at) < 12 * 36e5)), [])
  const products = useLiveQuery(async () => (await db.products.toArray()).filter(p => p.active && p.type !== 'bahan' && !p.has_variants), [])
  useEffect(() => { setPoll(4000); const t = setInterval(() => tick(x => x + 1), 15000); return () => { setPoll(15000); clearInterval(t) } }, [])
  const mine = (l: Line) => !st || l.station_id === st || !l.station_id
  const tk = (orders ?? []).map(o => ({ o, ls: live(o).filter(l => l.sent_at && ['antre', 'masak', 'siap'].includes(l.kitchen ?? '') && mine(l)).sort((a, b) => (a.course ?? 0) - (b.course ?? 0)) })).filter(x => x.ls.some(l => l.kitchen !== 'siap')).map(x => ({ ...x, at: Math.min(...x.ls.map(l => Date.parse(l.sent_at!))) })).sort((a, b) => a.at - b.at)
  const seen = useRef<Set<string> | null>(null)
  useEffect(() => { if (!orders) return; const ids = tk.flatMap(x => x.ls.map(l => l.id)); if (seen.current && ids.some(i => !seen.current!.has(i))) beep(3); seen.current = new Set(ids) }, [orders])
  const limit = stations?.find(s => s.id === st)?.late_minutes ?? 15
  const sum = new Map<string, number>(); for (const x of tk) for (const l of x.ls) if (l.kitchen !== 'siap') { const k = l.name + (l.modifiers?.length ? ` (${l.modifiers.map(m => m.name).join(', ')})` : ''); sum.set(k, (sum.get(k) ?? 0) + l.qty_m) }
  return <Page title="Dapur" actions={<Sel aria-label="Stasiun" value={st} onChange={v => { setSt(v); localStorage.setItem('stasiun', v) }} empty="Semua stasiun" options={stations ?? []} style={{ width: 180 }} />}>
    <Tabs value={tab} onChange={setTab} items={[['tiket', `Tiket (${tk.length})`], ['total', 'Jumlah per menu'], ['habis', 'Tandai habis']]} />
    {tab === 'tiket' && <div className="kds">{tk.map(({ o, ls, at }) => { const m = Math.floor((now() - at) / 6e4); let c = -1; return <article key={o.id} className={cx('tk', m >= limit && 'telat')}><header><span>{o.table_id ? `Meja ${tables?.get(o.table_id) ?? ''}` : o.queue_no ? `Antrean ${o.queue_no}` : o.guest_name ?? o.no}</span><span>{m} menit</span></header><p className="sm mut" style={{ padding: '6px 12px 0' }}>{CHANNELS[o.channel]}{o.note ? `. ${o.note}` : ''}</p>
      <ul>{ls.map(l => { const h = (l.course ?? 0) !== c && ls.some(x => x.course) ? ((c = l.course ?? 0), <p key={'c' + c} className="xs b mut" style={{ padding: '6px 12px 0' }}>{['Langsung', 'Pembuka', 'Utama', 'Penutup'][c] ?? `Sajian ${c}`}</p>) : null; return <div key={l.id}>{h}<li className={l.kitchen ?? ''} role="button" tabIndex={0} onKeyDown={e => { if (e.key === 'Enter') setKitchen(o, [l.id], next[l.kitchen!]).catch(fail) }} onClick={() => setKitchen(o, [l.id], next[l.kitchen!]).catch(fail)}><b>{qty(l.qty_m)}</b><span>{l.name}{l.modifiers?.map(x => <div key={x.id ?? x.name} className="sm mut">+ {x.name}</div>)}{l.note && <div className="sm bad">! {l.note}</div>}</span></li></div> })}</ul>
      <div style={{ padding: 10 }}><button className="btn acc w" onClick={() => setKitchen(o, ls.map(l => l.id), 'siap').catch(fail)}>Semua siap</button></div></article> })}</div>}
    {tab === 'tiket' && orders && !tk.length && <div className="card"><Empty title="Dapur kosong"><span>Pesanan baru muncul di sini dan berbunyi.</span></Empty></div>}
    {tab === 'total' && <div className="card col">{[...sum].sort((a, b) => b[1] - a[1]).map(([k, v]) => <div key={k} className="row sb"><span>{k}</span><b className="big">{qty(v)}</b></div>)}{!sum.size && <p className="mut">Tidak ada yang menunggu.</p>}</div>}
    {tab === 'habis' && can('dapur', 'kasir.jual', 'produk.ubah') && <div className="card"><p className="mut sm">Menu yang ditandai habis langsung tidak bisa dipesan di outlet ini, termasuk lewat QR meja.</p><div className="row wrap" style={{ marginTop: 12 }}>{products?.map(p => { const off = p.off_outlets?.includes(outletId()); return <button key={p.id} className={cx('chip', off && 'on')} aria-pressed={!!off} onClick={() => enqueue('product.off', { product_id: p.id, off: !off }, { label: `${p.name} ${off ? 'ada lagi' : 'habis'}` }, async () => { await db.products.update(p.id, { off_outlets: off ? (p.off_outlets ?? []).filter(x => x !== outletId()) : [...(p.off_outlets ?? []), outletId()] } as any) }).catch(fail)}>{p.name}{p.variant_name ? ` ${p.variant_name}` : ''}{off ? ' habis' : ''}</button> })}</div></div>}
  </Page>
}
export { uid }
