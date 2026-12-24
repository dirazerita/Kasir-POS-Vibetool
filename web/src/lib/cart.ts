/** Mesin hitung. Kembaran server/app/Services/Cart.php; keduanya diuji dengan shared/uji-hitung.json. */
export interface Mod { id?: string; name: string; price: number; qty?: number; product_id?: string | null; qty_m?: number }
export interface Disc { type: 'pct' | 'amt'; value: number; reason?: string }
export interface CalcLine {
  id: string; qty_m: number; price: number; modifiers?: Mod[] | null; discount?: Disc | null
  promo_amount?: number; tax_exempt?: boolean; voided?: boolean
}
export interface Cfg {
  tax_name?: string; tax_type?: string; tax_bp: number; tax_inclusive: boolean
  service_bp: number; service_base: string; round_to: number; round_mode: string
}
export interface CalcIn {
  lines: CalcLine[]; cfg?: Partial<Cfg>; discount?: Disc | null; voucher_amount?: number; points_amount?: number
  delivery_fee?: number; tip?: number; cash_rounding?: boolean
}
export interface LineOut { id: string; gross: number; item_discount: number; order_discount: number; net: number; service: number; tax: number; total: number }
export interface CalcOut {
  lines: LineOut[]; gross: number; item_discount: number; manual_discount: number; voucher_amount: number; points_amount: number
  order_discount: number; net: number; service: number; tax: number; delivery_fee: number; tip: number; rounding: number; total: number
}
export const MAX = 3_000_000_000

const sum = (a: number[]) => a.reduce((x, y) => x + y, 0)
export function mulDiv(a: number, b: number, c: number): number {
  if (c === 0) return 0
  const p = a * b
  // Di luar batas aman bilangan biasa, pakai BigInt.
  if (p > 9e15) return Number((BigInt(a) * BigInt(b) + BigInt(Math.floor(c / 2))) / BigInt(c))
  return Math.floor((p + Math.floor(c / 2)) / c)
}
export function allocate(amount: number, weights: number[]): number[] {
  const total = sum(weights)
  if (total <= 0 || amount === 0) return weights.map(() => 0)
  const A = BigInt(amount), T = BigInt(total)
  const rem: bigint[] = []
  const out = weights.map((w, i) => { const x = A * BigInt(w); rem[i] = x % T; return Number(x / T) })
  const order = weights.map((_, i) => i).sort((x, y) => (rem[y] > rem[x] ? 1 : rem[y] < rem[x] ? -1 : x - y))
  const left = amount - sum(out)
  for (let k = 0; k < left; k++) out[order[k]]++
  return out
}
export function roundCash(total: number, step: number, mode: string): number {
  if (step <= 1) return 0
  const r = total % step
  if (r === 0) return 0
  if (mode === 'down') return -r
  if (mode === 'up') return step - r
  return r * 2 >= step ? step - r : -r
}
export const unitPrice = (l: { price: number; modifiers?: Mod[] | null }) =>
  (l.modifiers ?? []).reduce((p, m) => p + (m.price || 0) * (m.qty ?? 1), l.price)

export function calc(o: CalcIn): CalcOut {
  const cfg: Cfg = { tax_bp: 0, tax_inclusive: false, service_bp: 0, service_base: 'after', round_to: 0, round_mode: 'nearest', ...(o.cfg ?? {}) }
  const lines = o.lines.filter(l => !l.voided)
  const gross: number[] = [], itemDisc: number[] = [], net: number[] = []
  lines.forEach((l, i) => {
    const unit = unitPrice(l)
    if (unit < 0 || l.qty_m < 0 || unit > MAX || l.qty_m > 100_000_000 || unit * l.qty_m > MAX * 1000) throw new Error('Nilai barang di luar batas.')
    gross[i] = mulDiv(unit, l.qty_m, 1000)
    let d = 0
    if (l.discount?.value) {
      const v = Math.max(0, l.discount.value)
      d = l.discount.type === 'pct' ? mulDiv(gross[i], Math.min(v, 10000), 10000) : Math.min(v, gross[i])
    }
    d += Math.min(Math.max(0, l.promo_amount ?? 0), gross[i] - d)
    itemDisc[i] = d
    net[i] = gross[i] - d
  })
  const sumNet = sum(net)
  if (sum(gross) > MAX) throw new Error('Nilai transaksi melebihi Rp 3 miliar.')
  let manual = 0
  if (o.discount?.value) {
    const v = Math.max(0, o.discount.value)
    manual = o.discount.type === 'pct' ? mulDiv(sumNet, Math.min(v, 10000), 10000) : Math.min(v, sumNet)
  }
  const voucher = Math.min(Math.max(0, o.voucher_amount ?? 0), sumNet - manual)
  const points = Math.min(Math.max(0, o.points_amount ?? 0), sumNet - manual - voucher)
  const orderDisc = manual + voucher + points
  const od = allocate(orderDisc, net)
  const base = net.map((n, i) => n - od[i])
  const sBase = cfg.service_base === 'before' ? gross : base
  const sv = allocate(mulDiv(sum(sBase), cfg.service_bp, 10000), sBase)
  const service = sum(sv)
  const taxable = base.map((b, i) => (lines[i].tax_exempt ? 0 : b + sv[i]))
  const bp = cfg.tax_bp, incl = !!cfg.tax_inclusive
  const tx = allocate(mulDiv(sum(taxable), bp, incl ? 10000 + bp : 10000), taxable)
  const tax = sum(tx)
  const out = lines.map((l, i) => ({
    id: l.id, gross: gross[i], item_discount: itemDisc[i], order_discount: od[i], net: base[i], service: sv[i], tax: tx[i],
    total: base[i] + sv[i] + (incl ? 0 : tx[i]),
  }))
  const delivery = Math.max(0, o.delivery_fee ?? 0), tip = Math.max(0, o.tip ?? 0)
  const total = sum(out.map(x => x.total)) + delivery + tip
  const rounding = o.cash_rounding ? roundCash(total, cfg.round_to, cfg.round_mode) : 0
  return {
    lines: out, gross: sum(gross), item_discount: sum(itemDisc), manual_discount: manual, voucher_amount: voucher, points_amount: points,
    order_discount: orderDisc, net: sum(base), service, tax, delivery_fee: delivery, tip, rounding, total: total + rounding,
  }
}
export const refundPart = (lineTotal: number, lineQty: number, done: number, qty: number) =>
  mulDiv(lineTotal, done + qty, lineQty) - mulDiv(lineTotal, done, lineQty)
