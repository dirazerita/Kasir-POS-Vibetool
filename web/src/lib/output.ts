import { tr } from '../i18n/jsx-runtime'
import { db } from './db'
import { kitchenPrinters, printers, printReceipt, printTo } from './printer'
import { kitchenTicket, receipt, toText, type Row } from './receipt'
import { session } from './session'
import type { Line, Order } from './types'

/** Rangkai struk dari data di perangkat. */
export async function receiptRows(o: Order, copy = false): Promise<Row[]> {
  const s = session.get(), out = s.me!.outlets.find(x => x.id === o.outlet_id) ?? s.me!.outlets[0]
  const who = o.cashier_id ? (await db.users.get(o.cashier_id))?.name : s.staff?.name
  return receipt(o, { business: s.me!.business.name, outlet: out, s: s.settings!, cashier: who, table: o.table_id ? (await db.dining_tables.get(o.table_id))?.name : undefined, customer: o.customer_id ? (await db.customers.get(o.customer_id))?.name : undefined, copy, link: o.token ? `${location.origin}/s/${o.token}` : undefined })
}
export async function printOrder(o: Order, copy = false, drawer = false) { return printReceipt(await receiptRows(o, copy), drawer) }
export async function waText(o: Order) { const r = (await receiptRows(o)).filter(x => x.t !== 'logo' && x.t !== 'qr'); return toText(r.filter(x => !(x.t === 'text' && x.v === tr('Struk digital dan ulasan')))) + (o.token ? `\n\nStruk: ${location.origin}/s/${o.token}` : '') }
/** Kirim tiket ke printer dapur sesuai stasiun. Barang tanpa stasiun ikut ke semua printer dapur. */
export async function printKitchen(o: Order, lines: Line[]) {
  if (!lines.length || !printers().some(p => p.stations?.length)) return
  const names = new Map((await db.stations.toArray()).map(x => [x.id, x.name]))
  const table = o.table_id ? (await db.dining_tables.get(o.table_id))?.name : undefined
  const groups = new Map<string | null, Line[]>()
  for (const l of lines) { const k = l.station_id ?? null; groups.set(k, [...(groups.get(k) ?? []), l]) }
  for (const [k, ls] of groups) for (const p of kitchenPrinters(k)) await printTo(p, kitchenTicket(o, ls, k ? names.get(k) ?? 'Dapur' : 'Dapur', { table, staff: session.get().staff?.name }))
}
