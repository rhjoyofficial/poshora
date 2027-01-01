package app.poshora.phone

import android.content.BroadcastReceiver
import android.content.Context
import android.content.Intent
import android.provider.Telephony.Sms.Intents

/** A message has arrived. What is not from a wallet is forgotten here, without a trace. */
class Arrived : BroadcastReceiver() {
    override fun onReceive(context: Context, intent: Intent) {
        if (intent.action != Intents.SMS_RECEIVED_ACTION) return
        val store = Store.of(context)
        if (store.key == null) return
        // A long message comes in pieces.
        val pieces = Intents.getMessagesFromIntent(intent)?.filterNotNull().orEmpty()
        val heard = Wallets.read(pieces.firstOrNull()?.originatingAddress, pieces.joinToString("") { it.messageBody.orEmpty() }) ?: return
        // The shop goes by the time of the network. The one of this phone is for the page here only, and may be wrong.
        store.heard(heard, pieces.first().timestampMillis, System.currentTimeMillis())
        Deliver.soon(context)
    }
}
