package id.vibetool.kasir

import android.Manifest
import android.annotation.SuppressLint
import android.app.AlertDialog
import android.app.Presentation
import android.content.ContentValues
import android.content.Context
import android.content.Intent
import android.content.pm.PackageManager
import android.graphics.Color
import android.hardware.display.DisplayManager
import android.net.Uri
import android.os.Build
import android.os.Bundle
import android.os.Environment
import android.print.PrintAttributes
import android.print.PrintManager
import android.provider.MediaStore
import android.speech.tts.TextToSpeech
import android.util.Base64
import android.view.ViewGroup
import android.view.WindowManager
import android.webkit.GeolocationPermissions
import android.webkit.PermissionRequest
import android.webkit.ValueCallback
import android.webkit.WebChromeClient
import android.webkit.WebResourceError
import android.webkit.WebResourceRequest
import android.webkit.WebSettings
import android.webkit.WebView
import android.webkit.WebViewClient
import android.widget.EditText
import android.widget.FrameLayout
import android.widget.Toast
import androidx.activity.ComponentActivity
import androidx.activity.OnBackPressedCallback
import androidx.activity.result.contract.ActivityResultContracts
import androidx.webkit.JavaScriptReplyProxy
import androidx.webkit.WebViewCompat
import androidx.webkit.WebViewFeature
import org.json.JSONObject
import java.io.File
import java.util.Locale
import java.util.concurrent.Executors

/**
 * Pembungkus aplikasi web: menambah printer Bluetooth, USB, dan jaringan, suara, unduhan, serta layar pelanggan di tablet dua layar.
 * Jembatan ke perangkat hanya terbuka untuk alamat server yang diisi pengguna.
 */
class MainActivity : ComponentActivity() {
    private lateinit var web: WebView
    private lateinit var printers: Printers
    private lateinit var aliran: Aliran
    private var jawab: JavaScriptReplyProxy? = null
    private val bg = Executors.newSingleThreadExecutor()
    private val alat = Executors.newCachedThreadPool()
    private val prefs by lazy { getSharedPreferences("kasir", Context.MODE_PRIVATE) }
    private var tts: TextToSpeech? = null
    private var second: Presentation? = null
    private var fileCb: ValueCallback<Array<Uri>>? = null
    private var afterPerm: ((Boolean) -> Unit)? = null

    private val perm = registerForActivityResult(ActivityResultContracts.RequestMultiplePermissions()) { r -> afterPerm?.invoke(r.values.any { it }); afterPerm = null }
    private val file = registerForActivityResult(ActivityResultContracts.StartActivityForResult()) { r -> fileCb?.onReceiveValue(WebChromeClient.FileChooserParams.parseResult(r.resultCode, r.data)); fileCb = null }

    private val server get() = prefs.getString("server", null) ?: BuildConfig.SERVER.ifEmpty { null }

    override fun onCreate(b: Bundle?) {
        super.onCreate(b)
        window.addFlags(WindowManager.LayoutParams.FLAG_KEEP_SCREEN_ON)
        printers = Printers(this)
        aliran = Aliran(this, printers) { id, d -> runOnUiThread { runCatching { jawab?.postMessage(JSONObject().put("id", 0).put("s", id).put("v", d ?: JSONObject.NULL).toString()) } } }
        tts = TextToSpeech(this) { if (it == TextToSpeech.SUCCESS) tts?.language = Locale("id", "ID") }
        web = WebView(this)
        val root = FrameLayout(this).apply { addView(web, ViewGroup.LayoutParams(-1, -1)) }
        setContentView(root)
        root.setOnApplyWindowInsetsListener { v, i ->
            @Suppress("DEPRECATION")
            v.setPadding(i.systemWindowInsetLeft, i.systemWindowInsetTop, i.systemWindowInsetRight, i.systemWindowInsetBottom)
            i
        }
        setup(web)
        onBackPressedDispatcher.addCallback(this, object : OnBackPressedCallback(true) {
            override fun handleOnBackPressed() {
                if (web.canGoBack()) web.goBack() else moveTaskToBack(true)
            }
        })
        server?.let { open(it) } ?: askServer()
    }

    private fun open(s: String) {
        connect(s)
        web.loadUrl("$s/")
        showSecond(s)
    }

