// Beberapa kasir menjual barang yang sama pada saat yang sama, tiap kiriman sengaja diulang.
// Pakai: node tools/uji-serentak.mjs http://127.0.0.1:8123
import { createHash, createHmac, pbkdf2Sync, randomUUID } from 'node:crypto'
const base = (process.argv[2] ?? 'http://127.0.0.1:8123') + '/api', KASIR = 6, JUAL = 20
const call = async (m, p, b, t) => { const r = await fetch(base + p, { method: m, headers: { Accept: 'application/json', 'Content-Type': 'application/json', ...(t ? { Authorization: 'Bearer ' + t } : {}) }, body: b && JSON.stringify(b) }); const j = await r.json(); if (!r.ok) throw new Error(`${m} ${p}: ${r.status} ${JSON.stringify(j).slice(0, 300)}`); return j }
const sha = s => createHash('sha256').update(s).digest('hex'), gagal = []
const cek = (n, a, b) => { const ok = JSON.stringify(a) === JSON.stringify(b); console.log(`${ok ? 'LULUS' : 'GAGAL'}  ${n}: ${JSON.stringify(a)}${ok ? '' : ` (seharusnya ${JSON.stringify(b)})`}`); if (!ok) gagal.push(n) }

const d = await call('POST', '/auth/demo', { type: 'toko' }), T = d.token, out = d.device.outlet_id
await call('POST', '/settings', { settings: { require_shift: false, tax_type: 'none' } }, T)
const barang = (await call('GET', '/r/products', null, T)).find(p => p.track_stock && !p.has_variants && !p.by_weight && !p.track_serial && !p.track_batch && !p.components)
const awal = 1000000
await call('POST', '/stock-docs', { type: 'opname', outlet_id: out, items: [{ product_id: barang.id, qty_m: awal, unit: barang.unit, factor_m: 1000 }], process: true }, T)
const voucher = await call('POST', '/r/vouchers', { code: 'UJI' + Date.now(), name: 'Uji', type: 'nominal', value: 500, quota: 5, active: true }, T)
const dev = []
for (let i = 0; i < KASIR; i++) { const { code } = await call('POST', '/devices/invite', { outlet_id: out, name: 'Uji ' + i }, T); dev.push(await call('POST', '/auth/activate', { code })) }
const users = (await call('POST', '/sync/pull', { cursors: {} }, dev[0].device_token)).data.users, u = users.find(x => x.name.startsWith('Sari')) ?? users[0]
const K = pbkdf2Sync(d.demo_pin, u.pin_salt, 60000, 32, 'sha256').toString('hex')
const op = (type, p) => { const id = randomUUID(), payload = JSON.stringify(p); return { id, type, user_id: u.id, payload, proof: createHmac('sha256', K).update(`op|${id}|${type}|${sha(payload)}`).digest('hex') } }
const jual = (k, i, v) => { const at = new Date().toISOString(), pot = v ? 500 : 0, total = barang.price * 2 - pot; return op('sale.create', { id: randomUUID(), no: `U${k}-${i}${v ? 'V' : ''}`, outlet_id: out, kind: 'jual', channel: 'toko', pax: 1, cfg: { tax_bp: 0, tax_inclusive: false, service_bp: 0, service_base: 'after', round_to: 100, round_mode: 'nearest' }, opened_at: at, sold_at: at, voucher_code: v ? voucher.code : null, voucher_amount: pot, totals: { total, rounding: 0 }, payments: [{ id: randomUUID(), method: 'qris', amount: total }], lines: [{ id: randomUUID(), product_id: barang.id, name: barang.name, unit: barang.unit, factor_m: 1000, qty_m: 2000, price: barang.price, modifiers: [], discount: null, promo_id: null, promo_amount: 0, line_rev: Date.now(), sort: 0 }] }) }
const kirim = async (t, ops) => { let sisa = ops, hasil = [], n = 0; while (sisa.length) { if (n++ > 60) throw new Error('terlalu lama diulang'); const { results } = await call('POST', '/sync/push', { ops: sisa }, t); hasil.push(...results.filter(r => r.status !== 'coba_lagi')); sisa = sisa.filter(o => !hasil.some(r => r.id === o.id)); if (sisa.length) await new Promise(r => setTimeout(r, 50 + Math.random() * 150)) } return hasil }
const t0 = Date.now()
const res = (await Promise.all(dev.map(async (x, k) => {
  const r = []
  for (let i = 0; i < JUAL / 5; i++) { const ops = Array.from({ length: 5 }, (_, j) => jual(k, i * 5 + j)); const [a, b] = await Promise.all([kirim(x.device_token, ops), kirim(x.device_token, ops)]); r.push(...a); if (JSON.stringify(a.map(z => [z.id, z.status]).sort()) !== JSON.stringify(b.map(z => [z.id, z.status]).sort())) throw new Error('Jawaban kiriman ulang berbeda') }
  return r
}))).flat()
const sec = (Date.now() - t0) / 1000, vr = (await Promise.all(dev.flatMap((x, k) => [0, 1, 2, 3].map(i => kirim(x.device_token, [jual(k, i, true)]))))).flat()
const vOk = vr.filter(r => r.status === 'ok').length
cek('penjualan diterima', res.filter(r => r.status === 'ok').length, KASIR * JUAL)
cek('voucher kuota 5 dipakai 24 kasir bersamaan', vOk, 5)
const tgl = new Intl.DateTimeFormat('en-CA', { timeZone: 'Asia/Jakarta' }).format(new Date())
const o = (await call('GET', `/orders?from=${tgl}&to=${tgl}`, null, T)).filter(x => x.no.startsWith('U'))
cek('transaksi di server, tanpa dobel', o.length, KASIR * JUAL + vOk)
const stok = (await call('GET', `/reports/stok?outlet=${out}`, null, T)).find(s => s.product_id === barang.id)
cek('stok akhir', stok.qty_m, awal - (KASIR * JUAL + vOk) * 2000)
cek('neraca seimbang', (await call('GET', `/reports/neraca?from=${tgl}&to=${tgl}`, null, T)).balanced, true)
console.log(`${KASIR} kasir, ${KASIR * JUAL} penjualan dikirim dua kali dalam ${sec.toFixed(1)} detik`)
process.exit(gagal.length ? 1 : 0)
