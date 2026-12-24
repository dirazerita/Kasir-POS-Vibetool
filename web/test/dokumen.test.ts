import { expect, test, vi } from 'vitest'
vi.stubGlobal('localStorage', { getItem: () => null, setItem() {}, removeItem() {} }); vi.stubGlobal('navigator', { onLine: true })
const { dokumenHtml } = await import('../src/lib/dokumen')
const o: any = { no: 'K1-1', kind: 'jual', status: 'selesai', total: 22000, order_discount: 0, service: 0, tax: 2000, delivery_fee: 0, rounding: 0, opened_at: '2026-12-24T05:00:00Z', sold_at: '2026-12-24T05:00:00Z', due_date: '2027-01-07', cfg: { tax_name: 'PPN' }, payments: [{ method: 'tempo', amount: 22000 }], items: [{ name: 'Kabel <b>', unit: 'm', qty_m: 2000, price: 10000, modifiers: [], gross: 20000, item_discount: 0 }] }
const c = { usaha: 'Toko & Co', outlet: { name: 'Pusat' }, nama: 'Budi', bank: 'BCA 1' }
test('faktur tempo menampilkan jatuh tempo, sisa, dan rekening; isi tidak bisa menyisipkan kode', () => { const h = dokumenHtml(o, c); expect(h).toContain('Kabel &lt;b>'); expect(h).toContain('Toko &amp; Co'); expect(h).toContain('Jatuh tempo'); expect(h).toContain('Belum dibayar'); expect(h).toContain('BCA 1') })
test('surat jalan tidak memuat harga', () => { const h = dokumenHtml(o, c, true); expect(h).toContain('Surat jalan'); expect(h).not.toContain('Rp'); expect(h).not.toContain('10.000') })
