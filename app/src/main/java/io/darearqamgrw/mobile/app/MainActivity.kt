package io.darearqamgrw.mobile.app

import android.Manifest
import android.annotation.SuppressLint
import android.app.Activity
import android.app.NotificationChannel
import android.app.NotificationManager
import android.app.PendingIntent
import android.content.ClipData
import android.content.ContentValues
import android.content.Context
import android.content.Intent
import android.content.pm.PackageManager
import android.graphics.Color
import android.net.Uri
import android.net.http.SslError
import android.os.Build
import android.os.Bundle
import android.os.Environment
import android.provider.MediaStore
import android.provider.Settings
import android.util.Base64
import android.view.ViewGroup
import android.webkit.CookieManager
import android.webkit.JavascriptInterface
import android.webkit.SslErrorHandler
import android.webkit.ValueCallback
import android.webkit.WebChromeClient
import android.webkit.WebResourceError
import android.webkit.WebResourceRequest
import android.webkit.WebResourceResponse
import android.webkit.WebSettings
import android.webkit.WebView
import android.webkit.WebViewClient
import android.widget.FrameLayout
import android.widget.LinearLayout
import android.widget.ProgressBar
import android.widget.TextView
import android.widget.Toast
import androidx.activity.OnBackPressedCallback
import androidx.activity.result.contract.ActivityResultContracts
import androidx.appcompat.app.AlertDialog
import androidx.appcompat.app.AppCompatActivity
import androidx.core.app.NotificationCompat
import androidx.core.app.NotificationManagerCompat
import androidx.core.content.ContextCompat
import androidx.core.content.FileProvider
import androidx.core.view.WindowCompat
import androidx.swiperefreshlayout.widget.SwipeRefreshLayout
import org.json.JSONObject
import java.io.BufferedInputStream
import java.io.File
import java.io.FileOutputStream
import java.net.HttpURLConnection
import java.net.URL

class MainActivity : AppCompatActivity() {

    private lateinit var web: WebView
    private lateinit var swipeRefresh: SwipeRefreshLayout
    private var fileCallback: ValueCallback<Array<Uri>>? = null
    @Volatile
    private var jsChildCanScrollUp: Boolean = false

    private val startUrl = "https://mobile.darearqamgrw.io/azeementerprises/"
    private val allowedHost = "mobile.darearqamgrw.io"
    private val pharmaChannelId = "dms_pharma_alerts"
    private val updateCheckUrl = "https://github.com/laiqahmadkhawaja/DMS/releases/download/latest-apk/version.json"
    private val keepInsideApp = false
    private var pendingUpdateApkUrl: String? = null
    private var pendingUpdateVersionName: String? = null

    private val notificationPermissionLauncher = registerForActivityResult(ActivityResultContracts.RequestPermission()) { _ ->
        // Permission granted or denied; notifications will fire whenever granted
    }

    private val unknownSourcesLauncher = registerForActivityResult(ActivityResultContracts.StartActivityForResult()) {
        val url = pendingUpdateApkUrl
        val vName = pendingUpdateVersionName ?: ""
        pendingUpdateApkUrl = null
        pendingUpdateVersionName = null
        if (url != null && (Build.VERSION.SDK_INT < Build.VERSION_CODES.O || packageManager.canRequestPackageInstalls())) {
            downloadAndInstallApk(url, vName)
        }
    }

    private val chooser = registerForActivityResult(ActivityResultContracts.StartActivityForResult()) { result ->
        if (result.resultCode == Activity.RESULT_OK) {
            val data = result.data
            val clipData = data?.clipData
            var uris: Array<Uri>? = null
            
            if (clipData != null) {
                uris = Array(clipData.itemCount) { i -> clipData.getItemAt(i).uri }
            } else if (data?.data != null) {
                uris = arrayOf(data.data!!)
            }
            fileCallback?.onReceiveValue(uris)
        } else {
            fileCallback?.onReceiveValue(null)
        }
        fileCallback = null
    }

