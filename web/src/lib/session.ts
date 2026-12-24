import { useSyncExternalStore } from 'react'
import { ApiError, call, onAuthLost, tokens } from './api'
import { db, SYNCED } from './db'
import { pinKey, sha, sign } from './pin'
import type { Me, Settings, Staff } from './types'
import { now, setTz } from './util'

/** Siapa yang memakai perangkat ini sekarang. Kunci PIN hanya ada selama tab terbuka. */
export interface Session {
  ready: boolean; me: Me | null; settings: Settings | null
  staff: { id: string; name: string; key: string; perms: string[]; role: string } | null
  online: boolean; revoked: boolean
}
let s: Session = { ready: false, me: null, settings: null, staff: null, online: navigator.onLine, revoked: false }
const subs = new Set<() => void>()
export const session = { get: () => s, set(p: Partial<Session>) { s = { ...s, ...p }; subs.forEach(f => f()) } }
export const useSession = () => useSyncExternalStore(f => { subs.add(f); return () => subs.delete(f) }, () => s)

export const can = (...p: string[]) => { const have = s.staff?.perms ?? s.me?.user?.permissions ?? []; return p.some(x => have.includes(x)) }
export const deviceId = () => s.me?.device?.id ?? null
export const outletId = () => s.me?.device?.outlet_id ?? s.me?.outlets[0]?.id ?? ''

export function applyMe(me: Me) {
  localStorage.setItem('saya', JSON.stringify(me))
  const o = me.outlets.find(x => x.id === me.device?.outlet_id)
  const settings = o?.effective ?? me.business.settings
  setTz(settings.timezone)
  session.set({ me, settings, revoked: false })
}
export async function boot() {
  onAuthLost((code, kind) => {
    if (kind === 'user') { tokens.user = null; if (!tokens.device) signOut() }
    else if (code === 'dicabut') session.set({ revoked: true })
  })
  addEventListener('online', () => session.set({ online: true }))
  addEventListener('offline', () => session.set({ online: false }))
  const saved = localStorage.getItem('saya')
  if (saved) applyMe(JSON.parse(saved))
  const un = sessionStorage.getItem('buka')
  if (un) session.set({ staff: JSON.parse(un) })
  session.set({ ready: true })
  if (tokens.user) refreshMe().catch(() => {})
}
export async function refreshMe() {
  const me = await call<Me>('GET', '/me')
  applyMe({ ...me, device: me.device ?? s.me?.device ?? null })
}
export async function enter(r: any) {
  if (r.device_token) { await wipe(); tokens.device = r.device_token }
  if (r.token) tokens.user = r.token
  applyMe({ user: r.user, business: r.business, device: r.device, outlets: r.outlets })
}
/** Buka kunci dengan PIN. Dicocokkan di perangkat, jadi jalan tanpa internet. */
export async function unlock(u: Staff, pin: string): Promise<boolean> {
  if (!u.pin_salt || !u.pin_check) return false
  const key = await pinKey(pin, u.pin_salt)
  if (sha(key) !== u.pin_check) return false
  const role = await db.roles.get(u.role_id)
  const staff = { id: u.id, name: u.name, key, perms: role?.permissions ?? [], role: role?.name ?? '' }
  sessionStorage.setItem('buka', JSON.stringify(staff))
  tokens.user = null
  session.set({ staff })
  officeToken().catch(() => {})
  return true
}
/** Tukar tanda tangan PIN dengan token untuk halaman kantor. */
export async function officeToken() {
  if (!s.staff || !tokens.device || !s.me?.device) return
  const at = Math.floor(now() / 1000), who = s.staff.id
  const r = await call('POST', '/auth/pin', { user_id: who, at, proof: sign(s.staff.key, `masuk|${s.me.device.id}|${at}`) }, 'device')
  if (s.staff?.id !== who) return
  tokens.user = r.token
  applyMe({ user: r.user, business: r.business, device: r.device, outlets: r.outlets })
}
export function lock() { sessionStorage.removeItem('buka'); tokens.user = null; session.set({ staff: null }) }
/** Persetujuan atasan: PIN-nya menghasilkan tanda tangan untuk satu tindakan saja. */
export async function approveBy(u: Staff, pin: string, action: string, subject: string, detail = '') {
  if (!u.pin_salt) return null
  const key = await pinKey(pin, u.pin_salt)
  return sha(key) === u.pin_check ? { user_id: u.id, action, proof: sign(key, `setuju|${action}|${subject}|${detail}`) } : null
}
export async function wipe() {
  const n = await db.queue.count()
  if (n > 0) throw new ApiError(`Masih ada ${n} transaksi yang belum terkirim. Sambungkan internet dulu supaya tidak hilang.`, 409)
  await Promise.all([...SYNCED.map(t => db.table(t).clear()), db.kv.clear(), db.drafts.clear()])
}
/** Keluar. Ditolak selama ada transaksi yang belum terkirim. */
export async function signOut() {
  await wipe()
  if (tokens.user) await call('POST', '/auth/logout').catch(() => {})
  tokens.user = null; tokens.device = null
  localStorage.removeItem('saya'); sessionStorage.removeItem('buka')
  session.set({ me: null, settings: null, staff: null, revoked: false })
}
