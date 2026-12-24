import { Camera, ChevronLeft, Clock, FileText, MoreHorizontal, Search, ShoppingBag, Tag as TagIcon, Trash2, User, UtensilsCrossed, X } from 'lucide-react'
import { useEffect, useMemo, useRef, useState } from 'react'
import { useLocation } from 'wouter'
import { ApiError, call } from '../lib/api'
import { mulDiv, unitPrice } from '../lib/cart'
import { db } from '../lib/db'
import { addLine, cfgFor, changeLine, CHANNELS, deposits, findByCode, levelFor, lineFrom, live, nextNo, PLATFORM, removeLine, saveOpen, type Draft } from '../lib/pos'
import { priceOf } from '../lib/promo'
import { usePos } from '../lib/posdata'
import { cart } from '../lib/posstore'
import { openDrawer, printers } from '../lib/printer'
import { printKitchen, printOrder } from '../lib/output'
import { can } from '../lib/session'
import { enqueue } from '../lib/sync'
import type { Line, Order, Product } from '../lib/types'
import { cx, local, num, pct, qty, rp, uid } from '../lib/util'
import { approval } from '../ui/approve'
import { askPpob, autoPpob } from '../ui/ppob'
import { Act, ask, confirmBox, Empty, F, fail, Modal, Money, Pct, promptBox, Qty, Sel, Text, toast } from '../ui/kit'
import { askQty, pickCustomer, pickMods, pickVariant, pname, scanCamera } from '../ui/pickers'
import { PayBox } from './PayBox'
import { DoneBox, ShareOrder } from './Done'
import { OpenShift } from './Shift'

export function available(p: Product, outlet: string): boolean {
  if (p.off_outlets?.includes(outlet)) return false
  const s = p.schedule
  if (!s) return true
  const t = local()
  return !(s.days?.length && !s.days.map(Number).includes(t.dow)) && !(s.from && s.to && (t.time < s.from || t.time >= s.to))
}

