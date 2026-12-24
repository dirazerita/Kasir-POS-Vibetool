package id.vibetool.kasir

import android.annotation.SuppressLint
import android.bluetooth.BluetoothManager
import android.content.Context
import android.hardware.usb.UsbConstants
import android.hardware.usb.UsbDevice
import android.hardware.usb.UsbManager
import android.util.Base64
import org.json.JSONArray
import org.json.JSONObject
import java.net.Inet4Address
import java.net.InetSocketAddress
import java.net.NetworkInterface
import java.net.Socket
import java.util.UUID
import java.util.concurrent.ConcurrentHashMap
import java.util.concurrent.Executors
import java.util.concurrent.atomic.AtomicInteger
import kotlin.concurrent.thread

/** Aliran data mentah: timbangan Bluetooth, USB, atau jaringan, dan sambungan ke penghubung toko. */
class Aliran(private val ctx: Context, private val printers: Printers, private val kirim: (String, String?) -> Unit) {
    private class Buka(val tulis: (ByteArray) -> Unit, val tutup: () -> Unit)

    private val buka = ConcurrentHashMap<String, Buka>()
    private val nomor = AtomicInteger()
    private val penulis = Executors.newSingleThreadExecutor()
    private var hub: Penghubung? = null
    private val usb get() = ctx.getSystemService(Context.USB_SERVICE) as UsbManager
    private val bt get() = (ctx.getSystemService(Context.BLUETOOTH_SERVICE) as? BluetoothManager)?.adapter

    /** Dipanggil dari utas latar. */
    fun jalan(f: String, a: JSONObject): JSONObject = when (f) {
        "ports" -> JSONObject().put("ports", daftar())
        "open" -> JSONObject().put("id", sambung(a))
        "write" -> {
            val b = buka[a.getString("id")] ?: error("Sambungan sudah tertutup.")
            val d = Base64.decode(a.getString("data"), Base64.DEFAULT)
            penulis.execute { runCatching { b.tulis(d) }.onFailure { b.tutup() } }
            JSONObject()
        }
        "close" -> { buka.remove(a.getString("id"))?.tutup?.invoke(); JSONObject() }
        "serve" -> {
            if (hub == null) hub = runCatching { Penghubung(a.getInt("port")) }.getOrElse { error("Penghubung tidak bisa dinyalakan. Mulai ulang aplikasi lalu coba lagi.") }
            JSONObject().put("ips", JSONArray(alamat()))
        }
        "unserve" -> { hub?.tutup(); hub = null; JSONObject() }
        else -> error("Perintah tidak dikenal.")
    }

    @SuppressLint("MissingPermission")
    private fun daftar() = JSONArray().apply {
        fun add(address: String, name: String, type: String) = put(JSONObject().put("address", address).put("name", name).put("type", type))
        if (printers.mayBluetooth()) bt?.takeIf { it.isEnabled }?.bondedDevices?.forEach { add("bt:${it.address}", it.name ?: it.address, "Bluetooth") }
        usb.deviceList.values.filter { data(it) != null }.forEach { add("usb:${it.vendorId}:${it.productId}", it.productName ?: "Alat USB", "USB serial") }
    }

    @SuppressLint("MissingPermission")
    private fun sambung(a: JSONObject): String {
        val (kind, rest) = a.getString("address").split(":", limit = 2).let { it[0] to it.getOrElse(1) { "" } }
        val id = nomor.incrementAndGet().toString()
        when (kind) {
            "tcp" -> {
                val s = Socket()
                try {
                    s.connect(InetSocketAddress(rest.substringBeforeLast(":"), rest.substringAfterLast(":").toInt()), 5000)
                } catch (e: java.io.IOException) {
                    error("${rest.substringBeforeLast(":")} tidak menjawab. Periksa jaringan dan alamatnya.")
                }
                s.tcpNoDelay = true
                buka[id] = Buka({ s.getOutputStream().write(it) }) { runCatching { s.close() } }
                baca(id) { b -> s.getInputStream().read(b) }
            }
            "bt" -> {
                if (!printers.mayBluetooth()) error("Izinkan Bluetooth untuk aplikasi ini.")
                val ad = bt?.takeIf { it.isEnabled } ?: error("Bluetooth mati. Nyalakan dulu.")
                val s = ad.getRemoteDevice(rest).createRfcommSocketToServiceRecord(UUID.fromString("00001101-0000-1000-8000-00805F9B34FB"))
                try {
                    s.connect()
                } catch (e: java.io.IOException) {
                    runCatching { s.close() }
                    error("Alat Bluetooth tidak menjawab. Pastikan menyala dan dekat.")
                }
                buka[id] = Buka({ s.outputStream.write(it) }) { runCatching { s.close() } }
                baca(id) { b -> s.inputStream.read(b) }
            }
            "usb" -> usbSerial(id, rest, a)
            else -> error("Alamat alat tidak dikenal.")
        }
        return id
    }

