import { expect, test, type Page } from '@playwright/test'
import { createRequire } from 'node:module'
import { antrean, api, demo, hariIni, jual, PIN } from './bantu'

const buat = createRequire(import.meta.url)('../../desktop/io.js')
/** Jembatan aplikasi Windows yang asli (desktop/io.js), dipasang ke halaman uji. */
async function jembatan(p: Page) {
  const io = buat((id: string, d: string | null) => p.evaluate(([i, x]) => (window as any).__data?.(i, x), [id, d] as const).catch(() => {}))
  await p.exposeFunction('__io', async (f: string, j: string) => { const r = await io(f, JSON.parse(j)); return JSON.stringify(f === 'serve' && !r.error ? { ...r, ips: ['192.168.1.7'] } : r) })
  await p.addInitScript(() => { (window as any).KasirBridge = { platform: 'Windows', list: () => '[]', print: () => 'ok', io: (f: string, j: string) => (window as any).__io(f, j), onData: (g: any) => { (window as any).__data = g } } })
  return () => io('unserve', {})
}

test('timbangan (simulasi): berat stabil dikurangi wadah masuk ke nota', async ({ page: p }) => {
  await demo(p, 'Toko')
  await p.getByRole('link', { name: 'Pengaturan' }).click()
  await p.getByRole('tab', { name: 'Printer dan alat' }).click()
  await p.getByRole('button', { name: 'Simulasi', exact: true }).click()
  await p.getByRole('link', { name: 'Kasir', exact: true }).click()
  await p.locator('.tile', { hasText: 'Telur ayam' }).click()
  await expect(p.getByText('Simulasi, bukan timbangan')).toBeVisible()
  await expect(p.getByRole('button', { name: 'Letakkan barang di timbangan' })).toBeDisabled()
  await p.getByLabel('Berat simulasi').fill('0,2')
  await p.getByRole('button', { name: 'Nolkan wadah' }).click()
  await p.getByLabel('Berat simulasi').fill('1,45')
  await p.getByRole('button', { name: /^Pakai 1,25 kg/ }).click()
  await expect(p.locator('.ln', { hasText: 'Telur ayam' })).toContainText('1,25')
})

test('mesin EDC (simulasi): selesai setelah disetujui, lalu disebutkan pengeras suara', async ({ page: p, context: c }) => {
  await demo(p, 'Toko')
  const s = await c.newPage()
  await s.goto('/suara')
  await s.getByRole('button', { name: 'Nyalakan suara' }).click()
  await expect(s.getByText('Belum ada pembayaran')).toBeVisible()
  await jual(p, 'Beras 5 kg')
  await p.getByRole('button', { name: 'Bayar', exact: true }).click()
  await p.getByRole('radio', { name: 'Mesin EDC otomatis' }).click()
  await p.getByRole('button', { name: /ke mesin EDC$/ }).click()
  await expect(p.getByText('Minta pelanggan menempelkan')).toBeVisible()
  await p.getByRole('button', { name: 'Simulasikan dibayar' }).click()
  await expect(p.getByText('Total dibayar')).toBeVisible({ timeout: 15000 })
  await expect(s.locator('.big')).toContainText('74.000', { timeout: 15000 })
  await expect(s.getByText('simulasi').first()).toBeVisible()
})

test('jaringan lokal: internet mati, pesanan tetap sampai ke dapur dan kembali ke kasir', async ({ page: p, context: c, browser }) => {
  const henti = await jembatan(p)
  await demo(p, 'Kafe')
  await p.getByRole('link', { name: 'Pengaturan' }).click()
  await p.getByRole('tab', { name: 'Printer dan alat' }).click()
  await p.getByRole('button', { name: 'Jadikan perangkat ini penghubung' }).click()
  await expect(p.getByText('Tersambung', { exact: true })).toBeVisible()
  const outlet = (await api(p, '/me')).outlets[0].id
  const { code } = await p.evaluate(async o => (await fetch('/api/devices/invite', { method: 'POST', headers: { Accept: 'application/json', 'Content-Type': 'application/json', Authorization: 'Bearer ' + localStorage.getItem('token_orang') }, body: JSON.stringify({ name: 'Dapur', outlet_id: o }) })).json(), outlet)
  // Perangkat kedua. Alamat penghubung di uji ini diarahkan ke komputer yang sama.
  const c2 = await browser.newContext(), q = await c2.newPage(), io2 = buat((id: string, d: string | null) => q.evaluate(([i, x]) => (window as any).__data?.(i, x), [id, d] as const).catch(() => {}))
  await q.exposeFunction('__io', async (f: string, j: string) => JSON.stringify(await io2(f, JSON.parse(j.replace('192.168.1.7', '127.0.0.1')))))
  await q.addInitScript(() => { (window as any).KasirBridge = { platform: 'Windows', list: () => '[]', print: () => 'ok', io: (f: string, j: string) => (window as any).__io(f, j), onData: (g: any) => { (window as any).__data = g } } })
  await q.goto('/')
  await q.getByRole('tab', { name: 'Perangkat kasir' }).click()
  await q.getByLabel('Kode perangkat').fill(code)
  await q.getByRole('button', { name: 'Jadikan kasir' }).click()
  await q.locator('.who button', { hasText: 'Sari' }).click()
  await q.keyboard.type(PIN)
  await expect(q.getByRole('link', { name: 'Dapur' })).toBeVisible({ timeout: 20000 })
  await q.getByRole('link', { name: 'Dapur' }).click()
  await q.waitForTimeout(1500)
  await c.setOffline(true); await c2.setOffline(true)
  await p.getByRole('link', { name: 'Meja' }).click()
  await p.locator('.tb', { hasText: 'D3' }).click()
  await jual(p, 'Nasi putih')
  await p.getByRole('button', { name: 'Kirim', exact: true }).click()
  await expect(q.locator('.tk li', { hasText: 'Nasi putih' })).toBeVisible({ timeout: 10000 })
  expect(await antrean(p)).toBeGreaterThan(0)
  expect(await antrean(q)).toBe(0)
  await q.locator('.tk li', { hasText: 'Nasi putih' }).click()
  await expect(q.locator('.tk li.masak', { hasText: 'Nasi putih' })).toBeVisible()
  // Begitu internet kembali, keduanya mengirim dan server menyatukan.
  await c.setOffline(false); await c2.setOffline(false)
  await expect.poll(async () => (await antrean(p)) + (await antrean(q)), { timeout: 30000 }).toBe(0)
  await expect.poll(async () => (await api(p, `/orders?from=${hariIni()}&to=${hariIni()}`)).filter((o: any) => o.items?.some((l: any) => l.name === 'Nasi putih' && l.kitchen === 'masak')).length, { timeout: 15000 }).toBe(1)
  await henti(); await c2.close()
})
