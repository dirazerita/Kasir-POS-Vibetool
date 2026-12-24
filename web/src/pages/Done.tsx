import { useEffect, useState } from 'react'
import { printOrder, receiptRows, waText } from '../lib/output'
import { html, printSystem, printers } from '../lib/printer'
import { cetakDokumen } from '../lib/dokumen'
import { db } from '../lib/db'
import type { Order } from '../lib/types'
import { rp, waLink } from '../lib/util'
import { Act, F, Modal, Text, toast } from '../ui/kit'
import { fillQr } from '../lib/printer'
import type { Row } from '../lib/receipt'
import { PpobStatus } from '../ui/ppob'

export function Paper({ rows, width = 32 }: { rows: Row[]; width?: number }) { const [r, set] = useState<HTMLDivElement | null>(null); useEffect(() => { if (r) fillQr(r) }, [r, rows]); return <div className="paper" ref={set} dangerouslySetInnerHTML={{ __html: html(rows, width) }} /> }
function Share({ o }: { o: Order }) {
  const [ph, set] = useState(o.guest_phone ?? ''), [rows, setRows] = useState<Row[]>([]), [mail, setMail] = useState('')
  useEffect(() => { receiptRows(o).then(setRows); if (!o.guest_phone && o.customer_id) db.customers.get(o.customer_id).then(c => c?.phone && set(c.phone)); if (o.customer_id) db.customers.get(o.customer_id).then(c => setMail(c?.email ?? '')) }, [o.id, o.token])
  return <><div className="grid2 k"><Act className="btn lg" onClick={async () => { if (!(await printOrder(o))) await printSystem(rows) }}>Cetak struk</Act><Act className="btn lg" onClick={async () => { open(waLink(ph, await waText(o)), '_blank') }}>Kirim WhatsApp</Act></div>
    <F label="Nomor WhatsApp"><Text inputMode="tel" value={ph} onChange={set} placeholder="0812..." /></F><div className="row wrap"><Act className="btn sm" onClick={() => cetakDokumen(o)}>{o.kind === 'penawaran' ? 'Penawaran A4' : 'Faktur A4'}</Act><Act className="btn sm" onClick={() => cetakDokumen(o, true)}>Surat jalan</Act><Act className="btn sm" onClick={async () => { location.href = `mailto:${encodeURIComponent(mail)}?subject=${encodeURIComponent('Struk ' + o.no)}&body=${encodeURIComponent(await waText(o))}` }}>Kirim email</Act></div><details><summary className="mut sm">Lihat struk</summary><Paper rows={rows} /></details></>
}
export function DoneBox({ o, change, onClose }: { o: Order; change: number; onClose: () => void }) {
  const [cur, set] = useState(o)
  // Token struk baru ada setelah server menerima transaksinya.
  useEffect(() => { if (cur.token) return; const t = setInterval(async () => { const x = await db.orders.get(o.id); if (x?.token) { set(x); clearInterval(t) } }, 1500); return () => clearInterval(t) }, [cur.token])
  return <Modal title="Selesai" onClose={onClose} footer={<button className="btn acc lg w" autoFocus onClick={onClose}>Transaksi berikutnya</button>}>
    <div className="c">{change > 0 ? <><p className="mut">Kembalian</p><p className="big" style={{ fontSize: 40 }}>{rp(change)}</p><p className="mut">dari total {rp(o.total)}</p></> : <><p className="mut">Total dibayar</p><p className="big" style={{ fontSize: 34 }}>{rp(o.total)}</p></>}{o.queue_no && <p className="b">Antrean {o.queue_no}</p>}<p className="mut sm">{o.no}</p></div>
    <PpobStatus o={cur} onDone={r => {
      // Struk pulsa dan token baru lengkap setelah nomor serinya datang.
      const x = { ...cur, items: cur.items.map(l => { const t = r.find(y => y.order_item_id === l.id); return t?.sn ? { ...l, meta: { ...l.meta, sn: t.sn } } : l }) }; set(x)
      if (localStorage.getItem('cetak_otomatis') !== '0' && printers().some(p => p.receipt)) printOrder(x).catch(e => toast('Struk belum tercetak: ' + e.message, true))
    }} />
    <Share o={cur} />{!printers().some(p => p.receipt) && <p className="mut xs c">Belum ada printer struk. Atur di Pengaturan, Printer.</p>}
  </Modal>
}
export const ShareOrder = ({ o, onClose }: { o: Order; onClose: () => void }) => <Modal title={o.no} onClose={onClose} footer={<button className="btn pri" onClick={onClose}>Tutup</button>}><Share o={o} /></Modal>
export { toast }
