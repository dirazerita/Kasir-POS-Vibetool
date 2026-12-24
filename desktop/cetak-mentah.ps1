# Kirim berkas mentah (ESC/POS) ke printer Windows lewat antrean cetak, tanpa diubah driver.
param([Parameter(Mandatory)][string]$Printer, [Parameter(Mandatory)][string]$Berkas)
$ErrorActionPreference = 'Stop'
Add-Type -TypeDefinition @'
using System;
using System.Runtime.InteropServices;
public static class Mentah {
  [StructLayout(LayoutKind.Sequential, CharSet = CharSet.Unicode)] public class Doc { public string Nama; public string Keluar; public string Jenis; }
  [DllImport("winspool.drv", CharSet = CharSet.Unicode, SetLastError = true)] static extern bool OpenPrinter(string n, out IntPtr h, IntPtr d);
  [DllImport("winspool.drv", SetLastError = true)] static extern bool ClosePrinter(IntPtr h);
  [DllImport("winspool.drv", CharSet = CharSet.Unicode, SetLastError = true)] static extern int StartDocPrinter(IntPtr h, int l, [In] Doc d);
  [DllImport("winspool.drv", SetLastError = true)] static extern bool EndDocPrinter(IntPtr h);
  [DllImport("winspool.drv", SetLastError = true)] static extern bool StartPagePrinter(IntPtr h);
  [DllImport("winspool.drv", SetLastError = true)] static extern bool EndPagePrinter(IntPtr h);
  [DllImport("winspool.drv", SetLastError = true)] static extern bool WritePrinter(IntPtr h, byte[] b, int n, out int w);
  public static void Kirim(string nama, byte[] b) {
    IntPtr h; int w = 0;
    if (!OpenPrinter(nama, out h, IntPtr.Zero)) throw new Exception("Printer tidak bisa dibuka");
    try {
      if (StartDocPrinter(h, 1, new Doc { Nama = "Struk", Jenis = "RAW" }) == 0) throw new Exception("Antrean cetak menolak");
      StartPagePrinter(h);
      bool ok = WritePrinter(h, b, b.Length, out w) && w == b.Length;
      EndPagePrinter(h); EndDocPrinter(h);
      if (!ok) throw new Exception("Data tidak terkirim lengkap");
    } finally { ClosePrinter(h); }
  }
}
'@
[Mentah]::Kirim($Printer, [IO.File]::ReadAllBytes($Berkas))
