import { useEffect, useState } from 'react'
import { call } from '../lib/api'
import { db } from '../lib/db'
import { useSession } from '../lib/session'
import { syncNow } from '../lib/sync'
import type { Order, Product } from '../lib/types'
import { rp } from '../lib/util'
import { Act, ask, F, Modal, Tag, Text } from './kit'

/** Produk pulsa dan tagihan yang dibelikan otomatis ke penyedia. */
export const autoPpob = (p: Pick<Product, 'type' | 'ppob_sku'> | undefined, provider: string | null | undefined) => p?.type === 'ppob' && !!p.ppob_sku && !!provider
export interface PpobPick { price?: number; meta: { customer_no: string; customer_name?: string; ppob_ref?: string; ppob: true } }
export const askPpob = (p: Product, name: string) => ask<PpobPick>(done => <Box p={p} name={name} done={done} />)
function Box({ p, name, done }: { p: Product; name: string; done: (v: PpobPick | null) => void }) {
  const [no, sn] = useState(''), [r, sr] = useState<any>(null), bill = p.ppob_kind === 'pascabayar', pln = (p.ppob_sku ?? '').toLowerCase().startsWith('pln'), ok = no.replace(/[^\w.@|-]/g, '').length >= 4
  const check = async () => sr(await call('POST', '/ppob/cek', { product_id: p.id, customer_no: no }, 'device'))
  const take = () => done({ price: bill ? r.price : undefined, meta: { ppob: true, customer_no: r?.customer_no ?? no.replace(/[^\w.@|-]/g, ''), ...(r?.name ? { customer_name: r.name } : {}), ...(bill ? { ppob_ref: r.ref } : {}) } })
  return <Modal title={name} onClose={() => done(null)} footer={bill && !r ? <Act className="btn pri lg w" disabled={!ok} onClick={check}>Cek tagihan</Act> : <button className="btn pri lg w" disabled={!ok} onClick={take}>{bill ? `Masukkan tagihan ${rp(r.price)}` : 'Masukkan ke keranjang'}</button>}>
    <F label={bill || pln ? 'Nomor pelanggan' : 'Nomor tujuan'} hint="Bacakan ulang nomornya ke pelanggan. Pembelian yang sudah terkirim tidak bisa dibatalkan."><Text inputMode="tel" autoFocus value={no} onChange={v => { sn(v); sr(null) }} /></F>
    {pln && !bill && <Act className="btn" disabled={!ok} onClick={check}>Cek nama pelanggan</Act>}
    {r && <div className="card col" style={{ gap: 4 }}><b>{r.name ?? 'Nama tidak diberikan penyedia'}</b>{bill && <><div className="row sb"><span>Tagihan</span><span>{rp(r.bill)}</span></div><div className="row sb"><span>Biaya layanan</span><span>{rp(r.price - r.bill)}</span></div></>}</div>}
  </Modal>
}
const K: Record<string, 'ok' | 'bad' | 'warn'> = { sukses: 'ok', gagal: 'bad' }
/** Status pembelian ke penyedia. Meminta server menjalankannya, lalu bertanya sampai ada kepastian. */
export function PpobStatus({ o, onDone }: { o: Order; onDone?: (r: any[]) => void }) {
  const on = useSession().online, mine = o.items.filter(l => !l.voided && l.meta?.ppob), [l, s] = useState<any[] | null>(null), go = async () => {
    // Penjualan yang belum sampai di server belum punya pembelian.
    if (!(await db.orders.get(o.id))?.token && o._local) return
    const r = await call<any[]>('POST', `/ppob/jalan/${o.id}`, {}, 'device'); s(r)
    if (r.length && r.every(x => ['sukses', 'gagal'].includes(x.status))) { syncNow(); onDone?.(r) }
  }
  const wait = !l || l.some(x => !['sukses', 'gagal'].includes(x.status))
  useEffect(() => { if (!mine.length || o.status !== 'selesai') return; go().catch(() => {}); const t = setInterval(() => go().catch(() => {}), 5000); if (!wait) clearInterval(t); return () => clearInterval(t) }, [o.id, wait])
  if (!mine.length || o.status !== 'selesai') return null
  return <div className="card col" style={{ gap: 8 }}><b>Pulsa dan tagihan</b>{mine.map(x => { const t = l?.find(y => y.order_item_id === x.id), sn = t?.sn ?? x.meta?.sn; return <div key={x.id} className="row sb wrap"><span>{x.name}<br /><small className="mut">{x.meta?.customer_no}{x.meta?.customer_name ? `, ${x.meta.customer_name}` : ''}</small>{sn && <><br /><b style={{ wordBreak: 'break-all' }}>{sn}</b></>}</span><Tag k={K[t?.status] ?? 'warn'}>{t?.status === 'sukses' ? 'Berhasil' : t?.status === 'gagal' ? 'Gagal' : on ? 'Diproses' : 'Menunggu internet'}</Tag>{t?.status === 'gagal' && <small className="bad w">{t.message}. Kembalikan uangnya lewat Riwayat, tombol Retur.</small>}</div> })}
    {wait && <small className="mut">Boleh ditutup. Server terus menanyakan ke penyedia, dan hasilnya ada di Riwayat.</small>}</div>
}
