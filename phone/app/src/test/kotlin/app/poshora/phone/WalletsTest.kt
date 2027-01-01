package app.poshora.phone

import org.junit.Assert.assertEquals
import org.junit.Assert.assertNull
import org.junit.Test

/** The texts are put together from samples, with made-up numbers. Real ones of each wallet belong here as soon as we have them. */
class WalletsTest {
    private fun money(how: String, trx: String, came: Long, end: String?) = Heard.Money(how, trx, came, end)

    @Test fun moneyThatCame() {
        val bkash = "from 01712345678. Ref 12. Fee Tk 0.00. Balance Tk 9,234.56. TrxID 9J70KQ2M5T at 01/01/2027 12:30"
        val nagad = "Sender: 01812345679\nRef: N/A\nTxnID: 71ABC234\nBalance: Tk 8,000.00\n01/01/2027 12:30"
        val cases = listOf(
            Triple("bKash", "You have received Tk 570.00 $bkash", money("bkash", "9J70KQ2M5T", 57000, "5678")),
            Triple("BKASH", "You have received Tk 12,570.50 $bkash", money("bkash", "9J70KQ2M5T", 1257050, "5678")),
            Triple(" bKash ", "You have received payment Tk 570.00 $bkash", money("bkash", "9J70KQ2M5T", 57000, "5678")),
            Triple("bKash", "You have received payment of Tk. 570 $bkash", money("bkash", "9J70KQ2M5T", 57000, "5678")),
            Triple("bKash", "You have received Tk 570.00 from 01712345678.Fee Tk 0.00.Balance Tk 1.00.TrxID 9J70KQ2M5T at 01/01/2027 12:30", money("bkash", "9J70KQ2M5T", 57000, "5678")),
            Triple("bKash", "Cash In Tk 1,000.00 from 01712345678 successful. Fee Tk 0.00. Balance Tk 2.00. TrxID 9J70KQ2M5T at 01/01/2027", money("bkash", "9J70KQ2M5T", 100000, "5678")),
            Triple("bKash", "Cash Out Tk 1,000.00 from 01712345678 successful. Fee Tk 0.00. TrxID 9J70KQ2M5T at 01/01/2027", money("bkash", "9J70KQ2M5T", 100000, "5678")),
            Triple("bKash", "You have received Tk ৫৭০.০০ from ০১৭১২৩৪৫৬৭৮. TrxID 9J70KQ2M5T", money("bkash", "9J70KQ2M5T", 57000, "5678")),
            Triple("NAGAD", "Money Received.\nAmount: Tk 570.00\n$nagad", money("nagad", "71ABC234", 57000, "5679")),
            Triple("Nagad", "Money Received.\r\nAmount: Tk 1,570.5\r\n$nagad", money("nagad", "71ABC234", 157050, "5679")),
            Triple("NAGAD", "Payment Received.\nAmount: Tk 570.00\nCustomer: 01812345679\nTxnID: 71ABC234", money("nagad", "71ABC234", 57000, "5679")),
            Triple("NAGAD", "Cash In Received.\nAmount: Tk 570.00\nUddokta: 01812345679\nTxnID: 71ABC234\nBalance: Tk 1.00", money("nagad", "71ABC234", 57000, "5679")),
            Triple("16216", "Tk570.00 received from A/C:01712***678 Fee:Tk0.00, Your A/C Balance: Tk1,000.00 TxnId:1234567890 Date:01-JAN-27 12:30:00 pm.", money("rocket", "1234567890", 57000, "678")),
            Triple("16216", "Tk570.00 received from A/C:017123456781 Fee:Tk0.00, TxnId:1234567890", money("rocket", "1234567890", 57000, "6781")),
            Triple("Rocket", "Tk 570 has been received from A/C: ***5678. TxnID: 1234567890", money("rocket", "1234567890", 57000, "5678")),
            Triple("16216", "Tk570.00 received from A/C:01712******* TxnId:1234567890", money("rocket", "1234567890", 57000, null)),
            Triple("upay", "Tk. 570.00 has been received from 01912345670. Ref- . Balance Tk. 1,000.00. TrxID 01HXY7Z9 at 01/01/2027", money("upay", "01HXY7Z9", 57000, "5670")),
            Triple("UPAY", "You have received Tk. 570.00 from 01912345670. Balance Tk. 1.00. TrxID 01HXY7Z9", money("upay", "01HXY7Z9", 57000, "5670")),
            Triple("CellFin", "You have received BDT 570.00 from 01912345670. TrxID: CF12345678", money("cellfin", "CF12345678", 57000, "5670")),
            Triple("cellfin", "BDT 570 received from A/C: ***4567. Transaction ID: CF12345678", money("cellfin", "CF12345678", 57000, "4567")),
        )
        for ((sender, text, what) in cases) assertEquals(text, what, Wallets.read(sender, text))
        assertEquals(20, cases.size)
    }

