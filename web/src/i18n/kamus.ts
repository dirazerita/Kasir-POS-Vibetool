/**
 * Isi kamus, satu baris satu tulisan: "Indonesia=Inggris".
 * {} berarti isian yang ikut dibawa; {0} dan {1} dipakai bila urutannya berubah. Baris yang diawali ^ adalah pola biasa.
 */
export function kamus(raw: string) {
  const dict = new Map<string, string>(), pola: [RegExp, string][] = [], ingat = new Map<string, string | null>(), nama = new Set<string>()
  for (const l of raw.split('\n')) {
    const i = l.indexOf('=', 1)
    if (i < 0) continue
    const a = l.slice(0, i), b = l.slice(i + 1)
    if (a[0] === '^') pola.push([new RegExp(a), b])
    else if (a.includes('{}')) {
      let n = 0
      const re = a.split('{}').map(x => x.replace(/[.*+?^$()|[\]\\]/g, '\\$&')).join('([^]*?)')
      pola.push([new RegExp('^' + re + '$'), b.replace(/\{(\d*)\}/g, (_, d) => '$' + (d === '' ? ++n : Number(d) + 1))])
    } else dict.set(a, b)
  }
  // Yang tulisan tetapnya paling panjang dicoba lebih dulu.
  pola.sort((x, y) => y[0].source.length - x[0].source.length)
  const cari = (s: string, dalam = 0): string | null => {
    for (const [re, b] of pola) {
      const m = re.exec(s)
      if (m) return b.replace(/\$(\d+)/g, (_, d) => { const g = m[Number(d)] ?? ''; return dict.get(g) ?? dict.get(g.toLowerCase()) ?? dict.get(g.charAt(0).toUpperCase() + g.slice(1))?.toLowerCase() ?? (dalam < 1 && !nama.has(g) ? cari(g, 1) : null) ?? g })
    }
    return null
  }
  return {
    dict,
    tr(s: string): string {
      const t = s.trim()
      if (t.length < 2) return s
      let v = dict.get(t) ?? null
      if (v === null && !nama.has(t)) {
        const lama = ingat.get(t)
        if (lama !== undefined) v = lama
        else { v = cari(t); if (ingat.size > 4000) ingat.clear(); ingat.set(t, v) }
      }
      return v === null ? s : s.replace(t, () => v)
    },
    asli(x: unknown, dalam = 0): void {
      if (!x || typeof x !== 'object' || dalam > 6) return
      if (Array.isArray(x)) { for (const y of x) this.asli(y, dalam + 1); return }
      for (const [a, v] of Object.entries(x)) {
        if (typeof v !== 'string') this.asli(v, dalam + 1)
        else if (['name', 'variant_name', 'guest_name', 'note', 'address'].includes(a)) { nama.add(v); ingat.set(v, null) }
      }
    },
  }
}