export function Pos() {
  const P = usePos(), { d, s, edit, map } = P
  const [q, setQ] = useState(''), [cat, setCat] = useState('semua'), [mob, setMob] = useState(false), [pay, setPay] = useState(false), [done, setDone] = useState<any>(null), [line, setLine] = useState<string | null>(null), [more, setMore] = useState(false)
  const [, go] = useLocation(), sref = useRef<HTMLInputElement>(null), resto = s.me?.business.type === 'resto', outlet = s.me?.device?.outlet_id ?? ''
  const ex = d?.meta?.tukar as { id: string; amount: number; no: string } | undefined
  const tops = useMemo(() => P.products.filter(p => p.active && !p.parent_id && p.type !== 'bahan'), [P.products])
  const kids = useMemo(() => { const m = new Map<string, Product[]>(); for (const p of P.products) if (p.parent_id && p.active) m.set(p.parent_id, [...(m.get(p.parent_id) ?? []), p]); return m }, [P.products])
  const hasFav = tops.some(p => p.favorite)
  const shown = useMemo(() => {
    const t = q.trim().toLowerCase()
    const l = t ? tops.filter(p => p.name.toLowerCase().includes(t) || p.sku?.toLowerCase().includes(t) || p.barcode === t || kids.get(p.id)?.some(k => k.variant_name?.toLowerCase().includes(t) || k.sku?.toLowerCase() === t || k.barcode === t)) : cat === 'fav' && hasFav ? tops.filter(p => p.favorite) : cat === 'fav' || cat === 'semua' ? tops : tops.filter(p => p.category_id === cat)
    return l.sort((a, b) => Number(b.favorite) - Number(a.favorite) || a.name.localeCompare(b.name)).slice(0, 240)
  }, [tops, q, cat, kids, hasFav])
  const inCart = useMemo(() => { const m = new Map<string, number>(); for (const l of d?.items ?? []) if (!l.voided) for (const k of [l.product_id, l.parent_id]) if (k) m.set(k, (m.get(k) ?? 0) + l.qty_m); return m }, [d])

  const add = async (p: Product, o: { unit?: any; qty_m?: number } = {}) => {
    try {
      if (!available(p, outlet)) return toast(`${p.name} sedang tidak dijual`, true)
      let x = p
      if (p.has_variants) { const v = await pickVariant(p, (kids.get(p.id) ?? []).filter(k => available(k, outlet)), P.stocks); if (!v) return; x = v }
      const gs = (x.modifier_group_ids ?? map.get(x.parent_id ?? '')?.modifier_group_ids ?? []).map(id => P.groups!.get(id)).filter(Boolean) as any[]
      const base: Partial<Line> = {}
      if (gs.length) { const m = await pickMods(x, gs); if (!m) return; base.modifiers = m }
      if (x.by_weight && !o.qty_m) { const n = await askQty(x); if (!n) return; base.qty_m = n } else if (o.qty_m) base.qty_m = o.qty_m
      const auto = autoPpob(x, s.settings!.ppob_provider)
      if (auto) { const r = await askPpob(x, pname(x)); if (!r) return; base.meta = r.meta; if (r.price) { base.price = r.price; base.price_manual = true } }
      if (x.open_price && !auto) { const v = await promptBox(pname(x), 'Harga', { money: true, required: true }); if (!v) return; base.price = Number(v); base.price_manual = true }
      if (o.unit) { base.unit = o.unit.name; base.factor_m = o.unit.factor_m }
      if (x.track_serial) { const sn = await promptBox(pname(x), 'Nomor seri / IMEI', { required: true, hint: 'Ketik atau scan' }); if (!sn) return; base.meta = { serials: [sn.trim()], warranty: x.warranty_days } }
      const need = (base.qty_m ?? 1000) * ((base.factor_m ?? 1000) / 1000) + (inCart.get(x.id) ?? 0)
      if (x.track_stock && !s.settings!.allow_negative && (P.stocks.get(x.id) ?? 0) < need) return toast(`Stok ${pname(x)} tinggal ${qty(P.stocks.get(x.id) ?? 0)}`, true)
      const station = x.station_id ?? P.categories.find(c => c.id === x.category_id)?.station_id ?? null
      edit(d => addLine(d, lineFrom(x, base, station), !x.track_serial && !x.by_weight))
      setQ('')
    } catch (e) { fail(e) }
  }
  const code = async (c: string) => { const r = await findByCode(c); if (!r) { toast(`Kode ${c} tidak dikenal`, true); return false } await add(r.p, r); return true }
  const codeRef = useRef(code); codeRef.current = code
  // Alat scan bekerja seperti keyboard yang sangat cepat dan diakhiri Enter.
  useEffect(() => {
    let buf = '', t = 0
    const k = (e: KeyboardEvent) => {
      const el = e.target as HTMLElement
      if (document.querySelector('.md') || /INPUT|TEXTAREA|SELECT/.test(el.tagName)) return
      if (e.key === 'F2') { e.preventDefault(); sref.current?.focus(); return }
      if (e.timeStamp - t > 80) buf = ''
      t = e.timeStamp
      if (e.key === 'Enter' && buf.length >= 4) { e.preventDefault(); codeRef.current(buf); buf = '' } else if (e.key.length === 1) buf += e.key
    }
    addEventListener('keydown', k); return () => removeEventListener('keydown', k)
  }, [])

  if (!P.ready || !d) return <Empty title="Menyiapkan kasir..." />
  if (P.shift === null && s.settings!.require_shift && can('kasir.shift')) return <OpenShift />
  const lines = live(d), n = lines.reduce((a, l) => a + (l.unit === 'pcs' ? l.qty_m : 1000), 0), dep = deposits(d), unsent = resto && lines.some(l => !l.sent_at)
  const setChannel = (c: string) => edit(d => { d.channel = c; d.cfg = cfgFor(s.settings!, c); if (c !== 'dinein') d.table_id = null })
  const clear = async () => { if (lines.length && !(await confirmBox('Kosongkan keranjang?', d._server ? 'Pesanan ini tetap tersimpan di daftar pesanan.' : 'Barang yang sudah dipilih akan hilang.', 'Kosongkan', true))) return; cart.reset(); setMob(false) }
  const hold = async () => {
    if (!lines.length) return
    if (!d.table_id && !d.guest_name && !d.customer_id) { const v = await promptBox('Simpan pesanan', 'Nama pemesan atau penanda', { required: true, hint: 'Supaya mudah dicari lagi' }); if (!v) return; d.guest_name = v }
    if (P.shift) d.shift_id = P.shift.id
    const { order, sent } = await saveOpen(d, resto)
    printKitchen(order, sent).catch(fail)
    toast(sent.length ? `Dikirim ke dapur: ${sent.length} barang` : 'Pesanan disimpan')
    cart.reset(); setMob(false)
    if (order.table_id) go('/meja')
  }
  const openPay = async () => {
    const g = lines.reduce((a, l) => { if (!l.discount || l.meta?.package_id) return a; const v = mulDiv(unitPrice(l), l.qty_m, 1000); return a + (l.discount.type === 'pct' ? mulDiv(v, Math.min(10000, l.discount.value), 10000) : Math.min(v, l.discount.value)) }, 0)
    const net = d.gross - d.item_discount, manual = g + (d.discount ? (d.discount.type === 'pct' ? mulDiv(net, Math.min(10000, d.discount.value), 10000) : Math.min(net, d.discount.value)) : 0)
    if (manual > 0 && manual * 10000 > d.gross * s.settings!.discount_limit_bp) {
      const a = await approval('kasir.diskon', 'diskon', d.id, String(manual), `Diskon ${rp(manual)} melewati batas ${pct(s.settings!.discount_limit_bp)} untuk kasir.`)
      if (!a) return
      d.approvals = [...d.approvals.filter(x => x.action !== 'diskon'), ...a]
    }
    d.shift_id = P.shift?.id ?? null
    cart.set(d); setPay(true)
  }
  const finishUp = (o: Order, sent: Line[], change: number) => {
    setPay(false); setMob(false); cart.reset(); setDone({ o, change })
    cart.show({ type: 'done', total: o.total, change })
    const auto = localStorage.getItem('cetak_otomatis') !== '0', cash = o.payments.some(p => p.method === 'tunai')
    if (o.items.some(l => l.meta?.ppob)) { if (cash) openDrawer().catch(() => {}) }
    else if (auto && printers().some(p => p.receipt)) printOrder(o, false, cash).catch(e => fail(new Error('Struk belum tercetak: ' + e.message)))
    else if (cash) openDrawer().catch(() => {})
    printKitchen(o, sent).catch(fail)
  }
  const cur = line ? d.items.find(l => l.id === line) : null

  return <div className={cx('pos', mob && 'showcart')}>
    <section className="pos-l">
      <div className="pos-h">
        <div className="row"><div className="grow" style={{ position: 'relative' }}><Search size={17} className="mut" style={{ position: 'absolute', left: 12, top: 13 }} /><input ref={sref} className="inp" style={{ paddingLeft: 36 }} placeholder="Cari atau scan barang (F2)" aria-label="Cari barang" value={q} onChange={e => setQ(e.target.value)} onKeyDown={async e => { if (e.key === 'Enter' && q.trim()) { const r = await findByCode(q); if (r) { setQ(''); add(r.p, r) } else if (shown.length === 1) add(shown[0]) } if (e.key === 'Escape') setQ('') }} /></div>
          <button className="btn ic" aria-label="Scan dengan kamera" onClick={async () => { const c = await scanCamera(); if (c) code(c) }}><Camera size={18} /></button>
          <button className="btn hide-s" onClick={() => customItem(edit)}>Barang bebas</button></div>
        {!q && <div className="chips"><button className={cx('chip', cat === 'semua' && 'on')} onClick={() => setCat('semua')}>Semua</button>{hasFav && <button className={cx('chip', cat === 'fav' && 'on')} onClick={() => setCat('fav')}>Andalan</button>}{P.categories.map(c => <button key={c.id} className={cx('chip', cat === c.id && 'on')} onClick={() => setCat(c.id)}><i style={{ background: c.color ?? 'var(--line)' }} />{c.name}</button>)}</div>}
      </div>
      <div className="grid">
        {shown.map(p => { const c = P.categories.find(x => x.id === p.category_id), off = !available(p, outlet), k = kids.get(p.id), st = p.has_variants ? null : p.track_stock ? P.stocks.get(p.id) ?? 0 : null, price = p.has_variants && k?.length ? Math.min(...k.map(x => x.price)) : priceOf(p, outlet, levelFor(d, P.ctx!), 1000)
          return <button key={p.id} className="tile" disabled={off} style={{ '--k': c?.color ?? 'var(--line)' } as any} onClick={() => add(p)}>{p.image && <span className="im" style={{ backgroundImage: `url(${p.image})` }} />}<span className={cx('tx', p.image && 'i')}><span className="nm">{p.name}</span>{(st !== null && st <= Math.max(0, p.min_stock_m)) || off ? <span className={cx('xs b', off || st! <= 0 ? 'bad' : 'warn')}>{off ? 'Tidak dijual' : st! <= 0 ? 'Stok habis' : `Sisa ${qty(st!)}`}</span> : null}<span className="pr">{p.open_price ? 'Harga bebas' : (p.has_variants ? 'mulai ' : '') + num(price) + (p.by_weight ? `/${p.unit}` : '')}</span></span>{inCart.get(p.id) ? <span className="cnt">{qty(inCart.get(p.id)!)}</span> : null}</button> })}
        {!shown.length && <div className="full"><Empty title={q ? `"${q}" tidak ketemu` : 'Belum ada produk'}>{!q && can('produk.ubah') && <button className="btn pri" onClick={() => go('/produk')}>Tambah produk</button>}</Empty></div>}
      </div>
      <button className="btn acc lg cartbar" onClick={() => setMob(true)}><ShoppingBag size={19} />{lines.length ? `${qty(n)} barang, ${rp(d.total)}` : 'Lihat keranjang'}</button>
    </section>
    <aside className="cart" aria-label="Keranjang">
      <div className="cart-h">
        <div className="row"><button className="btn gh ic sm mobi" onClick={() => setMob(false)} aria-label="Kembali ke produk"><ChevronLeft /></button>
          <button className="btn sm grow" style={{ justifyContent: 'flex-start' }} onClick={async () => { if (d.customer_id) edit(d => { d.customer_id = null; d.points_used = 0 }); else { const c = await pickCustomer(); if (c) edit(d => { d.customer_id = c.id }) } }}><User size={15} /><span className="el">{P.customer?.name ?? d.guest_name ?? 'Pelanggan umum'}</span>{d.customer_id && <X size={14} style={{ marginLeft: 'auto' }} />}</button>
          <button className="btn ic sm" onClick={() => setMore(true)} aria-label="Pilihan lain"><MoreHorizontal size={17} /></button><button className="btn ic sm" onClick={clear} aria-label="Kosongkan keranjang"><Trash2 size={16} /></button></div>
        <div className="row"><Sel aria-label="Jenis pesanan" value={d.channel} onChange={setChannel} options={Object.entries(CHANNELS).filter(([k]) => (resto || !['dinein', 'takeaway', 'kiosk'].includes(k)) && (!['online', 'kiosk'].includes(k) || d.channel === k))} style={{ minHeight: 36, padding: '4px 8px' }} />
          {resto && d.channel === 'dinein' && <button className="btn sm nw" onClick={() => go('/meja')}><UtensilsCrossed size={14} />{P.table ? `Meja ${P.table.name}` : 'Pilih meja'}</button>}</div>
        {ex && <p className="tag info">Tukar dari {ex.no}, nilai {rp(ex.amount)}</p>}
        {d.no && d._server && <p className="xs mut">{d.no}{d.kind !== 'jual' ? `, ${d.kind}` : ''}{dep > 0 ? `, uang muka ${rp(dep)}` : ''}</p>}
      </div>
      <div className="lines">{d.items.map(l => <button key={l.id} className={cx('ln', l.voided && 'void')} onClick={() => !l.voided && setLine(l.id)}><span className="b"><span className="q">{qty(l.qty_m)}{l.unit !== 'pcs' ? ' ' + l.unit : ''}</span>{l.name}</span><span className="b">{num(mulDiv(unitPrice(l), l.qty_m, 1000))}</span>
        {(l.modifiers.length > 0 || l.note || l.promo_amount > 0 || l.discount || l.kitchen || l.meta?.serials || l.meta?.ppob || l.staff_id) && <span className="sub">{[l.modifiers.map(m => m.name).join(', '), l.note && `"${l.note}"`, l.meta?.serials?.join(', '), l.meta?.ppob && l.meta.customer_no, l.staff_id && P.staff.find(u => u.id === l.staff_id)?.name].filter(Boolean).join(' · ')}{l.promo_amount > 0 && <b className="ok"> promo -{num(l.promo_amount)}</b>}{l.discount && <b className="ok"> diskon {l.discount.type === 'pct' ? pct(l.discount.value) : num(l.discount.value)}</b>}{l.kitchen && <span className="tag" style={{ marginLeft: 6 }}>{({ antre: 'di dapur', masak: 'dimasak', siap: 'siap', saji: 'tersaji' } as any)[l.kitchen]}</span>}</span>}</button>)}
        {!d.items.length && <Empty title="Keranjang kosong"><span>Ketuk barang atau scan barcode.</span></Empty>}</div>
      <div className="sum">
        {d.item_discount + d.order_discount > 0 && <div className="ln2"><span>Potongan</span><span className="ok b">-{num(d.item_discount + d.order_discount)}</span></div>}
        {d.service > 0 && <div className="ln2"><span>Service {pct(d.cfg.service_bp)}</span><span>{num(d.service)}</span></div>}{d.tax > 0 && <div className="ln2"><span>{d.cfg.tax_name} {pct(d.cfg.tax_bp)}{d.cfg.tax_inclusive ? ' (termasuk)' : ''}</span><span>{num(d.tax)}</span></div>}{d.delivery_fee > 0 && <div className="ln2"><span>Ongkir</span><span>{num(d.delivery_fee)}</span></div>}{d.tip > 0 && <div className="ln2"><span>Tip</span><span>{num(d.tip)}</span></div>}
        <div className="row sb"><span className="b">Total</span><span className="tot">{rp(d.total)}</span></div>
        <div className="row"><button className="btn ic lg" style={{ width: 54 }} aria-label="Diskon dan voucher" disabled={!lines.length} onClick={() => ask<Partial<Draft>>(z => <DiscBox d={d} customer={P.customer} s={s.settings!} done={z} />).then(r => r && edit(d => Object.assign(d, r)))}><TagIcon size={19} /></button>
          <Act className="btn lg" disabled={!lines.length} onClick={hold}>{resto ? (unsent ? 'Kirim' : 'Simpan') : 'Simpan'}</Act>
          {can('kasir.jual') && <Act className="btn acc lg grow" disabled={!lines.length} onClick={openPay}>Bayar</Act>}</div>
      </div>
    </aside>
    {cur && <LineBox key={cur.id} l={cur} p={cur.product_id ? map.get(cur.product_id) : undefined} P={P} d={d} onClose={() => setLine(null)} />}
    {more && <MoreBox P={P} d={d} onClose={() => setMore(false)} />}
    {pay && <PayBox d={d} customer={P.customer} kitchen={resto} exchange={ex} onClose={() => setPay(false)} onDone={finishUp} />}
    {done && <DoneBox o={done.o} change={done.change} onClose={() => { setDone(null); cart.show({ type: 'idle' }) }} />}
  </div>
}