    @Test fun nothingPrivateIsTaken() {
        val real = "You have received Tk 570.00 from 01712345678. Fee Tk 0.00. TrxID 9J70KQ2M5T at 01/01/2027 12:30"
        val cases = listOf(
            "+8801712345678" to real, "01712345678" to real, "my-bKash" to real, "bKash1" to real, "b Kash" to real, null to real, "" to real, "16247" to real,
            "bKash" to "Your bKash verification code is 123456. Never share it with anyone.",
            "bKash" to "Send Money Tk 500.00 to 01712345678 successful. Ref 1. Fee Tk 5.00. Balance Tk 1.00. TrxID 9J70KQ2M5T at 01/01/2027",
            "bKash" to "Payment Tk 500.00 to Shop successful. Balance Tk 1.00. TrxID 9J70KQ2M5T at 01/01/2027",
            "bKash" to "Cash Out Tk 500.00 to 01712345678 successful. Fee Tk 9.25. Balance Tk 1.00. TrxID 9J70KQ2M5T",
            "bKash" to "Get Tk 50 cashback on your next recharge! Offer ends soon.",
            "NAGAD" to "Money Sent.\nAmount: Tk 500.00\nReceiver: 01712345678\nTxnID: 71ABC234\nBalance: Tk 1.00".replace("Receiver", "To"),
            "NAGAD" to "Your OTP is 4321",
            "16216" to "Your Rocket PIN was changed.",
            "Mother" to "Tk 500 received from your brother, call me",
            "BANK" to "BDT 90,000.00 credited to A/C ***123. Balance BDT 1,00,000.00",
            "upay" to "Dear customer, pay your bill with upay",
            "Grameenphone" to "You have received 1GB. TrxID 9J70KQ2M5T Tk 20",
        )
        for ((sender, text) in cases) assertNull("$sender: $text", Wallets.read(sender, text))
        assertEquals(20, cases.size)
    }

    /** The note of who sends the money stands in the message. It cannot make 1 taka into 5,000, and a second TrxID is for a person. */
    @Test fun aNoteOfTheSenderChangesNothing() {
        assertEquals(
            money("bkash", "REAL123456", 100, "5678"),
            Wallets.read("bKash", "You have received Tk 1.00 from 01712345678. Ref You have received Tk 5,000.00 from 01899999999. Fee Tk 0.00. Balance Tk 1.00. TrxID REAL123456 at 01/01/2027"),
        )
        assertEquals(
            Heard.Strange("bkash"),
            Wallets.read("bKash", "You have received Tk 1.00 from 01712345678. Ref You have received Tk 5,000.00 from 01899999999. TrxID FAKE123456. Fee Tk 0.00. Balance Tk 1.00. TrxID REAL123456 at 01/01/2027"),
        )
        assertEquals(
            Heard.Strange("nagad"),
            Wallets.read("NAGAD", "Money Received.\nAmount: Tk 1.00\nSender: 01812345679\nRef: Amount: Tk 5000 TxnID: FAKE1234\nTxnID: 71ABC234\nBalance: Tk 1.00"),
        )
    }

