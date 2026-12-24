import { lang } from '../i18n/jsx-runtime'
/** Nomor unik urut waktu (UUIDv7), jalan juga di http biasa (jaringan lokal). */
let last = 0, seq = 0
export function uid(): string {
  let t = Date.now()
  if (t <= last) { t = last; seq = (seq + 1) & 0xfff; if (seq === 0) t = ++last } else { last = t; seq = 0 }
  const r = new Uint8Array(8)
  crypto.getRandomValues(r)
  const h = t.toString(16).padStart(12, '0')
  const b = [...r].map(x => x.toString(16).padStart(2, '0')).join('')
  return `${h.slice(0, 8)}-${h.slice(8)}-7${seq.toString(16).padStart(3, '0')}-${(8 + (r[0] & 3)).toString(16)}${b.slice(3, 6)}-${b.slice(4)}`
}
const nf = new Intl.NumberFormat('id-ID', { maximumFractionDigits: 3 })
export const num = (n: number) => nf.format(n)
export const rp = (n: number | null | undefined) => (n == null ? '-' : (n < 0 ? '-' : '') + 'Rp' + nf.format(Math.abs(Math.round(n))))
export const qty = (m: number) => nf.format(m / 1000)
export const pct = (bp: number) => nf.format(bp / 100) + '%'
export const parseNum = (s: string) => { const n = Number(String(s).replace(/\./g, '').replace(',', '.').replace(/[^\d.-]/g, '')); return Number.isFinite(n) ? n : 0 }
export const parseQty = (s: string) => Math.round(Math.max(0, parseNum(s)) * 1000)

let tz = 'Asia/Jakarta'
export const setTz = (z?: string) => { if (z) tz = z }
/** Nama bulan mengikuti bahasa layar; angka tetap cara Indonesia. */
const LOK = lang() === 'en' ? 'en-GB' : 'id-ID'
const df = (o: Intl.DateTimeFormatOptions) => (d: string | number | Date | null | undefined) => d ? new Intl.DateTimeFormat(LOK, { timeZone: tz, ...o }).format(new Date(d)) : '-'
export const jam = (d: string | number | Date | null | undefined) => df({ hour: '2-digit', minute: '2-digit', hourCycle: 'h23' })(d)
export const tgl = (d: string | number | Date | null | undefined) => (typeof d === 'string' && d.length === 10 ? new Intl.DateTimeFormat(LOK, { timeZone: 'UTC', day: 'numeric', month: 'short', year: 'numeric' }).format(new Date(d + 'T00:00:00Z')) : df({ day: 'numeric', month: 'short', year: 'numeric' })(d))
export const wkt = (d: string | number | Date | null | undefined) => df({ day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit', hourCycle: 'h23' })(d)
/** Tanggal, jam, dan hari menurut zona waktu toko. */
export function local(d = new Date(now()), dayStart = 0) {
  const p = Object.fromEntries(new Intl.DateTimeFormat('en-CA', { timeZone: tz, year: 'numeric', month: '2-digit', day: '2-digit', hour: '2-digit', minute: '2-digit', hourCycle: 'h23' }).formatToParts(d).map(x => [x.type, x.value]))
  const date = `${p.year}-${p.month}-${p.day}`
  const biz = Number(p.hour) < dayStart ? addDays(date, -1) : date
  return { date, biz, time: `${p.hour}:${p.minute}`, dow: new Date(date + 'T00:00:00Z').getUTCDay() }
}
export const addDays = (d: string, n: number) => new Date(Date.parse(d + 'T00:00:00Z') + n * 864e5).toISOString().slice(0, 10)
/** Ubah "2026-12-24T19:00" waktu toko menjadi ISO UTC. */
export function zoned(s: string): string {
  const guess = Date.parse(s + ':00Z')
  const l = local(new Date(guess))
  return new Date(guess - (Date.parse(`${l.date}T${l.time}:00Z`) - guess)).toISOString()
}
export const inputDT = (d: string | Date) => { const l = local(new Date(d)); return `${l.date}T${l.time}` }

/** Selisih jam perangkat dengan jam server; jam tablet sering salah. */
let skew = Number(globalThis.localStorage?.getItem('skew') ?? 0) || 0
export const now = () => Date.now() + skew
export const nowIso = () => new Date(now()).toISOString()
export function syncClock(server?: string) {
  if (!server) return
  const s = Date.parse(server) - Date.now()
  if (Math.abs(s - skew) > 2000) { skew = s; try { localStorage.setItem('skew', String(s)) } catch { /* penyimpanan penuh */ } }
}
export const waNumber = (p?: string | null) => { const d = (p ?? '').replace(/\D/g, ''); return !d ? '' : (p ?? '').trim().startsWith('+') ? d : d.startsWith('0') ? '62' + d.slice(1) : d.startsWith('8') ? '62' + d : d }
export const waLink = (phone: string | null | undefined, text: string) => `https://wa.me/${waNumber(phone)}?text=${encodeURIComponent(text)}`
export const cx = (...a: (string | number | false | null | undefined)[]) => a.filter(Boolean).join(' ')
export const by = <T extends object, K extends keyof T>(a: T[], k: K) => new Map(a.map(x => [x[k] as string, x]))
export const sumBy = <T,>(a: T[], f: (x: T) => number) => a.reduce((s, x) => s + f(x), 0)
export function download(name: string, data: BlobPart, type = 'text/plain') {
  const u = URL.createObjectURL(new Blob([data], { type }))
  const a = Object.assign(document.createElement('a'), { href: u, download: name })
  a.click()
  setTimeout(() => URL.revokeObjectURL(u), 5000)
}

/** Untuk teks yang disisipkan ke HTML cetak. */
export const esc = (s: unknown) => String(s ?? '').replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/"/g, '&quot;')
