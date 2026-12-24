import { useLiveQuery } from 'dexie-react-hooks'
import { useState } from 'react'
import { db } from '../lib/db'
import { approveBy, can, session } from '../lib/session'
import { ask, Modal, PinPad } from './kit'

export type Approval = { user_id: string; action: string; proof: string }
/** Minta persetujuan atasan bila pelaku tidak punya haknya. [] = tidak perlu, null = batal. */
export async function approval(perm: string, action: string, subject: string, detail: string, why: string): Promise<Approval[] | null> {
  if (can(perm)) return []
  const a = await ask<Approval>(done => <Box perm={perm} why={why} run={(u, p) => approveBy(u, p, action, subject, detail)} done={done} />)
  return a ? [a] : null
}
function Box({ perm, why, run, done }: { perm: string; why: string; run: (u: any, pin: string) => Promise<Approval | null>; done: (a: Approval | null) => void }) {
  const list = useLiveQuery(async () => { const roles = new Map((await db.roles.toArray()).map(r => [r.id, r])); const o = session.get().me?.device?.outlet_id; return (await db.users.toArray()).filter(u => u.active && u.pin_check && roles.get(u.role_id)?.permissions.includes(perm) && (!u.outlet_ids?.length || (o && u.outlet_ids.includes(o)))) }, [perm])
  const [who, setWho] = useState<any>(null), [busy, setBusy] = useState(false), [err, setErr] = useState(0)
  const w = who ?? (list?.length === 1 ? list[0] : null)
  return <Modal title="Perlu persetujuan" onClose={() => done(null)}>
    <p>{why}</p>
    {!w ? <div className="who">{list?.map(u => <button key={u.id} onClick={() => setWho(u)}><span className="av">{u.name[0]}</span>{u.name}</button>)}{list && !list.length && <p className="mut">Belum ada orang dengan hak ini di outlet ini.</p>}</div>
      : <><p className="c b">PIN {w.name}</p><PinPad busy={busy} error={err} onPin={async p => { setBusy(true); const r = await run(w, p); setBusy(false); r ? done(r) : setErr(e => e + 1) }} />{err > 0 && <p className="c bad" role="alert">PIN salah</p>}</>}
  </Modal>
}
