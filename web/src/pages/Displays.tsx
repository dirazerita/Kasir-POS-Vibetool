import { useLiveQuery } from 'dexie-react-hooks'
import { useEffect, useRef, useState } from 'react'
import { call } from '../lib/api'
import { calc } from '../lib/cart'
import { db } from '../lib/db'
import { priceOf } from '../lib/promo'
import { outletId, useSession } from '../lib/session'
import { setPoll } from '../lib/sync'
import { cx, local, num, qty, rp } from '../lib/util'
import { Empty, F, Load, Text, useLoad } from '../ui/kit'
import { pname } from '../ui/pickers'
import { beep } from './Kds'
import { Qr } from './PayBox'
import { MenuApp } from './Public'

/** Layar yang menghadap pembeli: jendela kedua di perangkat kasir yang sama. */
export function CustomerDisplay() {
  const s = useSession(), [m, sm] = useState<any>(null)
  useEffect(() => { const c = new BroadcastChannel('layar-pelanggan'); c.onmessage = e => sm(typeof e.data === 'string' ? JSON.parse(e.data) : e.data); return () => c.close() }, [])
  const items: any[] = m?.items ?? []
  return <div style={{ height: '100dvh', display: 'grid', gridTemplateRows: 'auto 1fr auto', padding: 28, gap: 18 }}><h1 style={{ fontSize: 30 }}>{s.me?.business.name}</h1>
    {m?.type === 'qr' ? <div className="c" style={{ placeSelf: 'center' }}><Qr v={m.qr} size={360} /><p className="big" style={{ fontSize: 46 }}>{rp(m.amount)}</p><p>Pindai dengan aplikasi bank atau e-wallet</p></div> : m?.type === 'done' ? <div className="c" style={{ placeSelf: 'center' }}><p className="big" style={{ fontSize: 56 }}>Terima kasih</p>{m.change > 0 && <p style={{ fontSize: 30 }}>Kembalian {rp(m.change)}</p>}</div>
      : items.length ? <div style={{ overflow: 'auto', fontSize: 22 }}>{items.map(l => <div key={l.id} className="row sb top" style={{ padding: '10px 0', borderBottom: '1px solid var(--line)' }}><span><b>{qty(l.qty_m)}</b> {l.name}{l.modifiers?.length ? <small className="mut"> {l.modifiers.map((x: any) => x.name).join(', ')}</small> : null}</span><span className="nw">{rp(calc({ lines: [{ id: l.id, qty_m: l.qty_m, price: l.price, modifiers: l.modifiers, promo_amount: l.promo_amount }] }).total)}</span></div>)}</div> : <div className="c" style={{ placeSelf: 'center' }}><p className="big" style={{ fontSize: 48 }}>Selamat datang</p><p className="mut">Belanjaan Anda tampil di sini</p></div>}
    {items.length > 0 && m?.type === 'cart' && <div className="row sb" style={{ borderTop: '2px dashed var(--line)', paddingTop: 16, alignItems: 'end' }}><span className="mut">{m.discount > 0 && <>Hemat {rp(m.discount)}<br /></>}{m.tax > 0 && <>Pajak {rp(m.tax)}</>}</span><span className="big" style={{ fontSize: 52 }}>{rp(m.total)}</span></div>}</div>
}
/** Layar antrean pengambilan. */
export function QueueDisplay() {
  const today = local().biz, last = useRef(new Set<string>()), [on, so] = useState(false)
  const o = useLiveQuery(async () => (await db.orders.where('status').anyOf(['buka', 'selesai']).toArray()).filter(x => x.queue_no && local(new Date(x.opened_at)).biz === today && x.items.some(l => !l.voided && l.kitchen && l.kitchen !== 'saji')), [today])
  useEffect(() => { setPoll(4000); return () => setPoll(15000) }, [])
  const ready = (o ?? []).filter(x => x.stage === 'siap' || x.items.filter(l => !l.voided && l.kitchen).every(l => ['siap', 'saji'].includes(l.kitchen!))), wait = (o ?? []).filter(x => !ready.includes(x)), key = ready.map(x => x.id).join()
  useEffect(() => { for (const x of ready) if (!last.current.has(x.id)) { if (on) { beep(2); try { const u = new SpeechSynthesisUtterance(`Antrean nomor ${x.queue_no}, silakan diambil`); u.lang = 'id-ID'; speechSynthesis.speak(u) } catch { /* tanpa suara */ } } last.current.add(x.id) } }, [key, on])
  const Col = ({ t, l, k }: { t: string; l: any[]; k?: boolean }) => <div className="card" style={k ? { background: 'var(--brand)', color: 'var(--on-brand)' } : undefined}><h1 style={{ fontSize: 30, marginBottom: 18 }}>{t}</h1><div className="row wrap" style={{ gap: 18 }}>{l.sort((a, b) => a.queue_no - b.queue_no).map(x => <span key={x.id} style={{ fontSize: k ? 72 : 48, fontWeight: 800, minWidth: 110, textAlign: 'center' }}>{x.queue_no}</span>)}</div>{!l.length && <p style={{ opacity: .7 }}>Belum ada</p>}</div>
  return <div style={{ height: '100dvh', display: 'grid', gridTemplateColumns: '1fr 1.3fr', gap: 18, padding: 18 }}><Col t="Sedang disiapkan" l={wait} /><Col t="Silakan diambil" l={ready} k />{!on && <button className="btn" style={{ position: 'fixed', bottom: 14, left: 14 }} onClick={() => so(true)}>Nyalakan suara</button>}</div>
}
export function Kiosk() {
  const l = useLoad(() => call('GET', '/kios', undefined, 'device'), []), [ok, so] = useState<any>(null), [n, sn] = useState(0)
  useEffect(() => { const t = setInterval(l.reload, 120000); return () => clearInterval(t) }, [])
  useEffect(() => { if (!ok) return; const t = setTimeout(() => { so(null); sn(x => x + 1) }, 40000); return () => clearTimeout(t) }, [ok])
  if (ok) return <div className="lockw"><div className="card c col" style={{ maxWidth: 480, width: '100%' }}><p>Nomor antrean Anda</p><p className="big" style={{ fontSize: 96, lineHeight: 1 }}>{ok.queue_no}</p><p className="big">{rp(ok.total)}</p><p>Bayar di kasir dengan menyebut nomor ini{l.data?.pay_online ? ', atau pindai untuk membayar dengan QRIS dari HP Anda' : ''}.</p>{l.data?.pay_online && <Qr v={`${location.origin}/s/${ok.token}`} size={200} />}<button className="btn pri lg" onClick={() => { so(null); sn(n + 1) }}>Selesai</button></div></div>
  return l.data ? <MenuApp key={n} cat={l.data} channel="kiosk" big form={(f, set) => <F label="Nama panggilan (boleh kosong)"><Text value={f.name} onChange={v => set({ name: v })} /></F>} send={async b => so(await call('POST', '/kios', b, 'device'))} /> : <Load q={l}>{null}</Load>
}
/** Pembeli memindai barang sendiri untuk melihat harganya. */
export function PriceCheck() {
  const [q, sq] = useState(''), [hit, sh] = useState<any>(null), ref = useRef<HTMLInputElement>(null), s = useSession()
  useEffect(() => { const t = setInterval(() => { if (document.activeElement !== ref.current) ref.current?.focus() }, 1500); return () => clearInterval(t) }, [])
  useEffect(() => { if (!hit) return; const t = setTimeout(() => sh(null), 12000); return () => clearTimeout(t) }, [hit])
  const find = async (c: string) => { const all = await db.products.toArray(), p = all.find(x => x.active && (x.barcode === c || x.sku === c || x.units?.some(u => u.barcode === c))); if (!p) return sh({ none: true }); const st = (await db.stocks.toArray()).find(x => x.product_id === p.id); sh({ p, price: priceOf(p, outletId(), null, 1000, null), st: p.track_stock ? st?.qty_m ?? 0 : null }) }
  return <div className="lockw"><div className="c col" style={{ width: '100%', maxWidth: 640 }}><h1>{s.me?.business.name}</h1>{hit?.none ? <Empty title="Barang tidak ditemukan"><span>Silakan tanya kasir.</span></Empty> : hit ? <div className="card col"><h2 style={{ fontSize: 28 }}>{pname(hit.p)}</h2><p className={cx('big')} style={{ fontSize: 72, lineHeight: 1.1 }}>{rp(hit.price)}</p><p className="mut">per {hit.p.unit}{hit.st !== null && hit.st <= 0 ? ', stok habis' : ''}</p>{hit.p.prices?.filter((x: any) => x.min_qty_m > 1000 && !x.level_id && !x.outlet_id).map((x: any, i: number) => <p key={i} className="b">Beli {num(x.min_qty_m / 1000)} atau lebih: {rp(x.price)}</p>)}</div> : <p style={{ fontSize: 24 }}>Pindai barcode untuk melihat harga</p>}<form onSubmit={e => { e.preventDefault(); if (q) find(q.trim()); sq('') }}><input ref={ref} className="inp c" value={q} onChange={e => sq(e.target.value)} aria-label="Barcode" autoFocus /></form></div></div>
}
