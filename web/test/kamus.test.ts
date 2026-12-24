import { execFileSync } from 'node:child_process'
import { readFileSync } from 'node:fs'
import { expect, test } from 'vitest'
import { kamus } from '../src/i18n/kamus'

const raw = readFileSync(new URL('../src/i18n/en.txt', import.meta.url), 'utf8')

test('kamus: isian, urutan, dan nama dari data usaha', () => {
  const k = kamus('Dapur {}=Kitchen {}\nStok {} tinggal {}=Only {1} left of {0}\nBelum ada {}=No {} yet\ntingkat=tier\nKasir=Register')
  expect(k.tr('Kasir')).toBe('Register')
  expect(k.tr(' Kasir ')).toBe(' Register ')
  expect(k.tr('Stok Kopi $1 tinggal 3')).toBe('Only 3 left of Kopi $1')
  expect(k.tr('Belum ada tingkat')).toBe('No tier yet')
  expect(k.tr('Dapur 1')).toBe('Kitchen 1')
  k.asli({ products: [{ name: 'Dapur Sehat' }] })
  expect(k.tr('Dapur Sehat')).toBe('Dapur Sehat')
  expect(k.tr('Tidak ada di kamus')).toBe('Tidak ada di kamus')
})
test('kamus Inggris: isian lengkap dan tidak ada tulisan ganda', () => {
  const l = raw.split('\n').filter(x => x.indexOf('=', 1) > 0 && x[0] !== '^').map(x => [x.slice(0, x.indexOf('=', 1)), x.slice(x.indexOf('=', 1) + 1)])
  expect(new Set(l.map(x => x[0])).size).toBe(l.length)
  for (const [a, b] of l) { expect(b.trim(), a).not.toBe(''); expect((b.match(/\{\d*\}/g) ?? []).length, a).toBe((a.match(/\{\}/g) ?? []).length) }
})
test('semua tulisan di layar sudah ada di kamus Inggris', () => {
  expect(() => execFileSync('node', ['../tools/kamus.mjs'], { stdio: 'pipe' })).not.toThrow()
}, 60000)