    @SuppressLint("SetJavaScriptEnabled")
    private fun setup(w: WebView) {
        w.setBackgroundColor(Color.WHITE)
        w.settings.apply {
            javaScriptEnabled = true
            domStorageEnabled = true
            mediaPlaybackRequiresUserGesture = false
            allowFileAccess = false
            allowContentAccess = false
            mixedContentMode = WebSettings.MIXED_CONTENT_NEVER_ALLOW
            userAgentString += " KasirVibetool/${BuildConfig.VERSION_NAME}"
        }
        w.webViewClient = object : WebViewClient() {
            override fun shouldOverrideUrlLoading(v: WebView, r: WebResourceRequest): Boolean {
                if (Alamat.asal(r.url.toString()) == server) return false
                if (r.url.scheme in listOf("https", "http", "tel", "mailto", "whatsapp")) runCatching { startActivity(Intent(Intent.ACTION_VIEW, r.url)) }.onFailure { say("Tidak ada aplikasi untuk membuka tautan ini.") }
                return true
            }

            override fun onReceivedError(v: WebView, r: WebResourceRequest, e: WebResourceError) {
                if (r.isForMainFrame && v === web) offline(e.description.toString())
            }
        }
        w.webChromeClient = object : WebChromeClient() {
            override fun onPermissionRequest(r: PermissionRequest) {
                val ok = r.resources.filter { it == PermissionRequest.RESOURCE_VIDEO_CAPTURE }.toTypedArray()
                if (Alamat.asal(r.origin.toString()) != server || ok.isEmpty()) return r.deny()
                need(Manifest.permission.CAMERA) { if (it) r.grant(ok) else r.deny() }
            }

            override fun onGeolocationPermissionsShowPrompt(origin: String, cb: GeolocationPermissions.Callback) {
                if (Alamat.asal(origin) != server) return cb.invoke(origin, false, false)
                need(Manifest.permission.ACCESS_FINE_LOCATION, Manifest.permission.ACCESS_COARSE_LOCATION) { cb.invoke(origin, it, false) }
            }

            override fun onShowFileChooser(v: WebView, cb: ValueCallback<Array<Uri>>, p: FileChooserParams): Boolean {
                fileCb?.onReceiveValue(null)
                fileCb = cb
                // Beberapa aplikasi berkas tidak mengenal ".xlsx", jadi tampilkan semua berkas dan biarkan halaman memeriksanya.
                val i = Intent(Intent.ACTION_GET_CONTENT).addCategory(Intent.CATEGORY_OPENABLE).setType(if (p.acceptTypes.any { it.startsWith("image/") }) "image/*" else "*/*")
                return runCatching { file.launch(i); true }.getOrElse { fileCb = null; false }
            }
        }
    }

    /** Pasang window.KasirBridge, hanya di alamat server ini. */
    private fun connect(origin: String) {
        if (!WebViewFeature.isFeatureSupported(WebViewFeature.WEB_MESSAGE_LISTENER) || !WebViewFeature.isFeatureSupported(WebViewFeature.DOCUMENT_START_SCRIPT)) {
            say("Perbarui Android System WebView di Play Store supaya printer bisa dipakai.")
            return
        }
        runCatching { WebViewCompat.removeWebMessageListener(web, "KasirNative") }
        WebViewCompat.addWebMessageListener(web, "KasirNative", setOf(origin)) { _, msg, _, main, reply -> if (main) handle(msg.data ?: "", reply) }
        WebViewCompat.addDocumentStartJavaScript(web, BRIDGE, setOf(origin))
    }

    private fun handle(raw: String, reply: JavaScriptReplyProxy) {
        val m = runCatching { JSONObject(raw) }.getOrNull() ?: return
        val id = m.optInt("id")
        fun answer(v: String) = runOnUiThread { runCatching { reply.postMessage(JSONObject().put("id", id).put("v", v).toString()) } }
        when (m.optString("f")) {
            "list" -> {
                val go = { bg.execute { answer(runCatching { printers.list() }.getOrDefault("[]")) } }
                if (Build.VERSION.SDK_INT >= 31 && !printers.mayBluetooth()) need(Manifest.permission.BLUETOOTH_CONNECT) { go() } else go()
            }
            "print" -> bg.execute { answer(runCatching { printers.print(m.getString("a"), Base64.decode(m.getString("b"), Base64.DEFAULT)); "ok" }.getOrElse { it.message ?: "Gagal mencetak." }) }
            "io" -> {
                jawab = reply
                val go = { alat.execute { answer(runCatching { aliran.jalan(m.getString("a"), JSONObject(m.optString("b", "{}"))).toString() }.getOrElse { JSONObject().put("error", it.message ?: "Alat tidak menjawab.").toString() }) } }
                if (m.optString("a") == "ports" && Build.VERSION.SDK_INT >= 31 && !printers.mayBluetooth()) need(Manifest.permission.BLUETOOTH_CONNECT) { go() } else go()
            }
            "html" -> { printPage(m.optString("b")); answer("ok") }
            "say" -> tts?.speak(m.optString("a").take(300), TextToSpeech.QUEUE_ADD, null, "kasir")
            "save" -> bg.execute { answer(runCatching { save(m.getString("a"), Base64.decode(m.getString("b"), Base64.DEFAULT)); "ok" }.getOrElse { "Berkas gagal disimpan." }) }
            "server" -> askServer()
        }
    }

    private fun printPage(html: String) {
        val w = WebView(this)
        w.webViewClient = object : WebViewClient() {
            override fun onPageFinished(v: WebView, url: String?) {
                (getSystemService(Context.PRINT_SERVICE) as PrintManager).print("Kasir Vibetool", w.createPrintDocumentAdapter("struk"), PrintAttributes.Builder().build())
            }
        }
        w.loadDataWithBaseURL(server, html, "text/html", "utf-8", null)
    }

