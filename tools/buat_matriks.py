#!/usr/bin/env python3
"""Menyusun docs/riset/MATRIKS.md dari docs/riset/data/*.json. Jalankan: python3 tools/buat_matriks.py"""
import json, glob, os, collections
R=os.path.join(os.path.dirname(__file__),'..','docs','riset')
F=json.load(open(f'{R}/fitur.json'))
D=sorted((json.load(open(f)) for f in glob.glob(f'{R}/data/*.json')),key=lambda d:(d['country']!='Indonesia' and 'Indonesia' not in d['country'],d['name'].lower()))
ID=[d for d in D if 'Indonesia' in d['country']]; IN=[d for d in D if d not in ID]
esc=lambda s:str(s).replace('|','/').replace('\n',' ')
o=['# Matriks fitur pesaing','',
f'Dibaca 24 Desember 2026. {len(D)} produk: {len(ID)} dari Indonesia, {len(IN)} dari luar negeri. Berkas ini dibuat otomatis dari `data/*.json`; di sana tiap sel punya catatan dan alamat sumber.','',
'Tanda: **Y** = disebut di halaman resmi atau halaman toko aplikasinya. **A** = halaman resmi menyebut hanya ada di paket lebih tinggi atau tambahan berbayar. **s** = hanya terlihat di cuplikan pencarian atau situs pihak ketiga. **–** = halaman resmi menyebut tidak ada. Kosong = tidak ditemukan di halaman yang dibaca, **bukan** bukti bahwa fiturnya tidak ada.','',
'Semua tanda berasal dari pengakuan penjual sendiri. Tidak ada aplikasi pesaing yang dipasang atau dicoba.','']
for judul,G in(('Produk Indonesia',ID),('Produk luar negeri',IN)):
    o+=[f'## {judul}: harga dan perangkat','','| Produk | Segmen | Perangkat | Harga | Paket gratis | Rating yang terlihat |','|---|---|---|---|---|---|']
    for d in G:o.append('| '+' | '.join(esc(x) for x in(f"[{d['name']}]({d['price_source']})" if str(d.get('price_source','')).startswith('http') else d['name'],d['segment'],', '.join(d['platforms']),d['price'],d['free_plan'],d['store_rating']))+' |')
    o.append('')
    o+=[f'## {judul}: fitur','']
    for g,fs in F.items():
        o+=[f'### {g}','','| Fitur | '+' | '.join(d['name'] for d in G)+' |','|---|'+':-:|'*len(G)]
        for k,l in fs.items():
            o.append(f'| {l} | '+' | '.join({'Y':'Y','A':'A','S':'s','N':'–'}.get(d['features'].get(k,[''])[0],'') for d in G)+' |')
        o.append('')
o+=['## Seberapa umum tiap fitur','','Jumlah produk yang menyebut fitur itu (Y, A, atau s).','','| Fitur | Indonesia | Luar negeri |','|---|---:|---:|']
c=[(l,sum(d['features'].get(k,['N'])[0]!='N' for d in ID),sum(d['features'].get(k,['N'])[0]!='N' for d in IN)) for fs in F.values() for k,l in fs.items()]
for l,a,b in sorted(c,key=lambda x:-x[1]-x[2]):o.append(f'| {l} | {a} | {b} |')
o+=['','## Fitur khas di luar daftar','']
for d in D:
    if d.get('extra_features'):o.append(f"- **{d['name']}:** "+'; '.join(f"[{esc(e['name'])}]({e['url']})" if str(e.get('url','')).startswith('http') else esc(e['name']) for e in d['extra_features']))
o+=['','## Keluhan pengguna yang terbaca','','Contoh, bukan statistik: halaman toko aplikasi hanya menampilkan beberapa ulasan.','']
for d in D:
    for e in d.get('complaints',[]):o.append(f"- **{d['name']}:** {esc(e['theme'])}"+(f" ([sumber]({e['url']}))" if str(e.get('url','')).startswith('http') else ''))
o+=['','## Yang tidak bisa dipastikan','']
for d in D:
    for u in d.get('unconfirmed',[]):o.append(f"- **{d['name']}:** {esc(u)}")
o+=['','## Sumber','']
for d in D:
    o.append(f"- **{d['name']}:** "+', '.join(f"{s['url']} ({s.get('read','')})" for s in d['sources']))
open(f'{R}/MATRIKS.md','w').write('\n'.join(o)+'\n')
print(len(D),len(ID),len(IN),len(c))
