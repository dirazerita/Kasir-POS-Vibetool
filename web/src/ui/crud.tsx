import { Plus, Trash2 } from 'lucide-react'
import { useEffect, useMemo, useState, useSyncExternalStore, type ReactNode } from 'react'
import { ApiError, del, get, post, put } from '../lib/api'
import { can, useSession } from '../lib/session'
import { syncNow } from '../lib/sync'
import { Act, ask, confirmBox, F, Load, Modal, Money, Multi, Num, Pct, Qty, Sel, Tbl, Text, Tgl, toast, type Colm } from './kit'

/** Data kantor dari server, satu salinan bersama untuk semua halaman yang terbuka. */
const cache = new Map<string, { data?: any[]; error: string | null; at: number; busy?: boolean }>(), subs = new Set<() => void>()
const tell = () => subs.forEach(f => f())
export function reloadR(...names: string[]) {
  for (const n of names) {
    const c = cache.get(n) ?? { error: null, at: 0 }
    cache.set(n, { ...c, busy: true, at: Date.now() })
    get<any[]>(n.startsWith('/') ? n : `/r/${n}`).then(data => { cache.set(n, { data, error: null, at: Date.now() }); tell() }, e => { cache.set(n, { data: c.data, error: e instanceof ApiError ? e.message : String(e), at: 0 }); tell() })
  }
}
export const clearR = () => { cache.clear() }
export function useR<T = any>(name: string | null): { data: T[] | undefined; error: string | null; reload: () => void } {
  const c = useSyncExternalStore(f => { subs.add(f); return () => subs.delete(f) }, () => (name ? cache.get(name) : undefined))
  useEffect(() => { if (name) { const x = cache.get(name); if (!x || (!x.busy && Date.now() - x.at > 20000)) reloadR(name) } }, [name])
  return { data: c?.data, error: c?.error ?? null, reload: () => name && reloadR(name) }
}
export const nameOf = (l: any[] | undefined, id: string | null | undefined, d = '-') => l?.find(x => x.id === id)?.name ?? d
export async function saveR(name: string, v: any, also: string[] = []) { const r = v.id ? await put(`/r/${name}/${v.id}`, v) : await post(`/r/${name}`, v); reloadR(name, ...also); syncNow(); return r }
export async function delR(name: string, id: string, label: string) { if (!(await confirmBox(`Hapus ${label}?`, 'Riwayat yang sudah memakainya tetap tersimpan.', 'Hapus', true))) return false; await del(`/r/${name}/${id}`); reloadR(name); syncNow(); toast('Dihapus'); return true }

