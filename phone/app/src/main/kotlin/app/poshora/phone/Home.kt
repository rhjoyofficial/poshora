package app.poshora.phone

import android.Manifest.permission.RECEIVE_SMS
import android.app.Activity
import android.app.AlertDialog
import android.content.Intent
import android.content.pm.PackageManager
import android.net.Uri
import android.os.Build
import android.os.Bundle
import android.provider.Settings
import android.text.format.DateUtils
import android.view.LayoutInflater
import android.view.View
import android.view.WindowInsets
import android.widget.Button
import android.widget.EditText
import android.widget.LinearLayout
import android.widget.TextView
import java.io.IOException
import java.text.DateFormat
import java.text.NumberFormat
import java.util.Date
import java.util.Locale
import java.util.concurrent.Executors

/** The only page: join a shop, allow the messages, see that it works. */
class Home : Activity() {
    private val store by lazy { Store.of(this) }
    private val away = Executors.newSingleThreadExecutor()
    private var refused = false

    override fun onCreate(saved: Bundle?) {
        super.onCreate(saved)
        setContentView(R.layout.home)
        findViewById<View>(R.id.page).setOnApplyWindowInsetsListener { page, insets ->
            if (Build.VERSION.SDK_INT >= 30) {
                val edge = insets.getInsets(WindowInsets.Type.systemBars() or WindowInsets.Type.ime() or WindowInsets.Type.displayCutout())
                page.setPadding(edge.left, edge.top, edge.right, edge.bottom)
            }
            insets
        }
        refused = saved?.getBoolean("refused") ?: false
        button(R.id.join) { join() }
        button(R.id.allow) { if (refused) openSettings() else requestPermissions(arrayOf(RECEIVE_SMS), 1) }
        // Not every phone has this page.
        button(R.id.battery) { runCatching { startActivity(Intent(Settings.ACTION_IGNORE_BATTERY_OPTIMIZATION_SETTINGS)) }.onFailure { openSettings() } }
        button(R.id.sleep) { openSettings() }
        button(R.id.leave) { askToLeave() }
        findViewById<EditText>(R.id.code).setOnEditorActionListener { _, _, _ -> join(); true }
    }

    override fun onSaveInstanceState(out: Bundle) {
        super.onSaveInstanceState(out)
        out.putBoolean("refused", refused)
    }

    override fun onResume() {
        super.onResume()
        show()
        if (store.key != null) {
            Deliver.keepAlive(this)
            away.execute { Deliver.handIn(this); runOnUiThread(::show) }
        }
    }

    override fun onDestroy() {
        away.shutdown()
        super.onDestroy()
    }

    override fun onRequestPermissionsResult(request: Int, rights: Array<out String>, answers: IntArray) {
        refused = answers.isNotEmpty() && answers[0] != PackageManager.PERMISSION_GRANTED && !shouldShowRequestPermissionRationale(RECEIVE_SMS)
        show()
    }

    private fun show() {
        if (isDestroyed) return
        val joined = store.key != null
        val allowed = Deliver.mayRead(this)
        visible(R.id.joining, !joined)
        visible(R.id.allowing, joined && !allowed)
        visible(R.id.working, joined && allowed)
        visible(R.id.leave, joined)
        visible(R.id.shop, joined)
        text(R.id.shop, store.shop)
        text(R.id.title, getString(if (!joined) R.string.join_title else if (!allowed) R.string.allow_title else if (isSilent()) R.string.silent_title else R.string.works_title))
        visible(R.id.taken_off, !joined && store.wasTakenOff)
        text(R.id.allow_lead, getString(if (refused) R.string.allow_blocked else R.string.allow_lead))
        text(R.id.allow, getString(if (refused) R.string.open_settings else R.string.allow))
        if (joined && allowed) showWork()
    }

    /** More than a day without a word to the shop. To say that all is well would not be true. */
    private fun isSilent() = store.told != 0L && System.currentTimeMillis() - store.told > Store.DAY

