package app.poshora.phone

import java.io.IOException
import java.net.HttpURLConnection
import java.net.URL
import org.json.JSONArray
import org.json.JSONObject

/** Talks to the shop. It can join, hand in what came, and leave. There is nothing it could ask for. */
object Door {
    class Answer(val status: Int, val body: JSONObject?)

    fun join(code: String, name: String) = post("/join", JSONObject().put("code", code).put("name", name), null)

    /** [reads] is whether Android lets this app see messages. Without it the phone is there and hears nothing. */
    fun tell(lines: List<Line>, strange: String?, reads: Boolean, key: String): Int {
        val texts = JSONArray()
        for (line in lines) {
            texts.put(JSONObject().put("how", line.how).put("trx", line.trx).put("came", line.came).put("at", line.at / 1000).apply { line.end?.let { put("end", it) } })
        }
        return post("", JSONObject().put("texts", texts).put("strange", strange).put("reads", reads), key).status
    }

    fun leave(key: String) = post("/leave", JSONObject(), key).status

    @Throws(IOException::class)
    private fun post(path: String, body: JSONObject, key: String?): Answer {
        val line = URL("${BuildConfig.HOST}/hooks/pay-phone$path").openConnection() as HttpURLConnection
        try {
            line.requestMethod = "POST"
            line.connectTimeout = 15_000
            line.readTimeout = 20_000
            line.instanceFollowRedirects = false
            line.doOutput = true
            line.setRequestProperty("Content-Type", "application/json")
            line.setRequestProperty("Accept", "application/json")
            key?.let { line.setRequestProperty("Authorization", "Bearer $it") }
            line.outputStream.use { it.write(body.toString().toByteArray()) }
            val status = line.responseCode
            val text = if (status == 200) line.inputStream.bufferedReader().use { it.readText() } else ""
            return Answer(status, runCatching { JSONObject(text) }.getOrNull())
        } finally {
            line.disconnect()
        }
    }
}
