import { ApiError } from './api'
import { calc, type CalcOut, type Cfg } from './cart'
import { applyPromos, priceOf } from './promo'
import { db, kv } from './db'
import { enqueue, runOnline } from './sync'
import { deviceId, outletId, session } from './session'
import type { Customer, Line, Order, Pay, Product, Settings } from './types'
import { local, now, nowIso, uid } from './util'

export const CHANNELS: Record<string, string> = { toko: 'Di toko', dinein: 'Makan di sini', takeaway: 'Bawa pulang', delivery: 'Antar sendiri', gofood: 'GoFood', grabfood: 'GrabFood', shopeefood: 'ShopeeFood', online: 'Toko online', kiosk: 'Kiosk' }
export const PLATFORM = ['gofood', 'grabfood', 'shopeefood']
export const METHODS: Record<string, string> = { tunai: 'Tunai', qris: 'QRIS', qris_dinamis: 'QRIS otomatis', kartu: 'Kartu / EDC', edc: 'Mesin EDC otomatis', ewallet: 'E-wallet', transfer: 'Transfer', link: 'Link bayar', kartu_hadiah: 'Kartu hadiah', saldo: 'Saldo toko', tempo: 'Tempo / kasbon', tukar: 'Tukar barang', kanal: 'Dibayar aplikasi', piutang: 'Potong piutang' }
export const ONLINE_METHODS = ['qris_dinamis', 'edc', 'link', 'kartu_hadiah', 'saldo']

export type Draft = Order & { approvals: { user_id: string; action: string; proof: string }[]; voucher_type?: any; _server?: boolean }

export function cfgFor(s: Settings, channel: string): Cfg {
  return { tax_name: s.tax_name, tax_type: s.tax_type, tax_bp: s.tax_type === 'none' ? 0 : s.tax_bp, tax_inclusive: s.tax_inclusive, service_bp: s.service_channels?.includes(channel) ? s.service_bp : 0, service_base: s.service_base, round_to: s.round_to, round_mode: s.round_mode }
}
/** Nomor struk dibuat perangkat, jadi tetap urut dan unik saat offline. */
export async function nextNo(prefix = ''): Promise<string> {
  const code = session.get().me?.device?.code ?? 'X'
  const d = local().date.slice(2).replace(/-/g, '')
  return db.transaction('rw', db.kv, async () => {
    const k = `no-${d}`
    const n = (await kv.get(k, 0)) + 1
    await kv.set(k, n)
    return `${prefix}${code}-${d}-${String(n).padStart(3, '0')}`
  })
}
export async function nextQueue(): Promise<number> {
  const k = `antre-${local().date}`
  return db.transaction('rw', db.kv, async () => { const n = (await kv.get(k, 0)) + 1; await kv.set(k, n); return n })
}
export const defaultChannel = () => (session.get().me?.business.type === 'resto' ? 'takeaway' : 'toko')
export function blank(channel = defaultChannel()): Draft {
  const s = session.get().settings!
  return {
    id: uid(), outlet_id: outletId(), no: '', kind: 'jual', channel, status: 'buka', stage: null, queue_no: null, table_id: null, customer_id: null, guest_name: null, guest_phone: null, pax: 1, shift_id: null, cfg: cfgFor(s, channel), discount: null,
    voucher_code: null, voucher_amount: 0, points_used: 0, points_amount: 0, gross: 0, item_discount: 0, order_discount: 0, net: 0, service: 0, tax: 0, delivery_fee: 0, tip: 0, rounding: 0, total: 0, paid: 0, refunded: 0, channel_ref: null, meta: null, note: null,
    due_date: null, opened_at: nowIso(), sold_at: null, business_date: null, items: [], payments: [], approvals: [],
  }
}
const bump = (l: Line) => { l.line_rev = Math.max(l.line_rev + 1, now()) }
export const live = (d: { items: Line[] }) => d.items.filter(l => !l.voided)
export const deposits = (d: Order) => d.payments.filter(p => !p.reversed).reduce((a, p) => a + p.amount, 0)

