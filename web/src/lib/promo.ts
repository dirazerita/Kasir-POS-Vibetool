/** Promo otomatis dan pemilihan harga. Kembaran server/app/Services/Promos.php */
import { allocate, mulDiv, unitPrice, type Disc, type Mod } from './cart'

export interface PriceRow { outlet_id?: string | null; level_id?: string | null; min_qty_m?: number; price: number }
export interface UnitRow { name: string; barcode?: string | null; factor_m: number; price?: number }
export interface PromoRow {
  id: string; name?: string; type: string; value: number; max_discount?: number; min_total?: number; min_qty_m?: number; free_qty_m?: number
  product_ids?: string[] | null; category_ids?: string[] | null; outlet_ids?: string[] | null; tier_ids?: string[] | null; channels?: string[] | null
  members_only?: boolean; birthday_only?: boolean; starts_on?: string | null; ends_on?: string | null; days?: number[] | null
  time_from?: string | null; time_to?: string | null; active?: boolean
}
export interface PromoCtx { outlet_id: string; channel: string; customer?: { tier_id?: string | null; birthday?: string | null } | null; date: string; time: string; dow: number }
export interface PromoLine {
  id: string; product_id?: string | null; parent_id?: string | null; category_id?: string | null; qty_m: number; price: number
  modifiers?: Mod[] | null; discount?: Disc | null; voided?: boolean
}

export function priceOf(p: { price: number; prices?: PriceRow[] | null }, outletId: string | null, levelId: string | null, qtyM: number, unit?: UnitRow | null): number {
  if (unit && (unit.price ?? 0) > 0) return unit.price!
  const factor = unit?.factor_m ?? 1000
  const qty = mulDiv(qtyM, factor, 1000)
  let best: number | null = null, bestScore = -1
  for (const r of p.prices ?? []) {
    const min = r.min_qty_m ?? 0
    if ((r.level_id && r.level_id !== levelId) || (r.outlet_id && r.outlet_id !== outletId) || min > qty) continue
    const score = (r.level_id ? 4 : 0) * 1e9 + (r.outlet_id ? 2 : 0) * 1e9 + min
    if (score > bestScore) { best = r.price; bestScore = score }
  }
  const price = best ?? p.price
  return factor === 1000 ? price : mulDiv(price, factor, 1000)
}

export function promoActive(p: PromoRow, c: PromoCtx): boolean {
  const cust = c.customer
  if (p.active === false) return false
  if (p.outlet_ids?.length && !p.outlet_ids.includes(c.outlet_id)) return false
  if (p.channels?.length && !p.channels.includes(c.channel)) return false
  if (p.members_only && !cust) return false
  if (p.tier_ids?.length && (!cust || !p.tier_ids.includes(cust.tier_id ?? ''))) return false
  if (p.birthday_only && (!cust?.birthday || cust.birthday.slice(5, 10) !== c.date.slice(5, 10))) return false
  if ((p.starts_on && c.date < p.starts_on.slice(0, 10)) || (p.ends_on && c.date > p.ends_on.slice(0, 10))) return false
  if (p.days?.length && !p.days.map(Number).includes(c.dow)) return false
  if (p.time_from && p.time_to) {
    const t = c.time
    if (!(p.time_from <= p.time_to ? t >= p.time_from && t < p.time_to : t >= p.time_from || t < p.time_to)) return false
  }
  return true
}

const cmp = (a: string, b: string) => (a < b ? -1 : a > b ? 1 : 0)
export function applyPromos(lines: PromoLine[], promos: PromoRow[], c: PromoCtx): Record<string, { promo_id: string; amount: number }> {
  let free = lines.filter(l => !l.voided && !l.discount?.value)
  const list = promos.filter(p => promoActive(p, c))
  const out: Record<string, { promo_id: string; amount: number }> = {}
  while (list.length && free.length) {
    let bestI = -1, bestSum = 0, bestMap: Record<string, number> = {}
    list.forEach((p, i) => {
      const map = evaluate(p, free)
      const s = Object.values(map).reduce((a, b) => a + b, 0)
      if (s > bestSum || (s === bestSum && s > 0 && cmp(p.id, list[bestI].id) < 0)) { bestI = i; bestSum = s; bestMap = map }
    })
    if (bestI < 0) break
    for (const [id, amt] of Object.entries(bestMap)) if (amt > 0) { out[id] = { promo_id: list[bestI].id, amount: amt }; free = free.filter(l => l.id !== id) }
    list.splice(bestI, 1)
  }
  return out
}

function evaluate(p: PromoRow, lines: PromoLine[]): Record<string, number> {
  const prod = p.product_ids ?? [], cat = p.category_ids ?? []
  const el = lines
    .filter(l => (!prod.length && !cat.length) || prod.includes(l.product_id ?? '-') || prod.includes(l.parent_id ?? '-') || cat.includes(l.category_id ?? '-'))
    .map(l => { const u = unitPrice(l); return { id: l.id, u, q: l.qty_m, g: mulDiv(u, l.qty_m, 1000) } })
  const total = el.reduce((a, e) => a + e.g, 0), qty = el.reduce((a, e) => a + e.q, 0)
  if (!el.length || total < (p.min_total ?? 0)) return {}
  const min = p.min_qty_m ?? 0, v = p.value
  const map: Record<string, number> = {}
  if (p.type === 'beli_gratis') {
    const fq = p.free_qty_m ?? 0
    if (min <= 0 || fq <= 0) return {}
    let left = Math.floor(qty / (min + fq)) * fq
    for (const e of [...el].sort((a, b) => a.u - b.u || cmp(a.id, b.id))) {
      const q = Math.min(left, e.q)
      if (q <= 0) break
      map[e.id] = mulDiv(e.u, q, 1000)
      left -= q
    }
    return map
  }
  if (qty < min) return {}
  for (const e of el) {
    map[e.id] = p.type === 'persen' ? mulDiv(e.g, Math.min(v, 10000), 10000)
      : p.type === 'nominal' ? Math.min(e.g, mulDiv(v, e.q, 1000))
      : p.type === 'harga' ? Math.max(0, e.g - mulDiv(v, e.q, 1000)) : 0
  }
  const cap = p.max_discount ?? 0, tot = Object.values(map).reduce((a, b) => a + b, 0)
  if (cap > 0 && tot > cap) { const a = allocate(cap, Object.values(map)); Object.keys(map).forEach((k, i) => (map[k] = a[i])) }
  return map
}
