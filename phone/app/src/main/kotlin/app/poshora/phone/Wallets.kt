package app.poshora.phone

import java.text.Normalizer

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
 * Who sends money may add a note of their own, and it stands in the message. So the sum and the sender are only
 * read from the beginning, before that note. The TrxID must be the only one and the message must end behind it in a
 * way that is known: then no other number is left that could be the true one. In all other cases a person looks.
 */
object Wallets {
    private const val TAKA = "(?:Tk|BDT|Taka|টাকা|৳)"
    private const val SUM = """$TAKA\.?\s*([\d,]+(?:\.\d{1,2})?)"""
    private const val WHO = """(\+?\d(?:[\d -]{1,18}\d)?(?![\d*xX])|[\d*xX]+)"""

    private class Wallet(val how: String, val names: Set<String>, vararg starts: String) {
        val starts = starts.map { Regex("^$it", RegexOption.IGNORE_CASE) }
    }

    private val all = listOf(
        Wallet(
            "bkash", setOf("bkash"),
            """You have received (?:payment |deposit )?(?:of )?$SUM from $WHO""",
            """Cash[ -]?(?:In|Out) $SUM from $WHO""",
        ),
        Wallet("nagad", setOf("nagad"), """(?:Money|Payment|Cash[ -]?In|Cash[ -]?Out) Received\.?\s+Amount:?\s*$SUM\s+(?:Sender|Customer|Uddokta|From):?\s*$WHO"""),
        Wallet("rocket", setOf("16216", "rocket"), """$SUM (?:is |has been )?received from (?:A/C)?:?\s*$WHO"""),
        Wallet("upay", setOf("upay"), """You have received $SUM from $WHO""", """$SUM (?:is |has been )?received from $WHO"""),
        Wallet("cellfin", setOf("cellfin"), """You have received $SUM from (?:A/C)?:?\s*$WHO""", """$SUM (?:is |has been )?received from (?:A/C)?:?\s*$WHO"""),
    )

    private val trxId = Regex("""\b(?:Trx|Tx|Txn|Transaction)\s?ID\s*[:.]?\s*([A-Za-z0-9]{6,40})""", RegexOption.IGNORE_CASE)
    private val trxWord = Regex("Trx|Txn|\\bTx|Transaction", RegexOption.IGNORE_CASE)

    /** What may stand behind the TrxID: the balance, the day, the time, and nothing else. */
    private val ending = Regex(
        """[.,;]?\s*(?:Balance:?\s*$SUM[.,;]?)?\s*(?:(?:at|on|Date):?)?\s*(?:\d{1,4}[/-](?:\d{1,2}|[A-Z]{3})[/-]\d{2,4})?,?\s*(?:\d{1,2}:\d{2}(?::\d{2})?\s*(?:[ap]m)?)?\.?""",
        RegexOption.IGNORE_CASE,
    )
    private val anySum = Regex("""$SUM|\d\s*$TAKA""", RegexOption.IGNORE_CASE)
    private val soundsLikeIncome = Regex(whole("receiv|cash[ -]?in|credited|deposited|added to|পেয়েছেন|এসেছে|জমা|গ্রহণ"), RegexOption.IGNORE_CASE)

    /** Money of the wallet itself. No buyer has sent it, so there is nothing to look at. */
    private val ofTheWallet = Regex(whole("cash ?back|bonus|loan|refund|interest|reward|ক্যাশব্যাক|বোনাস|লোন|ঋণ|রিফান্ড"), RegexOption.IGNORE_CASE)
    private val takenBack = Regex(whole("revers|cancel|unsuccessful|failed|pending|on hold|request|within \\d+ hours|বাতিল|ব্যর্থ|অপেক্ষ"), RegexOption.IGNORE_CASE)

    /** Money with the number of a person behind it is not from the wallet, whatever the note of that person says. */
    private val person = Regex("""(?<!\d)(?:88)?01[\d*xX]{3}""")
    private val goesOut = Regex("""^(?:Send Money|Money Sent|(?:Payment|Cash[ -]?Out) $SUM to)\b""", RegexOption.IGNORE_CASE)

    /** So long is the number of these. One that is longer has the next word stuck to it. */
    private val lengths = mapOf("bkash" to 10, "nagad" to 8)

    /** Whether it is worth looking at all. The exact name, so "my-bkash" or a private number is nobody. */
    private fun of(sender: String?) = sender?.trim()?.lowercase()?.let { name -> all.firstOrNull { name in it.names } }

    fun read(sender: String?, message: String): Heard? {
        val wallet = of(sender) ?: return null
        val text = tidy(message)
        val id = trxId.findAll(text).singleOrNull()?.takeIf { trxWord.findAll(text).count() == 1 && ending.matches(text.substring(it.range.last + 1)) }
        val start = wallet.starts.firstNotNullOfOrNull { it.find(text) }
        val came = start?.let { poisha(it.groupValues[1]) }
        val trx = id?.groupValues?.get(1)?.takeIf { isOne(wallet.how, it) }
        if (start != null && came != null && trx != null && !takenBack.containsMatchIn(text)) {
            return Heard.Money(wallet.how, trx.uppercase(), came, end(start.groupValues[2]))
        }
        val ofNobody = ofTheWallet.containsMatchIn(text) && !person.containsMatchIn(text)
        val maybe = trxWord.containsMatchIn(text) && anySum.containsMatchIn(text) && soundsLikeIncome.containsMatchIn(text) && !ofNobody && !goesOut.containsMatchIn(text)
        return if (start != null || maybe) Heard.Strange(wallet.how) else null
    }

    /** Small and large letters together, or a word behind a long number, mean that the next word is stuck to it. */
    private fun isOne(how: String, id: String) = (lengths[how]?.let { id.length == it } ?: (id.length <= 20 && id.any(Char::isDigit))) &&
        !(id.any(Char::isLowerCase) && id.any(Char::isUpperCase)) && !stuck.matches(id)

    private val stuck = Regex("""\d{8,}[A-Za-z]{2,}""")

    private fun tidy(message: String) = whole(buildString {
        for (sign in message) append(if (sign in '০'..'৯') '0' + (sign - '০') else sign)
    }).replace(Regex("[\\s\\u00a0\\u200b-\\u200f\\ufeff]+"), " ").trim()

    /** Some letters of Bangla can be written in two ways that look the same. */
    private fun whole(text: String): String = Normalizer.normalize(text, Normalizer.Form.NFC)

    /** "1,250.50" is 125050. */
    private fun poisha(sum: String): Long? {
        val parts = sum.replace(",", "").split('.')
        val taka = parts[0].takeIf { it.length in 1..9 }?.toLongOrNull() ?: return null
        return (taka * 100 + (parts.getOrNull(1)?.padEnd(2, '0')?.toLong() ?: 0)).takeIf { it > 0 }
    }

    /** A whole number gives its last four digits, "01712***678" the three it shows. What is neither says nothing. */
    private fun end(number: String): String? {
        val signs = number.filterNot { it == ' ' || it == '-' || it == '+' }
        val whole = signs.removePrefix("88").length
        // A twelfth digit behind a blank may belong to what comes next.
        if (signs.all(Char::isDigit)) return signs.takeIf { whole == 11 || (whole == 12 && ' ' !in number) }?.takeLast(4)
        return signs.takeLastWhile(Char::isDigit).takeLast(4).takeIf { it.length >= 3 }
    }
}
