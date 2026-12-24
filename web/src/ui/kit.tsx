import { X } from 'lucide-react'
import { useCallback, useEffect, useRef, useState, useSyncExternalStore, type ReactNode } from 'react'
import { createRoot } from 'react-dom/client'
import { tr } from '../i18n/jsx-runtime'
import { ApiError } from '../lib/api'
import { cx, num, parseNum } from '../lib/util'

// ---------- pemberitahuan
let toasts: { id: number; msg: string; bad?: boolean }[] = []
const ts = new Set<() => void>()
let tid = 0
export function toast(msg: string, bad = false) { const id = ++tid; toasts = [...toasts.slice(-2), { id, msg, bad }]; ts.forEach(f => f()); setTimeout(() => { toasts = toasts.filter(x => x.id !== id); ts.forEach(f => f()) }, bad ? 6000 : 2800) }
export const fail = (e: unknown) => { console.error(e); toast(e instanceof Error ? e.message : String(e), true) }
export function Toasts() { const l = useSyncExternalStore(f => { ts.add(f); return () => ts.delete(f) }, () => toasts); return <div className="toasts" role="status" aria-live="polite">{l.map(x => <div key={x.id} className={cx('toast', x.bad && 'bad')}>{x.msg}</div>)}</div> }

// ---------- jendela
export function Modal({ title, onClose, children, footer, size }: { title: ReactNode; onClose: () => void; children: ReactNode; footer?: ReactNode; size?: 2 | 3 }) {
  const ref = useRef<HTMLDivElement>(null)
  useEffect(() => {
    const old = document.activeElement as HTMLElement | null
    const k = (e: KeyboardEvent) => { if (e.key === 'Escape' && ref.current === [...document.querySelectorAll('.md')].pop()) { e.stopPropagation(); onClose() } }
    addEventListener('keydown', k, true)
    if (!ref.current?.contains(document.activeElement)) ref.current?.focus()
    return () => { removeEventListener('keydown', k, true); old?.focus?.() }
  }, [])
  return <div className="ov" onMouseDown={e => { if (e.target === e.currentTarget) onClose() }}>
    <div className={cx('md', size && 'w' + size)} role="dialog" aria-modal="true" tabIndex={-1} ref={ref}>
      <header><h2>{title}</h2><button className="btn gh ic sm" onClick={onClose} aria-label="Tutup"><X size={18} /></button></header>
      <div className="bd">{children}</div>{footer && <footer>{footer}</footer>}
    </div></div>
}
/** Tampilkan jendela dari fungsi biasa dan tunggu jawabannya. */
export function ask<T>(render: (done: (v: T | null) => void) => ReactNode): Promise<T | null> {
  return new Promise(res => { const el = document.createElement('div'); document.body.append(el); const root = createRoot(el); const done = (v: T | null) => { root.unmount(); el.remove(); res(v) }; root.render(render(done)) })
}
export const confirmBox = (title: string, text: string, yes = 'Ya', danger = false) => ask<boolean>(done => <Modal title={title} onClose={() => done(null)} footer={<><button className="btn" onClick={() => done(null)}>Batal</button><button className={cx('btn pri', danger && 'dng')} autoFocus onClick={() => done(true)}>{yes}</button></>}><p>{text}</p></Modal>)
export function promptBox(title: string, label: string, o: { value?: string; money?: boolean; quick?: string[]; required?: boolean; hint?: string } = {}) {
  return ask<string>(done => <Prompt title={title} label={label} o={o} done={done} />)
}
function Prompt({ title, label, o, done }: { title: string; label: string; o: any; done: (v: string | null) => void }) {
  const [v, s] = useState<string>(o.value ?? '')
  const ok = !o.required || v.trim() !== ''
  return <Modal title={title} onClose={() => done(null)} footer={<><button className="btn" onClick={() => done(null)}>Batal</button><button className="btn pri" disabled={!ok} onClick={() => done(v)}>Simpan</button></>}>
    <form onSubmit={e => { e.preventDefault(); if (ok) done(v) }} className="col">{o.quick && <div className="row wrap">{o.quick.map((q: string) => <button type="button" className={cx('chip', v === q && 'on')} key={q} onClick={() => s(q)}>{q}</button>)}</div>}
      <F label={label} hint={o.hint}>{o.money ? <Money value={Number(v) || 0} onChange={n => s(String(n))} auto /> : <input className="inp" value={v} onChange={e => s(e.target.value)} autoFocus />}</F></form>
  </Modal>
}