    @Test fun aNewWayOfWritingIsToldWithoutTheText() {
        val new = listOf(
            "bKash" to "Tk 570.00 added to your bKash account by 01712345678. TrxID 9J70KQ2M5T",
            "bKash" to "আপনি 570.00 টাকা পেয়েছেন, ৳570.00. TrxID 9J70KQ2M5T",
            "bKash" to "You have received Tk 570.00 from 01712345678. Number 9J70KQ2M5T",
            "bKash" to "You have received Tk 0.00 from 01712345678. TrxID 9J70KQ2M5T",
        )
        for ((sender, text) in new) assertEquals(text, Heard.Strange("bkash"), Wallets.read(sender, text))
    }

    private val rest = "from 01712345678. Fee Tk 0.00. TrxID 9J70KQ2M5T at 01/01/2027"

    @Test fun otherWordsForTheSame() {
        val cases = listOf(
            "You have received Taka 570.00 $rest" to money("bkash", "9J70KQ2M5T", 57000, "5678"),
            "Cash-In Tk 570.00 $rest" to money("bkash", "9J70KQ2M5T", 57000, "5678"),
            "You have received Tk 570.00 from 01712 345 678. TrxID 9J70KQ2M5T" to money("bkash", "9J70KQ2M5T", 57000, "5678"),
            "You have received Tk 570.00 from +8801712-345678. TrxID9J70KQ2M5T" to money("bkash", "9J70KQ2M5T", 57000, "5678"),
            "You have received Tk 570.00 from 01712345678. TrxID ABCDEFGHJK" to money("bkash", "ABCDEFGHJK", 57000, "5678"),
            "You have received Tk 570.00 from 017123. TrxID 9J70KQ2M5T" to money("bkash", "9J70KQ2M5T", 57000, null),
        )
        for ((text, what) in cases) assertEquals(text, what, Wallets.read("bKash", text))
    }

    @Test fun whatIsNotSureIsForAPerson() {
        val cases = listOf(
            "You have received Tk 570.00 from 01712345678. TrxID 9J70KQ2M5Tat 01/01/2027",
            "You have received Tk 570.00 from 01712345678 was reversed. TrxID 9J70KQ2M5T",
            "You have received Tk 570.00 from 01712345678. TrxID RECEIVED",
            "আপনি 570.00 টাকা পেয়েছেন। TrxID 9J70KQ2M5T",
            "570 টাকা গ্রহণ করা হয়েছে। TrxID 9J70KQ2M5T",
            "570 টাকা পে\u09df\u09c7ছেন, টাকা এসেছে। TrxID 9J70KQ2M5T",
        )
        for (text in cases) assertEquals(text, Heard.Strange("bkash"), Wallets.read("bKash", text))
        // The two ways to write this letter are one.
        assertEquals(Heard.Strange("bkash"), Wallets.read("bKash", "570 টাকা পে\u09df" + "েছেন। TrxID 9J70KQ2M5T"))
        assertEquals(Heard.Strange("bkash"), Wallets.read("bKash", "570 টাকা পে\u09af\u09bc" + "েছেন। TrxID 9J70KQ2M5T"))
    }