    private fun showWork() {
        // Android takes the rights of an app back when nobody opens it for months, and this one is never opened.
        visible(R.id.sleeping, Build.VERSION.SDK_INT >= 30 && !packageManager.isAutoRevokeWhitelisted)
        val waiting = store.howManyWait()
        text(R.id.told, if (store.told == 0L) getString(R.string.told_never) else getString(R.string.told, time(store.told)))
        visible(R.id.waiting, waiting > 0)
        text(R.id.waiting, getString(R.string.waiting, waiting.toString()))
        val list = findViewById<LinearLayout>(R.id.lines)
        list.removeAllViews()
        val lines = store.newest(5)
        text(R.id.lines_title, getString(if (lines.isEmpty()) R.string.lines_none else R.string.lines))
        for (line in lines) {
            val row = LayoutInflater.from(this).inflate(R.layout.line, list, false)
            row.findViewById<TextView>(R.id.how).text = getString(names.getValue(line.how))
            row.findViewById<TextView>(R.id.came).text = getString(R.string.taka, NumberFormat.getNumberInstance(Locale.US).format(line.came / 100.0))
            row.findViewById<TextView>(R.id.trx).text = line.trx
            row.findViewById<TextView>(R.id.at).text = time(line.got)
            list.addView(row)
        }
    }

    private fun join() {
        val code = findViewById<EditText>(R.id.code).text.toString()
        if (code.count(Char::isLetterOrDigit) != 8) return problem(R.string.code_short)
        busy(true)
        away.execute {
            val answer = try {
                Door.join(code, "${Build.MANUFACTURER} ${Build.MODEL}")
            } catch (_: IOException) {
                null
            }
            val key = answer?.body?.optString("key").orEmpty()
            if (answer?.status == 200 && key.isNotEmpty()) {
                store.join(key, answer.body?.optString("shop").orEmpty())
                Deliver.keepAlive(this)
                Deliver.handIn(this)
            }
            runOnUiThread {
                busy(false)
                problem(when {
                    store.key != null -> null
                    answer == null -> R.string.no_line
                    answer.status == 422 -> R.string.code_wrong
                    answer.status == 409 -> R.string.code_full
                    answer.status == 429 -> R.string.code_often
                    else -> R.string.no_answer
                })
                show()
            }
        }
    }

    private fun askToLeave() {
        AlertDialog.Builder(this).setTitle(R.string.leave_sure).setMessage(R.string.leave_hint)
            .setNegativeButton(R.string.stay, null)
            .setPositiveButton(R.string.leave) { _, _ ->
                val key = store.key
                store.leave(takenOff = false)
                Deliver.stop(this)
                show()
                // Without internet the shop still shows this phone as silent, and the owner can take it off there.
                if (key != null) away.execute { runCatching { Door.leave(key) } }
            }.show()
    }

    private fun openSettings() = startActivity(Intent(Settings.ACTION_APPLICATION_DETAILS_SETTINGS, Uri.fromParts("package", packageName, null)))

    private fun busy(yes: Boolean) {
        findViewById<Button>(R.id.join).isEnabled = !yes
        text(R.id.join, getString(if (yes) R.string.joining else R.string.join))
        if (yes) problem(null)
    }

    private fun problem(what: Int?) {
        if (isDestroyed) return
        visible(R.id.problem, what != null)
        text(R.id.problem, what?.let(::getString).orEmpty())
    }

    private fun time(at: Long): String =
        if (DateUtils.isToday(at)) DateFormat.getTimeInstance(DateFormat.SHORT, Locale.US).format(Date(at)) else DateUtils.formatDateTime(this, at, DateUtils.FORMAT_SHOW_DATE or DateUtils.FORMAT_ABBREV_MONTH)

    private fun visible(id: Int, yes: Boolean) { findViewById<View>(id).visibility = if (yes) View.VISIBLE else View.GONE }

    private fun text(id: Int, what: String) { findViewById<TextView>(id).text = what }

    private fun button(id: Int, work: () -> Unit) = findViewById<View>(id).setOnClickListener { work() }

    private companion object {
        val names = mapOf("bkash" to R.string.bkash, "nagad" to R.string.nagad, "rocket" to R.string.rocket, "upay" to R.string.upay, "cellfin" to R.string.cellfin)
    }
}