    private fun isInternal(host: String?): Boolean {
        if (host == null) return false
        return host == allowedHost || host.endsWith("." + allowedHost)
    }

    @SuppressLint("SetJavaScriptEnabled")
    override fun onCreate(savedInstanceState: Bundle?) {
        super.onCreate(savedInstanceState)
        
        val rootLayout = FrameLayout(this)
        rootLayout.setBackgroundColor(Color.parseColor("#0f1e36"))

        swipeRefresh = SwipeRefreshLayout(this).apply {
            setBackgroundColor(Color.parseColor("#0f1e36"))
            setColorSchemeColors(Color.parseColor("#1a66ff"), Color.parseColor("#f59e0b"))
        }
        web = WebView(this).apply {
            setBackgroundColor(Color.parseColor("#0f1e36"))
            layoutParams = ViewGroup.LayoutParams(
                ViewGroup.LayoutParams.MATCH_PARENT,
                ViewGroup.LayoutParams.MATCH_PARENT
            )
        }
        swipeRefresh.addView(
            web,
            ViewGroup.LayoutParams(
                ViewGroup.LayoutParams.MATCH_PARENT,
                ViewGroup.LayoutParams.MATCH_PARENT
            )
        )
        rootLayout.addView(
            swipeRefresh,
            FrameLayout.LayoutParams(
                FrameLayout.LayoutParams.MATCH_PARENT,
                FrameLayout.LayoutParams.MATCH_PARENT
            )
        )

        setContentView(rootLayout)
        WindowCompat.setDecorFitsSystemWindows(window, true)

        val cookieManager = CookieManager.getInstance()
        cookieManager.setAcceptCookie(true)
        cookieManager.setAcceptThirdPartyCookies(web, true)

        web.settings.apply {
            javaScriptEnabled = true
            domStorageEnabled = true
            databaseEnabled = true
            javaScriptCanOpenWindowsAutomatically = true
            allowFileAccess = true
            allowContentAccess = true
            allowFileAccessFromFileURLs = true
            allowUniversalAccessFromFileURLs = true
            setSupportMultipleWindows(false)
            mixedContentMode = WebSettings.MIXED_CONTENT_NEVER_ALLOW

            useWideViewPort = true
            loadWithOverviewMode = true
            mediaPlaybackRequiresUserGesture = false
        }

        web.addJavascriptInterface(WebAppInterface(), "AndroidDownloader")

        swipeRefresh.setDistanceToTriggerSync(260)
        swipeRefresh.setOnChildScrollUpCallback { _, _ -> web.scrollY > 0 || jsChildCanScrollUp }
        swipeRefresh.setOnRefreshListener { web.reload() }

        web.setDownloadListener { url, _, _, _, _ ->
            try {
                startActivity(Intent(Intent.ACTION_VIEW, Uri.parse(url)))
            } catch (e: Exception) {}
        }

        web.webViewClient = object : WebViewClient() {
            override fun shouldOverrideUrlLoading(view: WebView, request: WebResourceRequest): Boolean {
                val uri = request.url
                val scheme = uri.scheme
                if (scheme == "http" || scheme == "https") {
                    if (keepInsideApp || isInternal(uri.host)) return false
                }
                try {
                    startActivity(Intent(Intent.ACTION_VIEW, uri))
                } catch (e: Exception) {}
                return true
            }

            override fun onPageFinished(view: WebView?, url: String?) {
                super.onPageFinished(view, url)
                swipeRefresh.isRefreshing = false
                jsChildCanScrollUp = false
                CookieManager.getInstance().flush()
                
                web.evaluateJavascript("""
                    (function() {
                        if (!window.hasSwipeScrollTrackerInstalled) {
                            window.hasSwipeScrollTrackerInstalled = true;
                            var lastScrollFlag = null;
                            var checkScrolled = function(target) {
                                var scrolled = ((window.scrollY || document.documentElement.scrollTop || (document.body ? document.body.scrollTop : 0) || 0) > 1);
                                if (!scrolled && target && target.nodeType === 1) {
                                    var el = target;
                                    while (el && el !== document.documentElement) {
                                        if (el.scrollTop > 1) { scrolled = true; break; }
                                        el = el.parentElement;
                                    }
                                }
                                if (!scrolled) {
                                    var scrollers = document.querySelectorAll('.dms-content, .dms-sidebar-nav, .dms-drawer-body, .modal-body, .sheet-container, .table-responsive');
                                    for (var i = 0; i < scrollers.length; i++) {
                                        if (scrollers[i].scrollTop > 1) { scrolled = true; break; }
                                    }
                                }
                                if (!scrolled && document.querySelector('.modal-sheet.show, .modal.show, .dms-drawer.open')) {
                                    scrolled = true;
                                }
                                if (scrolled !== lastScrollFlag) {
                                    lastScrollFlag = scrolled;
                                    if (window.AndroidDownloader && typeof window.AndroidDownloader.setChildScrolled === 'function') {
                                        window.AndroidDownloader.setChildScrolled(scrolled);
                                    }
                                }
                            };
                            document.addEventListener('scroll', function(e) { checkScrolled(e.target); }, true);
                            document.addEventListener('touchstart', function(e) { checkScrolled(e.target); }, { capture: true, passive: true });
                            checkScrolled(document.body);
                        }
                        if (window.hasDownloaderInstalled) return;
                        window.hasDownloaderInstalled = true;
                        document.addEventListener('click', function(e) {
                            var target = e.target.closest('a');
                            if (target && target.hasAttribute('download') && target.href.startsWith('blob:')) {
                                e.preventDefault();
                                fetch(target.href)
                                    .then(r => r.blob())
                                    .then(blob => {
                                        var reader = new FileReader();
                                        reader.onload = function() {
                                            var base64 = reader.result.split(',')[1];
                                            var filename = target.getAttribute('download') || 'tooldeck_download';
                                            AndroidDownloader.downloadBase64(filename, base64);
                                        };
                                        reader.readAsDataURL(blob);
                                    });
                            }
                        });
                    })();
                """, null)
            }

            override fun onReceivedError(view: WebView, request: WebResourceRequest, error: WebResourceError) {
                if (request.isForMainFrame) {
                    swipeRefresh.isRefreshing = false
                    view.loadUrl("file:///android_asset/offline.html")
                }
            }

            override fun onReceivedHttpError(view: WebView, request: WebResourceRequest, errorResponse: WebResourceResponse) {
                if (request.isForMainFrame && errorResponse.statusCode >= 500) {
                    swipeRefresh.isRefreshing = false
                }
            }

            override fun onReceivedSslError(view: WebView, handler: SslErrorHandler, error: SslError) {
                handler.cancel()
                swipeRefresh.isRefreshing = false
                val errHtml = """
                    <!doctype html>
                    <html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
                    <title>Connection Security Error</title>
                    <style>body{margin:0;min-height:100vh;display:flex;align-items:center;justify-content:center;font-family:sans-serif;background:#0f1e36;color:#f8fafc;text-align:center;padding:24px}
                    .card{max-width:360px;background:#1a3158;padding:24px;border-radius:12px}
                    a{display:inline-block;margin-top:16px;padding:12px 24px;border-radius:8px;background:#1a66ff;color:#fff;text-decoration:none;font-weight:600}</style></head>
                    <body><div class="card"><h3>Secure Connection Issue</h3>
                    <p style="font-size:14px;opacity:.9">Unable to verify HTTPS certificate (Code ${error.primaryError}). Check that your phone date &amp; time are correct and retry.</p>
                    <a href="$startUrl">Retry</a></div></body></html>
                """.trimIndent()
                view.loadDataWithBaseURL(null, errHtml, "text/html", "utf-8", null)
            }
        }

        web.webChromeClient = object : WebChromeClient() {
            override fun onShowFileChooser(
                webView: WebView,
                filePathCallback: ValueCallback<Array<Uri>>,
                fileChooserParams: FileChooserParams
            ): Boolean {
                fileCallback?.onReceiveValue(null)
                fileCallback = filePathCallback

                val intent = Intent(Intent.ACTION_OPEN_DOCUMENT)
                intent.addCategory(Intent.CATEGORY_OPENABLE)
                intent.type = "*/*"
                
                if (fileChooserParams.mode == FileChooserParams.MODE_OPEN_MULTIPLE) {
                    intent.putExtra(Intent.EXTRA_ALLOW_MULTIPLE, true)
                }
                
                intent.addFlags(Intent.FLAG_GRANT_READ_URI_PERMISSION or Intent.FLAG_GRANT_WRITE_URI_PERMISSION)

                return try {
                    chooser.launch(intent)
                    true
                } catch (e: Exception) {
                    fileCallback = null
                    false
                }
            }
        }

        onBackPressedDispatcher.addCallback(this, object : OnBackPressedCallback(true) {
            override fun handleOnBackPressed() {
                if (web.canGoBack()) web.goBack() else finish()
            }
        })

        if (savedInstanceState == null) {
            web.loadUrl(startUrl)
        } else {
            web.restoreState(savedInstanceState)
        }
        createPharmaNotificationChannel()
        requestNotificationPermissionIfNeeded()
        checkForAppUpdate()
    }

