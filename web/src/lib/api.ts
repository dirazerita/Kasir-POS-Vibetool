import { dataAsli } from '../i18n/jsx-runtime'
import { syncClock } from './util'

export class ApiError extends Error {
  constructor(message: string, public status: number, public body: any = {}) { super(message) }
  get offline() { return this.status === 0 }
}
const store = { get: (k: string) => localStorage.getItem(k), set: (k: string, v: string | null) => (v ? localStorage.setItem(k, v) : localStorage.removeItem(k)) }
export const tokens = {
  get device() { return store.get('token_perangkat') }, set device(v: string | null) { store.set('token_perangkat', v) },
  get user() { return store.get('token_orang') }, set user(v: string | null) { store.set('token_orang', v) },
}
let onAuth: (code: string, kind: 'device' | 'user') => void = () => {}
export const onAuthLost = (f: typeof onAuth) => { onAuth = f }

export async function call<T = any>(method: string, path: string, body?: any, kind: 'user' | 'device' | 'none' = 'user', timeout = 25000): Promise<T> {
  const token = kind === 'none' ? null : tokens[kind]
  if (kind !== 'none' && !token) throw new ApiError(kind === 'user' ? 'Halaman ini perlu internet. Buka kunci dengan PIN saat tersambung.' : 'Perangkat belum didaftarkan.', 401)
  const ac = new AbortController()
  const t = setTimeout(() => ac.abort(), timeout)
  let r: Response
  try {
    r = await fetch('/api' + path, {
      method, signal: ac.signal, headers: { Accept: 'application/json', ...(body instanceof FormData || body === undefined ? {} : { 'Content-Type': 'application/json' }), ...(token ? { Authorization: 'Bearer ' + token } : {}) },
      body: body === undefined ? undefined : body instanceof FormData ? body : JSON.stringify(body),
    })
  } catch { throw new ApiError('Tidak tersambung ke internet.', 0) } finally { clearTimeout(t) }
  const j = await r.json().catch(() => ({}))
  if (!r.ok) {
    if (r.status === 401 && j.code) onAuth(j.code, kind === 'device' ? 'device' : 'user')
    throw new ApiError(j.message || (r.status >= 500 ? 'Server sedang bermasalah.' : 'Permintaan gagal.'), r.status, j)
  }
  syncClock(j.server_time)
  dataAsli(j)
  return j
}
export const get = <T = any,>(p: string, q?: Record<string, any>) => call<T>('GET', p + (q ? '?' + new URLSearchParams(Object.entries(q).filter(([, v]) => v !== undefined && v !== null && v !== '').map(([k, v]) => [k, String(v)])) : ''))
export const post = <T = any,>(p: string, b: any = {}) => call<T>('POST', p, b)
export const put = <T = any,>(p: string, b: any = {}) => call<T>('PUT', p, b)
export const del = <T = any,>(p: string) => call<T>('DELETE', p)
export async function downloadAuth(path: string, name: string) {
  const r = await fetch('/api' + path, { headers: { Authorization: 'Bearer ' + tokens.user } })
  if (!r.ok) throw new ApiError((await r.json().catch(() => ({}))).message ?? 'Gagal mengunduh.', r.status)
  const u = URL.createObjectURL(await r.blob())
  Object.assign(document.createElement('a'), { href: u, download: name }).click()
}
