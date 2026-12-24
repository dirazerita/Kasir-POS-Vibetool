package id.vibetool.kasir

import android.Manifest
import android.annotation.SuppressLint
import android.app.PendingIntent
import android.bluetooth.BluetoothManager
import android.content.BroadcastReceiver
import android.content.Context
import android.content.Intent
import android.content.IntentFilter
import android.content.pm.PackageManager
import android.hardware.usb.UsbConstants
import android.hardware.usb.UsbDevice
import android.hardware.usb.UsbManager
import android.os.Build
import org.json.JSONArray
import org.json.JSONObject
import java.net.InetSocketAddress
import java.net.Socket
import java.util.UUID
import java.util.concurrent.CountDownLatch
import java.util.concurrent.TimeUnit

/** Kirim perintah ESC/POS mentah ke printer Bluetooth, jaringan, atau USB. Dipanggil dari utas latar. */
class Printers(private val ctx: Context) {
    private val spp: UUID = UUID.fromString("00001101-0000-1000-8000-00805F9B34FB")
    private val usb get() = ctx.getSystemService(Context.USB_SERVICE) as UsbManager
    private val bt get() = (ctx.getSystemService(Context.BLUETOOTH_SERVICE) as? BluetoothManager)?.adapter

    fun mayBluetooth() = Build.VERSION.SDK_INT < 31 || ctx.checkSelfPermission(Manifest.permission.BLUETOOTH_CONNECT) == PackageManager.PERMISSION_GRANTED

    @SuppressLint("MissingPermission")
    fun list(): String {
        val out = JSONArray()
        fun add(address: String, name: String, type: String) = out.put(JSONObject().put("address", address).put("name", name).put("type", type))
        if (mayBluetooth()) bt?.takeIf { it.isEnabled }?.bondedDevices?.forEach { add("bt:${it.address}", it.name ?: it.address, "Bluetooth") }
        usb.deviceList.values.filter { iface(it) != null }.forEach { add("usb:${it.vendorId}:${it.productId}", it.productName ?: "Printer USB", "USB") }
        return out.toString()
    }

    @Synchronized
    fun print(address: String, data: ByteArray) {
        val (kind, rest) = address.split(":", limit = 2).let { it[0] to it.getOrElse(1) { "" } }
        when (kind) {
            "bt" -> bluetooth(rest, data)
            "tcp" -> tcp(rest, data)
            "usb" -> usb(rest, data)
            else -> error("Alamat printer tidak dikenal.")
        }
    }

    @SuppressLint("MissingPermission")
    private fun bluetooth(mac: String, data: ByteArray) {
        if (!mayBluetooth()) error("Izinkan Bluetooth untuk aplikasi ini.")
        val a = bt ?: error("Perangkat ini tidak punya Bluetooth.")
        if (!a.isEnabled) error("Bluetooth mati. Nyalakan dulu.")
        val s = a.getRemoteDevice(mac).createRfcommSocketToServiceRecord(spp)
        try {
            s.connect()
            s.outputStream.write(data)
            s.outputStream.flush()
            // Printer murah membuang sisa data bila sambungan ditutup terlalu cepat.
            Thread.sleep(300L + data.size / 8)
        } catch (e: java.io.IOException) {
            error("Printer Bluetooth tidak menjawab. Pastikan menyala dan dekat.")
        } finally {
            runCatching { s.close() }
        }
    }

    private fun tcp(host: String, data: ByteArray) {
        val h = host.substringBefore(":")
        val p = host.substringAfter(":", "9100").toIntOrNull() ?: 9100
        try {
            Socket().use {
                it.connect(InetSocketAddress(h, p), 5000)
                it.getOutputStream().write(data)
                it.getOutputStream().flush()
            }
        } catch (e: java.io.IOException) {
            error("Printer $h tidak menjawab. Periksa jaringan dan alamatnya.")
        }
    }

    private fun iface(d: UsbDevice) = (0 until d.interfaceCount).map { d.getInterface(it) }.firstOrNull { it.interfaceClass == UsbConstants.USB_CLASS_PRINTER }

    private fun usb(id: String, data: ByteArray) {
        val d = usb.deviceList.values.firstOrNull { "${it.vendorId}:${it.productId}" == id } ?: error("Printer USB tidak tersambung.")
        if (!usb.hasPermission(d) && !askUsb(d)) error("Izin memakai printer USB belum diberikan.")
        val i = iface(d) ?: error("Perangkat USB ini bukan printer.")
        val ep = (0 until i.endpointCount).map { i.getEndpoint(it) }.firstOrNull { it.direction == UsbConstants.USB_DIR_OUT && it.type == UsbConstants.USB_ENDPOINT_XFER_BULK } ?: error("Printer USB tidak bisa ditulisi.")
        val c = usb.openDevice(d) ?: error("Printer USB tidak bisa dibuka.")
        try {
            c.claimInterface(i, true)
            var at = 0
            while (at < data.size) {
                val n = c.bulkTransfer(ep, data, at, minOf(4096, data.size - at), 5000)
                if (n <= 0) error("Printer USB berhenti menerima data. Periksa kertasnya.")
                at += n
            }
        } finally {
            c.releaseInterface(i)
            c.close()
        }
    }

    private fun askUsb(d: UsbDevice): Boolean {
        val act = "${ctx.packageName}.USB"
        val done = CountDownLatch(1)
        val r = object : BroadcastReceiver() {
            override fun onReceive(c: Context, i: Intent) = done.countDown()
        }
        if (Build.VERSION.SDK_INT >= 33) ctx.registerReceiver(r, IntentFilter(act), Context.RECEIVER_NOT_EXPORTED) else @Suppress("UnspecifiedRegisterReceiverFlag") ctx.registerReceiver(r, IntentFilter(act))
        val flag = if (Build.VERSION.SDK_INT >= 31) PendingIntent.FLAG_MUTABLE else 0
        usb.requestPermission(d, PendingIntent.getBroadcast(ctx, 0, Intent(act).setPackage(ctx.packageName), flag))
        done.await(60, TimeUnit.SECONDS)
        ctx.unregisterReceiver(r)
        return usb.hasPermission(d)
    }
}
