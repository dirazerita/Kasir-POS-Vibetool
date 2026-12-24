import { useLiveQuery } from 'dexie-react-hooks'
import { useEffect, useMemo } from 'react'
import { dataAsli } from '../i18n/jsx-runtime'
import { db } from './db'
import { cart, useCart } from './posstore'
import { currentShift, recalc, type Draft, type PriceCtx } from './pos'
import { session, useSession } from './session'
import type { Customer } from './types'
import { by } from './util'

/** Semua data yang dibutuhkan layar kasir, selalu dari perangkat. */
export function usePos() {
  const s = useSession(), d = useCart()
  const products = useLiveQuery(() => db.products.toArray(), [])
  const categories = useLiveQuery(() => db.categories.orderBy('sort').toArray(), [])
  const stocks = useLiveQuery(async () => new Map((await db.stocks.toArray()).map(x => [x.product_id, x.qty_m])), [])
  const levels = useLiveQuery(() => db.price_levels.toArray(), [])
  const promos = useLiveQuery(() => db.promos.toArray(), [])
  const groups = useLiveQuery(async () => by(await db.modifier_groups.toArray(), 'id'), [])
  const staff = useLiveQuery(async () => (await db.users.toArray()).filter(u => u.active), [])
  const customer = useLiveQuery(async () => (d?.customer_id ? (await db.customers.get(d.customer_id)) ?? null : null), [d?.customer_id])
  const shift = useLiveQuery(currentShift, [s.me?.device?.id])
  const table = useLiveQuery(async () => (d?.table_id ? (await db.dining_tables.get(d.table_id)) ?? null : null), [d?.table_id])
  const map = useMemo(() => by(products ?? [], 'id'), [products])
  const ctx: PriceCtx | null = products && levels && promos && s.settings ? { products: map, levels, promos, customer: customer as Customer | null, settings: s.settings } : null
  useEffect(() => { cart.restore() }, [])
  useMemo(() => { dataAsli(products); dataAsli(categories) }, [products, categories])
  // Promo jam tertentu mulai dan berakhir sendiri tanpa keranjang disentuh.
  useEffect(() => { if (!d || !ctx) return; const run = () => { const c = cart.get(); if (!c) return; const a = c.total; recalc(c, ctx); if (c.total !== a) cart.set(c) }; run(); const t = setInterval(run, 30000); return () => clearInterval(t) }, [products, levels, promos, customer?.id, customer?.tier_id, d?.id, d?.channel, s.settings])
  useEffect(() => { if (d) cart.show({ type: 'cart', name: session.get().me?.business.name, items: d.items.filter(l => !l.voided).map(l => ({ id: l.id, name: l.name, qty_m: l.qty_m, unit: l.unit, price: l.price, modifiers: l.modifiers, promo_amount: l.promo_amount })), total: d.total, discount: d.item_discount + d.order_discount, tax: d.tax, service: d.service }) }, [d])
  const edit = (f: (d: Draft) => void) => { const c = cart.get(); if (!c || !ctx) return; f(c); recalc(c, ctx); cart.set(c) }
  return { s, d, products: products ?? [], map, categories: categories ?? [], stocks: stocks ?? new Map<string, number>(), levels: levels ?? [], groups, staff: staff ?? [], customer, shift, table, ctx, edit, ready: !!(d && ctx && groups) }
}
