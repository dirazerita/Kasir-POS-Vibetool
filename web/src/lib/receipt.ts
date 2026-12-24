import { tr } from '../i18n/jsx-runtime'
import { unitPrice } from './cart'
import { CHANNELS, METHODS } from './pos'
import type { Line, Order, Settings } from './types'
import { num, qty, rp, wkt } from './util'

/** Struk ditulis sekali, lalu diubah ke printer kasir, layar, atau teks WhatsApp. */
export type Row =
  | { t: 'text'; v: string; a?: 'c' | 'r'; b?: boolean; big?: boolean }
  | { t: 'lr'; l: string; r: string; b?: boolean; big?: boolean }
  | { t: 'hr' } | { t: 'qr'; v: string } | { t: 'logo'; v: string } | { t: 'feed'; n?: number }
export interface Ctx { business: string; outlet: { name: string; address?: string | null; phone?: string | null }; s: Partial<Settings>; cashier?: string; table?: string; customer?: string; link?: string; copy?: boolean }

const m = (n: number) => num(n)
export const lineRows = (l: Pick<Line, 'name' | 'qty_m' | 'unit' | 'price' | 'modifiers' | 'note'> & { gross?: number; item_discount?: number }, money = true): Row[] => {
  const u = unitPrice(l), g = l.gross ?? Math.round((u * l.qty_m) / 1000)
  const out: Row[] = [{ t: 'text', v: l.name }]
  for (const x of l.modifiers ?? []) out.push({ t: 'text', v: `  + ${x.name}${(x.qty ?? 1) > 1 ? ' x' + x.qty : ''}${money && x.price ? ' ' + m(x.price * (x.qty ?? 1)) : ''}` })
  if (money) out.push({ t: 'lr', l: `  ${qty(l.qty_m)} ${l.unit === 'pcs' ? '' : l.unit + ' '}x ${m(u)}`, r: m(g) })
  if (money && l.item_discount) out.push({ t: 'lr', l: tr('  Potongan'), r: '-' + m(l.item_discount) })
  if (l.note) out.push({ t: 'text', v: `  (${l.note})` })
  return out
}
export function receipt(o: Order, c: Ctx): Row[] {
  const r: Row[] = []
  if (c.s.receipt_logo) r.push({ t: 'logo', v: c.s.receipt_logo })
  r.push({ t: 'text', v: c.business, a: 'c', b: true, big: true })
  if (c.outlet.name && c.outlet.name !== c.business) r.push({ t: 'text', v: c.outlet.name, a: 'c' })
  if (c.outlet.address) r.push({ t: 'text', v: c.outlet.address, a: 'c' })
  if (c.outlet.phone) r.push({ t: 'text', v: c.outlet.phone, a: 'c' })
  if (c.s.receipt_header) r.push({ t: 'text', v: c.s.receipt_header, a: 'c' })
  r.push({ t: 'hr' })
  if (o.status === 'buka') r.push({ t: 'text', v: o.kind === 'penawaran' ? tr('PENAWARAN HARGA') : tr('BELUM DIBAYAR'), a: 'c', b: true })
  if (o.status === 'void') r.push({ t: 'text', v: tr('DIBATALKAN'), a: 'c', b: true })
  if (c.copy) r.push({ t: 'text', v: tr('SALINAN'), a: 'c' })
  if (o.queue_no) r.push({ t: 'text', v: tr('Antrean ') + o.queue_no, a: 'c', b: true, big: true })
  r.push({ t: 'lr', l: o.no, r: wkt(o.sold_at ?? o.opened_at) })
  if (c.cashier) r.push({ t: 'text', v: tr('Kasir: ') + c.cashier })
  if (c.table) r.push({ t: 'text', v: tr('Meja: ') + c.table })
  else if (o.channel !== 'toko') r.push({ t: 'text', v: tr(CHANNELS[o.channel] ?? o.channel) })
  if (c.customer || o.guest_name) r.push({ t: 'text', v: tr('Pelanggan: ') + (c.customer ?? o.guest_name) })
  if (o.meta?.unit) r.push({ t: 'text', v: tr('Barang: ') + o.meta.unit })
  if (o.meta?.janji_selesai) r.push({ t: 'text', v: tr('Janji selesai: ') + wkt(o.meta.janji_selesai) })
  r.push({ t: 'hr' })
  for (const l of o.items.filter(x => !x.voided)) r.push(...lineRows(l))
  r.push({ t: 'hr' })
  r.push({ t: 'lr', l: tr('Subtotal'), r: m(o.gross - o.item_discount) })
  if (o.order_discount) r.push({ t: 'lr', l: tr('Potongan'), r: '-' + m(o.order_discount) })
  if (o.service) r.push({ t: 'lr', l: tr('Service'), r: m(o.service) })
  if (o.tax) r.push({ t: 'lr', l: `${o.cfg?.tax_name ?? 'Pajak'}${o.cfg?.tax_inclusive ? tr(' (sudah termasuk)') : ''}`, r: m(o.tax) })
  if (o.delivery_fee) r.push({ t: 'lr', l: tr('Ongkir'), r: m(o.delivery_fee) })
  if (o.tip) r.push({ t: 'lr', l: tr('Tip'), r: m(o.tip) })
  if (o.rounding) r.push({ t: 'lr', l: tr('Pembulatan'), r: m(o.rounding) })
  r.push({ t: 'lr', l: tr('TOTAL'), r: rp(o.total), b: true, big: true })
  for (const p of (o.payments ?? []).filter(x => !x.reversed)) {
    r.push({ t: 'lr', l: tr(METHODS[p.method] ?? p.method), r: m(p.tendered && p.tendered > p.amount ? p.tendered : p.amount) })
    if (p.currency && p.fx_amount_c) r.push({ t: 'text', v: `  ${p.currency} ${num(p.fx_amount_c / 100)} x ${m(p.fx_rate ?? 0)}` })
    if (p.change) r.push({ t: 'lr', l: tr('Kembali'), r: m(p.change), b: true })
  }
  if (o.status === 'buka' && o.paid) r.push({ t: 'lr', l: tr('Sisa'), r: m(o.total - o.paid), b: true })
  if (o.refunded) r.push({ t: 'lr', l: tr('Sudah diretur'), r: '-' + m(o.refunded) })
  if (o.points_earned) r.push({ t: 'text', v: tr(`Anda mendapat ${o.points_earned} poin`), a: 'c' })
  const w = o.items.filter(x => !x.voided && x.meta?.serials?.length)
  if (w.length) { r.push({ t: 'hr' }); for (const l of w) r.push({ t: 'text', v: `${l.name}: ${l.meta!.serials!.join(', ')}` }) }
  const e = o.items.filter(x => !x.voided && x.meta?.ppob)
  if (e.length) { r.push({ t: 'hr' }); for (const l of e) { r.push({ t: 'text', v: `${l.name}: ${l.meta!.customer_no}${l.meta!.customer_name ? ` (${l.meta!.customer_name})` : ''}` }); r.push({ t: 'text', v: l.meta!.sn ? `SN/Token: ${l.meta!.sn}` : tr('Sedang diproses'), b: true }) } }
  r.push({ t: 'hr' })
  if (c.s.receipt_footer) r.push({ t: 'text', v: c.s.receipt_footer, a: 'c' })
  if (c.link) { r.push({ t: 'qr', v: c.link }, { t: 'text', v: tr('Struk digital dan ulasan'), a: 'c' }) }
  return r
}
export function kitchenTicket(o: Order, lines: Line[], station: string, c: { table?: string; staff?: string }): Row[] {
  const r: Row[] = [{ t: 'text', v: station.toUpperCase(), a: 'c', b: true }, { t: 'text', v: c.table ? tr('MEJA ') + c.table : o.queue_no ? tr('ANTREAN ') + o.queue_no : o.no, a: 'c', b: true, big: true }, { t: 'lr', l: tr(CHANNELS[o.channel] ?? o.channel), r: wkt(new Date()) }]
  if (c.staff) r.push({ t: 'text', v: tr('Oleh: ') + c.staff })
  if (o.guest_name) r.push({ t: 'text', v: o.guest_name })
  r.push({ t: 'hr' })
  let course = -1
  for (const l of [...lines].sort((a, b) => (a.course ?? 0) - (b.course ?? 0))) {
    if ((l.course ?? 0) !== course && lines.some(x => x.course)) { course = l.course ?? 0; r.push({ t: 'text', v: course ? `-- ${tr(`Sajian ${course}`)} --` : `-- ${tr('Langsung')} --`, a: 'c' }) }
    r.push({ t: 'text', v: `${qty(l.qty_m)} ${l.name}`, b: true, big: true })
    for (const x of l.modifiers ?? []) r.push({ t: 'text', v: `   + ${x.name}` })
    if (l.note) r.push({ t: 'text', v: `   ! ${l.note}`, b: true })
  }
  if (o.note) r.push({ t: 'hr' }, { t: 'text', v: tr('Catatan: ') + o.note, b: true })
  return r
}
export function shiftSlip(s: any, c: Ctx, who: string): Row[] {
  const x = s.summary ?? {}
  const r: Row[] = [{ t: 'text', v: c.business, a: 'c', b: true }, { t: 'text', v: tr('LAPORAN SHIFT'), a: 'c', b: true, big: true }, { t: 'text', v: tr('Kasir: ') + who }, { t: 'text', v: `${wkt(s.opened_at)} - ${s.closed_at ? wkt(s.closed_at) : tr('masih buka')}` }, { t: 'hr' },
    { t: 'lr', l: tr('Transaksi'), r: m(x.orders ?? 0) }, { t: 'lr', l: tr('Penjualan'), r: m(x.sales ?? 0) }]
  for (const p of x.payments ?? []) r.push({ t: 'lr', l: '  ' + (tr(METHODS[p.method] ?? p.method)), r: m(p.amount) })
  r.push({ t: 'lr', l: tr('Diskon'), r: m(x.discount ?? 0) }, { t: 'lr', l: tr('Void'), r: m(x.voids ?? 0) }, { t: 'hr' }, { t: 'lr', l: tr('Modal awal'), r: m(s.opening_cash) }, { t: 'lr', l: tr('Kas masuk'), r: m(x.cash_in ?? 0) }, { t: 'lr', l: tr('Kas keluar'), r: '-' + m(x.cash_out ?? 0) },
    { t: 'lr', l: tr('Refund tunai'), r: '-' + m(x.refunds?.tunai ?? 0) }, { t: 'lr', l: tr('Kas seharusnya'), r: m(s.expected_cash ?? x.expected_cash ?? 0), b: true })
  if (s.closed_at) r.push({ t: 'lr', l: tr('Kas dihitung'), r: m(s.counted_cash) }, { t: 'lr', l: tr('Selisih'), r: m(s.difference), b: true })
  return r
}
/** Lipat teks panjang per kata sesuai lebar kertas. */
export function wrap(s: string, w: number): string[] {
  const out: string[] = []
  for (const para of s.split('\n')) {
    const pad = para.match(/^ */)![0]
    let cur = ''
    for (let word of para.split(/(?<=\s)/)) {
      while (word.length > w) { if (cur.trim()) { out.push(cur.trimEnd()); cur = '' } out.push(word.slice(0, w)); word = word.slice(w) }
      if ((cur + word).trimEnd().length > w) { out.push(cur.trimEnd()); cur = pad + word.trimStart() } else cur += word
    }
    out.push(cur.trimEnd())
  }
  return out
}
export function lr(l: string, r: string, w: number): string[] {
  if (l.length + r.length + 1 <= w) return [l + ' '.repeat(w - l.length - r.length) + r]
  const ls = wrap(l, Math.max(8, w - r.length - 1)), lastl = ls.pop()!
  return [...ls, lastl + ' '.repeat(Math.max(1, w - lastl.length - r.length)) + r]
}
export function toText(rows: Row[], w = 32): string {
  return rows.flatMap(x => x.t === 'text' ? [x.v] : x.t === 'lr' ? [x.b ? `*${x.l}: ${x.r}*` : `${x.l.trimStart()}: ${x.r}`] : x.t === 'hr' ? ['-'.repeat(Math.min(24, w))] : x.t === 'qr' ? [x.v] : []).join('\n')
}
