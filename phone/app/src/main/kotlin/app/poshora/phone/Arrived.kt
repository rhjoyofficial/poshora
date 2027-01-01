package app.poshora.phone

import android.content.BroadcastReceiver
import android.content.Context
import android.content.Intent
import android.provider.Telephony.Sms.Intents
import kotlin.math.abs

/** A message has arrived. What is not from a wallet is forgotten here, without a trace. */
class Arrived : BroadcastReceiver() {
    override fun onReceive(context: Context, intent: Intent) {
        if (intent.action != Intents.SMS_RECEIVED_ACTION) return
        val store = Store.of(context)
        if (store.key == null) return
        // A long message comes in pieces.
        val pieces = Intents.getMessagesFromIntent(intent)?.filterNotNull().orEmpty()
        val heard = Wallets.read(pieces.firstOrNull()?.originatingAddress, pieces.joinToString("") { it.messageBody.orEmpty() }) ?: return
        store.heard(heard, time(pieces.first().timestampMillis, System.currentTimeMillis()))
        Deliver.soon(context)
    }

    companion object {
        /** The time of the network says when the money came. Some networks send nonsense, then it is now. */
        fun time(network: Long, now: Long) = if (abs(now - network) < 3 * Store.DAY && network <= now + 600_000) network else now
    }
}
