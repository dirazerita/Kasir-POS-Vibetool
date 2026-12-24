import { useLiveQuery } from 'dexie-react-hooks'
import { useEffect, useMemo, useRef, useState } from 'react'
import { db } from '../lib/db'
import type { Mod } from '../lib/cart'
import { enqueue } from '../lib/sync'
import type { Customer, ModGroup, Product } from '../lib/types'
import { cx, num, qty, rp, uid, waNumber } from '../lib/util'
import { scaleCfg, toQty, type Reading } from '../lib/scale'
import { ScaleLive } from './scale'
import { Act, ask, Empty, F, Modal, Qty, Text, Tgl, toast } from './kit'

export const pname = (p: Product) => p.name + (p.variant_name ? ' - ' + p.variant_name : '')
export const pickVariant = (p: Product, list: Product[], stocks: Map<string, number>) => ask<Product>(done => <Modal title={p.name} onClose={() => done(null)}><div className="grid2 k">{list.map(v => <button key={v.id} className="btn lg" style={{ flexDirection: 'column', gap: 0, padding: 10, height: 'auto' }} onClick={() => done(v)}><span>{v.variant_name}</span><span className="sm mut">{rp(v.price)}{v.track_stock ? `, stok ${qty(stocks.get(v.id) ?? 0)}` : ''}</span></button>)}</div></Modal>)
export const pickMods = (p: Product, groups: ModGroup[], init: Mod[] = []) => ask<Mod[]>(done => <Mods p={p} groups={groups} init={init} done={done} />)
function Mods({ p, groups, init, done }: { p: Product; groups: ModGroup[]; init: Mod[]; done: (m: Mod[] | null) => void }) {
  const [sel, set] = useState<Record<string, number>>(() => Object.fromEntries(init.map(m => [m.id!, m.qty ?? 1])))
  const count = (g: ModGroup) => g.options.reduce((a, o) => a + (sel[o.id] ?? 0), 0)
  const missing = groups.find(g => count(g) < g.min_select)
  const tap = (g: ModGroup, id: string) => set(s => { const n = { ...s }; if (g.max_select === 1) { for (const o of g.options) if (o.id !== id) delete n[o.id]; if (n[id] && g.min_select === 0) delete n[id]; else n[id] = 1 } else if (n[id]) delete n[id]; else if (count(g) < g.max_select) n[id] = 1; else toast(`Paling banyak ${g.max_select} pilihan`); return n })
  const res = groups.flatMap(g => g.options.filter(o => sel[o.id]).map(o => ({ id: o.id, name: o.name, price: o.price, qty: sel[o.id], product_id: o.product_id ?? null, qty_m: o.qty_m ?? 0 })))
  return <Modal title={pname(p)} onClose={() => done(null)} footer={<button className="btn pri lg w" disabled={!!missing} onClick={() => done(res)}>{missing ? `Pilih ${missing.name}` : `Tambahkan ${rp(p.price + res.reduce((a, m) => a + m.price * m.qty, 0))}`}</button>}>
    {groups.map(g => <div key={g.id} className="col" style={{ gap: 8 }}><p className="b">{g.name} <span className="mut sm">{g.min_select ? 'wajib' : 'boleh dilewati'}{g.max_select > 1 ? `, sampai ${g.max_select}` : ''}</span></p><div className="row wrap">{g.options.map(o => <button key={o.id} aria-pressed={!!sel[o.id]} className={cx('chip', sel[o.id] && 'on')} onClick={() => tap(g, o.id)}>{o.name}{o.price ? ` +${num(o.price)}` : ''}</button>)}</div></div>)}
  </Modal>
}
export const askQty = (p: Product, init = 1000) => ask<number>(done => <QtyBox p={p} init={init} done={done} />)
function QtyBox({ p, init, done }: { p: Product; init: number; done: (n: number | null) => void }) {
  // Berat dari timbangan hanya dipakai saat stabil dan sesudah dikurangi wadahnya.
  const scale = p.by_weight && !!scaleCfg() && toQty(1, p.unit) !== null, [hand, sh] = useState(!scale), [q, s] = useState(scale ? 0 : init), [tare, st] = useState(0), [r, sr] = useState<Reading | null>(null)
  const net = r?.stable && !r.over ? toQty(r.g - tare, p.unit)! : 0, n = hand ? q : net
  return <Modal title={pname(p)} onClose={() => done(null)} footer={<button className="btn pri lg w" disabled={n <= 0} onClick={() => done(n)}>{n > 0 ? `Pakai ${qty(n)} ${p.unit} ${rp(Math.round((p.price * n) / 1000))}` : 'Letakkan barang di timbangan'}</button>}>{hand ? <form onSubmit={e => { e.preventDefault(); if (q > 0) done(q) }}><F label={`Jumlah (${p.unit})`} hint={`${rp(p.price)} per ${p.unit}`}><Qty value={q} onChange={s} auto /></F></form> : <ScaleLive tare={tare} onTare={st} onRead={sr} />}{scale && <button className="btn gh sm" onClick={() => sh(!hand)}>{hand ? 'Pakai timbangan' : 'Ketik beratnya'}</button>}</Modal>
}

