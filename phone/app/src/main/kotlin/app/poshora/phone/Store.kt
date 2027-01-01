package app.poshora.phone

import android.content.ContentValues
import android.content.Context
import android.content.SharedPreferences
import android.database.sqlite.SQLiteDatabase
import android.database.sqlite.SQLiteOpenHelper

/** One line of money that came, as it is told to the shop: [at] is the time of the network, [got] the time of this phone. */
class Line(val id: Long, val how: String, val trx: String, val came: Long, val end: String?, val at: Long, val got: Long, val sent: Boolean)

/** What this phone keeps: the key of the shop, and the money it has heard of in the last days. Never a message. */
class Store private constructor(context: Context) : SQLiteOpenHelper(context, "poshora", null, 2) {
    private val notes: SharedPreferences = context.getSharedPreferences("poshora", Context.MODE_PRIVATE)

    val key get() = notes.getString("key", null)
    val shop get() = notes.getString("shop", null).orEmpty()
    val told get() = notes.getLong("told", 0)
    val strange get() = notes.getString("strange", null)

    /** The shop has taken this phone off. */
    val wasTakenOff get() = notes.getBoolean("off", false)

    fun join(key: String, shop: String) = notes.edit { clear().putString("key", key).putString("shop", shop) }

    fun leave(takenOff: Boolean) {
        notes.edit { clear().putBoolean("off", takenOff) }
        writableDatabase.delete("lines", null, null)
    }

    fun heard(what: Heard, at: Long, got: Long) {
        when (what) {
            is Heard.Strange -> notes.edit { putString("strange", what.how) }
            is Heard.Money -> writableDatabase.insertWithOnConflict("lines", null, ContentValues().apply {
                put("how", what.how); put("trx", what.trx); put("came", what.came); put("sender_end", what.end); put("sent_at", at); put("got_at", got)
            }, SQLiteDatabase.CONFLICT_IGNORE)
        }
    }

    fun waiting(most: Int) = lines("sent = 0", "id", most)

    fun newest(most: Int) = lines(null, "id desc", most)

    fun howManyWait() = readableDatabase.compileStatement("select count(*) from lines where sent = 0").use { it.simpleQueryForLong() }

    fun toldOf(lines: List<Line>, strange: String?, now: Long) {
        for (line in lines) writableDatabase.execSQL("update lines set sent = 1 where id = ?", arrayOf(line.id))
        // What the shop has not heard stays, however old the clock says it is.
        writableDatabase.execSQL("delete from lines where sent = 1 and (got_at < ? or got_at > ?)", arrayOf(now - 7 * DAY, now + DAY))
        notes.edit { putLong("told", now).also { if (this@Store.strange == strange) it.remove("strange") } }
    }

    private fun lines(where: String?, order: String, most: Int): List<Line> =
        readableDatabase.query("lines", arrayOf("id", "how", "trx", "came", "sender_end", "sent_at", "got_at", "sent"), where, null, null, null, order, most.toString()).use {
            List(it.count) { _ ->
                it.moveToNext()
                Line(it.getLong(0), it.getString(1), it.getString(2), it.getLong(3), it.getString(4), it.getLong(5), it.getLong(6), it.getInt(7) == 1)
            }
        }

    override fun onCreate(db: SQLiteDatabase) = db.execSQL(
        "create table lines (id integer primary key autoincrement, how text not null, trx text not null, came integer not null, sender_end text, sent_at integer not null, got_at integer not null, sent integer not null default 0, unique (how, trx))",
    )

    override fun onUpgrade(db: SQLiteDatabase, from: Int, to: Int) {
        db.execSQL("drop table lines")
        onCreate(db)
    }

    companion object {
        const val DAY = 86_400_000L

        @Volatile private var one: Store? = null

        fun of(context: Context) = one ?: synchronized(this) { one ?: Store(context.applicationContext).also { one = it } }
    }
}

private inline fun SharedPreferences.edit(work: SharedPreferences.Editor.() -> Unit) {
    val editor = edit()
    editor.work()
    editor.apply()
}
