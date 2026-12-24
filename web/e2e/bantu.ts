import { expect, type Page } from '@playwright/test'

export const PIN = '482915'
/** Buka usaha contoh dan shift. Tiap uji mendapat usaha sendiri. */
export async function demo(p: Page, jenis: 'Kafe' | 'Toko' | 'Jasa' = 'Kafe', kas = '200000') {
  const err: string[] = []
  p.on('pageerror', e => err.push(e.message))
  await p.goto('/')
  await p.getByRole('button', { name: jenis, exact: true }).click()
  await p.getByLabel('Uang di laci').fill(kas, { timeout: 40000 })
  await p.getByRole('button', { name: 'Mulai' }).click()
  await expect(p.locator('.tile').first()).toBeVisible()
  return err
}
export const tile = (p: Page, nama: string) => p.locator('.tile', { has: p.locator('.nm', { hasText: new RegExp(`^${nama}$`) }) })
/** Tambah barang; $pilih untuk barang dengan pilihan wajib. */
export async function jual(p: Page, nama: string, pilih?: string) {
  await tile(p, nama).click()
  if (pilih) { await p.locator('.md').getByRole('button', { name: pilih, exact: true }).click(); await p.getByRole('button', { name: /^Tambahkan/ }).click() }
  await expect(p.locator('.ln', { hasText: nama }).first()).toBeVisible()
}
export async function bayarPas(p: Page) {
  await p.getByRole('button', { name: 'Bayar', exact: true }).click()
  await p.getByRole('button', { name: 'Uang pas, selesai' }).click()
  await p.getByRole('button', { name: 'Transaksi berikutnya' }).click()
}
/** Isi antrean di perangkat, dibaca langsung dari IndexedDB. */
export const antrean = (p: Page) => p.evaluate(() => new Promise<number>(r => { const q = indexedDB.open('kasir-vibetool'); q.onsuccess = () => { const c = q.result.transaction('queue').objectStore('queue').count(); c.onsuccess = () => { r(c.result); q.result.close() } } }))
export const api = async (p: Page, path: string) => {
  await expect.poll(() => p.evaluate(() => !!localStorage.getItem('token_orang'))).toBe(true)
  return p.evaluate(async x => (await fetch('/api' + x, { headers: { Accept: 'application/json', Authorization: 'Bearer ' + localStorage.getItem('token_orang') } })).json(), path)
}
export const hariIni = () => new Intl.DateTimeFormat('en-CA', { timeZone: 'Asia/Jakarta' }).format(new Date())
