import { scaleCfg, simulate, useScale, type Reading } from '../lib/scale'
import { num } from '../lib/util'
import { Num, Tag } from './kit'
import { useEffect } from 'react'

/** Bacaan timbangan yang sedang berjalan. */
export function ScaleLive({ tare, onTare, onRead }: { tare: number; onTare?: (g: number) => void; onRead?: (r: Reading | null) => void }) {
  const { r, err } = useScale(true), c = scaleCfg()
  useEffect(() => onRead?.(r), [r])
  return <div className="card c col"><p className="big" style={{ fontSize: 44 }}>{r?.over ? 'Terlalu berat' : r ? `${num((r.g - tare) / 1000)} kg` : '...'}</p><p className={err ? 'bad' : 'mut'}>{err || (!r ? 'Menunggu timbangan' : r.over ? 'Kurangi barangnya' : r.stable ? 'Stabil' : 'Masih bergerak')}</p>{tare > 0 && <p className="mut sm">Wadah {num(tare / 1000)} kg sudah dikurangi</p>}
    <div className="row" style={{ justifyContent: 'center' }}>{onTare && <><button className="btn sm" disabled={!r?.stable || r.g <= 0} onClick={() => onTare(r!.g)}>Nolkan wadah</button>{tare > 0 && <button className="btn sm gh" onClick={() => onTare(0)}>Batal nolkan</button>}</>}</div>
    {c?.via === 'simulasi' && <><Tag k="warn">Simulasi, bukan timbangan sungguhan</Tag><div style={{ width: 180, margin: '0 auto' }}><Num scale={1000} suffix="kg" value={r?.g ?? 0} onChange={g => simulate(g)} aria-label="Berat simulasi" /></div></>}</div>
}