// ---------- isian
export const F = ({ label, hint, children, full }: { label: ReactNode; hint?: ReactNode; children: ReactNode; full?: boolean }) => <label className={cx('fld', full && 'full')}><span>{label}</span>{children}{hint && <small>{hint}</small>}</label>
export function Text({ value, onChange, ...p }: { value: string | null | undefined; onChange: (v: string) => void } & Omit<React.InputHTMLAttributes<HTMLInputElement>, 'value' | 'onChange'>) { return <input className="inp" {...p} value={value ?? ''} onChange={e => onChange(e.target.value)} /> }
/** Angka berformat ribuan. scale: nilai tersimpan = angka x scale (1000 untuk jumlah, 100 untuk persen). */
export function Num({ value, onChange, scale = 1, auto, prefix, suffix, ...p }: { value: number | null | undefined; onChange: (n: number) => void; scale?: number; auto?: boolean; prefix?: string; suffix?: string } & Omit<React.InputHTMLAttributes<HTMLInputElement>, 'value' | 'onChange' | 'prefix'>) {
  const show = (n: number | null | undefined) => (n ? num(n / scale) : '')
  const [s, set] = useState(show(value))
  const last = useRef(value)
  useEffect(() => { if (value !== last.current) { last.current = value; set(show(value)) } }, [value])
  return <div style={{ position: 'relative' }}>{prefix && <span className="mut" style={{ position: 'absolute', left: 12, top: 10 }}>{prefix}</span>}
    <input className="inp r" inputMode={scale > 1 ? 'decimal' : 'numeric'} placeholder="0" autoFocus={auto} style={{ paddingLeft: prefix ? 38 : undefined, paddingRight: suffix ? 34 : undefined }} {...p} value={s} onFocus={e => e.target.select()}
      onChange={e => { let v = e.target.value.replace(scale > 1 ? /[^\d.,]/g : /[^\d]/g, ''); if (scale === 1) v = v ? num(Number(v)) : ''; set(v); const n = Math.round(parseNum(v) * scale); last.current = n; onChange(n) }} onBlur={() => set(show(last.current))} />
    {suffix && <span className="mut" style={{ position: 'absolute', right: 12, top: 10 }}>{suffix}</span>}</div>
}
export const Money = (p: Omit<Parameters<typeof Num>[0], 'scale' | 'prefix'>) => <Num {...p} prefix="Rp" />
export const Qty = (p: Omit<Parameters<typeof Num>[0], 'scale'>) => <Num {...p} scale={1000} />
export const Pct = (p: Omit<Parameters<typeof Num>[0], 'scale'>) => <Num {...p} scale={100} suffix="%" />
export function Sel({ value, onChange, options, empty, ...p }: { value: any; onChange: (v: string) => void; options: ([string, string] | { id: string; name: string })[]; empty?: string } & Omit<React.SelectHTMLAttributes<HTMLSelectElement>, 'value' | 'onChange'>) {
  return <select className="inp" {...p} value={value ?? ''} onChange={e => onChange(e.target.value)}>{empty !== undefined && <option value="">{empty}</option>}{options.map(o => Array.isArray(o) ? <option key={o[0]} value={o[0]}>{o[1]}</option> : <option key={o.id} value={o.id}>{o.name}</option>)}</select>
}
export const Tgl = ({ value, onChange, label, hint, disabled }: { value: boolean | undefined | null; onChange: (v: boolean) => void; label: ReactNode; hint?: ReactNode; disabled?: boolean }) => <label className="tgl"><input type="checkbox" role="switch" checked={!!value} disabled={disabled} onChange={e => onChange(e.target.checked)} /><span>{label}{hint && <small>{hint}</small>}</span></label>
export const Tag = ({ k, children }: { k?: 'ok' | 'bad' | 'warn' | 'info'; children: ReactNode }) => <span className={cx('tag', k)}>{children}</span>
export const Tabs = ({ items, value, onChange }: { items: [string, ReactNode][]; value: string; onChange: (v: string) => void }) => <div className="tabs" role="tablist">{items.map(([k, l]) => <button key={k} role="tab" aria-selected={k === value} className={cx(k === value && 'on')} onClick={() => onChange(k)}>{l}</button>)}</div>
export const Multi = ({ options, value, onChange }: { options: { id: string; name: string }[]; value: string[] | null | undefined; onChange: (v: string[]) => void }) => <div className="row wrap" role="group">{options.map(o => { const on = (value ?? []).includes(o.id); return <button type="button" key={o.id} aria-pressed={on} className={cx('chip', on && 'on')} onClick={() => onChange(on ? (value ?? []).filter(x => x !== o.id) : [...(value ?? []), o.id])}>{o.name}</button> })}</div>
export const Empty = ({ title, children }: { title: string; children?: ReactNode }) => <div className="empty"><b>{title}</b>{children}</div>
export const Page = ({ title, actions, children }: { title: ReactNode; actions?: ReactNode; children: ReactNode }) => <div className="page"><div className="phead"><h1>{title}</h1>{actions}</div>{children}</div>
/** Tombol yang terkunci selama pekerjaannya berjalan, supaya tidak tertekan dua kali. */
export function Act({ onClick, className = 'btn', children, disabled, ...p }: { onClick: () => unknown } & Omit<React.ButtonHTMLAttributes<HTMLButtonElement>, 'onClick'>) {
  const [busy, set] = useState(false)
  const alive = useRef(true)
  useEffect(() => { alive.current = true; return () => { alive.current = false } }, [])
  return <button type="button" {...p} className={className} disabled={disabled || busy} aria-busy={busy} onClick={async () => { set(true); try { await onClick() } catch (e) { fail(e) } finally { if (alive.current) set(false) } }}>{children}</button>
}