async function customItem(edit: (f: (d: Draft) => void) => void) {
  const r = await ask<{ name: string; price: number; q: number }>(done => <Custom done={done} />)
  if (r) edit(d => { d.items.push({ id: uid(), product_id: null, name: r.name, unit: 'pcs', factor_m: 1000, qty_m: r.q, price: r.price, price_manual: true, modifiers: [], discount: null, promo_id: null, promo_amount: 0, line_rev: Date.now(), sort: d.items.length }) })
}
function Custom({ done }: { done: (r: any) => void }) { const [n, a] = useState(''), [p, b] = useState(0), [q, c] = useState(1000); return <Modal title="Barang bebas" onClose={() => done(null)} footer={<button className="btn pri" disabled={!n.trim() || !p} onClick={() => done({ name: n.trim(), price: p, q })}>Tambahkan</button>}><p className="mut sm">Untuk barang yang belum ada di daftar. Tidak mengurangi stok.</p><F label="Nama"><Text value={n} onChange={a} autoFocus /></F><div className="grid2 k"><F label="Harga"><Money value={p} onChange={b} /></F><F label="Jumlah"><Qty value={q} onChange={c} /></F></div></Modal> }

function LineBox({ l, p, P, d, onClose }: { l: Line; p?: Product; P: ReturnType<typeof usePos>; d: Draft; onClose: () => void }) {
  const { edit } = P, ch = (f: (x: Line) => void) => edit(d => changeLine(d, l.id, f)), step = (n: number) => ch(x => { x.qty_m = Math.max(1000, x.qty_m + n) })
  const [dt, setDt] = useState<'pct' | 'amt'>(l.discount?.type ?? 'pct'), gs = (p?.modifier_group_ids ?? []).map(id => P.groups!.get(id)).filter(Boolean) as any[]
  const packs = (P.customer ? P : null) && p
  const [pk, setPk] = useState<any[]>([])
  useEffect(() => { if (P.customer && p) db.customer_packages.where('customer_id').equals(P.customer.id).toArray().then(a => setPk(a.filter(x => x.used < x.uses))) }, [P.customer?.id])
  return <Modal title={l.name} onClose={onClose} footer={<><Act className="btn dng" onClick={async () => { if (l.sent_at && !(await confirmBox('Batalkan barang ini?', 'Barang sudah dikirim ke dapur. Pembatalan akan tercatat.', 'Batalkan barang', true))) return; edit(d => removeLine(d, l.id)); onClose() }}>Hapus</Act><span className="grow" /><button className="btn pri" onClick={onClose}>Selesai</button></>}>
    {l.meta?.ppob ? <p>Nomor <b>{l.meta.customer_no}</b>{l.meta.customer_name ? `, ${l.meta.customer_name}` : ''}. Untuk mengganti nomor, hapus baris ini lalu masukkan lagi.</p> : <div className="row" style={{ justifyContent: 'center' }}><button className="btn ic lg" style={{ width: 54 }} onClick={() => step(-1000)} aria-label="Kurangi">-</button><div style={{ width: 130 }}><Qty value={l.qty_m} onChange={n => n > 0 && ch(x => { x.qty_m = n })} aria-label="Jumlah" /></div><button className="btn ic lg" style={{ width: 54 }} onClick={() => step(1000)} aria-label="Tambah">+</button></div>}
    {p?.units?.length ? <F label="Satuan"><Sel value={String(l.factor_m)} onChange={v => { const u = p.units!.find(u => u.factor_m === Number(v)); ch(x => { x.factor_m = u ? u.factor_m : 1000; x.unit = u ? u.name : p.unit }) }} options={[['1000', p.unit], ...p.units.map(u => [String(u.factor_m), `${u.name} (${qty(u.factor_m)} ${p.unit})`] as [string, string])]} /></F> : null}
    {gs.length > 0 && <button className="btn" onClick={async () => { const m = await pickMods(p!, gs, l.modifiers); if (m) ch(x => { x.modifiers = m }) }}>Ubah pilihan: {l.modifiers.map(m => m.name).join(', ') || 'belum ada'}</button>}
    <F label="Catatan"><Text value={l.note} placeholder="Contoh: jangan terlalu manis" onChange={v => ch(x => { x.note = v || null })} /></F>
    <F label="Diskon barang"><div className="row"><div className="grow">{dt === 'pct' ? <Pct value={l.discount?.value ?? 0} onChange={n => ch(x => { x.discount = n ? { type: 'pct', value: Math.min(10000, n) } : null })} /> : <Money value={l.discount?.value ?? 0} onChange={n => ch(x => { x.discount = n ? { type: 'amt', value: n } : null })} />}</div><button className="btn" onClick={() => { setDt(dt === 'pct' ? 'amt' : 'pct'); ch(x => { x.discount = null }) }}>{dt === 'pct' ? 'Pakai Rp' : 'Pakai %'}</button></div></F>
    <div className="row sb"><span>Harga satuan <b>{rp(l.price)}</b></span>{!l.meta?.ppob && <Act className="btn sm" onClick={async () => { const a = await approval('kasir.harga', 'harga', d.id, '', 'Mengubah harga jual.'); if (!a) return; const v = await promptBox('Ubah harga', 'Harga satuan', { money: true, value: String(l.price) }); if (v === null) return; edit(d => { d.approvals.push(...a) }); ch(x => { x.price = Number(v); x.price_manual = true }) }}>Ubah harga</Act>}</div>
    {(p?.type === 'jasa' || P.s.me?.business.type === 'jasa') && <F label="Dikerjakan oleh"><Sel value={l.staff_id} onChange={v => ch(x => { x.staff_id = v || null })} empty="Belum dipilih" options={P.staff} /></F>}
    {P.s.me?.business.type === 'resto' && !l.sent_at && <F label="Urutan sajian"><Sel value={String(l.course ?? 0)} onChange={v => ch(x => { x.course = Number(v) })} options={[['0', 'Langsung'], ['1', 'Pembuka'], ['2', 'Utama'], ['3', 'Penutup']]} /></F>}
    {p?.track_serial && <F label="Nomor seri (pisahkan dengan koma)"><Text value={l.meta?.serials?.join(', ') ?? ''} onChange={v => ch(x => { x.meta = { ...x.meta, serials: v.split(',').map(s => s.trim()).filter(Boolean) } })} /></F>}
    {packs && pk.length > 0 && <F label="Pakai paket prabayar"><Sel value={l.meta?.package_id} empty="Tidak" options={pk.map(x => [x.id, `${x.name}, sisa ${x.uses - x.used}`] as [string, string])} onChange={v => ch(x => { x.meta = { ...x.meta, package_id: v || undefined }; x.discount = v ? { type: 'pct', value: 10000, reason: 'paket' } : null })} /></F>}
    {p?.allergens && <p className="warn sm">Mengandung: {p.allergens}</p>}
  </Modal>
}
function DiscBox({ d, customer, s, done }: { d: Draft; customer: any; s: any; done: (r: Partial<Draft> | null) => void }) {
  const [t, setT] = useState<'pct' | 'amt'>(d.discount?.type ?? 'pct'), [v, setV] = useState(d.discount?.value ?? 0), [why, setWhy] = useState(d.discount?.reason ?? ''), [code, setCode] = useState(d.voucher_code ?? ''), [vou, setVou] = useState<any>(d.voucher_code ? { code: d.voucher_code, amount: d.voucher_amount } : null), [pts, setPts] = useState(d.points_used)
  const net = d.gross - d.item_discount, manual = v ? (t === 'pct' ? mulDiv(net, Math.min(v, 10000), 10000) : Math.min(v, net)) : 0
  const maxPts = Math.min(customer?.points ?? 0, Math.floor(Math.max(0, net - manual - (vou?.amount ?? 0)) / Math.max(1, s.point_value)))
  return <Modal title="Diskon, voucher, poin" onClose={() => done(null)} footer={<><button className="btn" onClick={() => done({ discount: null, voucher_code: null, voucher_amount: 0, points_used: 0 })}>Hapus semua</button><button className="btn pri" onClick={() => done({ discount: v ? { type: t, value: v, reason: why } : null, voucher_code: vou?.code ?? null, voucher_amount: vou?.amount ?? 0, points_used: Math.min(pts, maxPts) })}>Pakai</button></>}>
    <F label="Diskon transaksi"><div className="row"><div className="grow">{t === 'pct' ? <Pct value={v} onChange={n => { setV(Math.min(10000, n)); setVou(null) }} auto /> : <Money value={v} onChange={n => { setV(n); setVou(null) }} auto />}</div><button className="btn" onClick={() => { setT(t === 'pct' ? 'amt' : 'pct'); setV(0) }}>{t === 'pct' ? 'Pakai Rp' : 'Pakai %'}</button></div></F>
    {v > 0 && <F label="Alasan"><Text value={why} onChange={setWhy} placeholder="Contoh: pelanggan tetap" /></F>}
    <F label="Kode voucher" hint="Voucher dicek ke server, jadi perlu internet."><div className="row"><Text value={code} onChange={x => { setCode(x.toUpperCase()); setVou(null) }} /><Act disabled={!code} onClick={async () => { const r = await call('POST', '/check', { kind: 'voucher', code, net: net - manual, customer_id: d.customer_id }, 'device'); setVou(r); toast(`${r.name}: potongan ${rp(r.amount)}`) }}>Cek</Act></div></F>
    {vou && <p className="ok b">Potongan voucher {rp(vou.amount)}</p>}
    {customer && s.points_per_rp > 0 && <F label={`Tukar poin (punya ${num(customer.points)})`} hint={`1 poin = ${rp(s.point_value)}. Paling banyak ${num(maxPts)} untuk transaksi ini.`}><div className="row"><input className="inp r" inputMode="numeric" value={pts || ''} placeholder="0" onChange={e => setPts(Math.min(maxPts, Number(e.target.value.replace(/\D/g, ''))))} /><button className="btn" onClick={() => setPts(maxPts)}>Semua</button></div></F>}
  </Modal>
}
function MoreBox({ P, d, onClose }: { P: ReturnType<typeof usePos>; d: Draft; onClose: () => void }) {
  const { edit } = P, [, go] = useLocation(), lines = live(d), kinds = [['jual', 'Penjualan'], ['penawaran', 'Penawaran harga'], ['preorder', 'Pre-order'], ['servis', 'Servis / laundry'], ['sewa', 'Sewa']]
  const save = async () => { d.shift_id = P.shift?.id ?? null; d.stage ??= d.kind === 'servis' ? 'diterima' : d.kind === 'sewa' ? 'dipinjam' : d.kind === 'preorder' ? 'menunggu' : null; const { order } = await saveOpen(d); onClose(); cart.reset(); await ask<void>(z => <ShareOrder o={order} onClose={() => z(null)} />) }
  const m = d.meta ?? {}, sm = (k: string, v: any) => edit(d => { d.meta = { ...d.meta, [k]: v || undefined } })
  return <Modal title="Pilihan pesanan" onClose={onClose} size={2}>
    <F label="Jenis"><div className="row wrap">{kinds.map(([k, l]) => <button key={k} className={cx('chip', d.kind === k && 'on')} disabled={!!d._server && d.kind !== k} onClick={() => edit(d => { d.kind = k })}>{l}</button>)}</div></F>
    <div className="grid2"><F label="Nama pemesan"><Text value={d.guest_name} onChange={v => edit(d => { d.guest_name = v || null })} /></F><F label="Nomor HP"><Text inputMode="tel" value={d.guest_phone} onChange={v => edit(d => { d.guest_phone = v || null })} /></F>
      {P.s.me?.business.type === 'resto' && <F label="Jumlah tamu"><Text inputMode="numeric" value={String(d.pax)} onChange={v => edit(d => { d.pax = Math.max(1, Number(v) || 1) })} /></F>}
      <F label="Tip"><Money value={d.tip} onChange={v => edit(d => { d.tip = v })} /></F><F label="Ongkir"><Money value={d.delivery_fee} onChange={v => edit(d => { d.delivery_fee = v })} /></F>
      {(d.delivery_fee > 0 || d.channel === 'delivery') && <><F label="Alamat antar" full><Text value={m.alamat} onChange={v => sm('alamat', v)} /></F><F label="Kurir"><Text value={m.kurir} onChange={v => sm('kurir', v)} /></F></>}
      {d.kind === 'servis' && <><F label="Barang yang diservis" hint="Contoh: Honda Beat B 1234 XX, atau kantong biru"><Text value={m.unit} onChange={v => sm('unit', v)} /></F><F label="Keluhan / permintaan"><Text value={m.keluhan} onChange={v => sm('keluhan', v)} /></F><F label="Lokasi rak"><Text value={m.rak} onChange={v => sm('rak', v)} /></F></>}
      {['servis', 'preorder', 'sewa'].includes(d.kind) && <F label={d.kind === 'sewa' ? 'Harus kembali' : 'Janji selesai / diambil'}><Text type="datetime-local" value={m.janji_lokal} onChange={v => edit(d => { d.meta = { ...d.meta, janji_lokal: v, janji_selesai: v ? new Date(v).toISOString() : undefined } })} /></F>}
      {d.kind === 'sewa' && <F label="Jaminan"><Text value={m.jaminan} placeholder="KTP, STNK, uang" onChange={v => sm('jaminan', v)} /></F>}
      {d.kind === 'penawaran' && <F label="Berlaku sampai"><Text type="date" value={d.due_date} onChange={v => edit(d => { d.due_date = v || null })} /></F>}
      {PLATFORM.includes(d.channel) && <F label="Nomor pesanan aplikasi"><Text value={d.channel_ref} onChange={v => edit(d => { d.channel_ref = v || null })} /></F>}
      {P.levels.some(l => !l.channel) && <F label="Tingkat harga"><Sel value={m.level_id} empty="Ikuti pelanggan" options={P.levels.filter(l => !l.channel)} onChange={v => sm('level_id', v)} /></F>}
      <F label="Catatan pesanan" full><Text value={d.note} onChange={v => edit(d => { d.note = v || null })} /></F></div>
    <div className="row wrap">
      {d.kind !== 'jual' && <Act className="btn pri" disabled={!lines.length} onClick={save}><FileText size={16} />Simpan {kinds.find(k => k[0] === d.kind)![1].toLowerCase()}</Act>}
      {lines.length > 1 && <button className="btn" onClick={() => { onClose(); ask<string[]>(z => <SplitBox d={d} done={z} />).then(async ids => { if (!ids?.length) return; await splitBill(d, ids, P); toast('Bill dipisah. Bagian yang dipilih siap dibayar.') }).catch(fail) }}>Pisah bill</button>}
      <button className="btn" onClick={() => { onClose(); go('/pesanan') }}><Clock size={16} />Pesanan tersimpan</button>
      <button className="btn mobi" onClick={() => { onClose(); customItem(edit) }}>Barang bebas</button>
      {can('kasir.kas') && <Act onClick={async () => { const w = await promptBox('Buka laci', 'Alasan', { required: true, quick: ['Tukar uang', 'Cek kas'] }); if (!w) return; if (P.shift) await enqueue('cash.move', { id: uid(), shift_id: P.shift.id, type: 'masuk', amount: 0, reason: w }, { label: 'Buka laci' }); await openDrawer() }}>Buka laci</Act>}
    </div>
  </Modal>
}
function SplitBox({ d, done }: { d: Draft; done: (ids: string[] | null) => void }) { const [sel, set] = useState<string[]>([]); const all = live(d); return <Modal title="Pisah bill" onClose={() => done(null)} footer={<button className="btn pri" disabled={!sel.length || sel.length === all.length} onClick={() => done(sel)}>Pisahkan {sel.length} barang</button>}><p className="mut sm">Pilih barang untuk bill baru. Sisanya tetap di bill ini. Untuk membagi satu barang, pecah jumlahnya dulu.</p>{all.map(l => <label key={l.id} className="tgl"><input type="checkbox" checked={sel.includes(l.id)} onChange={e => set(e.target.checked ? [...sel, l.id] : sel.filter(x => x !== l.id))} /><span>{qty(l.qty_m)} {l.name}</span><span className="grow r">{rp(mulDiv(unitPrice(l), l.qty_m, 1000))}</span></label>)}</Modal> }
/** Barang pindah ke bill baru dengan nomor baris baru; di bill lama ditandai pindah, bukan batal. */
export async function splitBill(d: Draft, ids: string[], P: ReturnType<typeof usePos>) {
  if (deposits(d) > 0) throw new ApiError('Pesanan dengan uang muka tidak bisa dipisah.', 422)
  const neu: Draft = { ...JSON.parse(JSON.stringify(d)), id: uid(), no: await nextNo(), items: [], _server: false, approvals: [], discount: null, voucher_code: null, voucher_amount: 0, points_used: 0, tip: 0, delivery_fee: 0 }
  neu.items = d.items.filter(l => ids.includes(l.id)).map(l => ({ ...JSON.parse(JSON.stringify(l)), id: uid(), line_rev: Date.now() }))
  P.edit(d => { for (const id of ids) changeLine(d, id, l => { l.voided = true; l.meta = { ...l.meta, moved_to: neu.id } }); if (!d._server) d.items = d.items.filter(l => !ids.includes(l.id)) })
  await saveOpen(cart.get()!)
  neu._server = false
  cart.set(neu)
  P.edit(() => {})
}
