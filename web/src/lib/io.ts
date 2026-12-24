import { bridge } from './printer'

/** Aliran data mentah lewat aplikasi Android atau Windows: timbangan dan jaringan lokal. */
export const b64e = (u: Uint8Array) => { let s = ''; for (let i = 0; i < u.length; i += 8192) s += String.fromCharCode(...u.subarray(i, i + 8192)); return btoa(s) }
export const b64d = (s: string) => Uint8Array.from(atob(s), c => c.charCodeAt(0))
const on = new Map<string, (d: string | null) => void>(), early = new Map<string, (string | null)[]>()
let wired = false
export const hasIo = () => !!bridge()?.io
function wire() {
  if (wired) return
  wired = true
  bridge()!.onData!((id, d) => { const f = on.get(id); if (f) f(d); else early.set(id, [...(early.get(id) ?? []), d].slice(-200)) })
}
async function cmd(f: string, a: any = {}): Promise<any> {
  const b = bridge()
  if (!b?.io) throw new Error('Perlu aplikasi Android atau Windows Kasir Vibetool versi terbaru.')
  wire()
  const r = JSON.parse(await b.io(f, JSON.stringify(a)))
  if (r.error) throw new Error(r.error)
  return r
}
export async function ioOpen(address: string, opts: any, data: (b64: string | null) => void): Promise<string> { const { id } = await cmd('open', { address, ...opts }); on.set(id, data); for (const d of early.get(id) ?? []) data(d); early.delete(id); return id }
export const ioWrite = (id: string, d: string) => cmd('write', { id, data: d })
export const ioClose = (id: string) => { on.delete(id); return cmd('close', { id }).catch(() => {}) }
export const ioPorts = async (): Promise<{ address: string; name: string; type: string }[]> => (await cmd('ports')).ports
/** Jadikan perangkat ini penghubung. Mengembalikan alamat IP-nya di jaringan toko. */
export const ioServe = async (port: number): Promise<string[]> => (await cmd('serve', { port })).ips
export const ioUnserve = () => cmd('unserve').catch(() => {})
