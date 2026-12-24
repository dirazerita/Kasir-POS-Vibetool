import { useState } from 'react'
import { call, get, post } from '../lib/api'
import { useSession } from '../lib/session'
import type { Order } from '../lib/types'
import { rp } from '../lib/util'
import { Act, ask, confirmBox, F, Modal, Sel, Tag, Text, toast, useLoad } from './kit'

const DONE = ['cancelled', 'rejected', 'courier_not_found', 'gagal']
/** Resi dan kurir untuk satu pesanan. */
export function Shipping({ o, phone }: { o: Order; phone?: string | null }) {
  const s = useSession(), l = useLoad(() => get<any[]>(`/orders/${o.id}/kiriman`), [o.id]), live = l.data?.find(x => !DONE.includes(x.status)), prov = s.settings?.courier_provider
  if (o._local || !l.data || (!l.data.length && !o.meta?.alamat && o.channel !== 'delivery')) return null
  const open = async () => { if (await ask<boolean>(d => <Send o={o} phone={phone} prov={prov} done={d} />)) l.reload() }
  return <div className="card col" style={{ gap: 8 }}><div className="row sb"><b>Pengiriman</b>{!live && <Act className="btn sm" onClick={open}>Kirim lewat kurir</Act>}</div>
    {l.data.map(x => <div key={x.id} className="row sb wrap"><span>{x.name} {x.price ? <small className="mut">{rp(x.price)}</small> : null}<br />{x.waybill ? <b>{x.waybill}</b> : <small className="mut">nomor resi belum terbit</small>}</span><span className="row"><Tag k={x.status === 'delivered' ? 'ok' : DONE.includes(x.status) ? 'bad' : 'info'}>{x.label}</Tag>{x.link && <a className="btn sm" href={x.link} target="_blank" rel="noreferrer">Lacak</a>}{x.id === live?.id && x.status !== 'delivered' && <Act className="btn sm dng" onClick={async () => { if (!(await confirmBox('Batalkan kiriman ini?', x.provider === 'biteship' ? 'Kurir yang sudah menjemput biasanya tidak bisa dibatalkan, dan bisa ada biaya dari Biteship.' : 'Resi ini dilepas dari pesanan.', 'Batalkan', true))) return; await post(`/kiriman/${x.id}/batal`, {}); l.reload() }}>Batalkan</Act>}</span></div>)}
  </div>
}
function Send({ o, phone, prov, done }: { o: Order; phone?: string | null; prov: any; done: (v: boolean | null) => void }) {
  const [own, so] = useState(!prov), [v, sv] = useState<any>({ postal: o.meta?.kodepos ?? '', courier: o.meta?.kurir && String(o.meta.kurir).includes(':') ? o.meta.kurir : '', name: o.guest_name ?? '', phone: phone ?? o.guest_phone ?? '', address: o.meta?.alamat ?? '', note: '' }), set = (p: any) => sv((x: any) => ({ ...x, ...p })), [r, sr] = useState<any[] | null>(null)
  const pick = r?.find(x => x.id === v.courier)
  const go = async () => {
    if (own) await post(`/orders/${o.id}/kiriman`, { manual: v.manual, waybill: v.waybill })
    else { if (!(await confirmBox('Pesan kurir sekarang?', `${pick.name}, ${rp(pick.price)}. ${prov === 'demo' ? 'Ini simulasi, tidak ada kurir yang datang.' : 'Biaya ini langsung dipotong dari saldo Biteship Anda dan kurir akan datang menjemput.'}`, 'Pesan kurir'))) return; await call('POST', `/orders/${o.id}/kiriman`, { ...v, confirm: true }, 'user', 60000) }
    toast('Kiriman tercatat'); done(true)
  }
  return <Modal title={`Kirim ${o.no}`} size={2} onClose={() => done(null)} footer={<Act className="btn pri" disabled={own ? !v.manual || !v.waybill : !pick || !v.name || !v.phone || (v.address ?? '').length < 10} onClick={go}>{own ? 'Simpan resi' : pick ? `Pesan ${pick.name}` : 'Pilih kurir'}</Act>}>
    {prov && <div className="row wrap"><button className={own ? 'chip' : 'chip on'} onClick={() => so(false)}>Pesan kurir dari sini</button><button className={own ? 'chip on' : 'chip'} onClick={() => so(true)}>Sudah punya resi</button></div>}
    {own ? <div className="grid2"><F label="Nama kurir"><Text value={v.manual} onChange={x => set({ manual: x })} placeholder="JNE, ojek, kurir toko" /></F><F label="Nomor resi"><Text value={v.waybill} onChange={x => set({ waybill: x })} /></F></div>
      : <div className="grid2"><F label="Nama penerima"><Text value={v.name} onChange={x => set({ name: x })} /></F><F label="Nomor HP"><Text inputMode="tel" value={v.phone} onChange={x => set({ phone: x })} /></F><F label="Alamat lengkap" full><textarea className="inp" value={v.address} onChange={e => set({ address: e.target.value })} /></F><F label="Kode pos tujuan"><div className="row"><Text inputMode="numeric" maxLength={5} value={v.postal} onChange={x => { set({ postal: x }); sr(null) }} /><Act className="btn" disabled={!/^\d{5}$/.test(v.postal)} onClick={async () => sr(await post(`/orders/${o.id}/ongkir`, { postal: v.postal }))}>Cek ongkir</Act></div></F><F label="Catatan untuk kurir"><Text value={v.note} onChange={x => set({ note: x })} /></F>
        {r && <F label="Kurir" full><Sel value={v.courier} onChange={x => set({ courier: x })} empty="Pilih..." options={r.map(x => [x.id, `${x.name}, ${rp(x.price)}${x.duration ? `, ${x.duration}` : ''}`] as [string, string])} /></F>}
        {r && pick && o.delivery_fee !== pick.price && <p className="mut sm full">Pembeli membayar ongkir {rp(o.delivery_fee)}, biaya kurirnya {rp(pick.price)}.</p>}</div>}
  </Modal>
}
