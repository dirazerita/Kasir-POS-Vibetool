import { beforeAll, expect, test, vi } from 'vitest'
import { bars, eanCheck } from '../src/lib/barcode'
import { ascii, encode } from '../src/lib/escpos'
import { opMessage, pinKey, sha, sign } from '../src/lib/pin'
import { local, parseNum, setTz, uid, waNumber, zoned } from '../src/lib/util'
import { anyDate, anyNum, parseCsv } from '../src/lib/xlsx'

beforeAll(() => { vi.stubGlobal('localStorage', { getItem: () => null, setItem() {}, removeItem() {} }) })
test('kunci dan tanda tangan PIN sama dengan server (nilai dari PHP)', async () => {
  const k = await pinKey('482915', 'garam-uji')
  expect(k).toBe('ad3fc472d50d225a0ee539dd28d6cdfb021fdef3a179e5e469afef0b7ffc2aa9'); expect(sha(k)).toBe('34f2460d855b8fab457c8be870dd5c2355e8ee2447bf0cd5e069cef7cd31c819')
  expect(sign(k, opMessage('a', 'sale.create', '{"é":1}'))).toBe('eb6b00cf3f8311b6ab39344cb812ac14294a9d82e4032ed3f887f7b22d1b03db')
})
test('nomor unik tidak pernah kembar dan urut waktu', () => { const a = Array.from({ length: 20000 }, uid); expect(new Set(a).size).toBe(a.length); expect([...a].sort()).toEqual(a); expect(a[0]).toMatch(/^[0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/) })
test('tanggal usaha mengikuti zona waktu dan jam mulai hari', () => { setTz('Asia/Jakarta'); expect(local(new Date('2026-12-24T18:30:00Z'))).toMatchObject({ date: '2026-12-25', biz: '2026-12-25', time: '01:30' }); expect(local(new Date('2026-12-24T18:30:00Z'), 4).biz).toBe('2026-12-24'); expect(zoned('2026-12-24T19:00')).toBe('2026-12-24T12:00:00.000Z') })
test('angka dan nomor HP', () => { expect(parseNum('12.500,5')).toBe(12500.5); expect(waNumber('0812-345')).toBe('62812345'); expect(waNumber('+65 9123')).toBe('659123') })
test('angka dan tanggal dari Excel atau CSV bank', () => {
  expect([anyNum('1.250.000,00'), anyNum('1,250,000.00'), anyNum('12.500'), anyNum('12,5'), anyNum('Rp 7.000'), anyNum(''), anyNum(5)]).toEqual([1250000, 1250000, 12500, 12.5, 7000, null, 5])
  expect([anyDate('24/12/2026'), anyDate('2026-12-24'), anyDate('24-12-26'), anyDate('x')]).toEqual(['2026-12-24', '2026-12-24', '2026-12-24', null])
  expect(parseCsv('a;b\n"x;1";"kata ""petik"""\n')).toEqual([['a', 'b'], ['x;1', 'kata "petik"']])
})
test('barcode', () => { expect(eanCheck('590123412345')).toBe('7'); expect(bars('5901234123457')).toHaveLength(95); expect(bars('5901234123457')!.startsWith('1010001011')).toBe(true); expect(bars('AB12')).toHaveLength(11 * 6 + 13); expect(bars('é')).toBeNull() })
test('perintah printer: rapi 32 kolom, tanpa huruf di luar ASCII', () => {
  const b = encode([{ t: 'text', v: 'Toko – Café', a: 'c', b: true }, { t: 'lr', l: 'Total', r: '12.500' }, { t: 'hr' }], { width: 32, cut: true, drawer: true }), s = String.fromCharCode(...b)
  expect(s).toContain('Total' + ' '.repeat(21) + '12.500'); expect(s).toContain('Toko - Cafe'); expect(s).toContain('-'.repeat(32)); expect(Math.max(...[...ascii('–•é')].map(c => c.charCodeAt(0)))).toBeLessThan(128)
  expect(s).toContain('\x1bp\x00')
})
