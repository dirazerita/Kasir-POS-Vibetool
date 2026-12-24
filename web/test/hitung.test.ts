import { readFileSync } from 'node:fs'
import { expect, test } from 'vitest'
import { calc, refundPart } from '../src/lib/cart'
import { applyPromos } from '../src/lib/promo'

const baca = (f: string) => JSON.parse(readFileSync(new URL(`../../shared/${f}`, import.meta.url), 'utf8'))
test('contoh tulisan tangan, termasuk contoh resmi pajak resto Jakarta', () => { for (const c of baca('uji-hitung-tetap.json')) expect(calc(c.in), c.nama).toMatchObject(c.harap) })
test('hasil hitung sama persis dengan server', () => { const d = baca('uji-hitung.json').hitung; expect(d.length).toBe(160); d.forEach((c: any, i: number) => expect(calc(c.in), `contoh ${i}`).toEqual(c.out)) })
test('promo sama persis dengan server', () => { baca('uji-hitung.json').promo.forEach((c: any, i: number) => { const r = applyPromos(c.lines, c.promos, c.ctx); expect(Object.keys(r).length ? r : {}, `promo ${i}`).toEqual(Array.isArray(c.out) ? {} : c.out) }) })
test('retur bertahap jumlahnya sama dengan total', () => { for (let i = 0; i < 300; i++) { const t = 1 + Math.floor(Math.random() * 999999), q = (1 + Math.floor(Math.random() * 20)) * 1000; let d = 0, s = 0; while (d < q) { const x = Math.min(q - d, 1 + Math.floor(Math.random() * 5000)); s += refundPart(t, q, d, x); d += x } expect(s).toBe(t) } })
