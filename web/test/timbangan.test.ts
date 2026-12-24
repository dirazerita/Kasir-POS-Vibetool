import { expect, test } from 'vitest'
import { seal, unseal } from '../src/lib/lan'
import { parseFrame, ScaleReader, toQty } from '../src/lib/scale'

const b = (s: string) => Uint8Array.from(s, c => c.charCodeAt(0))
test('bentuk kiriman timbangan yang umum', () => {
  expect(parseFrame('ST,GS,+  0.500kg')).toEqual({ g: 500, stable: true, over: undefined })
  expect(parseFrame('US,NT,-  0.125 kg')).toMatchObject({ g: -125, stable: false })
  expect(parseFrame('ST,GS,+   250 g')).toMatchObject({ g: 250, stable: true })
  expect(parseFrame('WG0004.139kg')).toMatchObject({ g: 4139, stable: null })
  expect(parseFrame('\x02 12.345')).toMatchObject({ g: 12345, stable: null })
  expect(parseFrame('\x02S ? s')).toMatchObject({ stable: false })
  expect(parseFrame('OL,GS,+99.999kg')).toMatchObject({ stable: false, over: true })
  expect(parseFrame('\x01\x02S  1.250kgX')).toMatchObject({ g: 1250, stable: true })
  const y = '+0012503', c = [...y].reduce((a, x) => a ^ x.charCodeAt(0), 0).toString(16).toUpperCase().padStart(2, '0')
  expect(parseFrame('\x02' + y + c)).toMatchObject({ g: 1250 })
  expect(parseFrame('\x02' + y + (c === '00' ? '01' : '00'))).toBeNull()
  expect(parseFrame('halo')).toBeNull()
  expect(parseFrame('12345')).toBeNull()
})
test('potongan data, format terbalik, dan stabil setelah empat bacaan sama', () => {
  const r = new ScaleReader()
  expect(r.feed(b('ST,GS,+  0.5'))).toEqual([])
  expect(r.feed(b('32kg\r\nST,GS,'))).toEqual([{ g: 532, stable: true }])
  const q = new ScaleReader(), out = q.feed(b('=51.07000=51.07000=51.07000=51.07000='))
  expect(out.map(x => x.g)).toEqual([70150, 70150, 70150, 70150])
  expect(out.map(x => x.stable)).toEqual([false, false, false, true])
  // Paritas 7 bit yang terbaca sebagai 8 bit
  expect(new ScaleReader().feed(b('0.250 kg\r').map(x => x | 0x80))[0].g).toBe(250)
})
test('berat menjadi jumlah menurut satuan', () => {
  expect(toQty(532, 'Kg')).toBe(532)
  expect(toQty(250, 'gram')).toBe(250000)
  expect(toQty(150, 'ons')).toBe(1500)
  expect(toQty(100, 'pcs')).toBeNull()
})
test('pesan jaringan lokal tidak bisa dibaca atau dipalsukan tanpa kunci', () => {
  const k = 'ab'.repeat(32), m = { t: 'pesanan', o: { id: 'x', nama: 'Kopi susu ☕' } }, s = seal(k, m)
  expect(unseal(k, s)).toEqual(m)
  expect(unseal('cd'.repeat(32), s)).toBeNull()
  expect(atob(s)).not.toContain('Kopi')
  const u = Uint8Array.from(atob(s), c => c.charCodeAt(0)); u[20] ^= 1
  expect(unseal(k, btoa(String.fromCharCode(...u)))).toBeNull()
  expect(seal(k, m)).not.toBe(s)
})