export interface PriceCtx { products: Map<string, Product>; levels: { id: string; channel: string | null }[]; promos: any[]; customer?: Customer | null; settings: Settings }
export const levelFor = (d: Order, c: PriceCtx) => c.levels.find(l => l.channel && l.channel === d.channel)?.id ?? d.meta?.level_id ?? c.customer?.price_level_id ?? null

/** Harga, promo, dan total dihitung ulang tiap kali keranjang berubah. */
export function recalc(d: Draft, c: PriceCtx, cash = false): CalcOut {
  const level = levelFor(d, c)
  const lines = live(d)
  const total = new Map<string, number>()
  for (const l of lines) if (l.product_id) { const k = l.product_id + '|' + l.factor_m; total.set(k, (total.get(k) ?? 0) + l.qty_m) }
  for (const l of lines) {
    const p = l.product_id ? c.products.get(l.product_id) : null
    if (!p || l.price_manual || p.open_price || l.meta?.package_id) continue
    const unit = l.factor_m !== 1000 ? p.units?.find(u => u.factor_m === l.factor_m) ?? null : null
    const price = priceOf(p, d.outlet_id, level, total.get(l.product_id + '|' + l.factor_m)!, unit)
    if (price !== l.price) { l.price = price; bump(l) }
  }
  const t = local()
  const promos = applyPromos(lines, c.promos, { outlet_id: d.outlet_id, channel: d.channel, customer: c.customer ?? null, date: t.date, time: t.time, dow: t.dow })
  for (const l of lines) {
    const p = promos[l.id]
    if ((p?.promo_id ?? null) !== l.promo_id || (p?.amount ?? 0) !== l.promo_amount) { l.promo_id = p?.promo_id ?? null; l.promo_amount = p?.amount ?? 0; bump(l) }
  }
  d.points_amount = d.points_used * (c.settings.point_value ?? 0)
  const r = calc({ lines, cfg: d.cfg, discount: d.discount, voucher_amount: d.voucher_amount, points_amount: d.points_amount, delivery_fee: d.delivery_fee, tip: d.tip, cash_rounding: cash })
  Object.assign(d, { gross: r.gross, item_discount: r.item_discount, order_discount: r.order_discount, net: r.net, service: r.service, tax: r.tax, rounding: r.rounding, total: r.total })
  return r
}
export function lineFrom(p: Product, o: Partial<Line> = {}, station?: string | null): Line {
  return { id: uid(), product_id: p.id, parent_id: p.parent_id, category_id: p.category_id, name: p.name + (p.variant_name ? ' - ' + p.variant_name : ''), unit: p.unit, factor_m: 1000, qty_m: 1000, price: p.price, modifiers: [], discount: null, promo_id: null, promo_amount: 0,
    tax_exempt: p.tax_exempt, note: null, staff_id: null, station_id: station ?? p.station_id, course: p.course, meta: null, kitchen: null, sent_at: null, voided: false, line_rev: now(), sort: 0, ...o }
}
const same = (a: Line, b: Line) => a.product_id === b.product_id && a.factor_m === b.factor_m && !a.sent_at && !a.voided && !b.discount && !a.discount && !a.price_manual && !b.price_manual && !a.note && !b.note && !a.meta && !b.meta && !a.staff_id && JSON.stringify(a.modifiers) === JSON.stringify(b.modifiers)
export function addLine(d: Draft, l: Line, merge = true) {
  const hit = merge ? d.items.find(x => same(x, l)) : null
  if (hit) { hit.qty_m += l.qty_m; bump(hit) } else d.items.push({ ...l, sort: d.items.length })
}
export function changeLine(d: Draft, id: string, f: (l: Line) => void) { const l = d.items.find(x => x.id === id); if (l) { f(l); bump(l) } }
/** Baris yang sudah tersimpan di server ditandai batal; yang baru di perangkat ini langsung dibuang. */
export function removeLine(d: Draft, id: string) {
  const l = d.items.find(x => x.id === id)
  if (!l) return
  if (d._server || l.sent_at) { l.voided = true; bump(l) } else d.items = d.items.filter(x => x.id !== id)
}
export const orderPayload = (d: Draft | Order) => {
  const { items, payments: _p, ...h } = d as Draft
  const keep = ['id', 'no', 'outlet_id', 'kind', 'channel', 'stage', 'queue_no', 'table_id', 'customer_id', 'guest_name', 'guest_phone', 'pax', 'shift_id', 'note', 'meta', 'channel_ref', 'due_date', 'cfg', 'discount', 'delivery_fee', 'tip', 'opened_at'] as const
  return { ...Object.fromEntries(keep.map(k => [k, h[k]])), lines: items.map(l => { const { gross: _1, item_discount: _2, order_discount: _3, net: _4, service: _5, tax: _6, total: _7, refunded_m: _8, refunded_amount: _9, price_manual: _a, parent_id: _b, category_id: _c, ready_at: _d, ...x } = l; return x }) }
}
const strip = (d: Draft): Order => { const { approvals: _a, _server: _s, voucher_type: _v, ...o } = d; return JSON.parse(JSON.stringify(o)) }

