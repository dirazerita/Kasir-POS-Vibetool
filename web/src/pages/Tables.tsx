import { useLiveQuery } from 'dexie-react-hooks'
import { useEffect, useState } from 'react'
import { useLocation } from 'wouter'
import { post, put, del } from '../lib/api'
import { db } from '../lib/db'
import { deposits, live, saveOpen, toDraft } from '../lib/pos'
import { cart } from '../lib/posstore'
import { can, outletId, useSession } from '../lib/session'
import { setPoll, syncNow } from '../lib/sync'
import type { Order } from '../lib/types'
import { cx, esc, now, rp } from '../lib/util'
import { Act, ask, Empty, F, Modal, Page, Sel, Tabs, Text, toast } from '../ui/kit'
import { Qr } from './PayBox'
import { fail } from '../ui/kit'

export function Tables() {
  const tables = useLiveQuery(() => db.dining_tables.toArray(), []), open = useLiveQuery(() => db.orders.where('status').equals('buka').filter(o => !!o.table_id && o.kind === 'jual').toArray(), []), bookings = useLiveQuery(async () => (await db.bookings.toArray()).filter(b => b.kind === 'meja' && b.table_id && ['baru', 'dikonfirmasi'].includes(b.status) && Math.abs(Date.parse(b.starts_at) - now()) < 90 * 6e4), [])
  const [area, setArea] = useState(''), [edit, setEdit] = useState(false), [pick, setPick] = useState<any>(null), [move, setMove] = useState<Order | null>(null), [, go] = useLocation(), [, tick] = useState(0), s = useSession()
  useEffect(() => { setPoll(5000); const t = setInterval(() => tick(x => x + 1), 30000); return () => { setPoll(15000); clearInterval(t) } }, [])
  const areas = [...new Set((tables ?? []).map(t => t.area))], a = areas.includes(area) ? area : areas[0] ?? 'Utama', by = new Map<string, Order[]>()
  for (const o of open ?? []) by.set(o.table_id!, [...(by.get(o.table_id!) ?? []), o])
  const start = (t: any, o?: Order) => { if (o) cart.open(o); else { cart.reset('dinein'); const d = cart.get()!; d.table_id = t.id; cart.set(d) } go('/') }
  const tap = async (t: any) => {
    if (edit) return setPick(t)
    const os = by.get(t.id) ?? []
    if (move) {
      const target = os[0]
      if (target && target.id !== move.id && deposits(move) > 0) throw new Error('Bill ini sudah ada pembayarannya, jadi tidak bisa digabung. Selesaikan dulu, atau gabungkan bill lain ke meja ini.')
      if (target && target.id !== move.id) { // gabung bill: barang pindah ke bill di meja tujuan
        const d = toDraft(target), m = toDraft(move), { uid } = await import('../lib/util')
        for (const l of live(m)) { d.items.push({ ...JSON.parse(JSON.stringify(l)), id: uid(), line_rev: Date.now(), sort: d.items.length }); l.voided = true; l.line_rev = Date.now() + 1; l.meta = { ...l.meta, moved_to: d.id } }
        await saveOpen(d); m.meta = { ...m.meta, gabung_ke: d.no }; await saveOpen(m)
        const { enqueue } = await import('../lib/sync')
        await enqueue('order.cancel', { order_id: move.id, reason: `Digabung ke ${d.no}` }, { order_id: move.id, label: `Gabung ${move.no}` }, async () => { await db.orders.update(move.id, { status: 'batal' } as any) })
        toast(`Digabung ke meja ${t.name}`)
      } else { const d = toDraft(move); d.table_id = t.id; await saveOpen(d); toast(`Pindah ke meja ${t.name}`) }
      return setMove(null)
    }
    if (!os.length) return start(t)
    setPick({ ...t, os })
  }
  const save = async (t: any) => { t.id ? await put(`/r/dining_tables/${t.id}`, t) : await post('/r/dining_tables', { ...t, outlet_id: outletId() }); await syncNow(); setPick(null) }
  return <Page title="Meja" actions={<>{move && <span className="tag info">Pilih meja tujuan untuk {move.no}</span>}{move && <button className="btn" onClick={() => setMove(null)}>Batal pindah</button>}{can('pengaturan', 'produk.ubah') && s.online && <button className={cx('btn', edit && 'pri')} onClick={() => setEdit(!edit)}>{edit ? 'Selesai mengatur' : 'Atur denah'}</button>}{edit && <button className="btn acc" onClick={() => setPick({ area: a, name: '', seats: 4, shape: 'kotak', x: 20, y: 20 })}>Tambah meja</button>}</>}>
    {areas.length > 1 && <Tabs value={a} onChange={setArea} items={areas.map(x => [x, x])} />}
    {tables && !tables.length ? <div className="card"><Empty title="Belum ada meja"><span>Tekan Atur denah, lalu tambahkan meja pertama.</span></Empty></div> :
      <div className="floor" style={{ height: Math.max(440, ...(tables ?? []).filter(t => t.area === a).map(t => t.y + 130)) }}>{tables?.filter(t => t.area === a).map(t => { const os = by.get(t.id) ?? [], o = os[0], min = o ? Math.floor((now() - Date.parse(o.opened_at)) / 6e4) : 0, ready = os.some(x => live(x).some(l => l.kitchen === 'siap')), late = t.time_limit_min > 0 && min > t.time_limit_min, bk = bookings?.find(b => b.table_id === t.id)
        return <button key={t.id} className={cx('tb', t.shape, o && 'isi', ready && 'siap', late && 'telat')} style={{ left: t.x, top: t.y }} onClick={() => tap(t).catch(fail)} draggable={edit} onDragEnd={e => { const r = e.currentTarget.parentElement!; const b = r.getBoundingClientRect(); const x = Math.max(0, Math.round((e.clientX - b.left + r.scrollLeft - 64) / 20) * 20), y = Math.max(0, Math.round((e.clientY - b.top + r.scrollTop - 52) / 20) * 20); if (edit) put(`/r/dining_tables/${t.id}`, { x, y }).then(syncNow).catch(fail) }}>
          <b>{t.name}</b>{o ? <><span>{rp(os.reduce((a, x) => a + x.total, 0))}</span><span>{ready ? 'Siap diantar' : `${min} menit${os.length > 1 ? `, ${os.length} bill` : ''}`}</span></> : <span>{bk ? `Dipesan ${bk.name.split(' ')[0]}` : `${t.seats} kursi`}</span>}</button> })}</div>}
    {pick && !edit && <Modal title={`Meja ${pick.name}`} onClose={() => setPick(null)}>{pick.os.map((o: Order) => <div key={o.id} className="card col" style={{ gap: 8 }}><div className="row sb"><b>{o.guest_name ?? o.no}</b><b>{rp(o.total)}</b></div><p className="sm mut">{live(o).map(l => l.name).join(', ')}</p><div className="row wrap"><button className="btn pri sm" onClick={() => start(pick, o)}>Buka</button><button className="btn sm" onClick={() => { setMove(o); setPick(null) }}>Pindah / gabung</button>{live(o).some(l => l.kitchen === 'siap') && <Act className="btn acc sm" onClick={async () => { const { enqueue } = await import('../lib/sync'); const ids = live(o).filter(l => l.kitchen === 'siap').map(l => l.id); await enqueue('order.status', { order_id: o.id, line_ids: ids, status: 'saji' }, { order_id: o.id, label: `Saji ${o.no}` }, async () => { await db.orders.update(o.id, { items: o.items.map(l => (ids.includes(l.id) ? { ...l, kitchen: 'saji' } : l)) } as any) }); setPick(null) }}>Sudah diantar</Act>}</div></div>)}<button className="btn" onClick={() => start(pick)}>Bill baru di meja ini</button></Modal>}
    {pick && edit && <TableForm t={pick} onClose={() => setPick(null)} save={save} remove={async () => { await del(`/r/dining_tables/${pick.id}`); await syncNow(); setPick(null) }} />}
  </Page>
}
function TableForm({ t, onClose, save, remove }: { t: any; onClose: () => void; save: (t: any) => Promise<void>; remove: () => Promise<void> }) {
  const [f, s] = useState(t), u = (k: string) => (v: any) => s({ ...f, [k]: v }), url = t.qr_token ? `${location.origin}/m/${t.qr_token}` : ''
  return <Modal title={t.id ? `Meja ${t.name}` : 'Meja baru'} onClose={onClose} footer={<>{t.id && <Act className="btn dng" onClick={remove}>Hapus</Act>}<span className="grow" /><Act className="btn pri" onClick={() => save({ ...f, seats: Number(f.seats), time_limit_min: Number(f.time_limit_min) || 0 })}>Simpan</Act></>}>
    <div className="grid2 k"><F label="Nama"><Text value={f.name} onChange={u('name')} autoFocus /></F><F label="Area"><Text value={f.area} onChange={u('area')} /></F><F label="Kursi"><Text inputMode="numeric" value={String(f.seats)} onChange={u('seats')} /></F><F label="Bentuk"><Sel value={f.shape} onChange={u('shape')} options={[['kotak', 'Kotak'], ['bulat', 'Bulat']]} /></F><F label="Batas waktu (menit)" hint="Untuk makan sepuasnya. 0 = tanpa batas" full><Text inputMode="numeric" value={String(f.time_limit_min ?? 0)} onChange={u('time_limit_min')} /></F></div>
    {url && <div className="c col"><Qr v={url} size={170} /><p className="xs mut">Pelanggan scan ini untuk pesan sendiri. Nyalakan dulu di Pengaturan, Online.</p><button className="btn" onClick={async () => { const { printHtml } = await import('../lib/printer'); await printHtml(`<div style="font-family:sans-serif;text-align:center;padding:30px"><h1 style="font-size:44px;margin:0">Meja ${esc(t.name)}</h1><img data-qr="${url}" width="300"><p style="font-size:20px">Scan untuk melihat menu dan memesan</p></div>`) }}>Cetak QR meja</button></div>}
  </Modal>
}
export { ask }
