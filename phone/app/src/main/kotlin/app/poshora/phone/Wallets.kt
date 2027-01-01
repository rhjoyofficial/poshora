package app.poshora.phone

/** What a message of a wallet says. Nothing else of the message leaves this file. */
sealed interface Heard {
    /** [came] in poisha, [end] the last digits of the number it came from. */
    data class Money(val how: String, val trx: String, val came: Long, val end: String?) : Heard

    /** Money seems to have come, but the wallet writes it in a way that is not known here. */
    data class Strange(val how: String) : Heard
}

/**
 * Knows how the wallets write that money came. Everything else is null at once.
 *
 * Who sends money may add a note of their own, and it stands in the message. So the sum and the sender are
 * only read from the beginning, before that note, and the TrxID is the last one, which stands after it.
 */
object Wallets {
    private const val SUM = """(?:Tk|BDT|৳)\.?\s*([\d,]+(?:\.\d{1,2})?)"""
    private const val WHO = """(\+?[\d*xX-]{3,16})"""

    private class Wallet(val how: String, val names: Set<String>, vararg starts: String) {
        val starts = starts.map { Regex("^$it", RegexOption.IGNORE_CASE) }
    }

    private val all = listOf(
        Wallet(
            "bkash", setOf("bkash"),
            """You have received (?:payment |deposit )?(?:of )?$SUM from $WHO""",
            """Cash ?(?:In|Out) $SUM from $WHO""",
        ),
        Wallet("nagad", setOf("nagad"), """(?:Money|Payment|Cash ?In|Cash ?Out) Received\.?\s+Amount:?\s*$SUM\s+(?:Sender|Customer|Uddokta|From):?\s*$WHO"""),
        Wallet("rocket", setOf("16216", "rocket"), """$SUM (?:is |has been )?received from (?:A/C)?:?\s*$WHO"""),
        Wallet("upay", setOf("upay"), """(?:You have received )?$SUM (?:is |has been )?(?:received )?from $WHO"""),
        Wallet("cellfin", setOf("cellfin"), """(?:You have received )?$SUM (?:is |has been )?(?:received )?from (?:A/C)?:?\s*$WHO"""),
    )

    private val trxId = Regex("""\b(?:Trx|Tx|Txn|Transaction)\s?ID\b\s*[:.]?\s*([A-Z0-9]{6,20})\b""", RegexOption.IGNORE_CASE)
    private val anySum = Regex(SUM, RegexOption.IGNORE_CASE)
    private val soundsLikeIncome = Regex("receiv|cash ?in|credited|added to your|পেয়েছেন|এসেছে|জমা", RegexOption.IGNORE_CASE)

    /** Whether it is worth looking at all. The exact name, so "my-bkash" or a private number is nobody. */
    private fun of(sender: String?) = sender?.trim()?.lowercase()?.let { name -> all.firstOrNull { name in it.names } }

    fun read(sender: String?, message: String): Heard? {
        val wallet = of(sender) ?: return null
        val text = tidy(message)
        val trx = trxId.findAll(text).lastOrNull()?.groupValues?.get(1)?.uppercase()
        val start = wallet.starts.firstNotNullOfOrNull { it.find(text) }
        val came = start?.let { poisha(it.groupValues[1]) }
        if (start != null && came != null && trx != null && trx.any(Char::isDigit)) {
            return Heard.Money(wallet.how, trx, came, end(start.groupValues[2]))
        }
        return if (start != null || (trx != null && anySum.containsMatchIn(text) && soundsLikeIncome.containsMatchIn(text))) Heard.Strange(wallet.how) else null
    }

    private fun tidy(message: String) = buildString {
        for (sign in message) append(if (sign in '০'..'৯') '0' + (sign - '০') else sign)
    }.replace(Regex("[\\s\\u00a0\\u200b-\\u200f\\ufeff]+"), " ").trim()

    /** "1,250.50" is 125050. */
    private fun poisha(sum: String): Long? {
        val parts = sum.replace(",", "").split('.')
        val taka = parts[0].takeIf { it.length in 1..9 }?.toLongOrNull() ?: return null
        return (taka * 100 + (parts.getOrNull(1)?.padEnd(2, '0')?.toLong() ?: 0)).takeIf { it > 0 }
    }

    /** "01712***678" shows three digits at its end, a whole number gives its last four. */
    private fun end(number: String) = number.takeLastWhile(Char::isDigit).takeLast(4).takeIf { it.length >= 3 }
}