    private fun baca(id: String, isi: (ByteArray) -> Int) = thread(isDaemon = true) {
        val b = ByteArray(16384)
        runCatching {
            while (buka.containsKey(id)) {
                val n = isi(b)
                if (n < 0) break
                if (n > 0) kirim(id, Base64.encodeToString(b, 0, n, Base64.NO_WRAP))
            }
        }
        buka.remove(id)?.let { it.tutup(); kirim(id, null) }
    }

    /** Antarmuka data CDC (kelas 10). Kabel dengan keping lain perlu drivernya sendiri. */
    private fun data(d: UsbDevice) = (0 until d.interfaceCount).map { d.getInterface(it) }.firstOrNull { it.interfaceClass == UsbConstants.USB_CLASS_CDC_DATA }

    private fun usbSerial(id: String, alat: String, a: JSONObject) {
        val d = usb.deviceList.values.firstOrNull { "${it.vendorId}:${it.productId}" == alat } ?: error("Timbangan USB tidak tersambung.")
        if (!usb.hasPermission(d) && !printers.askUsb(d)) error("Izin memakai alat USB belum diberikan.")
        val i = data(d) ?: error("Kabel USB ini tidak didukung. Pakai Bluetooth atau komputer Windows.")
        fun ep(dir: Int) = (0 until i.endpointCount).map { i.getEndpoint(it) }.first { it.direction == dir && it.type == UsbConstants.USB_ENDPOINT_XFER_BULK }
        val masuk = ep(UsbConstants.USB_DIR_IN)
        val keluar = ep(UsbConstants.USB_DIR_OUT)
        val c = usb.openDevice(d) ?: error("Alat USB tidak bisa dibuka.")
        val kontrol = (0 until d.interfaceCount).map { d.getInterface(it) }.firstOrNull { it.interfaceClass == UsbConstants.USB_CLASS_COMM }
        kontrol?.let { c.claimInterface(it, true) }
        c.claimInterface(i, true)
        val baud = a.optInt("baud", 9600)
        val parity = when (a.optString("parity")) { "odd" -> 1; "even" -> 2; else -> 0 }
        val line = byteArrayOf(baud.toByte(), (baud shr 8).toByte(), (baud shr 16).toByte(), (baud shr 24).toByte(), 0, parity.toByte(), a.optInt("bits", 8).toByte())
        val no = kontrol?.id ?: 0
        c.controlTransfer(0x21, 0x20, 0, no, line, line.size, 2000) // SET_LINE_CODING
        c.controlTransfer(0x21, 0x22, 3, no, null, 0, 2000) // DTR dan RTS menyala
        buka[id] = Buka({ c.bulkTransfer(keluar, it, it.size, 2000) }) { runCatching { c.releaseInterface(i); c.close() } }
        // bulkTransfer memberi -1 saat tidak ada data; kabel yang dicabut hilang dari daftar.
        baca(id) { b -> c.bulkTransfer(masuk, b, b.size, 500).let { n -> if (n >= 0) n else if (usb.deviceList.values.any { it.deviceName == d.deviceName }) 0 else -1 } }
    }

    private fun alamat() = NetworkInterface.getNetworkInterfaces().asSequence().filter { runCatching { it.isUp && !it.isLoopback }.getOrDefault(false) }
        .sortedByDescending { it.name.startsWith("wlan") || it.name.startsWith("eth") }
        .flatMap { it.inetAddresses.asSequence() }.filterIsInstance<Inet4Address>().mapNotNull { it.hostAddress }.toList()

    fun tutup() {
        buka.keys.toList().forEach { buka.remove(it)?.tutup?.invoke() }
        hub?.tutup()
        penulis.shutdown()
    }
}