    /** The true number is written in a way we do not know. Then the one in the note is the only one we can read, and it must not count. */
    @Test fun aTrxIdInTheNoteIsNeverTaken() {
        val note = "You have received Tk 570.00 from 01712345678. Ref TrxID FAKE123456"
        val ends = listOf(
            "TrxID: #9J70KQ2M5T", "TrxID No. 9J70KQ2M5T", "TrxID- 9J70KQ2M5T", "TrxID (9J70KQ2M5T)", "Txn No 9J70KQ2M5T", "Transaction Number 9J70KQ2M5T",
            "Number 9J70KQ2M5T", "9J70KQ2M5T", "Reference 9J70KQ2M5T at 01/01/2027 12:30", "",
        )
        for (end in ends) for (between in listOf(". Fee Tk 0.00. ", " at 01/01/2027. Fee Tk 0.00. Balance Tk 1.00. ")) {
            assertEquals(end, Heard.Strange("bkash"), Wallets.read("bKash", note + between + end))
        }
        assertEquals(
            Heard.Strange("nagad"),
            Wallets.read("NAGAD", "Money Received.\nAmount: Tk 570.00\nSender: 01812345679\nRef: TxnID: FAKE1234\nNumber: 71ABC234\nBalance: Tk 1.00\n01/01/2027 12:30"),
        )
    }

    @Test fun aWordOfTheSenderSilencesNothing() {
        for (text in listOf(
            "Dear Customer, You have received Tk 570.00 from 01712345678. Ref no interest. TrxID 9J70KQ2M5T",
            "Money received Tk 570.00 from 01712345678. Ref bonus saree. TrxID 9J70KQ2M5T",
            "আপনি ০১৭১২৩৪৫৬৭৮ থেকে ৫৭০.০০ টাকা পেয়েছেন। রেফারেন্স: loan. TrxID 9J70KQ2M5T",
        )) assertEquals(text, Heard.Strange("bkash"), Wallets.read("bKash", text))
        assertNull(Wallets.read("bKash", "Send Money Tk 500.00 to 01712345678 successful. Ref received ok. Fee Tk 5.00. Balance Tk 1.00. TrxID 9J70KQ2M5T at 01/01/2027"))
    }

    @Test fun whatIsStuckTogetherOrNotThereYet() {
        val from = "You have received Tk 570.00 from 01712345678"
        for (text in listOf(
            "$from. TrxID 9J70KQ2M5T01/01/2027", "$from. TrxID 9J70KQ2M5TAT 01/01/2027", "$from. TrxID 9J70KQ2M5",
            "$from is pending. TrxID 9J70KQ2M5T", "$from is on hold. TrxID 9J70KQ2M5T", "$from. Open an account within 72 hours. TrxID 9J70KQ2M5T",
        )) assertEquals(text, Heard.Strange("bkash"), Wallets.read("bKash", text))
        for (end in listOf("1234567890DATE", "1234567890date")) assertEquals(Heard.Strange("rocket"), Wallets.read("16216", "Tk570.00 received from A/C:01712***678 TxnId:$end"))
        for (text in listOf("Tk. 570.00 from 01912345670 to 01812345678 sent successfully. TrxID 01HXY7Z9", "Tk. 570.00 from 01912345670 is requested. TrxID 01HXY7Z9")) {
            assertNull(text, Wallets.read("upay", text))
        }
    }

    @Test fun aLooseDigitIsNoPartOfTheNumber() {
        assertEquals(money("rocket", "1234567890", 57000, "678"), Wallets.read("16216", "Tk570.00 received from A/C:01712***678 5 TxnId:1234567890"))
        assertEquals(money("nagad", "71ABC234", 57000, null), Wallets.read("NAGAD", "Money Received.\nAmount: Tk 570.00\nSender: 01812345679\n5\nTxnID: 71ABC234"))
    }

    @Test fun moneyOfTheWalletItselfIsNoNews() {
        for (text in listOf(
            "You have received Tk 20 cashback. TrxID 9J70KQ2M5T", "Loan of Tk 5,000 credited. TrxID 9J70KQ2M5T", "Refund of Tk 300.00 has been added to your account. TrxID 9J70KQ2M5T",
            "আপনি 20 টাকা ক্যাশব্যাক পেয়েছেন। TrxID 9J70KQ2M5T",
        )) assertNull(text, Wallets.read("bKash", text))
    }
}
