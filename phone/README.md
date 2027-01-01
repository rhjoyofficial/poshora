# The phone helper

A small Android app that tells a shop which money came. It reads the "money received" messages of bKash, Nagad, Rocket, Upay and CellFin as they arrive, and hands in five things: way, TrxID, sum, time and the last digits of the sender. Every other message is dropped on the phone.

- It asks for `RECEIVE_SMS` only. It cannot read messages that are already there.
- It uses nothing but what Android brings along.
- `Wallets.kt` knows how each wallet writes. When a wallet changes its texts, that is the place, with a new sample in `WalletsTest`.

```
./gradlew testDebugUnitTest lintDebug
./gradlew assembleDebug                                   # talks to this computer, after: adb reverse tcp:43515 tcp:43515
./gradlew assembleRelease -PposhoraHost=https://...       # needs an address with a lock
```

The JDK of Android Studio is enough (`JAVA_HOME`), and `ANDROID_HOME` says where the SDK is.