/** Simpan sebagai pesanan terbuka (meja, simpan bill, pre-order, servis). $send = kirim yang baru ke dapur. */
export async function saveOpen(d: Draft, send = false): Promise<{ order: Order; sent: Line[] }> {
  if (!d.no) d.no = await nextNo(d.kind === 'servis' ? 'S' : d.kind === 'preorder' ? 'P' : d.kind === 'penawaran' ? 'Q' : d.kind === 'sewa' ? 'R' : '')
  const sent: Line[] = []
  if (send) for (const l of live(d)) if (!l.sent_at) { l.sent_at = nowIso(); l.kitchen = 'antre'; bump(l); sent.push(l) }
  if (send && !d.queue_no && !d.table_id) d.queue_no = await nextQueue()
  const o = { ...strip(d), _local: 1 }
  await enqueue('order.put', orderPayload(d), { order_id: d.id, label: `Simpan ${d.no}`, amount: d.total }, async () => { await db.orders.put(o) })
  d._server = true
  return { order: o, sent }
}
/** Tutup penjualan. Selain cara bayar online, langsung selesai walau tanpa internet. */
export async function finish(d: Draft, payments: Pay[], totals: { total: number; rounding: number }, kitchen: boolean): Promise<{ order: Order; sent: Line[] }> {
  // Pembayaran sebelumnya bisa sudah sampai di server walau jawabannya hilang. Jangan sampai pelanggan membayar dua kali.
  if (await db.queue.where('order_id').equals(d.id).filter(q => q.type === 'sale.create' && q.status === 'antre').count()) throw new ApiError('Pembayaran sebelumnya masih dipastikan ke server. Tunggu sampai tersambung, jangan terima uang lagi.', 0)
  if ((await db.orders.get(d.id))?.status === 'selesai') throw new ApiError('Penjualan ini sudah lunas. Jangan terima uang lagi. Kosongkan keranjang dan lihat di Riwayat.', 409)
  if (!d.no) d.no = await nextNo()
  const at = nowIso(), s = session.get().settings!, t = local(new Date(now()), s.day_start_hour)
  const sent: Line[] = []
  if (kitchen) for (const l of live(d)) if (!l.sent_at) { l.sent_at = at; l.kitchen = 'antre'; bump(l); sent.push(l) }
  if (kitchen && !d.queue_no && !d.table_id) d.queue_no = await nextQueue()
  const p = { ...orderPayload(d), sold_at: at, totals, payments, approvals: d.approvals, voucher_code: d.voucher_code, voucher_amount: d.voucher_amount, points_used: d.points_used }
  const o: Order = { ...strip(d), status: 'selesai', sold_at: at, business_date: t.biz, cashier_id: session.get().staff!.id, device_id: deviceId(), rounding: totals.rounding, total: totals.total, paid: totals.total, payments: [...d.payments, ...payments.map(x => ({ ...x, paid_at: at, shift_id: d.shift_id }))], _local: 1 }
  const calcd = calc({ lines: live(d), cfg: d.cfg, discount: d.discount, voucher_amount: d.voucher_amount, points_amount: d.points_amount, delivery_fee: d.delivery_fee, tip: d.tip })
  for (const x of calcd.lines) Object.assign(o.items.find(l => l.id === x.id)!, x)
  const online = !!d.voucher_code || d.points_used > 0 || payments.some(x => ONLINE_METHODS.includes(x.method)) || live(d).some(l => l.meta?.package_id || l.meta?.ppob)
  const extra = { order_id: d.id, label: `Penjualan ${d.no}`, amount: totals.total }
  if (online) {
    const res = await runOnline('sale.create', p, extra)
    await db.orders.put(res)
    return { order: res, sent }
  }
  await enqueue('sale.create', p, extra, async () => {
    await db.orders.put(o)
    const prods = new Map((await db.products.toArray()).map(x => [x.id, x]))
    for (const l of live(d)) await take(prods, l.product_id, l.qty_m * l.factor_m / 1000, 0)
  })
  return { order: o, sent }
}
/** Perkiraan stok di layar sampai angka dari server datang. */
async function take(prods: Map<string, Product>, id: string | null, q: number, depth: number): Promise<void> {
  const p = id ? prods.get(id) : null
  if (!p || depth > 5) return
  if (p.track_stock) { await db.stocks.where('product_id').equals(p.id).modify(s => { s.qty_m -= Math.round(q) }); return }
  for (const c of p.components ?? []) await take(prods, c.product_id, q * c.qty_m / 1000, depth + 1)
}
export async function currentShift() {
  const dev = deviceId()
  return (await db.shifts.orderBy('opened_at').reverse().toArray()).find(x => !x.closed_at && x.device_id === dev) ?? null
}
export const isOpenOrder = (o: Order) => o.status === 'buka'
export function toDraft(o: Order): Draft { return { ...JSON.parse(JSON.stringify(o)), approvals: [], _server: true, cfg: o.cfg ?? cfgFor(session.get().settings!, o.channel) } }