    private fun createPharmaNotificationChannel() {
        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.O) {
            val channel = NotificationChannel(
                pharmaChannelId,
                "Medicine Expiry & Stock Alerts",
                NotificationManager.IMPORTANCE_HIGH
            ).apply {
                description = "Alerts for expired and near-expiry medicines in stock"
                enableVibration(true)
            }
            val nm = getSystemService(Context.NOTIFICATION_SERVICE) as NotificationManager
            nm.createNotificationChannel(channel)
        }
    }

    private fun requestNotificationPermissionIfNeeded() {
        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.TIRAMISU) {
            if (ContextCompat.checkSelfPermission(this, Manifest.permission.POST_NOTIFICATIONS) != PackageManager.PERMISSION_GRANTED) {
                notificationPermissionLauncher.launch(Manifest.permission.POST_NOTIFICATIONS)
            }
        }
    }

    private fun displayNativePharmaNotification(id: Int, title: String, summary: String, bigText: String) {
        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.TIRAMISU &&
            ContextCompat.checkSelfPermission(this, Manifest.permission.POST_NOTIFICATIONS) != PackageManager.PERMISSION_GRANTED
        ) {
            return
        }
        createPharmaNotificationChannel()
        val tapIntent = Intent(this, MainActivity::class.java).apply {
            flags = Intent.FLAG_ACTIVITY_SINGLE_TOP or Intent.FLAG_ACTIVITY_CLEAR_TOP
        }
        val piFlags = if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.M) {
            PendingIntent.FLAG_UPDATE_CURRENT or PendingIntent.FLAG_IMMUTABLE
        } else {
            PendingIntent.FLAG_UPDATE_CURRENT
        }
        val pendingIntent = PendingIntent.getActivity(this, id, tapIntent, piFlags)

        val builder = NotificationCompat.Builder(this, pharmaChannelId)
            .setSmallIcon(R.mipmap.ic_launcher)
            .setContentTitle(title)
            .setContentText(summary)
            .setStyle(NotificationCompat.BigTextStyle().bigText(bigText.ifBlank { summary }))
            .setPriority(NotificationCompat.PRIORITY_HIGH)
            .setDefaults(NotificationCompat.DEFAULT_ALL)
            .setAutoCancel(true)
            .setContentIntent(pendingIntent)

        NotificationManagerCompat.from(this).notify(id, builder.build())
    }

    inner class WebAppInterface {
        @JavascriptInterface
        fun setChildScrolled(scrolled: Boolean) {
            jsChildCanScrollUp = scrolled
        }

        @JavascriptInterface
        fun showPharmaNotification(id: Int, title: String, summary: String, bigText: String) {
            runOnUiThread {
                displayNativePharmaNotification(id, title, summary, bigText)
            }
        }

        @JavascriptInterface
        fun downloadBase64(filename: String, base64Data: String) {
            saveAndOptionallyShareBase64(filename, base64Data, filename.endsWith(".pdf", ignoreCase = true))
        }

        @JavascriptInterface
        fun downloadAndShareBase64(filename: String, base64Data: String) {
            saveAndOptionallyShareBase64(filename, base64Data, true)
        }

        private fun saveAndOptionallyShareBase64(rawFilename: String, base64Data: String, autoOpenShare: Boolean) {
            try {
                val safeName = rawFilename.replace(Regex("[^a-zA-Z0-9._-]"), "_").ifBlank { "DMS_Statement.pdf" }
                val isPdf = safeName.endsWith(".pdf", ignoreCase = true)
                val mimeType = if (isPdf) "application/pdf" else "application/octet-stream"
                val decodedBytes = Base64.decode(base64Data, Base64.DEFAULT)

                // 1. Save permanent copy into device Downloads
                if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.Q) {
                    val contentValues = ContentValues().apply {
                        put(MediaStore.MediaColumns.DISPLAY_NAME, safeName)
                        put(MediaStore.MediaColumns.MIME_TYPE, mimeType)
                        put(MediaStore.MediaColumns.RELATIVE_PATH, Environment.DIRECTORY_DOWNLOADS)
                    }
                    val dlUri = contentResolver.insert(MediaStore.Downloads.EXTERNAL_CONTENT_URI, contentValues)
                    if (dlUri != null) {
                        contentResolver.openOutputStream(dlUri)?.use { it.write(decodedBytes) }
                    }
                } else {
                    val downloadsDir = Environment.getExternalStoragePublicDirectory(Environment.DIRECTORY_DOWNLOADS)
                    if (!downloadsDir.exists()) downloadsDir.mkdirs()
                    FileOutputStream(File(downloadsDir, safeName)).use { it.write(decodedBytes) }
                }

                // 2. Write cache copy & open native Android Share Preview automatically after PDF save
                var shareUri: Uri? = null
                if (autoOpenShare) {
                    val exportDir = File(cacheDir, "exports")
                    if (!exportDir.exists()) exportDir.mkdirs()
                    val shareFile = File(exportDir, safeName)
                    FileOutputStream(shareFile).use { it.write(decodedBytes) }
                    shareUri = FileProvider.getUriForFile(
                        this@MainActivity,
                        "$packageName.fileprovider",
                        shareFile
                    )
                }

                runOnUiThread {
                    Toast.makeText(this@MainActivity, "Saved to Downloads: $safeName", Toast.LENGTH_SHORT).show()
                    if (shareUri != null) {
                        try {
                            val shareIntent = Intent(Intent.ACTION_SEND).apply {
                                type = mimeType
                                putExtra(Intent.EXTRA_STREAM, shareUri)
                                putExtra(Intent.EXTRA_SUBJECT, safeName)
                                putExtra(Intent.EXTRA_TITLE, safeName)
                                clipData = ClipData.newRawUri(safeName, shareUri)
                                addFlags(Intent.FLAG_GRANT_READ_URI_PERMISSION)
                            }
                            val chooserIntent = Intent.createChooser(shareIntent, "Share PDF")
                            chooserIntent.addFlags(Intent.FLAG_GRANT_READ_URI_PERMISSION)
                            startActivity(chooserIntent)
                        } catch (shareEx: Exception) {
                            shareEx.printStackTrace()
                            Toast.makeText(this@MainActivity, "PDF saved in Downloads", Toast.LENGTH_LONG).show()
                        }
                    }
                }
            } catch (e: Exception) {
                e.printStackTrace()
                runOnUiThread {
                    Toast.makeText(this@MainActivity, "Download failed", Toast.LENGTH_SHORT).show()
                }
            }
        }
    }

    private fun getInstalledVersionCode(): Long {
        return try {
            val info = if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.TIRAMISU) {
                packageManager.getPackageInfo(packageName, PackageManager.PackageInfoFlags.of(0))
            } else {
                @Suppress("DEPRECATION")
                packageManager.getPackageInfo(packageName, 0)
            }
            if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.P) info.longVersionCode else @Suppress("DEPRECATION") info.versionCode.toLong()
        } catch (e: Exception) {
            1L
        }
    }

    private fun isTrustedUpdateUrl(url: String): Boolean {
        return url.startsWith("https://github.com/laiqahmadkhawaja/DMS/")
            || url.startsWith("https://objects.githubusercontent.com/")
            || url.startsWith("https://release-assets.githubusercontent.com/")
            || url.startsWith("https://mobile.darearqamgrw.io/")
    }

    private fun openConnectionFollowingRedirects(rawUrl: String): HttpURLConnection {
        var currentUrl = rawUrl
        for (hop in 0 until 5) {
            val conn = (URL(currentUrl).openConnection() as HttpURLConnection).apply {
                connectTimeout = 10000
                readTimeout = 20000
                instanceFollowRedirects = false
                setRequestProperty("Accept", "application/json,application/vnd.android.package-archive,*/*")
            }
            val code = conn.responseCode
            if (code == HttpURLConnection.HTTP_MOVED_TEMP
                || code == HttpURLConnection.HTTP_MOVED_PERM
                || code == HttpURLConnection.HTTP_SEE_OTHER
                || code == 307
                || code == 308
            ) {
                val loc = conn.getHeaderField("Location")
                conn.disconnect()
                if (loc.isNullOrBlank() || !isTrustedUpdateUrl(loc)) {
                    throw SecurityException("Untrusted or empty redirect")
                }
                currentUrl = loc
                continue
            }
            return conn
        }
        throw IllegalStateException("Too many redirects")
    }

    private fun checkForAppUpdate() {
        val currentCode = getInstalledVersionCode()
        Thread {
            try {
                val bustUrl = "$updateCheckUrl?t=${System.currentTimeMillis()}"
                val conn = openConnectionFollowingRedirects(bustUrl)
                if (conn.responseCode != 200) {
                    conn.disconnect()
                    return@Thread
                }
                val body = conn.inputStream.bufferedReader().use { it.readText() }
                conn.disconnect()

                val json = JSONObject(body)
                val remoteCode = json.optLong("versionCode", 0L)
                val remoteName = json.optString("versionName", remoteCode.toString())
                val apkUrl = json.optString("apkUrl", "")
                val notes = json.optString("notes", "Latest bug fixes and improvements.")

                if (remoteCode > currentCode && apkUrl.isNotBlank() && isTrustedUpdateUrl(apkUrl)) {
                    runOnUiThread {
                        if (isFinishing || isDestroyed) return@runOnUiThread
                        AlertDialog.Builder(this@MainActivity)
                            .setTitle("New App Update Available (v$remoteName)")
                            .setMessage("$notes\n\nTap 'Update Now' to download and install automatically.")
                            .setPositiveButton("Update Now") { _, _ ->
                                startUpdateFlow(apkUrl, remoteName)
                            }
                            .setNegativeButton("Later", null)
                            .show()
                    }
                }
            } catch (_: Exception) {
                // Silent if offline or release not yet published
            }
        }.start()
    }

    private fun startUpdateFlow(apkUrl: String, versionName: String) {
        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.O && !packageManager.canRequestPackageInstalls()) {
            pendingUpdateApkUrl = apkUrl
            pendingUpdateVersionName = versionName
            Toast.makeText(this, "Enable 'Allow from this source' for app updates", Toast.LENGTH_LONG).show()
            val intent = Intent(Settings.ACTION_MANAGE_UNKNOWN_APP_SOURCES, Uri.parse("package:$packageName"))
            unknownSourcesLauncher.launch(intent)
            return
        }
        downloadAndInstallApk(apkUrl, versionName)
    }

    private fun downloadAndInstallApk(apkUrl: String, versionName: String) {
        val container = LinearLayout(this).apply {
            orientation = LinearLayout.VERTICAL
            setPadding(56, 36, 56, 24)
        }
        val statusText = TextView(this).apply {
            text = "Downloading update v$versionName..."
            textSize = 14f
        }
        val progressBar = ProgressBar(this, null, android.R.attr.progressBarStyleHorizontal).apply {
            isIndeterminate = true
            max = 100
        }
        container.addView(statusText)
        container.addView(progressBar)

        val progressDialog = AlertDialog.Builder(this)
            .setTitle("Updating App")
            .setView(container)
            .setCancelable(false)
            .create()
        progressDialog.show()

        Thread {
            try {
                val conn = openConnectionFollowingRedirects(apkUrl)
                if (conn.responseCode != 200) {
                    throw IllegalStateException("HTTP ${conn.responseCode}")
                }
                val totalBytes = conn.contentLengthLong
                val exportDir = File(cacheDir, "exports").apply { if (!exists()) mkdirs() }
                val apkFile = File(exportDir, "dms-update.apk")

                BufferedInputStream(conn.inputStream).use { input ->
                    FileOutputStream(apkFile).use { output ->
                        val buf = ByteArray(8192)
                        var downloaded = 0L
                        var read: Int
                        var firstChunk = true
                        while (input.read(buf).also { read = it } != -1) {
                            if (firstChunk) {
                                firstChunk = false
                                if (read < 2 || buf[0] != 0x50.toByte() || buf[1] != 0x4B.toByte()) {
                                    throw IllegalStateException("Invalid APK package")
                                }
                            }
                            output.write(buf, 0, read)
                            downloaded += read
                            if (totalBytes > 0) {
                                val pct = ((downloaded * 100) / totalBytes).toInt().coerceIn(0, 100)
                                runOnUiThread {
                                    progressBar.isIndeterminate = false
                                    progressBar.progress = pct
                                    statusText.text = "Downloading v$versionName ($pct%)"
                                }
                            }
                        }
                    }
                }
                conn.disconnect()

                if (apkFile.length() < 100_000L) {
                    throw IllegalStateException("Incomplete APK download")
                }

                val apkUri = FileProvider.getUriForFile(
                    this@MainActivity,
                    "$packageName.fileprovider",
                    apkFile
                )

                runOnUiThread {
                    if (progressDialog.isShowing) progressDialog.dismiss()
                    val installIntent = Intent(Intent.ACTION_VIEW).apply {
                        setDataAndType(apkUri, "application/vnd.android.package-archive")
                        addFlags(Intent.FLAG_GRANT_READ_URI_PERMISSION or Intent.FLAG_ACTIVITY_NEW_TASK)
                    }
                    startActivity(installIntent)
                }
            } catch (e: Exception) {
                e.printStackTrace()
                runOnUiThread {
                    if (progressDialog.isShowing) progressDialog.dismiss()
                    Toast.makeText(this@MainActivity, "Update failed: ${e.message}", Toast.LENGTH_LONG).show()
                }
            }
        }.start()
    }

    override fun onSaveInstanceState(outState: Bundle) {
        super.onSaveInstanceState(outState)
        web.saveState(outState)
    }

    override fun onDestroy() {
        web.destroy()
        super.onDestroy()
    }
}
