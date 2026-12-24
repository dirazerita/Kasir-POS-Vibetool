import { DRAWER, encode, raster } from './escpos'
import type { Row } from './receipt'

/** Sambungan ke printer. Aplikasi Android dan Windows menyediakan window.KasirBridge; browser memakai Bluetooth LE, USB, atau serial. */
export interface PrinterCfg { id: string; name: string; via: 'bridge' | 'ble' | 'usb' | 'serial' | 'sistem'; address: string; width: number; cut: boolean; drawer: boolean; receipt: boolean; stations: string[]; label?: boolean }
interface Bridge { platform: string; version?: string; list(): string | Promise<string>; print(address: string, base64: string): string | Promise<string>; printHtml?(address: string, html: string): Promise<string>; say?(text: string): void; io?(cmd: string, json: string): Promise<string>; onData?(f: (id: string, b64: string | null) => void): void }
declare global { interface Window { KasirBridge?: Bridge } interface Navigator { bluetooth?: any; usb?: any } }

const nav = navigator as any
const KEY = 'printer'
export const printers = (): PrinterCfg[] => JSON.parse(localStorage.getItem(KEY) ?? '[]')
export const savePrinters = (p: PrinterCfg[]) => localStorage.setItem(KEY, JSON.stringify(p))
export const bridge = () => window.KasirBridge
export const support = () => ({ bridge: !!bridge(), ble: !!navigator.bluetooth, usb: !!navigator.usb, serial: !!nav.serial })

const BLE = ['000018f0-0000-1000-8000-00805f9b34fb', '0000ff00-0000-1000-8000-00805f9b34fb', '0000ffe0-0000-1000-8000-00805f9b34fb', '49535343-fe7d-4ae5-8fa9-9fafd205e455', 'e7810a71-73ae-499d-8c15-faa9aef0c3f2']
const open = new Map<string, any>()

export async function listBridge(): Promise<{ address: string; name: string; type: string }[]> { const b = bridge(); return b ? JSON.parse(await b.list()) : [] }
/** Harus dipanggil dari ketukan pengguna: browser menampilkan daftar perangkat. */
export async function pick(via: 'ble' | 'usb' | 'serial'): Promise<{ address: string; name: string }> {
  if (via === 'ble') { const d = await navigator.bluetooth.requestDevice({ filters: BLE.map(s => ({ services: [s] })), optionalServices: BLE }); open.set(d.id, d); return { address: d.id, name: d.name || 'Printer Bluetooth' } }
  if (via === 'usb') { const d = await navigator.usb.requestDevice({ filters: [{ classCode: 7 }] }); return { address: `${d.vendorId}:${d.productId}:${d.serialNumber ?? ''}`, name: d.productName || 'Printer USB' } }
  const p = await nav.serial.requestPort(); const i = p.getInfo(); const a = JSON.stringify(i); open.set('s' + a, p)
  return { address: a, name: i.bluetoothServiceClassId ? 'Printer Bluetooth' : 'Printer serial' }
}
const b64 = (u: Uint8Array) => { let s = ''; for (let i = 0; i < u.length; i += 8192) s += String.fromCharCode(...u.subarray(i, i + 8192)); return btoa(s) }
const sleep = (ms: number) => new Promise(r => setTimeout(r, ms))