// ---------- data
export function useLoad<T>(fn: () => Promise<T>, deps: any[]): { data: T | undefined; error: string | null; reload: () => void; loading: boolean; set: (v: T) => void } {
  const [st, set] = useState<{ data?: T; error: string | null; loading: boolean }>({ error: null, loading: true })
  const n = useRef(0)
  const reload = useCallback(() => { const k = ++n.current; set(s => ({ ...s, loading: true, error: null })); fn().then(data => { if (k === n.current) set({ data, error: null, loading: false }) }, e => { if (k === n.current) set(s => ({ ...s, error: e instanceof ApiError ? e.message : String(e), loading: false })) }) }, deps)
  useEffect(reload, [reload])
  return { data: st.data, error: st.error, loading: st.loading, reload, set: v => set({ data: v, error: null, loading: false }) }
}
export const Load = ({ q, children }: { q: { data: any; error: string | null; reload: () => void }; children: ReactNode }) => q.error && !q.data ? <Empty title="Belum bisa dimuat"><span>{q.error}</span><button className="btn" onClick={q.reload}>Coba lagi</button></Empty> : q.data === undefined ? <Empty title="Memuat..." /> : <>{children}</>
export interface Colm<T> { h: string; v: (r: T) => ReactNode; r?: boolean; x?: (r: T) => string | number | null | undefined; hide?: boolean }
export function Tbl<T extends Record<string, any>>({ rows, cols, onRow, empty = 'Belum ada data', name, max = 300 }: { rows: T[]; cols: Colm<T>[]; onRow?: (r: T) => void; empty?: string; name?: string; max?: number }) {
  if (!rows.length) return <div className="card"><Empty title={empty} /></div>
  return <div className="card p0">{name && <div className="row end" style={{ padding: '8px 10px 0' }}><button className="btn sm gh" onClick={() => exportXlsx(name, cols, rows)}>Ekspor Excel</button></div>}<div className="tw"><table className="t"><thead><tr>{cols.map((c, i) => <th key={i} className={cx(c.r && 'r', c.hide && 'hide-s')}>{c.h}</th>)}</tr></thead>
    <tbody>{rows.slice(0, max).map((r, i) => <tr key={r.id ?? i} className={cx(onRow && 'k')} onClick={onRow ? () => onRow(r) : undefined} tabIndex={onRow ? 0 : undefined} onKeyDown={onRow ? e => { if (e.key === 'Enter') onRow(r) } : undefined}>{cols.map((c, j) => <td key={j} className={cx(c.r && 'r nw', c.hide && 'hide-s')}>{c.v(r)}</td>)}</tr>)}</tbody></table></div>{rows.length > max && <p className="mut sm" style={{ padding: 12 }}>Menampilkan {max} dari {rows.length}. Pakai pencarian atau ekspor untuk melihat semuanya.</p>}</div>
}
export async function exportXlsx<T>(name: string, cols: Colm<T>[], rows: T[]) {
  const write = (await import('write-excel-file/browser')).default
  const cell = (v: any) => typeof v === 'number' ? { value: v, type: Number } : { value: v == null ? '' : String(v), type: String }
  const c = cols.filter(x => x.h)
  await (write as any)([c.map(x => ({ value: tr(x.h), fontWeight: 'bold' })), ...rows.map(r => c.map(x => { const v = x.x ? x.x(r) : x.v(r); return cell(typeof v === 'object' ? '' : v) }))], { columns: c.map(() => ({ width: 18 })) }).toFile(`${name}.xlsx`)
}
/** Grafik batang satu seri dengan keterangan saat ditunjuk. */
export function Bars({ data, h = 150, fmt = num, labelEvery = 1 }: { data: { l: string; v: number; faint?: boolean; tip?: string }[]; h?: number; fmt?: (n: number) => string; labelEvery?: number }) {
  const W = 640, max = Math.max(1, ...data.map(d => d.v)), bw = W / Math.max(1, data.length)
  const top = data.reduce((a, d, i) => (d.v > (data[a]?.v ?? 0) ? i : a), 0)
  return <svg className="chart" viewBox={`0 0 ${W} ${h + 34}`} role="img" aria-label={data.map(d => `${d.l}: ${fmt(d.v)}`).join(', ')}><line x1="0" x2={W} y1={h + 14} y2={h + 14} stroke="var(--line)" />
    {data.map((d, i) => { const y = Math.max(d.v > 0 ? 2 : 0, (d.v / max) * (h - 6)); return <g key={i}><rect className={cx('bar', d.faint && 'p')} x={i * bw + bw * 0.14} width={bw * 0.72} y={h + 14 - y} height={y} rx={Math.min(4, bw / 5)}><title>{d.tip ?? `${d.l}: ${fmt(d.v)}`}</title></rect>{i % labelEvery === 0 && <text x={i * bw + bw / 2} y={h + 29} textAnchor="middle">{d.l}</text>}{i === top && d.v > 0 && <text x={Math.min(W - 40, Math.max(40, i * bw + bw / 2))} y={h + 8 - y} textAnchor="middle" style={{ fill: 'var(--ink)' }}>{fmt(d.v)}</text>}</g> })}</svg>
}
export function PinPad({ onPin, busy, error }: { onPin: (p: string) => void; busy?: boolean; error?: number }) {
  const [p, set] = useState('')
  const push = (d: string) => set(x => { if (busy) return x; const n = d === '<' ? x.slice(0, -1) : (x + d).slice(0, 6); return n })
  useEffect(() => { if (p.length === 6) { onPin(p); set('') } }, [p])
  useEffect(() => { const k = (e: KeyboardEvent) => { if ((e.target as HTMLElement).tagName === 'INPUT') return; if (/^\d$/.test(e.key)) push(e.key); else if (e.key === 'Backspace') push('<') }; addEventListener('keydown', k); return () => removeEventListener('keydown', k) }, [busy])
  return <div className="col"><div className={cx('dots', !!error && 'shake')} key={error} aria-label={`${p.length} dari 6 angka terisi`}>{[0, 1, 2, 3, 4, 5].map(i => <i key={i} className={cx((busy || i < p.length) && 'on')} />)}</div>
    <div className="keys">{['1', '2', '3', '4', '5', '6', '7', '8', '9', '', '0', '<'].map((k, i) => k ? <button key={i} type="button" onClick={() => push(k)} aria-label={k === '<' ? 'Hapus' : k}>{k === '<' ? '⌫' : k}</button> : <span key={i} />)}</div></div>
}
