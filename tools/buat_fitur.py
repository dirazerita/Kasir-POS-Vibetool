#!/usr/bin/env python3
"""Menyusun docs/FITUR.md dari docs/riset/keadaan.txt dan data pesaing. Gagal bila ada fitur matriks yang belum diberi keadaan.
Jalankan: python3 tools/buat_fitur.py  (tambah --cek untuk memeriksa saja)"""
import json, glob, os, sys, collections
A=os.path.join(os.path.dirname(os.path.abspath(__file__)),'..','docs'); R=A+'/riset'
F=json.load(open(R+'/fitur.json')); D=[json.load(open(f)) for f in glob.glob(R+'/data/*.json')]
NAMA={'jalan':'Jalan','alat':'Jalan, belum dicoba di alat asli','akun':'Simulasi jalan, sungguhan perlu akun','sebagian':'Sebagian','belum':'Belum dibuat'}
BUKTI={'U':'Uji otomatis','L':'Dilihat di layar','-':'Belum diuji'}
K={}
for i,l in enumerate(open(R+'/keadaan.txt',encoding='utf8'),1):
    l=l.strip()
    if not l or l[0]=='#':continue
    k,s,b,c=(l.split('|',3)+[''])[:4]
    assert s in NAMA and b in BUKTI and k not in K,f'baris {i}: {l}'
    K[k]=(s,b,c)
semua=[k for g in F.values() for k in g]
assert set(semua)==set(K),f'tidak cocok: {set(semua)^set(K)}'
n=collections.Counter(K[k][0] for k in semua); u=sum(K[k][1]=='U' for k in semua)
o=['# Keadaan tiap fitur','',f'Semua {len(semua)} fitur dari [matriks {len(D)} pesaing](riset/MATRIKS.md), dengan keadaan sebenarnya di aplikasi ini. Dibuat oleh `tools/buat_fitur.py` dari `riset/keadaan.txt`; ubah berkas itu bila keadaannya berubah.','',
'| Keadaan | Jumlah | Artinya |','|---|---:|---|',
f"| Jalan | {n['jalan']} | Bisa dipakai sekarang |",
f"| Jalan, belum dicoba di alat asli | {n['alat']} | Kodenya selesai, tetapi belum pernah dihubungkan ke printer, kamera, atau layar sungguhan |",
f"| Simulasi jalan, sungguhan perlu akun | {n['akun']} | Bisa dicoba di usaha contoh; untuk uang atau email sungguhan perlu akun penyedia, dan sambungan ke akun asli belum pernah diuji |",
f"| Sebagian | {n['sebagian']} | Ada yang belum, ditulis di catatan |",f"| Belum dibuat | {n['belum']} | Tidak ada di aplikasi |",'',
f'**Bukti.** {u} fitur punya uji otomatis. "Dilihat di layar" berarti layarnya dibuka dan diperiksa di browser, tetapi alurnya belum dijaga uji otomatis. "Pesaing" adalah jumlah dari {len(D)} produk yang mengaku punya fitur itu.','']
for g,fs in F.items():
    o+=[f'## {g}','','| Fitur | Keadaan | Bukti | Pesaing | Catatan |','|---|---|---|---:|---|']
    for k,l in fs.items():
        s,b,c=K[k]; p=sum(d['features'].get(k,['N'])[0]!='N' for d in D)
        o.append(f'| {l} | {"**"+NAMA[s]+"**" if s in("sebagian","belum") else NAMA[s]} | {BUKTI[b]} | {p} | {c} |')
    o.append('')
t='\n'.join(o)
if '--cek' in sys.argv: sys.exit(0 if open(A+'/FITUR.md',encoding='utf8').read()==t else 'docs/FITUR.md belum diperbarui')
open(A+'/FITUR.md','w',encoding='utf8').write(t); print(dict(n),'uji otomatis',u)