type Opt = ([string, string] | { id: string; name: string })[]
export interface Fld { k: string; l: string; t?: 'text' | 'money' | 'qty' | 'pct' | 'int' | 'sel' | 'multi' | 'bool' | 'date' | 'time' | 'area' | 'dt' | 'pw' | 'pin' | 'color'; o?: Opt | (() => Opt | undefined); h?: ReactNode; full?: boolean; show?: (v: any) => boolean; empty?: string; req?: boolean; render?: (v: any, set: (p: any) => void) => ReactNode }
export function Fields({ f, v, set }: { f: Fld[]; v: any; set: (p: any) => void }) {
  return <div className="grid2">{f.filter(x => !x.show || x.show(v)).map(x => {
    const on = (y: any) => set({ [x.k]: y === '' ? null : y }), val = v[x.k], o = (typeof x.o === 'function' ? x.o() : x.o) ?? []
    if (x.render) return <div key={x.k} className={x.full ? 'full' : ''}>{x.render(v, set)}</div>
    if (x.t === 'bool') return <Tgl key={x.k} value={val} onChange={on} label={x.l} hint={x.h} />
    if (x.t === 'multi') return <div key={x.k} className="fld full"><span>{x.l}</span><Multi options={o.map(a => (Array.isArray(a) ? { id: a[0], name: a[1] } : a))} value={val} onChange={on} />{x.h && <small className="mut">{x.h}</small>}</div>
    return <F key={x.k} label={x.l} hint={x.h} full={x.full || x.t === 'area'}>{x.t === 'money' ? <Money value={val} onChange={on} /> : x.t === 'qty' ? <Qty value={val} onChange={on} /> : x.t === 'pct' ? <Pct value={val} onChange={on} /> : x.t === 'int' ? <Num value={val} onChange={on} />
      : x.t === 'sel' ? <Sel value={val} onChange={on} options={o} empty={x.req ? (val ? undefined : 'Pilih...') : (x.empty ?? 'Tidak ada')} /> : x.t === 'area' ? <textarea className="inp" value={val ?? ''} onChange={e => on(e.target.value)} />
        : <Text type={{ date: 'date', time: 'time', dt: 'datetime-local', pw: 'password', color: 'color' }[x.t as string] ?? 'text'} inputMode={x.t === 'pin' ? 'numeric' : undefined} maxLength={x.t === 'pin' ? 6 : undefined} autoComplete="off" value={val} onChange={on} required={x.req} />}</F>
  })}</div>
}
export function editBox(o: { title: string; f: Fld[]; v: any; size?: 2 | 3; save: (v: any) => Promise<any>; remove?: () => Promise<any>; extra?: (v: any, set: (p: any) => void) => ReactNode; ok?: string }) { return ask<any>(done => <EditBox o={o} done={done} />) }
function EditBox({ o, done }: { o: Parameters<typeof editBox>[0]; done: (v: any) => void }) {
  const [v, s] = useState(o.v), set = (p: any) => s((x: any) => ({ ...x, ...p })), miss = o.f.find(x => x.req && (!x.show || x.show(v)) && (v[x.k] === undefined || v[x.k] === null || v[x.k] === '' || v[x.k] === 0))
  return <Modal title={o.title} size={o.size ?? 2} onClose={() => done(null)} footer={<>{o.remove && <Act className="btn dng" onClick={async () => { if (await o.remove!()) done(null) }}><Trash2 size={16} />Hapus</Act>}<span className="grow" />{miss && <span className="mut sm">{`Isi ${miss.l.toLowerCase()}`}</span>}<Act className="btn pri" disabled={!!miss} onClick={async () => { const r = await o.save(v); toast('Tersimpan'); done(r ?? v) }}>{o.ok ?? 'Simpan'}</Act></>}><Fields f={o.f} v={v} set={set} />{o.extra?.(v, set)}</Modal>
}
/** Daftar + tambah + ubah + hapus untuk satu jenis data. */
export function Crud({ name, one, cols, f, def, write, filter, hint, size, extra, also }: { name: string; one: string; cols: Colm<any>[]; f: Fld[]; def?: any; write?: string[]; filter?: (r: any) => boolean; hint?: ReactNode; size?: 2 | 3; extra?: (v: any, set: (p: any) => void) => ReactNode; also?: string[] }) {
  useSession()
  const q = useR(name), [s, setS] = useState(''), ok = !write || can(...write)
  const rows = useMemo(() => (q.data ?? []).filter(r => (!filter || filter(r)) && (!s || `${r.name ?? ''} ${r.code ?? ''} ${r.phone ?? ''}`.toLowerCase().includes(s.toLowerCase()))), [q.data, s, filter])
  const open = (v: any) => editBox({ title: v.id ? `Ubah ${one}` : `${one[0].toUpperCase()}${one.slice(1)} baru`, f, v, size, extra, save: x => saveR(name, x, also), remove: v.id ? () => delR(name, v.id, v.name ?? v.code ?? one) : undefined })
  return <><div className="row wrap">{(q.data?.length ?? 0) > 8 ? <div className="grow" style={{ minWidth: 160 }}><Text placeholder="Cari" value={s} onChange={setS} /></div> : <span className="grow mut sm">{hint}</span>}{ok && <button className="btn pri" onClick={() => open({ ...def })}><Plus size={17} />{one[0].toUpperCase() + one.slice(1)} baru</button>}</div>
    <Load q={q}><Tbl rows={rows} cols={cols} onRow={ok ? r => open(r) : undefined} empty={`Belum ada ${one}`} name={rows.length > 8 ? one : undefined} /></Load></>
}
/** Pilihan tanggal dan outlet untuk laporan. */
export function Range({ v, on, one }: { v: { from: string; to: string; outlet: string }; on: (v: any) => void; one?: boolean }) {
  const s = useSession(), set = (p: any) => on({ ...v, ...p })
  return <div className="row wrap">{!one && <><Text type="date" aria-label="Dari" value={v.from} onChange={x => x && set({ from: x, to: x > v.to ? x : v.to })} style={{ width: 160 }} /><span className="mut">sampai</span></>}<Text type="date" aria-label="Sampai" value={v.to} onChange={x => x && set({ to: x, from: x < v.from ? x : v.from })} style={{ width: 160 }} />{(s.me?.outlets.length ?? 0) > 1 && <div style={{ width: 180 }}><Sel aria-label="Outlet" value={v.outlet} onChange={x => set({ outlet: x })} options={s.me!.outlets} empty="Semua outlet" /></div>}</div>
}
