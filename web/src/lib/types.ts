import type { Cfg, Disc, Mod } from './cart'
import type { PriceRow, UnitRow } from './promo'

export interface Product {
  weight_g?: number | null; ppob_sku?: string | null; ppob_kind?: string | null;
  id: string; parent_id: string | null; category_id: string | null; name: string; variant_name: string | null; sku: string | null; barcode: string | null; type: string; price: number; cost?: number
  unit: string; has_variants: boolean; track_stock: boolean; track_batch: boolean; track_serial: boolean; by_weight: boolean; open_price: boolean; tax_exempt: boolean; favorite: boolean; online: boolean; active: boolean
  min_stock_m: number; prices: PriceRow[] | null; units: UnitRow[] | null; components: { product_id: string; qty_m: number }[] | null; modifier_group_ids: string[] | null
  schedule: { days?: number[]; from?: string; to?: string } | null; off_outlets: string[] | null; station_id: string | null; course: number; duration_min: number; warranty_days: number; package_uses: number
  commission_bp?: number; commission_amount?: number; consignor_id?: string | null; allergens: string | null; image: string | null; description: string | null
}
export interface ModGroup { id: string; name: string; min_select: number; max_select: number; options: { id: string; name: string; price: number; product_id?: string | null; qty_m?: number }[] }
export interface Line {
  id: string; product_id: string | null; parent_id?: string | null; category_id?: string | null; name: string; unit: string; factor_m: number; qty_m: number; price: number; price_manual?: boolean
  modifiers: Mod[]; discount: Disc | null; promo_id: string | null; promo_amount: number; tax_exempt?: boolean; note?: string | null; staff_id?: string | null; station_id?: string | null; course?: number
  meta?: { serials?: string[]; package_id?: string; moved_to?: string; seat?: number; warranty?: number; ppob?: true; customer_no?: string; customer_name?: string; ppob_ref?: string; sn?: string } | null; kitchen?: string | null; sent_at?: string | null; ready_at?: string | null; voided?: boolean; line_rev: number; sort: number
  gross?: number; item_discount?: number; order_discount?: number; net?: number; service?: number; tax?: number; total?: number; refunded_m?: number; refunded_amount?: number
}
export interface Pay { id: string; method: string; amount: number; tendered?: number; change?: number; ref?: string | null; intent_id?: string | null; currency?: string | null; fx_rate?: number | null; fx_amount_c?: number | null; is_deposit?: boolean; reversed?: boolean; paid_at?: string; shift_id?: string | null; verified?: boolean }
export interface Order {
  id: string; outlet_id: string; no: string; token?: string; kind: string; channel: string; status: string; stage: string | null; queue_no: number | null; table_id: string | null; customer_id: string | null
  guest_name: string | null; guest_phone: string | null; pax: number; device_id?: string | null; shift_id: string | null; cashier_id?: string | null; cfg: Cfg; discount: Disc | null; voucher_code: string | null; voucher_amount: number
  points_used: number; points_amount: number; points_earned?: number; gross: number; item_discount: number; order_discount: number; net: number; service: number; tax: number; delivery_fee: number; tip: number; rounding: number; total: number
  paid: number; refunded: number; channel_ref: string | null; meta: Record<string, any> | null; flags?: { code: string; text: string }[] | null; note: string | null; due_date: string | null; opened_at: string; sold_at: string | null; business_date: string | null
  void_reason?: string | null; items: Line[]; payments: Pay[]; _local?: number
}
export interface Customer { id: string; name: string; phone: string | null; email: string | null; birthday: string | null; address: string | null; member_no: string | null; tier_id: string | null; price_level_id: string | null; credit_limit: number; debt: number; points: number; store_credit: number; total_spend: number; visits: number; last_visit_at: string | null; consent_marketing: boolean; note: string | null }
export interface Staff { id: string; name: string; role_id: string; active: boolean; outlet_ids: string[] | null; pin_salt: string | null; pin_check: string | null }
export interface Shift { id: string; outlet_id: string; device_id: string | null; user_id: string; opened_at: string; opening_cash: number; closed_at: string | null; expected_cash: number | null; counted_cash: number | null; difference: number | null; note?: string | null; summary?: any }
export interface Settings { [k: string]: any; timezone: string; tax_type: string; tax_name: string; tax_bp: number; tax_inclusive: boolean; service_bp: number; service_base: string; service_channels: string[]; round_to: number; round_mode: string }
export interface Outlet { id: string; name: string; code: string; type: string; address: string | null; phone: string | null; active: boolean; effective?: Settings }
export interface Me {
  user: { id: string; name: string; email: string | null; role: string; permissions: string[]; outlet_ids: string[] | null; has_pin: boolean } | null
  business: { id: string; name: string; slug: string; type: string; is_demo: boolean; settings: Settings }; device: { id: string; name: string; code: string; mode: string; outlet_id: string } | null; outlets: Outlet[]
}
export interface QueueRow { seq?: number; id: string; type: string; payload: string; user_id: string; proof: string; status: 'antre' | 'ditolak' | 'tunggu'; lan?: boolean; error?: string; at: string; order_id?: string | null; label?: string; amount?: number }