/** Barcode timbangan: 2X + kode barang 5 angka + berat (gram) 5 angka + angka periksa. */
export function scaleCode(code: string): { sku: string; qty_m: number } | null {
  if (!/^2\d{12}$/.test(code)) return null
  const s = [...code].slice(0, 12).reduce((a, c, i) => a + Number(c) * (i % 2 ? 3 : 1), 0)
  if ((10 - (s % 10)) % 10 !== Number(code[12])) return null
  return { sku: code.slice(2, 7), qty_m: Number(code.slice(7, 12)) }
}
export async function findByCode(raw: string): Promise<{ p: Product; unit?: any; qty_m?: number; serial?: string } | null> {
  const code = raw.trim()
  if (!code) return null
  const all = await db.products.toArray()
  const ok = all.filter(p => p.active && !p.has_variants)
  const p = ok.find(x => x.barcode === code) ?? ok.find(x => x.sku && x.sku.toLowerCase() === code.toLowerCase())
  if (p) return { p }
  for (const x of ok) { const u = x.units?.find(u => u.barcode === code); if (u) return { p: x, unit: u } }
  const w = scaleCode(code)
  if (w) { const x = ok.find(x => x.by_weight && x.sku && x.sku.replace(/\D/g, '').padStart(5, '0') === w.sku); if (x) return { p: x, qty_m: w.qty_m } }
  return null
}
