/** Baca baris dari berkas Excel atau CSV. Baris pertama adalah judul kolom. */
export async function readSheet(f: File): Promise<Record<string, any>[]> {
  let rows: any[][]
  if (/\.(csv|txt)$/i.test(f.name)) rows = parseCsv(await f.text())
  else { const read = (await import('read-excel-file/browser')).default as any; const r = await read(f); rows = Array.isArray(r) && r[0]?.data ? r[0].data : r }
  const head = (rows.shift() ?? []).map(h => String(h ?? '').trim())
  return rows.filter(r => r.some(c => c !== null && c !== '')).map(r => Object.fromEntries(head.map((h, i) => [h, r[i] ?? null])))
}
export function parseCsv(t: string): string[][] {
  t = t.replace(/^\uFEFF/, '')
  const first = t.split('\n')[0], sep = [';', '\t', ','].sort((a, b) => first.split(b).length - first.split(a).length)[0]
  const out: string[][] = [[]]
  let q = false, c = ''
  for (let i = 0; i < t.length; i++) {
    const x = t[i]
    if (q) { if (x === '"' && t[i + 1] === '"') { c += '"'; i++ } else if (x === '"') q = false; else c += x }
    else if (x === '"') q = true
    else if (x === sep) { out[out.length - 1].push(c); c = '' }
    else if (x === '\n') { out[out.length - 1].push(c.replace(/\r$/, '')); c = ''; out.push([]) }
    else c += x
  }
  out[out.length - 1].push(c)
  return out.filter(r => r.some(x => x.trim()))
}
/** Angka gaya Indonesia (12.500,50) maupun gaya Inggris (12,500.50). */
export function anyNum(v: any): number | null {
  if (typeof v === 'number') return v
  let s = String(v ?? '').replace(/[^\d.,-]/g, '')
  if (!s) return null
  const d = s.lastIndexOf('.'), k = s.lastIndexOf(',')
  if (d >= 0 && k >= 0) s = d > k ? s.replace(/,/g, '') : s.replace(/\./g, '').replace(',', '.')
  else if (k >= 0) s = /,\d{3}(,|$)/.test(s) ? s.replace(/,/g, '') : s.replace(',', '.')
  else if (d >= 0) s = /^-?\d{1,3}(\.\d{3})+$/.test(s) ? s.replace(/\./g, '') : s
  const n = Number(s)
  return Number.isFinite(n) ? n : null
}
/** Tanggal dari Excel (Date), 24/12/2026, 24-12-2026, atau 2026-12-24. */
export function anyDate(v: any, year = new Date().getFullYear()): string | null {
  if (v instanceof Date) return v.toISOString().slice(0, 10)
  const s = String(v ?? '').trim()
  let m = s.match(/^(\d{4})-(\d\d?)-(\d\d?)/)
  if (m) return `${m[1]}-${m[2].padStart(2, '0')}-${m[3].padStart(2, '0')}`
  m = s.match(/^(\d\d?)[/.-](\d\d?)(?:[/.-](\d{2,4}))?/)
  return m ? `${m[3] ? (m[3].length === 2 ? '20' + m[3] : m[3]) : year}-${m[2].padStart(2, '0')}-${m[1].padStart(2, '0')}` : null
}