export const pickCustomer = () => ask<Customer>(done => <CustBox done={done} />)
function CustBox({ done }: { done: (c: Customer | null) => void }) {
  const [q, s] = useState(''), [neu, setNew] = useState<any>(null)
  const list = useLiveQuery(async () => { const t = q.trim().toLowerCase(), ph = waNumber(q); const a = await db.customers.toArray(); return (t ? a.filter(c => c.name.toLowerCase().includes(t) || (ph.length > 3 && c.phone?.includes(ph.replace(/^62/, ''))) || c.member_no === q.trim()) : a.sort((x, y) => (y.last_visit_at ?? '').localeCompare(x.last_visit_at ?? ''))).slice(0, 30) }, [q])
  if (neu) return <Modal title="Pelanggan baru" onClose={() => setNew(null)} footer={<Act className="btn pri" disabled={!neu.name?.trim()} onClick={async () => { const c = { id: uid(), name: neu.name.trim(), phone: neu.phone ? waNumber(neu.phone) : null, birthday: neu.birthday || null, consent_marketing: !!neu.consent, email: null, address: neu.address || null, note: null }; const full = { ...c, member_no: null, tier_id: null, price_level_id: null, credit_limit: 0, debt: 0, points: 0, store_credit: 0, total_spend: 0, visits: 0, last_visit_at: null } as Customer; await enqueue('customer.save', c, { label: `Pelanggan ${c.name}` }, async () => { await db.customers.put(full) }); done(full) }}>Simpan</Act>}>
    <F label="Nama"><Text value={neu.name} onChange={v => setNew({ ...neu, name: v })} autoFocus /></F><F label="Nomor HP"><Text inputMode="tel" value={neu.phone} onChange={v => setNew({ ...neu, phone: v })} /></F><F label="Tanggal lahir (boleh kosong)"><Text type="date" value={neu.birthday} onChange={v => setNew({ ...neu, birthday: v })} /></F><F label="Alamat (boleh kosong)"><Text value={neu.address} onChange={v => setNew({ ...neu, address: v })} /></F>
    <Tgl value={neu.consent} onChange={v => setNew({ ...neu, consent: v })} label="Setuju menerima info promo lewat WhatsApp" hint="Tanyakan dulu ke pelanggan." /></Modal>
  return <Modal title="Pilih pelanggan" onClose={() => done(null)}><div className="row"><Text placeholder="Cari nama, nomor HP, atau nomor member" value={q} onChange={s} autoFocus /><button className="btn" onClick={() => setNew(/\d{4}/.test(q) ? { phone: q } : { name: q })}>Baru</button></div>
    <div>{list?.map(c => <button key={c.id} className="ln" onClick={() => done(c)}><span className="b">{c.name}</span><span className="mut sm">{num(c.points)} poin</span><span className="sub">{c.phone ?? 'tanpa nomor'}{c.debt > 0 && <b className="bad"> utang {rp(c.debt)}</b>}</span></button>)}{list && !list.length && <Empty title="Tidak ketemu"><span>Tekan Baru untuk mendaftarkannya.</span></Empty>}</div></Modal>
}
/** Pilih produk dari daftar (dipakai di stok, resep, promo). */
export const pickProduct = (list: Product[], title = 'Pilih barang', filter: (p: Product) => boolean = () => true) => ask<Product>(done => <ProdBox list={list.filter(filter)} title={title} done={done} />)
function ProdBox({ list, title, done }: { list: Product[]; title: string; done: (p: Product | null) => void }) { const [q, s] = useState(''); const r = useMemo(() => { const t = q.toLowerCase(); return list.filter(p => pname(p).toLowerCase().includes(t) || p.sku?.toLowerCase() === t || p.barcode === q).slice(0, 60) }, [q, list]); return <Modal title={title} onClose={() => done(null)}><Text placeholder="Nama, SKU, atau barcode" value={q} onChange={s} autoFocus onKeyDown={e => { if (e.key === 'Enter' && r[0]) done(r[0]) }} /><div>{r.map(p => <button key={p.id} className="ln" onClick={() => done(p)}><span>{pname(p)}</span><span className="mut sm">{p.sku}</span></button>)}{!r.length && <Empty title="Tidak ketemu" />}</div></Modal> }

export const scanCamera = () => ask<string>(done => <Scan done={done} />)
function Scan({ done }: { done: (s: string | null) => void }) {
  const v = useRef<HTMLVideoElement>(null), [err, set] = useState('')
  useEffect(() => { let stop = () => {}, dead = false; (async () => { try { if (!navigator.mediaDevices) throw new Error('Kamera hanya bisa dipakai di alamat https.'); const { BrowserMultiFormatReader } = await import('@zxing/browser'); const c = await new BrowserMultiFormatReader().decodeFromConstraints({ video: { facingMode: 'environment' } }, v.current!, r => { if (r && !dead) { dead = true; navigator.vibrate?.(60); c.stop(); done(r.getText()) } }); stop = () => c.stop(); if (dead) stop() } catch (e: any) { set(e?.name === 'NotAllowedError' ? 'Izin kamera ditolak. Buka izinnya di pengaturan browser.' : e.message) } })(); return () => { dead = true; stop() } }, [])
  return <Modal title="Arahkan ke barcode" onClose={() => done(null)}><div className="scan"><video ref={v} muted playsInline /></div>{err && <p className="bad">{err}</p>}</Modal>
}