    private fun save(name: String, data: ByteArray) {
        val n = name.replace(Regex("""[^\w .()-]"""), "_").take(100).ifBlank { "berkas" }
        val mime = when (n.substringAfterLast('.', "").lowercase()) {
            "xlsx" -> "application/vnd.openxmlformats-officedocument.spreadsheetml.sheet"
            "json" -> "application/json"
            "csv" -> "text/csv"
            "png" -> "image/png"
            else -> "application/octet-stream"
        }
        if (Build.VERSION.SDK_INT >= 29) {
            val u = contentResolver.insert(MediaStore.Downloads.EXTERNAL_CONTENT_URI, ContentValues().apply { put(MediaStore.Downloads.DISPLAY_NAME, n); put(MediaStore.Downloads.MIME_TYPE, mime) }) ?: error("tidak bisa menulis")
            contentResolver.openOutputStream(u)!!.use { it.write(data) }
        } else {
            val dir = getExternalFilesDir(Environment.DIRECTORY_DOWNLOADS) ?: filesDir
            File(dir, n).writeBytes(data)
        }
        runOnUiThread { say("$n tersimpan di Unduhan") }
    }

    /** Tablet kasir dua layar: layar yang menghadap pembeli menampilkan belanjaannya. */
    private fun showSecond(s: String) {
        second?.dismiss()
        second = null
        val d = (getSystemService(Context.DISPLAY_SERVICE) as DisplayManager).getDisplays(DisplayManager.DISPLAY_CATEGORY_PRESENTATION).firstOrNull() ?: return
        runCatching {
            second = Presentation(this, d).also { p ->
                val w = WebView(p.context)
                setup(w)
                p.setContentView(w)
                p.show()
                w.loadUrl("$s/layar")
            }
        }
    }

    private fun offline(why: String) {
        AlertDialog.Builder(this).setTitle("Server belum terjangkau").setMessage("Aplikasi perlu internet saat dibuka pertama kali. Setelah itu kasir jalan tanpa internet.\n\n$server\n$why")
            .setPositiveButton("Coba lagi") { _, _ -> server?.let { web.loadUrl("$it/") } }.setNeutralButton("Ganti alamat") { _, _ -> askServer() }.setCancelable(false).show()
    }

    private fun askServer() {
        val t = EditText(this).apply { hint = "kasir.tokoanda.com"; setText(server ?: ""); inputType = android.text.InputType.TYPE_TEXT_VARIATION_URI or android.text.InputType.TYPE_CLASS_TEXT }
        val box = FrameLayout(this).apply { setPadding(48, 16, 48, 0); addView(t) }
        AlertDialog.Builder(this).setTitle("Alamat server kasir").setMessage("Isi alamat tempat Kasir Vibetool dipasang.").setView(box).setCancelable(server != null)
            .setPositiveButton("Sambungkan") { _, _ ->
                val s = Alamat.rapikan(t.text.toString())
                if (s == null) { say("Alamat tidak dikenali."); askServer() } else { prefs.edit().putString("server", s).apply(); recreate() }
            }.show()
    }

    private fun need(vararg p: String, then: (Boolean) -> Unit) {
        if (p.any { checkSelfPermission(it) == PackageManager.PERMISSION_GRANTED }) return then(true)
        afterPerm = then
        perm.launch(arrayOf(*p))
    }

    private fun say(s: String) = Toast.makeText(this, s, Toast.LENGTH_LONG).show()

    override fun onDestroy() {
        second?.dismiss()
        tts?.shutdown()
        aliran.tutup()
        alat.shutdown()
        bg.shutdown()
        web.destroy()
        super.onDestroy()
    }

    companion object {
        /** Menyamakan antarmuka printer dengan aplikasi Windows, dan menyimpan unduhan blob yang tidak didukung WebView. */
        private val BRIDGE = """
            (function(){ if (window.KasirBridge || !window.KasirNative) return;
              var n = 0, wait = {}, data = null;
              KasirNative.onmessage = function(e){ var m = JSON.parse(e.data); if (m.id === 0) { if (data) data(m.s, m.v); return } if (wait[m.id]) { wait[m.id](m.v); delete wait[m.id] } };
              function call(f, a, b){ return new Promise(function(r){ var id = ++n; wait[id] = r; KasirNative.postMessage(JSON.stringify({id: id, f: f, a: a, b: b})) }) }
              window.KasirBridge = { platform: 'Android', version: '${BuildConfig.VERSION_NAME}', list: function(){ return call('list') }, print: function(a, b){ return call('print', a, b) }, printHtml: function(a, h){ return call('html', a, h) }, say: function(t){ call('say', t) }, io: function(f, j){ return call('io', f, j) }, onData: function(f){ data = f }, server: function(){ call('server') } };
              var click = HTMLAnchorElement.prototype.click;
              HTMLAnchorElement.prototype.click = function(){ var a = this; if (!a.download || a.href.indexOf('blob:') !== 0) return click.call(a);
                fetch(a.href).then(function(r){ return r.blob() }).then(function(b){ var f = new FileReader(); f.onload = function(){ call('save', a.download, String(f.result).split(',')[1] || '') }; f.readAsDataURL(b) }) };
            })();
        """.trimIndent()
    }
}
