import { tr } from '../i18n/jsx-runtime'
import { unitPrice } from './cart'
import { db } from './db'
import { METHODS } from './pos'
import { printHtml } from './printer'
import { session } from './session'
import type { Order } from './types'
import { num, qty, rp, tgl } from './util'

const e = (s: any) => String(s ?? '').replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/"/g, '&quot;')
/** Isi dokumen A4: faktur, penawaran, atau surat jalan (tanpa harga). */
export function dokumenHtml(o: Order, c: { usaha: string; outlet: { name: string; address?: string | null; phone?: string | null }; logo?: string | null; header?: string | null; bank?: string | null; nama?: string; hp?: string | null; alamat?: string | null }, jalan = false): string {
  const judul = tr(jalan ? 'Surat jalan' : o.kind === 'penawaran' ? 'Penawaran harga' : 'Faktur'), ls = o.items.filter(l => !l.voided), sisa = o.total - (o.status === 'selesai' ? o.total : o.payments.filter(p => !p.reversed).reduce((a, p) => a + p.amount, 0)), kredit = o.payments.filter(p => p.method === 'tempo' && !p.reversed).reduce((a, p) => a + p.amount, 0)
  const baris = (k: string, v: number, b = false) => (v || b ? `<tr class="${b ? 'b' : ''}"><td>${e(tr(k))}</td><td class="r">${e(rp(v))}</td></tr>` : '')
  return `<style>@page{size:A4;margin:14mm}body{font:11pt/1.45 Arial,Helvetica,sans-serif;color:#111;margin:0}.h{display:flex;justify-content:space-between;gap:20px;border-bottom:2px solid #111;padding-bottom:10px}.h img{max-height:60px}h1{font-size:20pt;margin:0}p{margin:0}.s{color:#555;font-size:9.5pt}table{border-collapse:collapse;width:100%}.i{margin-top:16px}.i th{text-align:left;border-bottom:1px solid #111;padding:6px 4px;font-size:9.5pt}.i td{padding:6px 4px;border-bottom:1px solid #ddd;vertical-align:top}.r{text-align:right!important;white-space:nowrap}.t{width:46%;margin:12px 0 0 auto}.t td{padding:3px 4px}.b td{font-weight:bold;border-top:1px solid #111}.k{display:flex;justify-content:space-between;margin-top:14px;gap:20px}.ttd{display:flex;justify-content:space-around;margin-top:46px;text-align:center}.ttd div{width:30%;border-top:1px solid #111;padding-top:4px}</style>
<div class="h"><div>${c.logo ? `<img src="${e(c.logo)}">` : ''}<p style="font-size:14pt;font-weight:bold">${e(c.usaha)}</p><p class="s">${e([c.outlet.name !== c.usaha ? c.outlet.name : '', c.outlet.address, c.outlet.phone].filter(Boolean).join(', '))}</p>${c.header ? `<p class="s">${e(c.header)}</p>` : ''}</div><div class="r"><h1>${judul}</h1><p>${e(o.no)}</p><p class="s">${e(tgl(o.sold_at ?? o.opened_at))}</p></div></div>
<div class="k"><div><p class="s">${tr(jalan ? 'Dikirim ke' : 'Untuk')}</p><p><b>${e(c.nama ?? tr('Pelanggan umum'))}</b></p><p>${e(c.hp ?? '')}</p><p>${e(c.alamat ?? '')}</p></div><div class="r">${o.kind === 'penawaran' && o.due_date ? `<p>${tr('Berlaku sampai')} ${e(tgl(o.due_date))}</p>` : kredit && o.due_date ? `<p>${tr('Jatuh tempo')} <b>${e(tgl(o.due_date))}</b></p>` : ''}${jalan && o.meta?.kurir ? `<p>${tr('Kurir')} ${e(o.meta.kurir_nama ?? o.meta.kurir)}</p>` : ''}</div></div>
<table class="i"><tr><th>No</th><th>${tr('Barang')}</th><th class="r">${tr('Jumlah')}</th>${jalan ? '' : `<th class="r">${tr('Harga')}</th><th class="r">${tr('Jumlah harga')}</th>`}</tr>${ls.map((l, i) => `<tr><td>${i + 1}</td><td>${e(l.name)}${l.modifiers?.length ? `<br><span class="s">${e(l.modifiers.map(m => m.name).join(', '))}</span>` : ''}${l.meta?.serials?.length ? `<br><span class="s">SN ${e(l.meta.serials.join(', '))}</span>` : ''}</td><td class="r">${qty(l.qty_m)} ${e(l.unit)}</td>${jalan ? '' : `<td class="r">${num(unitPrice(l))}</td><td class="r">${num((l.gross ?? 0) - (l.item_discount ?? 0))}</td>`}</tr>`).join('')}</table>
${jalan ? '' : `<table class="t">${baris('Potongan', -o.order_discount)}${baris('Service', o.service)}${baris((o.cfg?.tax_name ?? 'Pajak') + (o.cfg?.tax_inclusive ? tr(' (sudah termasuk)') : ''), o.tax)}${baris('Ongkir', o.delivery_fee)}${baris('Pembulatan', o.rounding)}${baris('Total', o.total, true)}${o.payments.filter(p => !p.reversed).map(p => baris(METHODS[p.method] ?? p.method, p.amount)).join('')}${o.kind !== 'penawaran' ? baris(kredit ? 'Belum dibayar' : 'Sisa', kredit || sisa) : ''}</table>`}
${o.note ? `<p style="margin-top:14px">${tr('Catatan:')} ${e(o.note)}</p>` : ''}${!jalan && c.bank && (kredit || sisa > 0) ? `<p style="margin-top:14px;white-space:pre-wrap">${tr('Pembayaran ke:')}\n${e(c.bank)}</p>` : ''}<div class="ttd"><div>${tr(jalan ? 'Pengirim' : 'Hormat kami')}</div><div>${tr('Penerima')}</div></div>`
}
export async function cetakDokumen(o: Order, jalan = false) {
  const s = session.get(), cust = o.customer_id ? await db.customers.get(o.customer_id) : undefined
  const outlet = s.me!.outlets.find(x => x.id === o.outlet_id) ?? s.me!.outlets[0]
  await printHtml(dokumenHtml(o, { usaha: s.me!.business.name, outlet, logo: s.settings!.receipt_logo, header: s.settings!.receipt_header, bank: s.settings!.bank_info, nama: cust?.name ?? o.guest_name ?? undefined, hp: cust?.phone ?? o.guest_phone, alamat: o.meta?.alamat ?? cust?.address }, jalan))
}