export async function send(p: PrinterCfg, data: Uint8Array): Promise<void> {
  if (p.via === 'bridge') {
    const r = await bridge()?.print(p.address, b64(data)) ?? 'Aplikasi kasir tidak ditemukan'
    if (r !== 'ok') throw new Error(r)
  } else if (p.via === 'ble') {
    let d = open.get(p.address)
    if (!d) { d = (await navigator.bluetooth.getDevices?.())?.find((x: any) => x.id === p.address); if (!d) throw new Error('Sambungkan ulang printer Bluetooth di Pengaturan, Printer.'); open.set(p.address, d) }
    const g = d.gatt.connected ? d.gatt : await d.gatt.connect()
    let ch: any
    for (const s of await g.getPrimaryServices()) for (const c of await s.getCharacteristics()) if (!ch && (c.properties.write || c.properties.writeWithoutResponse)) ch = c
    if (!ch) throw new Error('Printer ini tidak bisa menerima data.')
    for (let i = 0; i < data.length; i += 180) { const part = data.slice(i, i + 180); if (ch.properties.writeWithoutResponse) { await ch.writeValueWithoutResponse(part); await sleep(15) } else await ch.writeValueWithResponse(part) }
  } else if (p.via === 'usb') {
    const d = (await navigator.usb.getDevices()).find((x: any) => `${x.vendorId}:${x.productId}:${x.serialNumber ?? ''}` === p.address)
    if (!d) throw new Error('Printer USB tidak tersambung.')
    if (!d.opened) await d.open()
    if (!d.configuration) await d.selectConfiguration(1)
    const i = d.configuration.interfaces.find((x: any) => x.alternates.some((a: any) => a.interfaceClass === 7))
    if (!i.claimed) await d.claimInterface(i.interfaceNumber)
    const ep = i.alternates.flatMap((a: any) => a.endpoints).find((e: any) => e.direction === 'out')
    await d.transferOut(ep.endpointNumber, data)
  } else if (p.via === 'serial') {
    const port = open.get('s' + p.address) ?? (await nav.serial.getPorts()).find((x: any) => JSON.stringify(x.getInfo()) === p.address)
    if (!port) throw new Error('Printer tidak tersambung.')
    if (!port.writable) await port.open({ baudRate: 9600 })
    const w = port.writable.getWriter()
    try { await w.write(data) } finally { w.releaseLock() }
  }
}
export function html(rows: Row[], width = 32): string {
  const e = (s: string) => s.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/"/g, '&quot;')
  const body = rows.map(r => {
    if (r.t === 'text') return `<p class="${r.a ?? ''} ${r.b ? 'b' : ''} ${r.big ? 'g' : ''}">${e(r.v).replace(/^ +/, m => '&nbsp;'.repeat(m.length)).replace(/\n/g, '<br>')}</p>`
    if (r.t === 'lr') return `<div class="${r.b ? 'b' : ''} ${r.big ? 'g' : ''}"><span>${e(r.l).replace(/^ +/, m => '&nbsp;'.repeat(m.length))}</span><span>${e(r.r)}</span></div>`
    if (r.t === 'hr') return '<hr>'
    if (r.t === 'logo') return `<p class="c"><img src="${e(r.v)}" style="max-width:60%;max-height:80px"></p>`
    if (r.t === 'qr') return `<p class="c"><img data-qr="${e(r.v)}" width="110"></p>`
    return '<br>'
  }).join('')
  return `<style>@page{margin:2mm;size:${width > 40 ? 80 : 58}mm auto}.struk{font:12px/1.35 ui-monospace,Menlo,Consolas,monospace;color:#111;background:#fff}.struk p{margin:0;white-space:pre-wrap}.struk div{display:flex;justify-content:space-between;gap:8px}.struk span:last-child{white-space:nowrap}.struk .c{text-align:center}.struk .r{text-align:right}.struk .b{font-weight:700}.struk .g{font-size:16px}.struk hr{border:0;border-top:1px dashed #555;margin:5px 0}</style><div class="struk" style="display:block">${body}</div>`
}
export async function fillQr(root: ParentNode) {
  const QR = (await import('qrcode')).default
  for (const i of root.querySelectorAll<HTMLImageElement>('img[data-qr]')) i.src = await QR.toDataURL(i.dataset.qr!, { margin: 1, width: 220 })
}
export async function printSystem(rows: Row[], width = 32, address = '') { return printHtml(html(rows, width), address) }
export async function printHtml(h: string, address = '') {
  const f = Object.assign(document.createElement('iframe'), { style: 'position:fixed;width:0;height:0;border:0;left:-99px' })
  document.body.append(f)
  f.contentDocument!.body.innerHTML = h
  await fillQr(f.contentDocument!)
  const b = bridge()
  if (b?.printHtml) { for (const i of f.contentDocument!.images) i.setAttribute('src', i.src); const r = await b.printHtml(address, f.contentDocument!.documentElement.outerHTML); f.remove(); if (r !== 'ok') throw new Error(r); return }
  await Promise.all([...f.contentDocument!.images].map(i => i.decode().catch(() => {})))
  f.contentWindow!.focus(); f.contentWindow!.print()
  setTimeout(() => f.remove(), 60000)
}
export async function printTo(p: PrinterCfg, rows: Row[], drawer = false) {
  if (p.via === 'sistem') return printSystem(rows, p.width, p.address)
  const images = new Map()
  for (const r of rows) if (r.t === 'logo') await raster(r.v, p.width > 40 ? 384 : 256).then(x => images.set(r.v, x)).catch(() => {})
  return send(p, encode(rows, { width: p.width, cut: p.cut, drawer: drawer && p.drawer, images }))
}
/** Cetak struk ke printer struk. Mengembalikan false bila belum ada printer. */
export async function printReceipt(rows: Row[], drawer = false): Promise<boolean> {
  const p = printers().find(x => x.receipt)
  if (!p) return false
  await printTo(p, rows, drawer)
  return true
}
export async function openDrawer() { const p = printers().find(x => x.receipt && x.drawer); if (!p || p.via === 'sistem') throw new Error('Belum ada printer yang tersambung ke laci kas.'); await send(p, new Uint8Array(DRAWER)) }
export const kitchenPrinters = (station: string | null) => printers().filter(p => p.stations?.includes('semua') || (station && p.stations?.includes(station)))
