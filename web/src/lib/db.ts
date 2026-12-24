import Dexie, { type Table } from 'dexie'
import type { Customer, ModGroup, Order, Outlet, Product, QueueRow, Shift, Staff } from './types'

/** Data di perangkat. Antrean (queue) adalah satu-satunya tempat transaksi yang belum sampai ke server. */
export const SYNCED = ['outlets', 'roles', 'users', 'categories', 'stations', 'price_levels', 'modifier_groups', 'products', 'stocks', 'customer_tiers', 'customers', 'customer_packages', 'promos', 'dining_tables', 'bookings', 'shifts', 'cash_moves', 'orders', 'refunds'] as const
class DB extends Dexie {
  kv!: Table<{ k: string; v: any }, string>
  queue!: Table<QueueRow, number>
  drafts!: Table<any, string>
  outlets!: Table<Outlet, string>
  roles!: Table<{ id: string; name: string; permissions: string[] }, string>
  users!: Table<Staff, string>
  categories!: Table<{ id: string; name: string; color: string | null; sort: number; station_id: string | null }, string>
  stations!: Table<{ id: string; name: string; late_minutes: number }, string>
  price_levels!: Table<{ id: string; name: string; channel: string | null; channel_fee_bp: number }, string>
  modifier_groups!: Table<ModGroup, string>
  products!: Table<Product, string>
  stocks!: Table<{ id: string; product_id: string; qty_m: number }, string>
  customer_tiers!: Table<any, string>
  customers!: Table<Customer, string>
  customer_packages!: Table<{ id: string; customer_id: string; product_id: string; name: string; uses: number; used: number; expires_on: string | null }, string>
  promos!: Table<any, string>
  dining_tables!: Table<{ id: string; outlet_id: string; area: string; name: string; seats: number; x: number; y: number; shape: string; time_limit_min: number; qr_token: string }, string>
  bookings!: Table<any, string>
  shifts!: Table<Shift, string>
  cash_moves!: Table<{ id: string; shift_id: string; type: string; amount: number; reason: string; user_id: string; created_at?: string }, string>
  orders!: Table<Order, string>
  refunds!: Table<any, string>
  constructor() {
    super('kasir-vibetool')
    this.version(1).stores({
      kv: 'k', queue: '++seq,&id,status,order_id', drafts: 'id', outlets: 'id', roles: 'id', users: 'id', categories: 'id,sort', stations: 'id', price_levels: 'id', modifier_groups: 'id',
      products: 'id,parent_id,category_id,barcode,sku', stocks: 'id,product_id', customer_tiers: 'id', customers: 'id,phone,name', customer_packages: 'id,customer_id', promos: 'id', dining_tables: 'id', bookings: 'id,starts_at',
      shifts: 'id,opened_at', cash_moves: 'id,shift_id', orders: 'id,status,table_id,business_date,shift_id,sold_at,no', refunds: 'id,order_id,shift_id',
    })
  }
}
export const db = new DB()
export const kv = {
  get: async <T,>(k: string, d: T): Promise<T> => ((await db.kv.get(k))?.v ?? d) as T,
  set: (k: string, v: any) => db.kv.put({ k, v }),
}
